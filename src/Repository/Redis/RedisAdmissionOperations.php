<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Repository\Redis;

use Maatify\RateLimiter\DTO\AdmissionOutcomeDTO;
use Maatify\RateLimiter\DTO\AdmissionReservationRequestDTO;
use Maatify\RateLimiter\DTO\AdmissionReservationResultDTO;
use Maatify\RateLimiter\DTO\AdmissionScopeDTO;
use Maatify\RateLimiter\DTO\AdmissionSharedConfigDTO;
use Maatify\RateLimiter\Enum\AdmissionOutcomeKindEnum;
use Maatify\RateLimiter\Enum\AdmissionPermitClaimEnum;
use Maatify\RateLimiter\Enum\AdmissionScopeKindEnum;
use Maatify\RateLimiter\Exception\AdmissionConfigurationException;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Service\AdmissionKeyDeriver;
use Maatify\RateLimiter\Service\KeyPreimageFraming;

/**
 * Redis implementation of the admission store operations (DEC-024, contract §2.4), used by `RedisFullCapabilityStore`.
 *
 * One Lua script per operation. No script calls `TIME` (DEC-016); `RESERVE`, `OUTCOME`, and `CLAIM_WITH_OUTCOME` take
 * the caller's `now` and relative TTLs, `CLAIM` takes the caller's `now`, bindings, and outcome and judges against the
 * stored `deadline` and `grace` (no relative TTL input), while `CONFIG_REBIND` and `MONOTONIC_COUNTER` do not depend
 * on caller time. Before its first write, each script validates the keys, types,
 * expiry invariants, and relevant fields/scores touched by its operation (`CLAIM` validates the permit record;
 * `OUTCOME` and `CLAIM_WITH_OUTCOME` validate the touched scopes and relevant scores; `RESERVE` validates the scopes,
 * permit record, and carried durable shared configuration), because Redis does not roll back the writes of a script
 * that fails half way. Present durable shared configuration (`pcfg`) and binding-epoch keys must carry no TTL
 * (`PTTL == -1`); `CONFIG_REBIND` replaces the registered configuration durably. On Redis 7.0+, the write paths
 * (`RESERVE`, `OUTCOME`, and `CLAIM_WITH_OUTCOME`) derive their exact write plan in execution order and check every
 * planned write command with `redis.acl_check_cmd` before the first write (`NOPERM …` naming only the command and
 * plan position, never keys, values, or permit ids); an ACL preflight refusal writes nothing (it is not a rollback for
 * other runtime Redis errors). Request-overlay commits (`RedisRequestOverlay`, DEC-037 / DEC-042) are separate. Malformed
 * stored state is a Lua error reply `malformed admission state: …`, returned before any write. The reference test executor
 * (`RespRedisCommandExecutor`) raises it as `RateLimiterException`; a Host executor whose client throws on an error reply
 * (phpredis: `RedisException`) propagates that exception unchanged, as `RedisCommandExecutorInterface` requires. It is
 * never a `BackendFailureException` and never a fallback. A refusal writes nothing, never prunes, and `RESERVE` never
 * writes a previous generation (while `OUTCOME` settlement may release a distinct previous-derived pending counter
 * scope when explicitly named per DEC-049). Every key carries the namespace hash tag, so all admission keys of a
 * namespace (hence of every verifier class) share one hash slot on the single, non-clustered Redis the store supports.
 *
 * Failure classification stays with the Host executor: `BackendFailureException` and every other throwable propagate
 * unchanged; nothing is wrapped and there is no fallback.
 *
 * @internal
 */
final class RedisAdmissionOperations
{
    private const PREFIX = 'maatify:rate-limiter:v1';

    private const PHYSICAL_SCOPE_MAGIC_PREFIX = 'maatify.rate-limiter.redis.adm.a1.scope.';
    private const PHYSICAL_PENDING_MAGIC = "maatify.rate-limiter.redis.adm.a1.pending\x00";
    private const PHYSICAL_CONFIG_MAGIC = "maatify.rate-limiter.redis.adm.a1.config\x00";

    /**
     * The largest integer Lua doubles and Redis represent exactly (2^53 - 1). On 32-bit PHP this literal is a `float` (it does not
     * fit a native `int`), so no PHP-side check may pass it where an `int` is required (`intdiv`, strict-typed parameters): the
     * comparisons below only compare a native `int` with it, which is exact on both widths because every native `int` it is
     * compared with is below 2^53 and therefore exactly representable as a double.
     */
    private const EXACT_MAX = 9007199254740991;

    /** A relative TTL in seconds that Redis can represent when added to a millisecond clock. */
    private const TTL_MAX = 9007199254740;

    private const PERMIT_EXISTS = 'permit_exists';

    private const KIND_CODE = [
        'counter' => 'c',
        'device_member' => 'd',
        'set_size' => 's',
        'bucket' => 'b',
    ];

    private const LUA_COMMON = <<<'LUA'
local EXACT = 9007199254740991
local function canonical(v)
  if v == nil or v == false or #v > 16 then return nil end
  if v == '0' or string.match(v, '^[1-9]%d*$') ~= nil then
    local x = tonumber(v)
    if x <= EXACT then return x end
  end
  return nil
end
local function nonBlank(v)
  return type(v) == 'string' and string.match(v, '[^ \t\r\n\11\12]') ~= nil
end
local function keyType(k) return redis.call('TYPE', k)['ok'] end
local function hasExpiry(k) return redis.call('TTL', k) >= 0 end
local function bad(what) return redis.error_reply('malformed admission state: ' .. what) end
-- Absent => {absent = true}; a valid record => its fields; anything else => nil, reason.
local function readPermit(k)
  local t = keyType(k)
  if t == 'none' then return {absent = true} end
  if t ~= 'hash' then return nil, 'permit record has type ' .. t end
  if not hasExpiry(k) then return nil, 'permit record has no expiry' end
  local f = redis.call('HMGET', k, 'state', 'lane', 'subject', 'operation', 'deadline', 'grace', 'outcome')
  local deadline, grace = canonical(f[5]), canonical(f[6])
  if (f[1] ~= 'ISSUED' and f[1] ~= 'CLAIMED') or not nonBlank(f[2]) or not nonBlank(f[3]) or not nonBlank(f[4]) or deadline == nil or grace == nil or deadline > EXACT - grace then
    return nil, 'permit record fields are malformed'
  end
  if f[1] == 'CLAIMED' and f[7] ~= 'failure' and f[7] ~= 'success' then return nil, 'permit record outcome is malformed' end
  return {state = f[1], lane = f[2], subject = f[3], operation = f[4], deadline = deadline, grace = grace, outcome = f[7]}
end
local function checkType(k, expected, label)
  if k == '' then return nil end
  local t = keyType(k)
  if t ~= 'none' and t ~= expected then return label .. ' key has type ' .. t end
  if t == expected and not hasExpiry(k) then return label .. ' key has no expiry' end
  return nil
end
-- Every score of a sorted set (absent included) is a canonical non-negative integer: true; any other score: false (DEC-017).
local function canonicalScores(k)
  if k == '' then return true end
  local all = redis.call('ZRANGE', k, 0, -1, 'WITHSCORES')
  for j = 2, #all, 2 do
    if canonical(all[j]) == nil then return false end
  end
  return true
end
local function liveMember(setKey, m, now)
  local score = redis.call('ZSCORE', setKey, m)
  return score ~= false and tonumber(score) > now
end
local function duePending(score, now, ttl)
  return score ~= false and tonumber(score) <= now and tonumber(score) > now - ttl
end
-- Settled size of a failure set: its live members plus the due pending members inside the window not live in it.
local function settledSize(setKey, pendingKey, now, ttl)
  local size = redis.call('ZCOUNT', setKey, '(' .. string.format('%d', now), '+inf')
  for _, m in ipairs(redis.call('ZRANGEBYSCORE', pendingKey, '(' .. string.format('%d', now - ttl), string.format('%d', now))) do
    if not liveMember(setKey, m, now) then size = size + 1 end
  end
  return size
end
-- Rank the expiry of each subject counted at now. When both sources contain
-- a subject, it occupies one slot until the later of the two expiries.
local function settledExpiryAtRank(setKey, pendingKey, nowStr, now, ttl, rank)
  local live = redis.call('ZRANGEBYSCORE', setKey, '(' .. nowStr, '+inf', 'WITHSCORES')
  local pending = redis.call('ZRANGEBYSCORE', pendingKey, '(' .. string.format('%d', now - ttl), nowStr, 'WITHSCORES')
  local byMember = {}
  for j = 1, #live, 2 do byMember[live[j]] = tonumber(live[j + 1]) end
  for j = 1, #pending, 2 do
    local member = pending[j]
    byMember[member] = math.max(byMember[member] or 0, tonumber(pending[j + 1]) + ttl)
  end
  local expiries = {}
  for _, expiry in pairs(byMember) do table.insert(expiries, expiry) end
  table.sort(expiries)
  return expiries[rank]
end
-- Bucket: absent => full; a valid bucket => its refilled credit; anything else => nil, reason.
local function readBucket(k, capacity, now)
  local t = keyType(k)
  if t == 'none' then return capacity, false end
  if t ~= 'hash' then return nil, 'bucket key has type ' .. t end
  if not hasExpiry(k) then return nil, 'bucket key has no expiry' end
  local f = redis.call('HMGET', k, 'credit', 'last')
  local credit, last = canonical(f[1]), canonical(f[2])
  if credit == nil or last == nil then return nil, 'bucket fields are malformed' end
  local elapsed = now - last
  if elapsed < 0 then elapsed = 0 end
  local refilled = credit + elapsed
  if refilled > capacity then refilled = capacity end
  return refilled, true
end
local function oldestLiveScore(cur, prev, nowStr, excess)
  if prev == '' or prev == nil then
    local res = redis.call('ZRANGEBYSCORE', cur, '(' .. nowStr, '+inf', 'WITHSCORES', 'LIMIT', excess - 1, 1)
    if #res >= 2 then return tonumber(res[2]) end
    return nil
  end
  local r1 = redis.call('ZRANGEBYSCORE', cur, '(' .. nowStr, '+inf', 'WITHSCORES', 'LIMIT', 0, excess)
  local r2 = redis.call('ZRANGEBYSCORE', prev, '(' .. nowStr, '+inf', 'WITHSCORES', 'LIMIT', 0, excess)
  local scores = {}
  for j = 2, #r1, 2 do table.insert(scores, tonumber(r1[j])) end
  for j = 2, #r2, 2 do table.insert(scores, tonumber(r2[j])) end
  table.sort(scores)
  return scores[excess]
end
LUA;

    private const RESERVE = self::LUA_COMMON . "\n" . <<<'LUA'
local nowStr = ARGV[1]
local now = tonumber(nowStr)
local n = tonumber(ARGV[2])
local hasPermit = ARGV[3] == '1'
local sc = {}
-- Phase 1: read and validate every key of every scope and of the permit. Nothing is written.
for i = 1, n do
  local base = 9 + (i - 1) * 6
  local kind = ARGV[base]
  local cap = tonumber(ARGV[base + 1])
  local ttl = tonumber(ARGV[base + 2])
  local cur, prev = KEYS[2 * i - 1], KEYS[2 * i]
  local s = {kind = kind, cap = cap, ttl = ttl, cur = cur, prev = prev, member = ARGV[base + 3], prevMember = ARGV[base + 4]}
  s.settles = ARGV[base + 5] == '1'
  if kind == 'c' then
    local e1 = checkType(cur, 'zset', 'counter')
    if e1 then return bad(e1) end
    local e2 = checkType(prev, 'zset', 'previous counter')
    if e2 then return bad(e2) end
    if not canonicalScores(cur) or not canonicalScores(prev) then
      return bad('counter member score is not a canonical non-negative integer')
    end
    local a = redis.call('ZCOUNT', cur, '(' .. nowStr, '+inf')
    local b = 0
    if prev ~= '' then b = redis.call('ZCOUNT', prev, '(' .. nowStr, '+inf') end
    s.a, s.b = a, b
  elseif kind == 'd' then
    local e1 = checkType(cur, 'zset', 'device set')
    if e1 then return bad(e1) end
    local e2 = checkType(prev, 'zset', 'previous device set')
    if e2 then return bad(e2) end
    -- Every score enters the gate (ZSCORE, ZCOUNT) or the prune of phase 3, so every score of both sets is validated here.
    if not canonicalScores(cur) or not canonicalScores(prev) then
      return bad('device member score is not a canonical non-negative integer')
    end
    local exists = false
    local score = redis.call('ZSCORE', cur, s.member)
    if score and tonumber(score) > now then exists = true end
    if not exists and s.prevMember ~= '' then
      local pcur = redis.call('ZSCORE', cur, s.prevMember)
      if pcur and tonumber(pcur) > now then exists = true end
    end
    if not exists and prev ~= '' then
      if s.prevMember ~= '' then
        local pscore = redis.call('ZSCORE', prev, s.prevMember)
        if pscore and tonumber(pscore) > now then exists = true end
      end
      if not exists then
        local cscore = redis.call('ZSCORE', prev, s.member)
        if cscore and tonumber(cscore) > now then exists = true end
      end
    end
    local live = redis.call('ZCOUNT', cur, '(' .. nowStr, '+inf')
    if prev ~= '' then live = live + redis.call('ZCOUNT', prev, '(' .. nowStr, '+inf') end
    s.exists, s.live = exists, live
  elseif kind == 's' then
    -- A set scope carries its pending key in the slot a previous generation would use.
    local e = checkType(cur, 'zset', 'set')
    if e then return bad(e) end
    if not canonicalScores(cur) then return bad('set member score is not a canonical non-negative integer') end
    s.inSet = liveMember(cur, s.member, now)
    if s.settles then
      local ep = checkType(prev, 'zset', 'pending set')
      if ep then return bad(ep) end
      -- Every pending score enters the settled size and the membership test below.
      if not canonicalScores(prev) then return bad('pending member score is not a canonical non-negative integer') end
      s.pending = prev
      s.deadline = hasPermit and tonumber(ARGV[7]) or 0
      s.isMember = s.inSet or duePending(redis.call('ZSCORE', prev, s.member), now, ttl)
      s.card = settledSize(cur, prev, now, ttl)
    else
      -- Tombstone semantics (the operations as merged at d6aea4d): the pending key is neither read nor written.
      s.isMember = s.inSet
      s.card = redis.call('ZCOUNT', cur, '(' .. nowStr, '+inf')
    end
  elseif kind == 'b' then
    s.full = cap * ttl
    local credit, existsOrErr = readBucket(cur, s.full, now)
    if credit == nil then return bad(existsOrErr) end
    s.credit, s.present = credit, existsOrErr
  else
    return bad('unknown scope kind')
  end
  sc[i] = s
end
local permitKey = KEYS[2 * n + 1]
local permitExists = false
if hasPermit then
  local record, err = readPermit(permitKey)
  if record == nil then return bad(err) end
  permitExists = not record.absent
end
-- Shared configuration (DEC-049, durable key without previousKey): compare before any gate and any write; register in phase 3.
local cfgKey, cfgValue = KEYS[2 * n + 2], ARGV[9 + 6 * n]
local cfgRegister = nil
if cfgValue ~= '' then
  local stored = nil
  if cfgKey ~= '' then
    local t = keyType(cfgKey)
    if t ~= 'none' then
      if t ~= 'string' then return bad('shared configuration key has type ' .. t) end
      if redis.call('PTTL', cfgKey) ~= -1 then return bad('shared configuration key has an expiry') end
      local v = redis.call('GET', cfgKey)
      local n = canonical(v)
      if v ~= 'off' and (n == nil or n < 1) then return bad('shared configuration value is malformed') end
      stored = v
    end
  end
  if stored ~= nil and stored ~= cfgValue then return {2, 0, 0} end
  if stored == nil then cfgRegister = cfgValue end
end
-- Phase 2: gates, in the order of the request. Keep the first refusal and the longest wait without writing.
local firstRefusal = nil
local longestRetry = 0
for i = 1, n do
  local s = sc[i]
  local retry = nil
  if s.kind == 'c' then
    if s.a + s.b >= s.cap then
      local excess = s.a + s.b - s.cap + 1
      local target = oldestLiveScore(s.cur, s.prev, nowStr, excess)
      retry = target and math.max(1, target - now) or 1
    end
  elseif s.kind == 'd' then
    if not s.exists and s.live >= s.cap then
      local excess = s.live - s.cap + 1
      local target = oldestLiveScore(s.cur, s.prev, nowStr, excess)
      retry = target and math.max(1, target - now) or 1
    end
  elseif s.kind == 's' then
    if not s.isMember and s.card >= s.cap then
      local excess = s.card - s.cap + 1
      local target
      if s.settles then
        target = settledExpiryAtRank(s.cur, s.pending, nowStr, now, s.ttl, excess)
      else
        target = oldestLiveScore(s.cur, '', nowStr, excess)
      end
      retry = target and math.max(1, target - now) or 1
    end
  else
    if s.credit < s.ttl then retry = s.ttl - s.credit end
  end
  if retry then
    if not firstRefusal then firstRefusal = i end
    longestRetry = math.max(longestRetry, retry)
  end
end
if firstRefusal then return {0, firstRefusal, longestRetry} end
if permitExists then return {0, 0, 0} end
-- Phase 3: derive the exact write plan from validated state, check every planned write command against the account's ACL
-- before the first write (DEC-042 pattern), and then execute the plan in order.
local plan = {}
if cfgRegister ~= nil then
  plan[#plan + 1] = {'SET', cfgKey, cfgRegister}
end
for i = 1, n do
  local s = sc[i]
  if s.kind == 'c' then
    plan[#plan + 1] = {'ZREMRANGEBYSCORE', s.cur, '-inf', nowStr}
    plan[#plan + 1] = {'ZADD', s.cur, string.format('%d', now + s.ttl), s.member}
    plan[#plan + 1] = {'EXPIRE', s.cur, s.ttl}
  elseif s.kind == 'd' then
    if not s.exists then
      plan[#plan + 1] = {'ZREMRANGEBYSCORE', s.cur, '-inf', nowStr}
      plan[#plan + 1] = {'ZADD', s.cur, string.format('%d', now + s.ttl), s.member}
      plan[#plan + 1] = {'EXPIRE', s.cur, s.ttl}
    end
  elseif s.kind == 's' then
    if hasPermit and s.settles and not s.inSet then
      local life = s.deadline - now + s.ttl
      if life < 1 then life = 1 end
      local pendingTtl = redis.call('TTL', s.pending)
      local surviving = pendingTtl >= life and #redis.call('ZRANGEBYSCORE', s.pending, '(' .. string.format('%d', now - s.ttl), '+inf', 'LIMIT', 0, 1) > 0
      plan[#plan + 1] = {'ZREMRANGEBYSCORE', s.pending, '-inf', string.format('%d', now - s.ttl)}
      plan[#plan + 1] = {'ZADD', s.pending, 'LT', string.format('%d', s.deadline), s.member}
      if not surviving then
        plan[#plan + 1] = {'EXPIRE', s.pending, string.format('%d', life)}
      end
    end
  elseif s.kind == 'b' then
    local remaining = s.credit - s.ttl
    plan[#plan + 1] = {'HSET', s.cur, 'credit', string.format('%d', remaining), 'last', nowStr}
    local untilFull = s.full - remaining
    if untilFull < 1 then untilFull = 1 end
    plan[#plan + 1] = {'EXPIRE', s.cur, string.format('%d', untilFull)}
  end
end
if hasPermit then
  plan[#plan + 1] = {'HSET', permitKey, 'state', 'ISSUED', 'lane', ARGV[4], 'subject', ARGV[5], 'operation', ARGV[6], 'deadline', ARGV[7], 'grace', ARGV[8]}
  local life = tonumber(ARGV[7]) + tonumber(ARGV[8]) - now
  if life < 1 then life = 1 end
  plan[#plan + 1] = {'EXPIRE', permitKey, string.format('%d', life)}
end
if redis.acl_check_cmd then
  for index, op in ipairs(plan) do
    if not redis.acl_check_cmd(unpack(op)) then
      return redis.error_reply('NOPERM admission reservation: the account may not run ' .. op[1] .. ' (plan step ' .. index .. ' of ' .. #plan .. ')')
    end
  end
end
for _, op in ipairs(plan) do redis.call(unpack(op)) end
return {1, 0, 0}
LUA;

    private const OUTCOME = self::LUA_COMMON . "\n" . <<<'LUA'
local nowStr = ARGV[1]
local now = tonumber(nowStr)
local n = tonumber(ARGV[2])
local success = ARGV[3] == 's'
local sc = {}
-- Phase 1: validate every key this outcome will touch. Nothing is written.
for i = 1, n do
  local base = 4 + (i - 1) * 6
  local kind = ARGV[base]
  local cap = tonumber(ARGV[base + 1])
  local ttl = tonumber(ARGV[base + 2])
  local cur = KEYS[2 * i - 1]
  local s = {kind = kind, cap = cap, ttl = ttl, cur = cur, member = ARGV[base + 3], keepsSettled = ARGV[base + 4] == '1'}
  s.settlesOut = ARGV[base + 5] == '1'
  if kind == 's' then
    local e = checkType(cur, 'zset', 'set')
    if e then return bad(e) end
    if not canonicalScores(cur) then return bad('set member score is not a canonical non-negative integer') end
    if s.settlesOut then
      local ep = checkType(KEYS[2 * i], 'zset', 'pending set')
      if ep then return bad(ep) end
      s.pending = KEYS[2 * i]
      local score = redis.call('ZSCORE', s.pending, s.member)
      if score then
        s.score = canonical(score)
        if s.score == nil then return bad('pending member score is not a canonical non-negative integer') end
      end
    end
  elseif kind == 'c' and (success or s.keepsSettled) then
    local e = checkType(cur, 'zset', 'counter')
    if e then return bad(e) end
    if not canonicalScores(cur) then return bad('counter member score is not a canonical non-negative integer') end
  elseif kind == 'b' and success then
    s.full = cap * ttl
    local credit, existsOrErr = readBucket(cur, s.full, now)
    if credit == nil then return bad(existsOrErr) end
    s.credit, s.present = credit, existsOrErr
  end
  sc[i] = s
end
-- Phase 2: derive the exact write plan from validated state, check every planned write command against the account's ACL
-- before the first write (DEC-042 pattern), and then execute the plan in order. A failure settles its member; a success
-- cancels a pending member that is not yet due, removes a settled one unless the scope keeps it, and refunds counters and
-- the bucket. A success never removes a due pending member.
local plan = {}
for i = 1, n do
  local s = sc[i]
  if s.kind == 's' then
    if success then
      if s.settlesOut then
        if not s.keepsSettled then plan[#plan + 1] = {'ZREM', s.cur, s.member} end
        if s.score ~= nil and s.score > now then plan[#plan + 1] = {'ZREM', s.pending, s.member} end
      else
        plan[#plan + 1] = {'ZREM', s.cur, s.member}
      end
    else
      plan[#plan + 1] = {'ZREMRANGEBYSCORE', s.cur, '-inf', nowStr}
      plan[#plan + 1] = {'ZADD', s.cur, string.format('%d', now + s.ttl), s.member}
      plan[#plan + 1] = {'EXPIRE', s.cur, string.format('%d', s.ttl)}
      if s.settlesOut then plan[#plan + 1] = {'ZREM', s.pending, s.member} end
    end
  elseif s.kind == 'c' and (success or s.keepsSettled) then
    -- For a counter the flag slot is `releasesOnFailure`: the pending-permit slot is freed by either outcome (#206).
    if s.member ~= '' then plan[#plan + 1] = {'ZREM', s.cur, s.member} end
  elseif s.kind == 'b' and success and s.present then
    local credit = s.credit + s.ttl
    if credit >= s.full then
      plan[#plan + 1] = {'DEL', s.cur}
    else
      plan[#plan + 1] = {'HSET', s.cur, 'credit', string.format('%d', credit), 'last', nowStr}
      plan[#plan + 1] = {'EXPIRE', s.cur, string.format('%d', s.full - credit)}
    end
  end
end
if redis.acl_check_cmd then
  for index, op in ipairs(plan) do
    if not redis.acl_check_cmd(unpack(op)) then
      return redis.error_reply('NOPERM admission outcome: the account may not run ' .. op[1] .. ' (plan step ' .. index .. ' of ' .. #plan .. ')')
    end
  end
end
for _, op in ipairs(plan) do redis.call(unpack(op)) end
return 1
LUA;

    private const CLAIM = self::LUA_COMMON . "\n" . <<<'LUA'
local now = tonumber(ARGV[1])
local record, err = readPermit(KEYS[1])
if record == nil then return bad(err) end
if record.absent then return 'unknown' end
if now >= record.deadline + record.grace then return 'unknown' end
if record.lane ~= ARGV[2] or record.subject ~= ARGV[3] or record.operation ~= ARGV[4] then return 'rejected' end
if record.state == 'CLAIMED' then
  if record.outcome == ARGV[5] then return 'duplicate' end
  return 'conflict'
end
if now >= record.deadline then return 'late' end
redis.call('HSET', KEYS[1], 'state', 'CLAIMED', 'outcome', ARGV[5])
return 'accepted'
LUA;

    private const CLAIM_WITH_OUTCOME = self::LUA_COMMON . "\n" . <<<'LUA'
local nowStr = ARGV[1]
local now = tonumber(nowStr)
local lane = ARGV[2]
local subject = ARGV[3]
local operation = ARGV[4]
local outcomeKind = ARGV[5]
local n = tonumber(ARGV[6])

-- Phase 1: validate permit record
local permitKey = KEYS[1]
local record, err = readPermit(permitKey)
if record == nil then return bad(err) end
if record.absent then return 'unknown' end
if now >= record.deadline + record.grace then return 'unknown' end
if record.lane ~= lane or record.subject ~= subject or record.operation ~= operation then return 'rejected' end
if record.state == 'CLAIMED' then
  if record.outcome == outcomeKind then return 'duplicate' end
  return 'conflict'
end
if now >= record.deadline then return 'late' end

-- Phase 2: validate every scope before any write. Malformed state throws while permit remains ISSUED.
local success = outcomeKind == 'success'
local sc = {}
for i = 1, n do
  local base = 7 + (i - 1) * 6
  local kind = ARGV[base]
  local cap = tonumber(ARGV[base + 1])
  local ttl = tonumber(ARGV[base + 2])
  local cur = KEYS[2 * i]
  local prev = KEYS[2 * i + 1]
  local s = {kind = kind, cap = cap, ttl = ttl, cur = cur, prev = prev, member = ARGV[base + 3], keepsSettled = ARGV[base + 4] == '1'}
  s.settlesOut = ARGV[base + 5] == '1'
  if kind == 's' then
    local e = checkType(cur, 'zset', 'set')
    if e then return bad(e) end
    if not canonicalScores(cur) then return bad('set member score is not a canonical non-negative integer') end
    if s.settlesOut then
      local ep = checkType(prev, 'zset', 'pending set')
      if ep then return bad(ep) end
      s.pending = prev
      local score = redis.call('ZSCORE', prev, s.member)
      if score then
        s.score = canonical(score)
        if s.score == nil then return bad('pending member score is not a canonical non-negative integer') end
      end
    end
  elseif kind == 'c' and (success or s.keepsSettled) then
    local e = checkType(cur, 'zset', 'counter')
    if e then return bad(e) end
    if not canonicalScores(cur) then return bad('counter member score is not a canonical non-negative integer') end
  elseif kind == 'b' and success then
    s.full = cap * ttl
    local credit, existsOrErr = readBucket(cur, s.full, now)
    if credit == nil then return bad(existsOrErr) end
    s.credit, s.present = credit, existsOrErr
  end
  sc[i] = s
end

-- Phase 3: derive the write plan (DEC-036, DEC-042). The plan is the exact sequence of write commands this settlement will issue, built
-- from the state validated above and nothing else; no command is sent while it is built.
local plan = {}
plan[#plan + 1] = {'HSET', permitKey, 'state', 'CLAIMED', 'outcome', outcomeKind}
for i = 1, n do
  local s = sc[i]
  if s.kind == 's' then
    if success then
      if s.settlesOut then
        if (not s.keepsSettled) then plan[#plan + 1] = {'ZREM', s.cur, s.member} end
        if (s.score ~= nil) and s.score > now then plan[#plan + 1] = {'ZREM', s.pending, s.member} end
      else
        plan[#plan + 1] = {'ZREM', s.cur, s.member}
      end
    else
      plan[#plan + 1] = {'ZREMRANGEBYSCORE', s.cur, '-inf', nowStr}
      plan[#plan + 1] = {'ZADD', s.cur, string.format('%d', now + s.ttl), s.member}
      plan[#plan + 1] = {'EXPIRE', s.cur, string.format('%d', s.ttl)}
      if s.settlesOut then plan[#plan + 1] = {'ZREM', s.pending, s.member} end
    end
  elseif s.kind == 'c' and (success or s.keepsSettled) then
    -- For a counter the flag slot is `releasesOnFailure`: the pending-permit slot is freed by either outcome (#206).
    if s.member ~= '' then plan[#plan + 1] = {'ZREM', s.cur, s.member} end
  elseif s.kind == 'b' and success and s.present then
    local credit = s.credit + s.ttl
    if credit >= s.full then
      plan[#plan + 1] = {'DEL', s.cur}
    else
      plan[#plan + 1] = {'HSET', s.cur, 'credit', string.format('%d', credit), 'last', nowStr}
      plan[#plan + 1] = {'EXPIRE', s.cur, string.format('%d', s.full - credit)}
    end
  end
end

-- Phase 4: the whole plan is checked against the account's ACL before the first write, inside this script (atomic with the writes). A command
-- the account may not run refuses the settlement with a NOPERM error reply: the permit stays ISSUED and no key, value or expiry changes.
-- The message names the command and its position, never a key, a value or a permit id. A server without redis.acl_check_cmd (before
-- Redis 7.0) keeps the earlier behaviour: the check is skipped.
if redis.acl_check_cmd then
  for index, op in ipairs(plan) do
    if not redis.acl_check_cmd(unpack(op)) then
      return redis.error_reply('NOPERM admission outcome settlement: the account may not run ' .. op[1] .. ' (plan step ' .. index .. ' of ' .. #plan .. ')')
    end
  end
end

-- Phase 5: execute the plan that passed the check, in order.
for _, op in ipairs(plan) do redis.call(unpack(op)) end

return 'accepted'
LUA;

    private const CONFIG_REBIND = self::LUA_COMMON . "\n" . <<<'LUA'
local t = keyType(KEYS[1])
if t ~= 'none' and t ~= 'string' then return bad('shared configuration key has type ' .. t) end
redis.call('SET', KEYS[1], ARGV[1])
return 1
LUA;

    private const MONOTONIC_COUNTER = self::LUA_COMMON . "\n" . <<<'LUA'
local label = ARGV[3]
local maxVal = tonumber(ARGV[2])
if maxVal == nil or maxVal > EXACT then maxVal = EXACT end
local function readCounter(k)
  if k == '' then return 0, false end
  local t = keyType(k)
  if t == 'none' then return 0, false end
  if t ~= 'string' then return nil, label .. ' key has type ' .. t end
  if label == 'epoch' and redis.call('PTTL', k) ~= -1 then return nil, label .. ' key has an expiry' end
  local v = canonical(redis.call('GET', k))
  if v == nil then return nil, label .. ' value is not a canonical non-negative integer' end
  return v, true
end
local current, currentPresent = readCounter(KEYS[1])
if current == nil then return bad(currentPresent) end
local previous, previousPresent = readCounter(KEYS[2])
if previous == nil then return bad(previousPresent) end
if ARGV[1] == 'read' then
  local out = currentPresent and current or previous
  if out > maxVal then return bad(label .. ' value exceeds caller integer range') end
  return out
end
local value = current
if previous > value then value = previous end
if value >= maxVal then return bad(label .. ' overflow') end
value = value + 1
redis.call('SET', KEYS[1], string.format('%d', value))
return value
LUA;

    public function __construct(
        private readonly RedisCommandExecutorInterface $redis,
        private readonly string $namespace,
    ) {}

    public function scopeKey(string $verifierClass, AdmissionScopeKindEnum $kind, string $key): string
    {
        $code = self::KIND_CODE[$kind->value];
        $preimage = KeyPreimageFraming::encodeTuple(
            self::PHYSICAL_SCOPE_MAGIC_PREFIX . $code . "\x00",
            [$verifierClass, $key],
            'admission physical scope key',
        );

        return $this->base() . ':' . $code . ':' . hash('sha256', $preimage);
    }

    /** Pending (not yet settled) members of a failure set: a zset scored by the permit deadline, same logical key as its set. */
    public function pendingKey(string $verifierClass, string $key): string
    {
        $preimage = KeyPreimageFraming::encodeTuple(
            self::PHYSICAL_PENDING_MAGIC,
            [$verifierClass, $key],
            'admission physical pending key',
        );

        return $this->base() . ':p:' . hash('sha256', $preimage);
    }

    /** The registered durable shared configuration of a budget group (DEC-049): a plain string, no expiry. */
    public function configKey(string $verifierClass, string $key): string
    {
        $preimage = KeyPreimageFraming::encodeTuple(
            self::PHYSICAL_CONFIG_MAGIC,
            [$verifierClass, $key],
            'admission physical config key',
        );

        return $this->base() . ':cfg:' . hash('sha256', $preimage);
    }

    public function rebindConfig(string $verifierClass, AdmissionSharedConfigDTO $config): void
    {
        $reply = $this->eval(self::CONFIG_REBIND, [$this->configKey($verifierClass, $config->key)], [$config->value]);
        if ($this->integer($reply, 'admission configuration rebind') !== 1) {
            throw new RateLimiterException('Malformed admission configuration rebind response.');
        }
    }

    public function permitKey(string $permitId): string
    {
        return $this->base() . ':permit:' . hash('sha256', $permitId);
    }

    /** Physical key for the fleet-fence family (DEC-048 D3: strictly separate from binding epochs). */
    public function fenceKey(string $key): string
    {
        return $this->base() . ':fence:' . hash('sha256', $key);
    }

    /** Physical key for the durable account binding-epoch family (DEC-048 D3: strictly separate from fleet fences). */
    public function epochKey(string $key): string
    {
        return $this->base() . ':epoch:' . hash('sha256', $key);
    }

    public function reserve(AdmissionReservationRequestDTO $request, int $now): AdmissionReservationResultDTO
    {
        $this->assertTime($now);
        $this->assertScopes($request->scopes, $now, true);
        $permit = $request->permit;
        if ($permit !== null) {
            if ($permit->deadlineAt > self::EXACT_MAX - $permit->graceSeconds) {
                throw new RateLimiterException('Admission permit deadline and grace are not representable.');
            }
            if ($permit->deadlineAt + $permit->graceSeconds - $now > self::TTL_MAX) {
                throw new RateLimiterException('Admission permit lifetime exceeds the representable expiry.');
            }
        }
        if ($permit !== null) {
            foreach ($request->scopes as $scope) {
                if ($scope->kind === AdmissionScopeKindEnum::SET_SIZE && $scope->settlesOnExpiry && $permit->deadlineAt - $now > $scope->ttlSeconds) {
                    throw new RateLimiterException('Admission permit deadline lies beyond the lifetime of a failure-set scope.');
                }
            }
        }
        foreach ($request->scopes as $scope) {
            if ($scope->kind === AdmissionScopeKindEnum::COUNTER) {
                $member = $scope->member;
                if (($member === null || $member === '') && ($permit === null || $permit->id === '')) {
                    throw new RateLimiterException('A counter admission scope requires a member.');
                }
            }
        }
        $keys = [];
        $args = [
            (string) $now,
            (string) count($request->scopes),
            $permit === null ? '0' : '1',
            $permit->lane ?? '',
            $permit->subject ?? '',
            $permit->operation ?? '',
            (string) ($permit->deadlineAt ?? 0),
            (string) ($permit->graceSeconds ?? 0),
        ];
        foreach ($request->scopes as $scope) {
            $previous = $this->previousKeyOf($scope);
            $keys[] = $this->scopeKey($request->verifierClass, $scope->kind, $scope->key);
            $keys[] = $scope->kind === AdmissionScopeKindEnum::SET_SIZE
                ? $this->pendingKey($request->verifierClass, $scope->key)
                : ($previous === null ? '' : $this->scopeKey($request->verifierClass, $scope->kind, $previous));
            $member = $scope->member;
            if ($scope->kind === AdmissionScopeKindEnum::COUNTER && ($member === null || $member === '')) {
                $member = $permit?->id;
            }
            array_push(
                $args,
                self::KIND_CODE[$scope->kind->value],
                (string) $scope->capacity,
                (string) $scope->ttlSeconds,
                $member ?? '',
                $scope->previousMember ?? '',
                $scope->settlesOnExpiry ? '1' : '0',
            );
        }
        $keys[] = $permit === null ? '' : $this->permitKey($permit->id);
        $config = $request->sharedConfig;
        $keys[] = $config === null ? '' : $this->configKey($request->verifierClass, $config->key);
        $args[] = $config === null ? '' : $config->value;

        $tuple = $this->tuple($this->eval(self::RESERVE, $keys, $args), 3, 'admission reservation');
        $verdict = $this->integer($tuple[0], 'admission reservation verdict');
        $index = $this->integer($tuple[1], 'admission reservation scope');
        $retry = $this->integer($tuple[2], 'admission reservation retry-after');
        if ($verdict === 2) {
            if ($config === null || $index !== 0 || $retry !== 0) {
                throw new RateLimiterException('Malformed admission reservation response.');
            }
            throw new AdmissionConfigurationException('The admission shared configuration of this worker (proven pending permit limit ' . $config->value . ') differs from the one registered for budget group "' . $request->verifierClass . '". No reservation was made. Align every worker, or rebind the shared value explicitly (DEC-049).');
        }
        if ($verdict === 1 && $index === 0 && $retry === 0) {
            return new AdmissionReservationResultDTO(true);
        }
        if ($verdict !== 0) {
            throw new RateLimiterException('Malformed admission reservation response.');
        }
        if ($index === 0) {
            if ($permit === null || $retry !== 0) {
                throw new RateLimiterException('Malformed admission reservation response.');
            }

            return new AdmissionReservationResultDTO(false, self::PERMIT_EXISTS);
        }
        if ($index < 1 || $index > count($request->scopes) || $retry < 1 || $retry > self::EXACT_MAX - $now) {
            throw new RateLimiterException('Malformed admission reservation response.');
        }

        return new AdmissionReservationResultDTO(false, $request->scopes[$index - 1]->name, $retry);
    }

    public function applyOutcome(AdmissionOutcomeDTO $outcome, int $now): void
    {
        $this->assertTime($now);
        $this->assertScopes($outcome->scopes, $now, false);
        if ($outcome->scopes === []) {
            return;
        }
        $keys = [];
        $args = [(string) $now, (string) count($outcome->scopes), $outcome->outcome === AdmissionOutcomeKindEnum::SUCCESS ? 's' : 'f'];
        foreach ($outcome->scopes as $scope) {
            $keys[] = $this->scopeKey($outcome->verifierClass, $scope->kind, $scope->key);
            $keys[] = $scope->kind === AdmissionScopeKindEnum::SET_SIZE ? $this->pendingKey($outcome->verifierClass, $scope->key) : '';
            $member = $scope->member;
            if ($scope->kind === AdmissionScopeKindEnum::COUNTER && ($member === null || $member === '')) {
                $member = $outcome->permitId ?? '';
            }
            array_push(
                $args,
                self::KIND_CODE[$scope->kind->value],
                (string) $scope->capacity,
                (string) $scope->ttlSeconds,
                $member ?? '',
                ($scope->successKeepsSettled || $scope->releasesOnFailure) ? '1' : '0',
                $scope->settlesOnExpiry ? '1' : '0',
            );
        }
        if ($this->integer($this->eval(self::OUTCOME, $keys, $args), 'admission outcome response') !== 1) {
            throw new RateLimiterException('Malformed admission outcome response.');
        }
    }

    public function claimPermit(string $permitId, string $lane, string $subject, string $operation, AdmissionOutcomeKindEnum $outcome, int $now): AdmissionPermitClaimEnum
    {
        $this->assertTime($now);
        foreach (['permit id' => $permitId, 'lane' => $lane, 'subject' => $subject, 'operation' => $operation] as $label => $value) {
            if (! AdmissionKeyDeriver::isNonBlank($value)) {
                throw new RateLimiterException('Admission permit ' . $label . ' must not be empty.');
            }
        }
        $reply = $this->eval(self::CLAIM, [$this->permitKey($permitId)], [(string) $now, $lane, $subject, $operation, $outcome->value]);
        $claim = is_string($reply) ? AdmissionPermitClaimEnum::tryFrom($reply) : null;
        if ($claim === null) {
            throw new RateLimiterException('Malformed admission permit claim response.');
        }

        return $claim;
    }

    public function claimAdmissionPermitWithOutcome(
        string $lane,
        string $subject,
        string $operation,
        AdmissionOutcomeDTO $outcome,
        int $now,
    ): AdmissionPermitClaimEnum {
        $this->assertTime($now);
        $permitId = $outcome->permitId;
        if ($permitId === null || ! AdmissionKeyDeriver::isNonBlank($permitId)) {
            throw new RateLimiterException('Admission permit id is required for atomic outcome claim.');
        }
        foreach (['permit id' => $permitId, 'lane' => $lane, 'subject' => $subject, 'operation' => $operation] as $label => $value) {
            if (! AdmissionKeyDeriver::isNonBlank($value)) {
                throw new RateLimiterException('Admission permit ' . $label . ' must not be empty.');
            }
        }
        $this->assertScopes($outcome->scopes, $now, false);

        $keys = [$this->permitKey($permitId)];
        $args = [
            (string) $now,
            $lane,
            $subject,
            $operation,
            $outcome->outcome->value,
            (string) count($outcome->scopes),
        ];
        foreach ($outcome->scopes as $scope) {
            $keys[] = $this->scopeKey($outcome->verifierClass, $scope->kind, $scope->key);
            $keys[] = $scope->kind === AdmissionScopeKindEnum::SET_SIZE ? $this->pendingKey($outcome->verifierClass, $scope->key) : '';
            $member = $scope->member;
            if ($scope->kind === AdmissionScopeKindEnum::COUNTER && ($member === null || $member === '')) {
                $member = $permitId;
            }
            array_push(
                $args,
                self::KIND_CODE[$scope->kind->value],
                (string) $scope->capacity,
                (string) $scope->ttlSeconds,
                $member ?? '',
                ($scope->successKeepsSettled || $scope->releasesOnFailure) ? '1' : '0',
                $scope->settlesOnExpiry ? '1' : '0',
            );
        }
        $reply = $this->eval(self::CLAIM_WITH_OUTCOME, $keys, $args);
        $claim = is_string($reply) ? AdmissionPermitClaimEnum::tryFrom($reply) : null;
        if ($claim === null) {
            throw new RateLimiterException('Malformed atomic admission permit claim response.');
        }

        return $claim;
    }

    public function readFence(string $key, ?string $previousKey): int
    {
        return $this->monotonicCounter('read', 'fence', $key, $previousKey, fn(string $k): string => $this->fenceKey($k));
    }

    public function bumpFence(string $key, ?string $previousKey): int
    {
        return $this->monotonicCounter('bump', 'fence', $key, $previousKey, fn(string $k): string => $this->fenceKey($k));
    }

    public function readEpoch(string $key): int
    {
        return $this->monotonicCounter('read', 'epoch', $key, null, fn(string $k): string => $this->epochKey($k));
    }

    public function bumpEpoch(string $key): int
    {
        return $this->monotonicCounter('bump', 'epoch', $key, null, fn(string $k): string => $this->epochKey($k));
    }

    /** @param \Closure(string): string $physicalKey */
    private function monotonicCounter(string $mode, string $label, string $key, ?string $previousKey, \Closure $physicalKey): int
    {
        if (! AdmissionKeyDeriver::isNonBlank($key)) {
            throw new RateLimiterException('Admission ' . $label . ' key must not be empty.');
        }
        $previousKey = $previousKey === $key ? null : $previousKey;
        if ($previousKey !== null && ! AdmissionKeyDeriver::isNonBlank($previousKey)) {
            throw new RateLimiterException('Admission ' . $label . ' previous key must not be blank.');
        }
        $value = $this->integer(
            $this->eval(
                self::MONOTONIC_COUNTER,
                [$physicalKey($key), $previousKey === null ? '' : $physicalKey($previousKey)],
                [$mode, self::nativeCounterMaxDecimal(), $label],
            ),
            'admission ' . $label . ' response',
        );
        $min = $mode === 'bump' ? 1 : 0;
        if ($value < $min || $value > self::EXACT_MAX) {
            throw new RateLimiterException('Malformed admission ' . $label . ' response.');
        }

        return $value;
    }

    private static function nativeCounterMaxDecimal(): string
    {
        return (float) PHP_INT_MAX < (float) self::EXACT_MAX
            ? (string) PHP_INT_MAX
            : '9007199254740991';
    }

    private function base(): string
    {
        return self::PREFIX . ':{' . hash('sha256', $this->namespace) . '}:adm:a1';
    }

    private function previousKeyOf(AdmissionScopeDTO $scope): ?string
    {
        return $scope->previousKey === $scope->key ? null : $scope->previousKey;
    }

    private function assertTime(int $now): void
    {
        if ($now < 0 || $now > self::EXACT_MAX) {
            throw new RateLimiterException('Admission caller time must be a non-negative representable timestamp.');
        }
    }

    /**
     * Rejects, before any command is sent, every request the scripts could not serve exactly: a scope whose fields do not
     * fit its kind, a duplicated key, or numbers that Lua doubles or Redis expiries cannot represent.
     *
     * @param list<AdmissionScopeDTO> $scopes
     */
    private function assertScopes(array $scopes, int $now, bool $reserve): void
    {
        $seen = [];
        $previousKeys = [];
        foreach ($scopes as $scope) {
            if ($reserve && $scope->name === self::PERMIT_EXISTS) {
                throw new RateLimiterException('Admission scope name is reserved.');
            }
            $previous = $this->previousKeyOf($scope);
            $device = $scope->kind === AdmissionScopeKindEnum::DEVICE_MEMBER;
            $keyed = $device || $scope->kind === AdmissionScopeKindEnum::SET_SIZE || $scope->kind === AdmissionScopeKindEnum::COUNTER;
            if ($previous !== null && ! ($device || $scope->kind === AdmissionScopeKindEnum::COUNTER)) {
                throw new RateLimiterException('Only counter and device-member admission scopes can name a previous generation.');
            }
            if ($previous !== null && ! AdmissionKeyDeriver::isNonBlank($previous)) {
                throw new RateLimiterException('Admission scope previous key must not be blank.');
            }
            if ((! $keyed && $scope->member !== null) || (! $device && $scope->previousMember !== null)) {
                throw new RateLimiterException('Admission scope carries a member its kind does not use.');
            }
            if ($scope->previousMember !== null && ! AdmissionKeyDeriver::isNonBlank($scope->previousMember)) {
                throw new RateLimiterException('Admission scope previous member must not be blank.');
            }
            if ($scope->ttlSeconds > self::TTL_MAX || $scope->capacity > self::EXACT_MAX || $now > self::EXACT_MAX - $scope->ttlSeconds) {
                throw new RateLimiterException('Admission scope capacity or lifetime is not representable.');
            }
            if ($scope->kind === AdmissionScopeKindEnum::BUCKET && self::productExceedsExactMax($scope->capacity, $scope->ttlSeconds)) {
                throw new RateLimiterException('Admission bucket capacity times its take cost is not representable.');
            }
            if (isset($seen[$scope->kind->value][$scope->key])) {
                throw new RateLimiterException('An admission request names the same scope key twice.');
            }
            $seen[$scope->kind->value][$scope->key] = true;
            if ($reserve && $previous !== null) {
                $previousKeys[$scope->kind->value][$previous] = true;
            }
        }
        if ($reserve) {
            foreach ($previousKeys as $kind => $keysByKind) {
                foreach (array_keys($keysByKind) as $previousKey) {
                    if (isset($seen[$kind][$previousKey])) {
                        throw new RateLimiterException('An admission reservation cannot write a scope key that another scope reads as its previous generation.');
                    }
                }
            }
        }
    }

    /**
     * @param list<string> $keys
     * @param list<string> $args
     */
    private function eval(string $script, array $keys, array $args): mixed
    {
        /** @var non-empty-list<int|string|float> $command */
        $command = array_merge(['EVAL', $script, count($keys)], $keys, $args);
        try {
            return $this->redis->execute($command);
        } catch (BackendFailureException $exception) {
            throw $exception;
        }
    }

    /** @return list<int|string|float> */
    private function tuple(mixed $value, int $size, string $label): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) !== $size) {
            throw new RateLimiterException('Malformed ' . $label . ' response.');
        }
        $tuple = [];
        foreach ($value as $part) {
            if (! is_int($part) && ! is_string($part) && ! is_float($part)) {
                throw new RateLimiterException('Malformed ' . $label . ' response.');
            }
            $tuple[] = $part;
        }

        return $tuple;
    }

    /**
     * Whether `$a * $b` (two non-negative native integers) exceeds {@see self::EXACT_MAX}, decided exactly on 32-bit and 64-bit PHP.
     * Both operands are below 2^53 here (they were range-checked before), so each converts to a double without loss, and the
     * correctly rounded double product is monotone with 2^53 - 1 and 2^53 both representable: it is above 2^53 - 1 exactly when
     * the true product is. No native integer overflow and no `float` is passed where an `int` is required.
     */
    private static function productExceedsExactMax(int $a, int $b): bool
    {
        return (float) $a * (float) $b > (float) self::EXACT_MAX;
    }

    /**
     * A Redis integer reply as a native `int`. A value that does not fit a native `int` (a 64-bit reply on 32-bit PHP) is
     * rejected as malformed, never saturated or wrapped by a cast, so no caller acts on a silently changed number.
     */
    private function integer(mixed $value, string $label): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A-?(0|[1-9]\d{0,17})\z/D', $value) === 1) {
            $integer = filter_var($value, FILTER_VALIDATE_INT);
            if (is_int($integer)) {
                return $integer;
            }
            throw new RateLimiterException('Malformed ' . $label . ': the value is not representable as a native integer on this PHP build.');
        }
        throw new RateLimiterException('Malformed ' . $label . '.');
    }
}
