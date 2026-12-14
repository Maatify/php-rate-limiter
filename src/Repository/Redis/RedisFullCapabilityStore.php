<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Repository\Redis;

use Maatify\RateLimiter\DTO\AdmissionOutcomeDTO;
use Maatify\RateLimiter\DTO\AdmissionReservationRequestDTO;
use Maatify\RateLimiter\DTO\AdmissionReservationResultDTO;
use Maatify\RateLimiter\DTO\BlockStateDTO;
use Maatify\RateLimiter\DTO\BoundedDistinctResultDTO;
use Maatify\RateLimiter\DTO\BoundedDistinctSnapshotDTO;
use Maatify\RateLimiter\DTO\BudgetStateDTO;
use Maatify\RateLimiter\DTO\CircuitBreakerStateDTO;
use Maatify\RateLimiter\DTO\DecayPauseStateDTO;
use Maatify\RateLimiter\DTO\HardBlockCycleResultDTO;
use Maatify\RateLimiter\DTO\GenerationBoundScoreMutationDTO;
use Maatify\RateLimiter\DTO\GenerationBoundScoreStateDTO;
use Maatify\RateLimiter\DTO\PostPunishmentReentryStateDTO;
use Maatify\RateLimiter\DTO\PunishmentLifecycleTransitionDTO;
use Maatify\RateLimiter\DTO\RateLimitStateDTO;
use Maatify\RateLimiter\Contract\ExecutionContextProviderInterface;
use Maatify\RateLimiter\Exception\OverlappingRequestException;
use Maatify\RateLimiter\Exception\RateLimitConcurrencyException;
use Maatify\RateLimiter\Service\ContextDomain;
use Maatify\RateLimiter\Service\OwnedResources;
use Maatify\RateLimiter\Repository\E1KeyspaceStoreInterface;
use Maatify\RateLimiter\Service\E1AccountScopeKeyDeriver;
use Maatify\RateLimiter\Service\OwnershipRegistry;
use Maatify\RateLimiter\Exception\RateLimiterException;
use Maatify\RateLimiter\Exception\BackendFailureException;
use Maatify\RateLimiter\Enum\AdmissionOutcomeKindEnum;
use Maatify\RateLimiter\Enum\AdmissionPermitClaimEnum;
use Maatify\RateLimiter\Repository\AdmissionCapableFullStoreInterface;
use Maatify\RateLimiter\Repository\AdmissionPermitStoreInterface;
use Maatify\RateLimiter\Repository\AtomicAdmissionPermitStoreInterface;
use Maatify\RateLimiter\Repository\SharedAdmissionConfigStoreInterface;
use Maatify\RateLimiter\DTO\AdmissionSharedConfigDTO;
use Maatify\RateLimiter\Repository\CallerTimeBoundedCorrelationSnapshotRotationStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeBudgetSeedStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeDecimalMillisecondsBoundedCorrelationRotationStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeDecimalMillisecondsBoundedCorrelationSnapshotRotationStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeDecimalMillisecondsCorrelationRotationStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeDecimalMillisecondsPunishmentLifecycleStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeMilliseconds;
use Maatify\RateLimiter\Repository\CallerTimePunishmentLifecycleStoreInterface;
use Maatify\RateLimiter\Repository\CircuitBreakerStateCasStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeScoreReplaceStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeOperationalReadOnlyStoreInterface;
use Maatify\RateLimiter\Repository\CallerTimeSnapshotFencedScoreStoreInterface;
use Maatify\RateLimiter\Repository\RequestAtomicStoreInterface;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\SharedCommon\Infrastructure\SystemClock;
use DateTimeZone;

/**
 * Official Redis-backed aggregate store.
 *
 * The Host supplies the raw-command executor. This adapter supports one
 * logical non-clustered Redis server and deliberately has no Redis-client
 * dependency. Every logical timestamp it stores or compares is the caller's
 * semantic time (#153 phase 2, DEC-016 rule 1): the caller-time methods receive
 * it, and the existing methods without a time parameter use the store's own
 * clock, never Redis `TIME` for logical deadlines. Physical key lifetimes stay
 * relative on the Redis clock (the request overlay/commit under DEC-051 and the
 * physical rotation-bridge fallback read Redis `TIME` strictly for physical
 * expiry bookkeeping); Redis judges relative expiry; DEC-043 cleanup is limited
 * to keys created by that call, while the scoped actual-plan preflights refuse
 * ACL before mutation; current-first/previous-read-only rotation semantics, and
 * fail explicitly on structurally malformed generated lifecycle state. The Host
 * executor owns operational failure classification; this adapter does not
 * reinterpret arbitrary throwables as backend outages.
 */
final class RedisFullCapabilityStore implements
    AdmissionCapableFullStoreInterface,
    AdmissionPermitStoreInterface,
    AtomicAdmissionPermitStoreInterface,
    SharedAdmissionConfigStoreInterface,
    CallerTimeBudgetSeedStoreInterface,
    CallerTimeBoundedCorrelationSnapshotRotationStoreInterface,
    CallerTimePunishmentLifecycleStoreInterface,
    CallerTimeDecimalMillisecondsCorrelationRotationStoreInterface,
    CallerTimeDecimalMillisecondsBoundedCorrelationRotationStoreInterface,
    CallerTimeDecimalMillisecondsBoundedCorrelationSnapshotRotationStoreInterface,
    CallerTimeDecimalMillisecondsPunishmentLifecycleStoreInterface,
    CallerTimeSnapshotFencedScoreStoreInterface,
    CircuitBreakerStateCasStoreInterface,
    CallerTimeScoreReplaceStoreInterface,
    CallerTimeOperationalReadOnlyStoreInterface,
    RequestAtomicStoreInterface,
    E1KeyspaceStoreInterface,
    OwnedResources
{
    private const PREFIX = 'maatify:rate-limiter:v1';

    private const E1_PREFIX = 'maatify:rate-limiter:e1';

    private const LAYOUT_V1 = 'v1';

    private const LAYOUT_E1 = 'e1';

    /** The families that hold E1 keys (E1 contract §6.2 invariant 4); `distinct` and `distinct-meta` hold only derivative hashes. */
    private const E1_FAMILIES = ['score' => true, 'block' => true, 'budget' => true, 'cycle' => true, 'pause' => true, 'reentry-claim' => true, 'watch' => true, 'watch-meta' => true];

    /** Maximum evaluations of one request before a persistent conflict is reported. */
    private const REQUEST_ATTEMPTS = 32;

    /** Time a request may spend recalculating after a conflict, from the first conflict (DEC-051, superseding DEC-037). */
    private const DEFAULT_REQUEST_RETRY_BUDGET_MILLISECONDS = 500;

    private ?RedisAdmissionOperations $admission = null;

    private ?RedisAdmissionOperations $outcomeAdmission = null;

    /** DEC-041: the context domain configured for this store, retained for the store's lifetime; null means the default Fiber domain. */
    private readonly ?ContextDomain $ownDomain;

    /** T-5: the first backend failure a step of the held request met, even when the step handled it and went on. */
    private ?BackendFailureException $requestBackendFailure = null;

    /** First overlay dispatch/import error that left this outer attempt without a complete trusted read set (DEC-051). */
    private ?\Throwable $requestOverlayFailure = null;

    /**
     * DEC-046 (superseding DEC-044): the store this object is a layout view of, or null for the store itself. A view shares the request state, the ownership and
     * `transactRequest()` of its root, so both layouts are one transaction.
     */
    private ?self $root = null;

    /** The physical layout of this object: `v1` for the store itself, `e1` for its E1 view. */
    private string $layout = self::LAYOUT_V1;

    private ?self $e1View = null;

    /**
     * Held state of the request being evaluated, `key => JSON state`, or null
     * outside `transactRequest()`.
     *
     * @var array<string, string>|null
     */
    private ?array $requestState = null;

    private const LUA_EXACT_INTEGER_MAX = 9007199254740991;

    /**
     * #270, LT-P2-12: the expiry judge shared by every direct store script.
     *
     * An expiry command (EXPIRE / PEXPIRE / PEXPIREAT) is run through redis.pcall. When Redis rejects it, every key this
     * call created is deleted (all or nothing) and the script answers with `expiryError`. Two different refusals reach
     * this point with the same pcall reply shape, so the account's own permission decides which one it was: the same
     * command with the same arguments is checked with `redis.acl_check_cmd` (Redis 7.0). A command the account may not
     * run answers `NOPERM` and names the command only (no key, no value); anything else keeps `expiry not representable`
     * (the genuine range refusal). A missing or failing `acl_check_cmd` keeps `expiry not representable`.
     *
     * A request overlay (transactRequest, DEC-042) hides `acl_check_cmd` (`false`), so the overlaid evaluation of a store
     * script answers exactly as before and the DEC-042 commit preflight stays the only ACL judge of a held request.
     * Only EXPIRE / PEXPIRE / PEXPIREAT are used as the judge: `SET ... EX` past Redis's bound replies OK and stores nothing.
     */
    private const LUA_EXPIRY_JUDGE = <<<'LUA'
local expiryError = 'expiry not representable'
local function expiryApplied(createdKeys, command, ...)
  local reply = redis.pcall(command, ...)
  if type(reply) == 'table' and reply.err then
    expiryError = 'expiry not representable'
    if redis.acl_check_cmd then
      local checked, allowed = pcall(redis.acl_check_cmd, command, ...)
      if checked and allowed == false then
        expiryError = "NOPERM this user has no permissions to run the '" .. string.lower(command) .. "' command"
      end
    end
    for _, createdKey in ipairs(createdKeys) do redis.call('DEL', createdKey) end
    return false
  end
  return true
end
LUA;

    /**
     * #153 phase 2 (DEC-016 rule 1): the caller's semantic time is the last
     * ARGV, a canonical non-negative Lua-exact integer (DEC-017). No store
     * script reads Redis `TIME` for logical deadlines; physical lifetimes stay
     * relative on the Redis clock (only physical expiry bookkeeping—such as the
     * request overlay/commit under DEC-051 and the physical rotation-bridge
     * fallback—reads Redis `TIME`). Logical deadlines are the caller's `now`
     * plus a TTL.
     */
    private const LUA_TIME_PRELUDE = self::LUA_EXPIRY_JUDGE . "\n" . <<<'LUA'
local nowStr = ARGV[#ARGV]
if nowStr == nil or string.match(nowStr, '^%d+$') == nil or (#nowStr > 1 and string.sub(nowStr, 1, 1) == '0') or #nowStr > 16 or (#nowStr == 16 and nowStr > '9007199254740991') then return redis.error_reply('caller time is not representable') end
local now = tonumber(nowStr)
local nowMsStr = nowStr == '0' and '0' or (nowStr .. '000')
local function compareDecimalStrings(a, b)
  if #a ~= #b then return (#a < #b) and -1 or 1 end
  if a == b then return 0 end
  return (a < b) and -1 or 1
end
local function addDecimalStrings(a, b)
  local ra, rb = a:reverse(), b:reverse()
  local out, carry = {}, 0
  local n = math.max(#ra, #rb)
  for i = 1, n do
    local da = tonumber(ra:sub(i, i)) or 0
    local db = tonumber(rb:sub(i, i)) or 0
    local s = da + db + carry
    carry = s >= 10 and 1 or 0
    out[i] = tostring(s % 10)
  end
  if carry == 1 then out[n + 1] = '1' end
  local rev = {}
  for i = #out, 1, -1 do rev[#rev + 1] = out[i] end
  return table.concat(rev)
end
-- Requires a >= b, both canonical non-negative decimal strings.
local function subtractDecimalStrings(a, b)
  local ra, rb = a:reverse(), b:reverse()
  local out, borrow = {}, 0
  for i = 1, #ra do
    local d = tonumber(ra:sub(i, i)) - borrow - (tonumber(rb:sub(i, i)) or 0)
    if d < 0 then d = d + 10; borrow = 1 else borrow = 0 end
    out[i] = tostring(d)
  end
  local rev = {}
  for i = #out, 1, -1 do rev[#rev + 1] = out[i] end
  local result = string.gsub(table.concat(rev), '^0+', '')
  if result == '' then result = '0' end
  return result
end
-- Redis validates a relative EXPIRE / SET EX as `ttl * 1000 + command-time ms
-- <= 9223372036854775807`, in milliseconds. This preflight judges it on the
-- caller's time (cheap, no state touched); Redis stays the final judge through
-- `expiryApplied()`. Both operands stay decimal strings, so a TTL above 2^53
-- is judged exactly.
local function ttlBackendRepresentable(rawTtl)
  if type(rawTtl) ~= 'string' or string.match(rawTtl, '^[1-9]%d*$') == nil or string.len(rawTtl) > 16 then return false end
  return compareDecimalStrings(addDecimalStrings(rawTtl .. '000', nowMsStr), '9223372036854775807') <= 0
end
LUA;

    /**
     * F15: one actual ordered plan for direct score/budget/block/lease/lifecycle mutations.
     * Redis 7+ checks every command/key/argument before executing that same list. The overlay
     * hides acl_check_cmd; DEC-042 remains its final-save authority. Each expiry keeps its own
     * created-key snapshot and DEC-043 cleanup; this is not rollback for other runtime errors.
     */
    private const DIRECT_STATE_MUTATION_PLAN = <<<'LUA'
local directOps = {}
local function planDirect(command, ...)
  local op = {command, ...}
  directOps[#directOps + 1] = op
  return op
end
local function planDirectExpiry(createdKeys, command, ...)
  local op = planDirect(command, ...)
  op.created = {}
  for _, key in ipairs(createdKeys) do op.created[#op.created + 1] = key end
end
local function executeDirectPlan()
  if redis.acl_check_cmd then
    for index, op in ipairs(directOps) do
      if not redis.acl_check_cmd(unpack(op)) then
        return redis.error_reply('NOPERM direct state mutation: the account may not run ' .. op[1] .. ' (plan step ' .. index .. ' of ' .. #directOps .. ')')
      end
    end
  end
  for _, op in ipairs(directOps) do
    if op.created then
      if not expiryApplied(op.created, unpack(op)) then return redis.error_reply(expiryError) end
    elseif op.overflow then
      local ok = pcall(redis.call, unpack(op))
      if not ok then return redis.error_reply(op.overflow) end
    else
      local reply = redis.call(unpack(op))
      if op.nx and not reply then return nil, false end
    end
  end
  return nil, true
end
LUA;

    /**
     * ARGV: TTL, amount, the caller PHP's `PHP_INT_MAX`, its `PHP_INT_MIN` (both canonical signed decimals), caller time.
     *
     * #227: the stored score is a 64-bit decimal in Redis but the caller reads it as a native PHP `int`, which on a
     * 32-bit build ends at 2147483647. The new value is judged against the caller's range as an exact signed decimal
     * sum (no Lua number: it is exact only to 2^53) before anything is written, so a score that the caller could not
     * read back is never stored. A stored value already outside the caller's range is rejected the same way.
     */
    private const SCORE_INCREMENT = self::LUA_TIME_PRELUDE . "\n" . self::DIRECT_STATE_MUTATION_PLAN . "\n" . <<<'LUA'
local function splitSigned(value)
  if string.sub(value, 1, 1) == '-' then return true, string.sub(value, 2) end
  return false, value
end
-- Exact sum of two canonical signed decimals.
local function signedSum(a, b)
  local aNegative, aDigits = splitSigned(a)
  local bNegative, bDigits = splitSigned(b)
  if aNegative == bNegative then
    local magnitude = addDecimalStrings(aDigits, bDigits)
    if aNegative and magnitude ~= '0' then return '-' .. magnitude end
    return magnitude
  end
  local order = compareDecimalStrings(aDigits, bDigits)
  if order == 0 then return '0' end
  if order > 0 then
    local magnitude = subtractDecimalStrings(aDigits, bDigits)
    return aNegative and ('-' .. magnitude) or magnitude
  end
  local magnitude = subtractDecimalStrings(bDigits, aDigits)
  return bNegative and ('-' .. magnitude) or magnitude
end
local function withinCallerRange(value)
  local negative, digits = splitSigned(value)
  if negative then return compareDecimalStrings(digits, string.sub(ARGV[4], 2)) <= 0 end
  return compareDecimalStrings(digits, ARGV[3]) <= 0
end
local function validPhpInteger(value)
  if type(value) ~= 'string' or string.match(value, '^%-?%d+$') == nil then return false end
  local negative = string.sub(value, 1, 1) == '-'
  local digits = negative and string.sub(value, 2) or value
  if digits == '' or (string.len(digits) > 1 and string.sub(digits, 1, 1) == '0') or (negative and digits == '0') then return false end
  local maximum = negative and '9223372036854775808' or '9223372036854775807'
  return string.len(digits) < 19 or (string.len(digits) == 19 and digits <= maximum)
end
-- DEC-017: `updatedAt` is a canonical non-negative PHP-int Unix timestamp.
local function validNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')))
end
local exists = redis.call('EXISTS', KEYS[1])
if exists == 0 then
  if not validPhpInteger(ARGV[2]) then return redis.error_reply('malformed score state') end
  if not withinCallerRange(ARGV[2]) then return redis.error_reply('score integer overflow') end
  if not ttlBackendRepresentable(ARGV[1]) then return redis.error_reply('score TTL exceeds Redis backend expiry representability') end
  planDirect('HSET', KEYS[1], 'value', ARGV[2], 'updatedAt', now)
  planDirectExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], ARGV[1])
  local refused = executeDirectPlan()
  if refused then return refused end
  return {ARGV[2], now}
end
if redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed score state') end
local value = redis.call('HGET', KEYS[1], 'value')
local updated = redis.call('HGET', KEYS[1], 'updatedAt')
if not value or not updated then
  return redis.error_reply('malformed score state')
end
if not validPhpInteger(value) or not validNonNegativeInteger(updated) then return redis.error_reply('malformed score state') end
-- #227: judged before any write, on the exact sum, against the caller's native range.
if not withinCallerRange(value) or not withinCallerRange(signedSum(value, ARGV[2])) then return redis.error_reply('score integer overflow') end
local increment = planDirect('HINCRBY', KEYS[1], 'value', ARGV[2])
increment.overflow = 'score integer overflow'
planDirect('HSET', KEYS[1], 'updatedAt', now)
-- Exact prevalidated sum, never the HINCRBY Lua-number reply (exact only up to 2^53).
local refused = executeDirectPlan()
if refused then return refused end
return {signedSum(value, ARGV[2]), now}
LUA;

    /**
     * #185 F-185-08 (DEC-030): the score write fenced by its snapshot. ARGV: TTL, expected value and expected updatedAt
     * (both '' for an absent score), new value, caller time. The structural checks of SCORE_INCREMENT run first, so
     * malformed state is an error, never a miss. A miss returns {} and writes nothing; an applied write returns the stored
     * value as a decimal string and the caller time. The TTL applies only when the score is created.
     */
    private const SCORE_SET_IF_SNAPSHOT = self::LUA_TIME_PRELUDE . "\n" . self::DIRECT_STATE_MUTATION_PLAN . "\n" . <<<'LUA'
local function validPhpInteger(value)
  if type(value) ~= 'string' or string.match(value, '^%-?%d+$') == nil then return false end
  local negative = string.sub(value, 1, 1) == '-'
  local digits = negative and string.sub(value, 2) or value
  if digits == '' or (string.len(digits) > 1 and string.sub(digits, 1, 1) == '0') or (negative and digits == '0') then return false end
  local maximum = negative and '9223372036854775808' or '9223372036854775807'
  return string.len(digits) < 19 or (string.len(digits) == 19 and digits <= maximum)
end
local function validNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')))
end
if not validPhpInteger(ARGV[4]) then return redis.error_reply('malformed score state') end
local exists = redis.call('EXISTS', KEYS[1])
if exists == 0 then
  if ARGV[2] ~= '' then return {} end
  if not ttlBackendRepresentable(ARGV[1]) then return redis.error_reply('score TTL exceeds Redis backend expiry representability') end
  planDirect('HSET', KEYS[1], 'value', ARGV[4], 'updatedAt', now)
  planDirectExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], ARGV[1])
  local refused = executeDirectPlan()
  if refused then return refused end
  return {ARGV[4], now}
end
if redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed score state') end
local value = redis.call('HGET', KEYS[1], 'value')
local updated = redis.call('HGET', KEYS[1], 'updatedAt')
if not value or not updated then return redis.error_reply('malformed score state') end
if not validPhpInteger(value) or not validNonNegativeInteger(updated) then return redis.error_reply('malformed score state') end
if ARGV[2] == '' or value ~= ARGV[2] or updated ~= ARGV[3] then return {} end
planDirect('HSET', KEYS[1], 'value', ARGV[4], 'updatedAt', now)
local refused = executeDirectPlan()
if refused then return refused end
return {ARGV[4], now}
LUA;

    /**
     * #185 F-185-17 (DEC-031): write a score and return the one it replaced, atomically. ARGV: TTL, value, native maximum/minimum, caller time.
     * The existing score is validated as SCORE_GET validates it (malformed state is an error and is not overwritten);
     * the TTL is set on every write, as SCORE_SET sets it. Previous fields must fit this caller's native integers
     * before mutation. Tagged read-only refusals preserve the legacy PHP exception messages without classifying
     * valid wider Redis64 state as structural corruption. Returns {previous value, previous updatedAt} or {}.
     */
    private const SCORE_REPLACE = self::LUA_TIME_PRELUDE . "\n" . self::DIRECT_STATE_MUTATION_PLAN . "\n" . <<<'LUA'
local function validPhpInteger(value)
  if type(value) ~= 'string' or string.match(value, '^%-?%d+$') == nil then return false end
  local negative = string.sub(value, 1, 1) == '-'
  local digits = negative and string.sub(value, 2) or value
  if digits == '' or (string.len(digits) > 1 and string.sub(digits, 1, 1) == '0') or (negative and digits == '0') then return false end
  local maximum = negative and '9223372036854775808' or '9223372036854775807'
  return string.len(digits) < 19 or (string.len(digits) == 19 and digits <= maximum)
end
local function validNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')))
end
if not validPhpInteger(ARGV[2]) then return redis.error_reply('malformed score state') end
if not ttlBackendRepresentable(ARGV[1]) then return redis.error_reply('score TTL exceeds Redis backend expiry representability') end
local previous = {}
if redis.call('EXISTS', KEYS[1]) == 1 then
  if redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed score state') end
  local value = redis.call('HGET', KEYS[1], 'value'); local updated = redis.call('HGET', KEYS[1], 'updatedAt')
  if not value or not updated or not validPhpInteger(value) or not validNonNegativeInteger(updated) then return redis.error_reply('malformed score state') end
  -- F-G4-16: only the fields returned to this caller must fit its native DTO.
  local negative = string.sub(value, 1, 1) == '-'
  local magnitude = negative and string.sub(value, 2) or value
  local limit = negative and string.sub(ARGV[4], 2) or ARGV[3]
  if compareDecimalStrings(magnitude, limit) > 0 then return {'native-score-value-out-of-range'} end
  if compareDecimalStrings(updated, ARGV[3]) > 0 then return {'native-score-updated-at-out-of-range'} end
  previous = {value, updated}
  planDirectExpiry({}, 'EXPIRE', KEYS[1], ARGV[1])
  planDirect('HSET', KEYS[1], 'value', ARGV[2], 'updatedAt', now)
else
  planDirect('HSET', KEYS[1], 'value', ARGV[2], 'updatedAt', now)
  planDirectExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], ARGV[1])
end
local refused = executeDirectPlan()
if refused then return refused end
return previous
LUA;

    /**
     * #185 F-185-18 (DEC-031, DEC-017): the circuit-breaker save fenced by the stored text it was computed from.
     * ARGV: [1] expected stored text ('' for absent), [2] new JSON state, [3] native PHP_INT_MAX decimal string.
     * Validates persisted JSON against the same value domain as {@see self::decodeCircuitState()} before comparing
     * versions or overwriting. 1 = written, 0 = valid stored state changed (or disappeared after read; nothing written),
     * error reply = malformed persisted state (nothing written).
     */
    private const CIRCUIT_SAVE_IF_VERSION = <<<'LUA'
local maxInt = ARGV[3]
if type(maxInt) ~= 'string' or string.match(maxInt, '^[1-9]%d*$') == nil then
  return redis.error_reply('malformed circuit-breaker integer bound')
end

local function utf8Encode(cp)
  if cp <= 0x7F then
    return string.char(cp)
  elseif cp <= 0x7FF then
    return string.char(0xC0 + math.floor(cp / 64), 0x80 + (cp % 64))
  elseif cp <= 0xFFFF then
    return string.char(0xE0 + math.floor(cp / 4096), 0x80 + (math.floor(cp / 64) % 64), 0x80 + (cp % 64))
  else
    return string.char(
      0xF0 + math.floor(cp / 262144),
      0x80 + (math.floor(cp / 4096) % 64),
      0x80 + (math.floor(cp / 64) % 64),
      0x80 + (cp % 64)
    )
  end
end

local function validCircuitStateJson(raw)
  local n = #raw
  if n == 0 then return false end
  local pos = 1

  local function skipWs()
    while pos <= n do
      local b = string.byte(raw, pos)
      if b == 32 or b == 9 or b == 10 or b == 13 then
        pos = pos + 1
      else
        break
      end
    end
  end

  local function parseString(capture)
    if string.byte(raw, pos) ~= 34 then return false, nil end
    pos = pos + 1
    local out = capture and {} or nil
    while pos <= n do
      local b = string.byte(raw, pos)
      if b == 34 then
        pos = pos + 1
        return true, capture and table.concat(out) or nil
      elseif b == 92 then
        pos = pos + 1
        if pos > n then return false, nil end
        local esc = string.byte(raw, pos)
        if esc == 34 or esc == 92 or esc == 47 then
          if capture then out[#out + 1] = string.char(esc) end
          pos = pos + 1
        elseif esc == 98 then
          if capture then out[#out + 1] = '\8' end
          pos = pos + 1
        elseif esc == 102 then
          if capture then out[#out + 1] = '\12' end
          pos = pos + 1
        elseif esc == 110 then
          if capture then out[#out + 1] = '\n' end
          pos = pos + 1
        elseif esc == 114 then
          if capture then out[#out + 1] = '\r' end
          pos = pos + 1
        elseif esc == 116 then
          if capture then out[#out + 1] = '\t' end
          pos = pos + 1
        elseif esc == 117 then
          local hex = string.sub(raw, pos + 1, pos + 4)
          if #hex ~= 4 or string.match(hex, '^[0-9a-fA-F]+$') == nil then return false, nil end
          local cp = tonumber(hex, 16)
          pos = pos + 5
          if cp >= 0xD800 and cp <= 0xDBFF then
            if string.sub(raw, pos, pos + 1) ~= '\\u' then return false, nil end
            local hex2 = string.sub(raw, pos + 2, pos + 5)
            if #hex2 ~= 4 or string.match(hex2, '^[0-9a-fA-F]+$') == nil then return false, nil end
            local cp2 = tonumber(hex2, 16)
            if cp2 < 0xDC00 or cp2 > 0xDFFF then return false, nil end
            cp = 0x10000 + (cp - 0xD800) * 1024 + (cp2 - 0xDC00)
            pos = pos + 6
          elseif cp >= 0xDC00 and cp <= 0xDFFF then
            return false, nil
          end
          if capture then out[#out + 1] = utf8Encode(cp) end
        else
          return false, nil
        end
      elseif b < 32 then
        return false, nil
      elseif b < 128 then
        if capture then out[#out + 1] = string.char(b) end
        pos = pos + 1
      elseif b >= 0xC2 and b <= 0xDF then
        local b2 = string.byte(raw, pos + 1)
        if not b2 or b2 < 0x80 or b2 > 0xBF then return false, nil end
        if capture then out[#out + 1] = string.sub(raw, pos, pos + 1) end
        pos = pos + 2
      elseif b >= 0xE0 and b <= 0xEF then
        local b2, b3 = string.byte(raw, pos + 1, pos + 2)
        if not b2 or not b3 or b2 < 0x80 or b2 > 0xBF or b3 < 0x80 or b3 > 0xBF then return false, nil end
        if (b == 0xE0 and b2 < 0xA0) or (b == 0xED and b2 > 0x9F) then return false, nil end
        if capture then out[#out + 1] = string.sub(raw, pos, pos + 2) end
        pos = pos + 3
      elseif b >= 0xF0 and b <= 0xF4 then
        local b2, b3, b4 = string.byte(raw, pos + 1, pos + 3)
        if not b2 or not b3 or not b4 or b2 < 0x80 or b2 > 0xBF or b3 < 0x80 or b3 > 0xBF or b4 < 0x80 or b4 > 0xBF then return false, nil end
        if (b == 0xF0 and b2 < 0x90) or (b == 0xF4 and b2 > 0x8F) then return false, nil end
        if capture then out[#out + 1] = string.sub(raw, pos, pos + 3) end
        pos = pos + 4
      else
        return false, nil
      end
    end
    return false, nil
  end

  local function parseNumber()
    local negative = false
    if string.byte(raw, pos) == 45 then
      negative = true
      pos = pos + 1
      if pos > n then return false, false end
    end
    local intStart = pos
    local first = string.byte(raw, pos)
    if first == 48 then
      pos = pos + 1
      local nextByte = string.byte(raw, pos)
      if nextByte and nextByte >= 48 and nextByte <= 57 then return false, false end
    elseif first and first >= 49 and first <= 57 then
      pos = pos + 1
      while pos <= n do
        local d = string.byte(raw, pos)
        if d >= 48 and d <= 57 then pos = pos + 1 else break end
      end
    else
      return false, false
    end
    local intEnd = pos - 1
    local hasFractionOrExponent = false
    if string.byte(raw, pos) == 46 then
      hasFractionOrExponent = true
      pos = pos + 1
      local fracStart = pos
      while pos <= n do
        local d = string.byte(raw, pos)
        if d >= 48 and d <= 57 then pos = pos + 1 else break end
      end
      if pos == fracStart then return false, false end
    end
    local expByte = string.byte(raw, pos)
    if expByte == 69 or expByte == 101 then
      hasFractionOrExponent = true
      pos = pos + 1
      local signByte = string.byte(raw, pos)
      if signByte == 43 or signByte == 45 then pos = pos + 1 end
      local expStart = pos
      while pos <= n do
        local d = string.byte(raw, pos)
        if d >= 48 and d <= 57 then pos = pos + 1 else break end
      end
      if pos == expStart then return false, false end
    end
    if hasFractionOrExponent then
      return true, false
    end
    local digits = string.sub(raw, intStart, intEnd)
    if negative then
      return true, digits == '0'
    end
    local validNonNegNativeInt = #digits < #maxInt or (#digits == #maxInt and digits <= maxInt)
    return true, validNonNegNativeInt
  end

  local parseValue
  parseValue = function(depth, captureMode)
    skipWs()
    if pos > n then return false, nil, nil end
    local b = string.byte(raw, pos)
    if b == 34 then
      local ok, str = parseString(captureMode == 'string')
      if not ok then return false, nil, nil end
      return true, 'string', str
    elseif b == 45 or (b >= 48 and b <= 57) then
      local ok, isValidInt = parseNumber()
      if not ok then return false, nil, nil end
      return true, 'number', isValidInt
    elseif b == 123 then
      if depth >= 511 then return false, nil, nil end
      pos = pos + 1
      skipWs()
      local captureHistory = captureMode == 'history'
      local historyMap = captureHistory and {} or nil
      if string.byte(raw, pos) == 125 then
        pos = pos + 1
        return true, 'object', captureHistory and true or nil
      end
      while true do
        skipWs()
        local okKey, keyStr = parseString(captureHistory)
        if not okKey then return false, nil, nil end
        skipWs()
        if string.byte(raw, pos) ~= 58 then return false, nil, nil end
        pos = pos + 1
        local okVal, valKind, valMeta = parseValue(depth + 1, nil)
        if not okVal then return false, nil, nil end
        if captureHistory then
          historyMap[keyStr] = (valKind == 'number' and valMeta == true)
        end
        skipWs()
        local sep = string.byte(raw, pos)
        if sep == 44 then
          pos = pos + 1
        elseif sep == 125 then
          pos = pos + 1
          break
        else
          return false, nil, nil
        end
      end
      if captureHistory then
        for _, validEntry in pairs(historyMap) do
          if not validEntry then return true, 'object', false end
        end
        return true, 'object', true
      end
      return true, 'object', nil
    elseif b == 91 then
      if depth >= 511 then return false, nil, nil end
      pos = pos + 1
      skipWs()
      local captureHistory = captureMode == 'history'
      local historyValid = true
      if string.byte(raw, pos) == 93 then
        pos = pos + 1
        return true, 'array', captureHistory and true or nil
      end
      while true do
        local okVal, valKind, valMeta = parseValue(depth + 1, nil)
        if not okVal then return false, nil, nil end
        if captureHistory and not (valKind == 'number' and valMeta == true) then
          historyValid = false
        end
        skipWs()
        local sep = string.byte(raw, pos)
        if sep == 44 then
          pos = pos + 1
        elseif sep == 93 then
          pos = pos + 1
          break
        else
          return false, nil, nil
        end
      end
      return true, 'array', captureHistory and historyValid or nil
    elseif string.sub(raw, pos, pos + 3) == 'true' then
      pos = pos + 4
      return true, 'boolean', nil
    elseif string.sub(raw, pos, pos + 4) == 'false' then
      pos = pos + 5
      return true, 'boolean', nil
    elseif string.sub(raw, pos, pos + 3) == 'null' then
      pos = pos + 4
      return true, 'null', nil
    else
      return false, nil, nil
    end
  end

  skipWs()
  if string.byte(raw, pos) ~= 123 then return false end
  pos = pos + 1
  skipWs()
  if string.byte(raw, pos) == 125 then return false end
  local fields = {}
  while true do
    skipWs()
    local okKey, keyStr = parseString(true)
    if not okKey then return false end
    skipWs()
    if string.byte(raw, pos) ~= 58 then return false end
    pos = pos + 1
    local mode = nil
    if keyStr == 'status' then
      mode = 'string'
    elseif keyStr == 'failures' or keyStr == 'reEntries' then
      mode = 'history'
    end
    local okVal, valKind, valMeta = parseValue(1, mode)
    if not okVal then return false end
    if keyStr == 'status' then
      fields.status = (valKind == 'string' and (valMeta == 'CLOSED' or valMeta == 'OPEN' or valMeta == 'HALF_OPEN'))
    elseif keyStr == 'failures' then
      fields.failures = ((valKind == 'array' or valKind == 'object') and valMeta == true)
    elseif keyStr == 'reEntries' then
      fields.reEntries = ((valKind == 'array' or valKind == 'object') and valMeta == true)
    elseif keyStr == 'lastFailure' or keyStr == 'openSince' or keyStr == 'lastSuccess' or keyStr == 'failClosedUntil' then
      fields[keyStr] = (valKind == 'number' and valMeta == true)
    end
    skipWs()
    local sep = string.byte(raw, pos)
    if sep == 44 then
      pos = pos + 1
    elseif sep == 125 then
      pos = pos + 1
      break
    else
      return false
    end
  end
  skipWs()
  if pos <= n then return false end
  return fields.status == true
    and fields.failures == true
    and fields.reEntries == true
    and fields.lastFailure == true
    and fields.openSince == true
    and fields.lastSuccess == true
    and fields.failClosedUntil == true
end

local reply = redis.call('GET', KEYS[1])
if reply == false then
  if ARGV[1] ~= '' then return 0 end
  redis.call('SET', KEYS[1], ARGV[2])
  return 1
end
if type(reply) ~= 'string' or not validCircuitStateJson(reply) then
  return redis.error_reply('malformed circuit-breaker state')
end
if reply ~= ARGV[1] then return 0 end
redis.call('SET', KEYS[1], ARGV[2])
return 1
LUA;

    /**
     * Atomic, read-only circuit-state read (DEC-018). redis.pcall keeps a Redis
     * ERROR distinguishable from a Redis NIL before any client representation:
     * missing key => {'absent'}; string => {'value', payload};
     * command error => {'error', text}.
     */
    private const CIRCUIT_READ = <<<'LUA'
local reply = redis.pcall('GET', KEYS[1])
if type(reply) == 'table' and reply.err then return {'error', reply.err} end
if reply == false then return {'absent'} end
if type(reply) == 'string' then return {'value', reply} end
return {'error', 'unexpected GET reply type'}
LUA;

    private const SCORE_GET = <<<'LUA'
local function validPhpInteger(value)
  if type(value) ~= 'string' or string.match(value, '^%-?%d+$') == nil then return false end
  local negative = string.sub(value, 1, 1) == '-'
  local digits = negative and string.sub(value, 2) or value
  if digits == '' or (string.len(digits) > 1 and string.sub(digits, 1, 1) == '0') or (negative and digits == '0') then return false end
  local maximum = negative and '9223372036854775808' or '9223372036854775807'
  return string.len(digits) < 19 or (string.len(digits) == 19 and digits <= maximum)
end
-- DEC-017: `updatedAt` is a canonical non-negative PHP-int Unix timestamp.
local function validNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')))
end
if redis.call('EXISTS', KEYS[1]) == 0 then return {} end
if redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed score state') end
local value = redis.call('HGET', KEYS[1], 'value')
local updated = redis.call('HGET', KEYS[1], 'updatedAt')
if not value or not updated then return redis.error_reply('malformed score state') end
if not validPhpInteger(value) or not validNonNegativeInteger(updated) then return redis.error_reply('malformed score state') end
return {value, updated}
LUA;

    private const SCORE_SET = self::LUA_TIME_PRELUDE . "\n" . self::DIRECT_STATE_MUTATION_PLAN . "\n" . <<<'LUA'
if not ttlBackendRepresentable(ARGV[1]) then return redis.error_reply('score TTL exceeds Redis backend expiry representability') end
if redis.call('EXISTS', KEYS[1]) == 1 then
  planDirectExpiry({}, 'EXPIRE', KEYS[1], ARGV[1])
  planDirect('HSET', KEYS[1], 'value', ARGV[2], 'updatedAt', now)
else
  planDirect('HSET', KEYS[1], 'value', ARGV[2], 'updatedAt', now)
  planDirectExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], ARGV[1])
end
local refused = executeDirectPlan()
if refused then return refused end
return now
LUA;

    private const LIFECYCLE_MUTATE = self::LUA_EXPIRY_JUDGE . "\n" . self::DIRECT_STATE_MUTATION_PLAN . "\n" . <<<'LUA'
-- #153 phase 2: the caller's time in milliseconds is the last ARGV, a
-- canonical non-negative Lua-exact integer (DEC-016 rule 1, DEC-017).
local nowMsStr = ARGV[#ARGV]
if nowMsStr == nil or string.match(nowMsStr, '^%d+$') == nil or (#nowMsStr > 1 and string.sub(nowMsStr, 1, 1) == '0') or #nowMsStr > 16 or (#nowMsStr == 16 and nowMsStr > '9007199254740991') then return redis.error_reply('caller time is not representable') end
local nowMs = tonumber(nowMsStr)
local nowSeconds = math.floor(nowMs / 1000)
local nowSecondsStr = tostring(nowSeconds)
-- #242: the caller's native integer maximum (the PHP_INT_MAX of the calling build) is the ARGV before the caller time. Every integer this
-- script returns becomes a native-int DTO field, so each is judged against it, as an exact decimal string, before the first write.
local nativeMax = ARGV[#ARGV - 1]
local function fitsNative(decimal)
  if #decimal ~= #nativeMax then return #decimal < #nativeMax end
  return decimal <= nativeMax
end
local function resultFitsNative(updatedAt, expiresAt, generation)
  return fitsNative(string.format('%.0f', updatedAt)) and fitsNative(string.format('%.0f', expiresAt)) and fitsNative(generation)
end
local exactIntegerMax = 9007199254740991
local exactIntegerMaxTtlSeconds = '9007199254740'
local function ttlMillisecondsRepresentable(rawTtl, baseMs)
  if type(rawTtl) ~= 'string' or string.match(rawTtl, '^[1-9]%d*$') == nil then return false end
  if string.len(rawTtl) > 13 or (string.len(rawTtl) == 13 and rawTtl > exactIntegerMaxTtlSeconds) then return false end
  if baseMs == nil or baseMs < 0 or baseMs > exactIntegerMax then return false end
  local ttlMs = tonumber(rawTtl) * 1000
  return ttlMs <= exactIntegerMax - baseMs
end
local function validPositiveInteger(value)
  return type(value) == 'string' and string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')
end
local current = KEYS[1]; local previous = KEYS[2]
local expectedSource = ARGV[1]
local function validPhpInteger(value)
  if type(value) ~= 'string' or string.match(value, '^%-?%d+$') == nil then return false end
  local negative = string.sub(value, 1, 1) == '-'
  local digits = negative and string.sub(value, 2) or value
  if digits == '' or (string.len(digits) > 1 and string.sub(digits, 1, 1) == '0') or (negative and digits == '0') then return false end
  local maximum = negative and '9223372036854775808' or '9223372036854775807'
  return string.len(digits) < 19 or (string.len(digits) == 19 and digits <= maximum)
end
-- DEC-017 / G12-R03-D: `updatedAt`, `expiresAt`, and `reentryValidUntil`
-- are canonical non-negative PHP-int-range decimal integers. They are
-- HGET-sourced Lua strings (never Redis native-integer replies), so this
-- adapter fully controls whether they are ever narrowed through a lossy
-- `tonumber()`; validation and ordering comparisons stay string-exact up
-- to PHP_INT_MAX and are never rejected merely for exceeding 2^53.
local function validNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')))
end
local function compareDecimalStrings(a, b)
  if #a ~= #b then return (#a < #b) and -1 or 1 end
  if a == b then return 0 end
  return (a < b) and -1 or 1
end
-- LT-P2-02: the logical `expiresAt` alone decides expiry; `PTTL` only says
-- whether a key is alive. Both are decimal strings here, so a 16+ digit
-- expiry is compared and subtracted exactly.
-- Requires a >= b, both canonical non-negative decimal strings.
local function subtractDecimalStrings(a, b)
  local ra, rb = a:reverse(), b:reverse()
  local out, borrow = {}, 0
  for i = 1, #ra do
    local d = tonumber(ra:sub(i, i)) - borrow - (tonumber(rb:sub(i, i)) or 0)
    if d < 0 then d = d + 10; borrow = 1 else borrow = 0 end
    out[i] = tostring(d)
  end
  local rev = {}
  for i = #out, 1, -1 do rev[#rev + 1] = out[i] end
  local result = string.gsub(table.concat(rev), '^0+', '')
  if result == '' then result = '0' end
  return result
end
local function incrementInteger(value)
  local digits = {}; for digit in string.gmatch(value, '%d') do digits[#digits + 1] = tonumber(digit) end
  local carry = 1
  for index = #digits, 1, -1 do
    local nextDigit = digits[index] + carry
    digits[index] = nextDigit % 10; carry = math.floor(nextDigit / 10)
  end
  if carry == 1 then table.insert(digits, 1, 1) end
  local result = {}; for _, digit in ipairs(digits) do result[#result + 1] = tostring(digit) end
  return table.concat(result)
end
local currentPttl = redis.call('PTTL', current)
if currentPttl == -1 then return redis.error_reply('malformed generation-bound score state') end
local source = ''
if currentPttl > 0 then
  source = current
elseif previous ~= '' then
  local previousPttl = redis.call('PTTL', previous)
  if previousPttl == -1 then return redis.error_reply('malformed generation-bound score state') end
  if previousPttl > 0 then source = previous end
end
-- A new generation 1 on Current when no source is live. `overwrite` is set when Current is still physically present but
-- logically expired (#185 F-185-09, LT-185-09): the key is not deleted (DEC-017); its TTL is set first, so a rejected
-- expiry changes nothing, then its logically expired lifecycle evidence and claim marker are dropped, as an applied
-- mutation drops them, and the score fields are written.
local function createCurrent(overwrite)
  if expectedSource ~= '' then return {0} end
  local rawTtl = ARGV[6]
  local ttl = tonumber(rawTtl); if ttl <= 0 then return redis.error_reply('invalid score TTL') end
  if not ttlMillisecondsRepresentable(rawTtl, nowMs) then return redis.error_reply('Generation-bound score expiry is not representable.') end
  -- #246: expiry = ceil((nowMs + ttl * 1000) / 1000), computed on the exact sum (ttlMillisecondsRepresentable keeps it at or below 2^53 - 1). Adding the
  -- rounding offset 999 to it would leave the exact range near its upper end and round the numerator up by one whole second; the remainder of an exact integer by
  -- 1000 is exact (math.fmod), and so is the division of what is left.
  local sumMs = nowMs + (ttl * 1000)
  local remainderMs = math.fmod(sumMs, 1000)
  local expiry = (sumMs - remainderMs) / 1000 + (remainderMs > 0 and 1 or 0)
  if not resultFitsNative(nowSeconds, expiry, '1') then return redis.error_reply('generation-bound result exceeds the caller native integer range') end
  if overwrite then
    planDirectExpiry({}, 'EXPIRE', current, rawTtl)
    planDirect('HDEL', current, 'reentryId', 'reentryValidUntil', 'reentryGeneration')
    if KEYS[3] ~= '' then planDirect('DEL', KEYS[3]) end
    planDirect('HSET', current, 'value', ARGV[7], 'updatedAt', nowSeconds, 'generation', 1, 'expiresAt', expiry)
  else
    planDirect('HSET', current, 'value', ARGV[7], 'updatedAt', nowSeconds, 'generation', 1, 'expiresAt', expiry)
    planDirectExpiry({current}, 'EXPIRE', current, rawTtl)
  end
  local refused = executeDirectPlan()
  if refused then return refused end
  return {1, ARGV[7], nowSeconds, expiry, 1}
end
-- Source selection matches LIFECYCLE_READ: Previous is consulted only when Current has no positive remaining PTTL (PTTL <= 0, absent or finite zero), and a source is
-- live only while its logical `expiresAt` is ahead of the caller's time (checked below, after the structural validation).
if source == '' then return createCurrent(false) end
local observedGeneration = redis.call('HGET', source, 'generation')
local observedUpdated = redis.call('HGET', source, 'updatedAt')
local observedValue = redis.call('HGET', source, 'value')
if not observedValue or not observedUpdated then
  return redis.error_reply('malformed generation-bound score state')
end
if not validPhpInteger(observedValue) or not validPhpInteger(ARGV[7]) or not validNonNegativeInteger(observedUpdated) then return redis.error_reply('malformed generation-bound score state') end
local observedExpiry = redis.call('HGET', source, 'expiresAt')
if observedGeneration then
  -- LT-P2-11: the same positive-integer rule as READ, CLAIM and PUBLICATION.
  if not validPositiveInteger(observedGeneration) then return redis.error_reply('malformed generation-bound score state') end
  if not observedExpiry then return redis.error_reply('malformed generation-bound score expiry') end
end
if observedExpiry then
  if not validNonNegativeInteger(observedExpiry) or observedExpiry == '0' or compareDecimalStrings(observedExpiry, observedUpdated) < 0 then return redis.error_reply('malformed score expiry') end
end
local evidenceCount = redis.call('HEXISTS', source, 'reentryId') + redis.call('HEXISTS', source, 'reentryValidUntil') + redis.call('HEXISTS', source, 'reentryGeneration')
if evidenceCount ~= 0 and evidenceCount ~= 3 then return redis.error_reply('malformed lifecycle evidence') end
if evidenceCount == 3 then
  local evidenceId = redis.call('HGET', source, 'reentryId')
  local evidenceUntil = redis.call('HGET', source, 'reentryValidUntil')
  local evidenceGeneration = redis.call('HGET', source, 'reentryGeneration')
  if not observedGeneration then return redis.error_reply('malformed lifecycle evidence generation') end
  if not evidenceId or string.len(evidenceId) ~= 32 or string.match(evidenceId, '^[a-f0-9]+$') == nil then return redis.error_reply('malformed lifecycle id') end
  if not validNonNegativeInteger(evidenceUntil) or evidenceUntil == '0' or not validPositiveInteger(evidenceGeneration) then return redis.error_reply('malformed lifecycle evidence') end
end
-- #185 F-185-09 (LT-P2-02): the logical deadline alone decides, as LIFECYCLE_READ decides it: a logically expired source
-- is absent. It is judged after the structural validation above, so malformed state still fails (DEC-017) and is never
-- overwritten. A logically expired Current is overwritten without looking at Previous; a logically expired Previous
-- leaves Current to be created and Previous untouched. A legacy source (no `expiresAt`) is alive while its PTTL is.
if observedExpiry and compareDecimalStrings(observedExpiry .. '000', nowMsStr) <= 0 then return createCurrent(source == current) end
if expectedSource == '' or expectedSource ~= source then return {0} end
-- #160 (a3, DEC-016 application note): a legacy score (no stored `expiresAt`,
-- hence no generation) is fenced by value and updatedAt alone. The expiry READ
-- derived from its remaining life is a caller-clock reading, not state: it is
-- never derived again here, and the first applied mutation writes the one the
-- snapshot carries (ARGV[5]).
local expiry = observedExpiry
if observedExpiry then
  if observedValue ~= ARGV[2] or observedUpdated ~= ARGV[3] or observedExpiry ~= ARGV[5] then return {0} end
else
  if not validNonNegativeInteger(ARGV[5]) or ARGV[5] == '0' then return redis.error_reply('invalid expected generation-bound score expiry') end
  if observedValue ~= ARGV[2] or observedUpdated ~= ARGV[3] then return {0} end
  if compareDecimalStrings(ARGV[5], observedUpdated) < 0 then return redis.error_reply('invalid expected generation-bound score expiry') end
  expiry = ARGV[5]
end
if ARGV[4] == '' then
  if observedGeneration then return {0} end
elseif not observedGeneration or observedGeneration ~= ARGV[4] then return {0} end
local requestedTtl = tonumber(ARGV[6]); if requestedTtl <= 0 then return redis.error_reply('invalid score TTL') end
local generation = observedGeneration and incrementInteger(observedGeneration) or '1'
if string.len(generation) > 19 or (string.len(generation) == 19 and generation > '9223372036854775807') then return redis.error_reply('generation integer overflow') end
local expiryMsStr = expiry .. '000'
if compareDecimalStrings(expiryMsStr, nowMsStr) <= 0 then return {0} end
if not resultFitsNative(nowSeconds, expiry, generation) then return redis.error_reply('generation-bound result exceeds the caller native integer range') end
-- The physical life stays relative: the logical remainder, never capped (LT-P2-02).
local remaining = subtractDecimalStrings(expiryMsStr, nowMsStr)
if redis.call('EXISTS', current) == 1 then
  planDirectExpiry({}, 'PEXPIRE', current, remaining)
  planDirect('HSET', current, 'value', ARGV[7], 'updatedAt', nowSeconds, 'generation', generation, 'expiresAt', expiry)
else
  planDirect('HSET', current, 'value', ARGV[7], 'updatedAt', nowSeconds, 'generation', generation, 'expiresAt', expiry)
  planDirectExpiry({current}, 'PEXPIRE', current, remaining)
end
planDirect('HDEL', current, 'reentryId', 'reentryValidUntil', 'reentryGeneration')
if KEYS[3] ~= '' then planDirect('DEL', KEYS[3]) end
local refused = executeDirectPlan()
if refused then return refused end
return {1, ARGV[7], nowSeconds, expiry, generation}
LUA;

    private const LIFECYCLE_READ = <<<'LUA'
-- #153 phase 2: the caller's time in milliseconds is the last ARGV, a
-- canonical non-negative Lua-exact integer (DEC-016 rule 1, DEC-017).
local nowMsStr = ARGV[#ARGV]
if nowMsStr == nil or string.match(nowMsStr, '^%d+$') == nil or (#nowMsStr > 1 and string.sub(nowMsStr, 1, 1) == '0') or #nowMsStr > 16 or (#nowMsStr == 16 and nowMsStr > '9007199254740991') then return redis.error_reply('caller time is not representable') end
local nowMs = tonumber(nowMsStr)
local nowSeconds = math.floor(nowMs / 1000)
local nowSecondsStr = tostring(nowSeconds)
local function validPositiveInteger(value)
  return type(value) == 'string' and string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')
end
local function validPhpInteger(value)
  if type(value) ~= 'string' or string.match(value, '^%-?%d+$') == nil then return false end
  local negative = string.sub(value, 1, 1) == '-'
  local digits = negative and string.sub(value, 2) or value
  if digits == '' or (string.len(digits) > 1 and string.sub(digits, 1, 1) == '0') or (negative and digits == '0') then return false end
  local maximum = negative and '9223372036854775808' or '9223372036854775807'
  return string.len(digits) < 19 or (string.len(digits) == 19 and digits <= maximum)
end
local function validNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')))
end
local function validBackendExpiry(value)
  if type(value) ~= 'string' or value == '0' then return value == '0' end
  if string.match(value, '^[1-9]%d*$') == nil then return false end
  if #value > 16 then return false end
  if #value == 16 and value > '9223372036854775' then return false end
  return true
end
local function compareDecimalStrings(a, b)
  if #a ~= #b then return (#a < #b) and -1 or 1 end
  if a == b then return 0 end
  return (a < b) and -1 or 1
end
local source = KEYS[1]
local currentPttl = redis.call('PTTL', source)
if currentPttl == -1 then return redis.error_reply('malformed generation-bound score state') end
if currentPttl <= 0 then
  source = KEYS[2]
  if source == '' then return {} end
  local previousPttl = redis.call('PTTL', source)
  if previousPttl == -1 then return redis.error_reply('malformed generation-bound score state') end
  if previousPttl <= 0 then return {} end
end
local value = redis.call('HGET', source, 'value'); local updated = redis.call('HGET', source, 'updatedAt')
if not value or not updated or not validPhpInteger(value) or not validNonNegativeInteger(updated) then return redis.error_reply('malformed generation-bound score state') end
local generationRaw = redis.call('HGET', source, 'generation')
if generationRaw ~= false and not validPositiveInteger(generationRaw) then return redis.error_reply('malformed generation') end
local generation = generationRaw or ''
local expiry = redis.call('HGET', source, 'expiresAt')
if generation == '' and not expiry then
  local pttl = redis.call('PTTL', source)
  if pttl <= 0 then return {} end
  -- A legacy score (no `expiresAt`) is mapped onto the caller's timeline by its remaining life.
  -- #248: expiry = ceil((nowMs + pttl) / 1000). While `pttl` is a Lua-exact integer (at most 2^53 - 1; `nowMs` is a canonical value of at most 2^53 - 1) the
  -- ceil is taken apart so no intermediate leaves the exact range: the remainders of each by 1000 are exact (math.fmod), so are the divisions of what is left,
  -- and the carry is ceil(remainders / 1000). The old combined sum plus the rounding offset 999 could pass 2^53 near the top of the clock domain and round up
  -- by a whole second.
  -- A PTTL above 2^53 - 1 reaches Lua as an already rounded double (a Redis integer reply is not an exact input there), so no arithmetic here can make that case
  -- exact. It keeps the historical computation unchanged (compatibility, not exactness; an exact treatment is #250), so a state accepted before is answered as before.
  if pttl <= 9007199254740991 then
    local nowRemainderMs = math.fmod(nowMs, 1000)
    local pttlRemainderMs = math.fmod(pttl, 1000)
    local remainderMs = nowRemainderMs + pttlRemainderMs
    local carrySeconds = (remainderMs > 1000) and 2 or ((remainderMs > 0) and 1 or 0)
    expiry = tostring((nowMs - nowRemainderMs) / 1000 + (pttl - pttlRemainderMs) / 1000 + carrySeconds)
  else
    expiry = tostring(math.floor((nowMs + pttl + 999) / 1000))
  end
end
if not expiry or not validNonNegativeInteger(expiry) or expiry == '0' or compareDecimalStrings(expiry, updated) < 0 then return redis.error_reply('malformed generation-bound score expiry') end
local sourcePttl = redis.call('PTTL', source)
if sourcePttl <= 0 then return {} end
-- LT-P2-02: the logical deadline alone decides; PTTL only says the key is alive.
if compareDecimalStrings(expiry .. '000', nowMsStr) <= 0 then return {} end
local active = false
for _, blockKey in ipairs({KEYS[3], KEYS[4]}) do
  if blockKey ~= '' and redis.call('EXISTS', blockKey) == 1 then
    local blockPttl = redis.call('PTTL', blockKey)
    if blockPttl == -1 then return redis.error_reply('malformed hard-block state') end
    if blockPttl > 0 then
      local blockExpiry = redis.call('HGET', blockKey, 'expiresAt'); local level = redis.call('HGET', blockKey, 'level')
      -- #185 F-185-19: a block level is canonical decimal text, one digit 1..6 (L1-L6), checked before tonumber().
      if not blockExpiry or not validBackendExpiry(blockExpiry) or not level or string.match(level, '^[1-6]$') == nil then return redis.error_reply('malformed hard-block state') end
      if compareDecimalStrings(blockExpiry, nowSecondsStr) > 0 and tonumber(level) >= 2 then active = true end
    end
  end
end
local evidenceCount = redis.call('HEXISTS', source, 'reentryId') + redis.call('HEXISTS', source, 'reentryValidUntil') + redis.call('HEXISTS', source, 'reentryGeneration')
if evidenceCount ~= 0 and evidenceCount ~= 3 then return redis.error_reply('malformed lifecycle evidence') end
local evidenceGeneration = ''
local evidenceId = ''
local evidenceUntil = ''
if evidenceCount == 3 then
  evidenceGeneration = redis.call('HGET', source, 'reentryGeneration')
  evidenceId = redis.call('HGET', source, 'reentryId')
  evidenceUntil = redis.call('HGET', source, 'reentryValidUntil')
  if not evidenceId or string.len(evidenceId) ~= 32 or string.match(evidenceId, '^[a-f0-9]+$') == nil then return redis.error_reply('malformed lifecycle id') end
  if not validNonNegativeInteger(evidenceUntil) or evidenceUntil == '0' or not validPositiveInteger(evidenceGeneration) then return redis.error_reply('malformed lifecycle evidence') end
  if generation == '' then return redis.error_reply('legacy score cannot carry lifecycle evidence') end
  if active or evidenceGeneration ~= generation or evidenceUntil ~= expiry or compareDecimalStrings(evidenceUntil, nowSecondsStr) <= 0 then evidenceId = ''; evidenceUntil = '' end
end
return {source == KEYS[1] and 1 or 2, value, updated, expiry, generation, evidenceId, evidenceUntil}
LUA;

    private const LIFECYCLE_CLAIM = self::LUA_EXPIRY_JUDGE . "\n" . self::DIRECT_STATE_MUTATION_PLAN . "\n" . <<<'LUA'
-- #153 phase 2: the caller's time in milliseconds is the last ARGV, a
-- canonical non-negative Lua-exact integer (DEC-016 rule 1, DEC-017).
local nowMsStr = ARGV[#ARGV]
if nowMsStr == nil or string.match(nowMsStr, '^%d+$') == nil or (#nowMsStr > 1 and string.sub(nowMsStr, 1, 1) == '0') or #nowMsStr > 16 or (#nowMsStr == 16 and nowMsStr > '9007199254740991') then return redis.error_reply('caller time is not representable') end
local nowMs = tonumber(nowMsStr)
local nowSeconds = math.floor(nowMs / 1000)
local nowSecondsStr = tostring(nowSeconds)
local function validPositiveInteger(value)
  return type(value) == 'string' and string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')
end
local function validPhpInteger(value)
  if type(value) ~= 'string' or string.match(value, '^%-?%d+$') == nil then return false end
  local negative = string.sub(value, 1, 1) == '-'
  local digits = negative and string.sub(value, 2) or value
  if digits == '' or (string.len(digits) > 1 and string.sub(digits, 1, 1) == '0') or (negative and digits == '0') then return false end
  local maximum = negative and '9223372036854775808' or '9223372036854775807'
  return string.len(digits) < 19 or (string.len(digits) == 19 and digits <= maximum)
end
local function validNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')))
end
local function validBackendExpiry(value)
  if type(value) ~= 'string' or value == '0' then return value == '0' end
  if string.match(value, '^[1-9]%d*$') == nil then return false end
  if #value > 16 then return false end
  if #value == 16 and value > '9223372036854775' then return false end
  return true
end
local function compareDecimalStrings(a, b)
  if #a ~= #b then return (#a < #b) and -1 or 1 end
  if a == b then return 0 end
  return (a < b) and -1 or 1
end
-- Requires a >= b, both canonical non-negative decimal strings.
local function subtractDecimalStrings(a, b)
  local ra, rb = a:reverse(), b:reverse()
  local out, borrow = {}, 0
  for i = 1, #ra do
    local d = tonumber(ra:sub(i, i)) - borrow - (tonumber(rb:sub(i, i)) or 0)
    if d < 0 then d = d + 10; borrow = 1 else borrow = 0 end
    out[i] = tostring(d)
  end
  local rev = {}
  for i = #out, 1, -1 do rev[#rev + 1] = out[i] end
  local result = string.gsub(table.concat(rev), '^0+', '')
  if result == '' then result = '0' end
  return result
end
-- #185 F-185-27: a live block is noted, not returned on: the score hash below is validated first (the F-185-10
-- pattern), so malformed state is an error with or without a live block (DEC-017). The block still answers 0.
local liveBlock = false
for _, blockKey in ipairs({KEYS[3], KEYS[4]}) do
  if blockKey ~= '' then
    local blockPttl = redis.call('PTTL', blockKey)
    if blockPttl == -1 then return redis.error_reply('malformed hard-block state') end
    if blockPttl > 0 then
    local rawExpires = redis.call('HGET', blockKey, 'expiresAt'); local rawLevel = redis.call('HGET', blockKey, 'level')
    -- #185 F-185-19: a block level is canonical decimal text, one digit 1..6 (L1-L6), checked before tonumber().
    if not rawExpires or not validBackendExpiry(rawExpires) or not rawLevel or string.match(rawLevel, '^[1-6]$') == nil then return redis.error_reply('malformed hard-block state') end
    local level = tonumber(rawLevel)
    if compareDecimalStrings(rawExpires, nowSecondsStr) > 0 then liveBlock = true end
    end
  end
end
local source = KEYS[1]
local currentPttl = redis.call('PTTL', source)
if currentPttl == -1 then return redis.error_reply('malformed generation-bound score state') end
if currentPttl <= 0 then source = KEYS[2] end
if source ~= '' then
  local sourcePttl = redis.call('PTTL', source)
  if sourcePttl == -1 then return redis.error_reply('malformed generation-bound score state') end
  if sourcePttl <= 0 then return 0 end
  local rawValue = redis.call('HGET', source, 'value'); local rawUpdated = redis.call('HGET', source, 'updatedAt')
  if not rawValue or not rawUpdated then return redis.error_reply('malformed generation-bound score state') end
  local value = rawValue; local updated = rawUpdated
  if not validPhpInteger(value) or not validNonNegativeInteger(updated) then return redis.error_reply('malformed generation-bound score state') end
  local generation = redis.call('HGET', source, 'generation')
  local rawExpiry = redis.call('HGET', source, 'expiresAt'); local expiry = nil
  if rawExpiry then
    expiry = rawExpiry
    if not validNonNegativeInteger(expiry) or expiry == '0' or compareDecimalStrings(expiry, updated) < 0 then return redis.error_reply('malformed generation-bound score expiry') end
  end
  if generation and expiry == nil then return redis.error_reply('malformed generation-bound score expiry') end
  if generation then
    if string.match(generation, '^[1-9]%d*$') == nil or string.len(generation) > 19 or (string.len(generation) == 19 and generation > '9223372036854775807') then return redis.error_reply('malformed generation') end
  end
  -- LT-P2-02: the logical deadline alone decides; PTTL only says the key is alive.
  if expiry ~= nil and compareDecimalStrings(expiry, nowSecondsStr) <= 0 then return 0 end
  local evidenceCount = redis.call('HEXISTS', source, 'reentryId') + redis.call('HEXISTS', source, 'reentryValidUntil') + redis.call('HEXISTS', source, 'reentryGeneration')
  if evidenceCount ~= 0 and evidenceCount ~= 3 then return redis.error_reply('malformed lifecycle evidence') end
  if evidenceCount == 3 then
    local id = redis.call('HGET', source, 'reentryId'); local validUntil = redis.call('HGET', source, 'reentryValidUntil'); local evidenceGeneration = redis.call('HGET', source, 'reentryGeneration')
    if not id or #id ~= 32 or string.match(id, '^[a-f0-9]+$') == nil then return redis.error_reply('malformed lifecycle id') end
    if not validNonNegativeInteger(validUntil) or validUntil == '0' or not validPositiveInteger(evidenceGeneration) then return redis.error_reply('malformed lifecycle evidence') end
    if not generation then return redis.error_reply('legacy score cannot carry lifecycle evidence') end
    if liveBlock then return 0 end
    if evidenceGeneration ~= generation then return 0 end
    if expiry ~= nil and validUntil ~= expiry then return 0 end
    if compareDecimalStrings(validUntil, nowSecondsStr) <= 0 or id ~= ARGV[1] then return 0 end
    local alreadyClaimed = false
    if source == KEYS[2] and KEYS[6] ~= nil and KEYS[6] ~= '' and KEYS[6] ~= KEYS[5] then
      local previousMarker = redis.call('GET', KEYS[6])
      local previousMarkerPttl = redis.call('PTTL', KEYS[6])
      if previousMarkerPttl == -1 then return redis.error_reply('malformed lifecycle claim marker') end
      if previousMarkerPttl > 0 then
        if previousMarker == id then
          alreadyClaimed = true
        else
          return redis.error_reply('inconsistent lifecycle claim marker')
        end
      end
      if previousMarker and previousMarkerPttl == 0 and previousMarker == id then alreadyClaimed = true end
    end
    local marker = redis.call('GET', KEYS[5])
    local markerPttl = redis.call('PTTL', KEYS[5])
    if markerPttl == -1 then return redis.error_reply('malformed lifecycle claim marker') end
    if markerPttl > 0 then
      if marker == id then
        alreadyClaimed = true
      else
        return redis.error_reply('inconsistent lifecycle claim marker')
      end
    end
    -- A still-present zero-PTTL marker makes SET NX fail; its branch needs no write or expiry permission.
    if marker and markerPttl == 0 then alreadyClaimed = true end
    if alreadyClaimed then return 0 end
    -- The marker lives for the evidence's logical remainder, relative and uncapped (LT-P2-02).
    local markerRemaining = subtractDecimalStrings(validUntil .. '000', nowMsStr)
    if markerRemaining == '0' then return 0 end
    local markerWrite = planDirect('SET', KEYS[5], id, 'NX')
    markerWrite.nx = true
    planDirectExpiry({KEYS[5]}, 'PEXPIRE', KEYS[5], markerRemaining)
    local refused, created = executeDirectPlan()
    if refused then return refused end
    if not created then
      local existingPttl = redis.call('PTTL', KEYS[5])
      if existingPttl == -1 then return redis.error_reply('malformed lifecycle claim marker') end
      if existingPttl > 0 then
        local existing = redis.call('GET', KEYS[5])
        if existing == id then return 0 end
        return redis.error_reply('inconsistent lifecycle claim marker')
      end
      return 0
    end
    -- A non-ACL expiry refusal retains the original created-marker cleanup.
    return 1
  end
end
return 0
LUA;

    private const BLOCK_SET = self::LUA_TIME_PRELUDE . "\n" . self::DIRECT_STATE_MUTATION_PLAN . "\n" . <<<'LUA'
if not ttlBackendRepresentable(ARGV[2]) then return redis.error_reply('block duration exceeds Redis backend expiry representability') end
local expires = addDecimalStrings(nowStr, ARGV[2])
if redis.call('EXISTS', KEYS[1]) == 1 then
  -- #185 F-185-16 (LT-185-16): no downgrade of a live block. A block that is still alive at the caller's time and is
  -- stronger (a higher level, or the same level ending no earlier) keeps its fields and TTL; the request keeps its own
  -- computed decision (DEC-029 P3). The existing block is validated first: malformed state is an error, never overwritten.
  if redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed block state') end
  local currentLevel = redis.call('HGET', KEYS[1], 'level'); local currentExpires = redis.call('HGET', KEYS[1], 'expiresAt')
  if not currentLevel or string.match(currentLevel, '^[1-6]$') == nil or not currentExpires
    or (currentExpires ~= '0' and (string.match(currentExpires, '^[1-9]%d*$') == nil or #currentExpires > 16 or (#currentExpires == 16 and currentExpires > '9223372036854775'))) then
    return redis.error_reply('malformed block state')
  end
  if compareDecimalStrings(currentExpires, nowStr) > 0 then
    local stored, requested = tonumber(currentLevel), tonumber(ARGV[1])
    if stored > requested or (stored == requested and compareDecimalStrings(currentExpires, expires) >= 0) then return currentExpires end
  end
  planDirectExpiry({}, 'EXPIRE', KEYS[1], ARGV[2])
  planDirect('HSET', KEYS[1], 'level', ARGV[1], 'expiresAt', expires)
else
  planDirect('HSET', KEYS[1], 'level', ARGV[1], 'expiresAt', expires)
  planDirectExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], ARGV[2])
end
local refused = executeDirectPlan()
if refused then return refused end
return expires
LUA;

    /** The block read's validation, shared by BLOCK_GET and BLOCK_PEEK; it ends with a live-or-expired block in `level`/`expires`. */
    private const BLOCK_VALIDATE = <<<'LUA'
local function validBackendExpiry(value)
  if type(value) ~= 'string' or value == '0' then return value == '0' end
  if string.match(value, '^[1-9]%d*$') == nil then return false end
  if #value > 16 then return false end
  if #value == 16 and value > '9223372036854775' then return false end
  return true
end
local function compareDecimalStrings(a, b)
  if #a ~= #b then return (#a < #b) and -1 or 1 end
  if a == b then return 0 end
  return (a < b) and -1 or 1
end
if ARGV[1] == nil or string.match(ARGV[1], '^%d+$') == nil or (#ARGV[1] > 1 and string.sub(ARGV[1], 1, 1) == '0') or #ARGV[1] > 16 or (#ARGV[1] == 16 and ARGV[1] > '9007199254740991') then return redis.error_reply('caller time is not representable') end
if redis.call('EXISTS', KEYS[1]) == 0 then return {} end
if redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed block state') end
local level = redis.call('HGET', KEYS[1], 'level')
local expires = redis.call('HGET', KEYS[1], 'expiresAt')
-- #185 F-185-19: a block level is canonical decimal text, one digit 1..6 (L1-L6), checked before tonumber().
if not level or not validBackendExpiry(expires) or string.match(level, '^[1-6]$') == nil then return redis.error_reply('malformed block state') end
level = tonumber(level)
LUA;

    private const BLOCK_GET = self::BLOCK_VALIDATE . "\n" . <<<'LUA'
if compareDecimalStrings(expires, ARGV[1]) <= 0 then
  redis.call('DEL', KEYS[1])
  return {}
end
return {level, expires}
LUA;

    /**
     * #185 F-185-26 (DEC-032): BLOCK_GET for Operational Read. The same validation (BLOCK_VALIDATE), and a logically
     * expired block is absent, but nothing is deleted: the read writes nothing. The runtime keeps BLOCK_GET (LT-P2-03).
     */
    private const BLOCK_PEEK = self::BLOCK_VALIDATE . "\n" . <<<'LUA'
if compareDecimalStrings(expires, ARGV[1]) <= 0 then return {} end
return {level, expires}
LUA;

    private const BUDGET_INCREMENT = self::LUA_TIME_PRELUDE . "\n" . self::DIRECT_STATE_MUTATION_PLAN . "\n" . <<<'LUA'
local exactIntegerMax = 9007199254740991
-- DEC-014: only Simple supplies the reset boundary limit before caller time.
local resetBoundaryMax = #ARGV == 5 and ARGV[4] or nil
-- DEC-017: `epochStart` is a canonical non-negative PHP-int Unix timestamp. It
-- is compared and added as a decimal string, so a value above 2^53 is handled
-- exactly instead of being narrowed through `tonumber()`.
local function validNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')))
end
local function validPositiveDuration(value)
  return type(value) == 'string' and string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')
end
-- Returns epoch-end as a decimal string, or nil plus an error for malformed state.
local function persistedEpochEnd(count, start, duration)
  if not count or not start or not duration then return nil, 'malformed budget state' end
  -- #185 F-185-19: the count is a canonical non-negative integer, like every other persisted counter.
  if not validNonNegativeInteger(count) or not validNonNegativeInteger(start) or not validPositiveDuration(duration) then return nil, 'malformed budget state' end
  if compareDecimalStrings(duration, '9007199254740991') > 0 then return nil, 'budget expiry exceeds Redis Lua exact integer range' end
  return addDecimalStrings(start, duration)
end
-- #185 F-185-24: the amount is a canonical positive PHP integer, checked before any write.
if ARGV[2] == nil or string.match(ARGV[2], '^[1-9]%d*$') == nil or #ARGV[2] > 19 or (#ARGV[2] == 19 and ARGV[2] > '9223372036854775807') then return redis.error_reply('malformed budget amount') end
local count = redis.call('HGET', KEYS[1], 'count')
local start = redis.call('HGET', KEYS[1], 'epochStart')
local storedDuration = redis.call('HGET', KEYS[1], 'epochDuration')
local requestedDuration = tonumber(ARGV[1])
local exists = redis.call('EXISTS', KEYS[1])
if exists == 1 and redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed budget state') end
local storedEnd = nil
if exists == 1 then
  local endError
  storedEnd, endError = persistedEpochEnd(count, start, storedDuration)
  if storedEnd == nil then return redis.error_reply(endError) end
end
if exists == 1 and compareDecimalStrings(nowStr, storedEnd) < 0 then
  -- #185 F-185-25: an increment past the PHP integer range is a classified error and writes nothing, as SCORE_INCREMENT.
  -- #230: the range is the caller's native `int` (ARGV[3], a canonical decimal; 2147483647 on a 32-bit build), judged on the exact
  -- decimal sum before the write, so a count the caller could not read back is never stored; a stored count already past it is rejected too.
  if compareDecimalStrings(count, ARGV[3]) > 0 or compareDecimalStrings(addDecimalStrings(count, ARGV[2]), ARGV[3]) > 0 then return redis.error_reply('budget count overflow') end
  -- DEC-014: the Simple result uses the selected epoch start and the policy duration.
  if resetBoundaryMax and compareDecimalStrings(addDecimalStrings(start, ARGV[1]), resetBoundaryMax) > 0 then return {'reset-boundary-out-of-range'} end
  if compareDecimalStrings(start, ARGV[3]) > 0 then return {'native-budget-epoch-start-out-of-range'} end
  local increment = planDirect('HINCRBY', KEYS[1], 'count', ARGV[2])
  increment.overflow = 'budget count overflow'
  local refused = executeDirectPlan()
  if refused then return refused end
  return {addDecimalStrings(count, ARGV[2]), start}
end
if not requestedDuration or requestedDuration <= 0 or requestedDuration ~= math.floor(requestedDuration) then return redis.error_reply('malformed budget state') end
if requestedDuration > exactIntegerMax - now then return redis.error_reply('budget expiry exceeds Redis Lua exact integer range') end
if resetBoundaryMax and compareDecimalStrings(addDecimalStrings(nowStr, ARGV[1]), resetBoundaryMax) > 0 then return {'reset-boundary-out-of-range'} end
if exists == 1 then
  planDirectExpiry({}, 'EXPIRE', KEYS[1], ARGV[1])
  planDirect('DEL', KEYS[1])
end
planDirect('HSET', KEYS[1], 'count', ARGV[2], 'epochStart', now, 'epochDuration', ARGV[1])
planDirectExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], ARGV[1])
local refused = executeDirectPlan()
if refused then return refused end
return {ARGV[2], now}
LUA;

    /** The budget read's validation, shared by BUDGET_GET and BUDGET_PEEK; it ends with the epoch end in `storedEnd`. */
    private const BUDGET_VALIDATE = self::LUA_TIME_PRELUDE . "\n" . <<<'LUA'
local exactIntegerMax = 9007199254740991
-- DEC-017: `epochStart` is a canonical non-negative PHP-int Unix timestamp. It
-- is compared and added as a decimal string, so a value above 2^53 is handled
-- exactly instead of being narrowed through `tonumber()`.
local function validNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')))
end
local function validPositiveDuration(value)
  return type(value) == 'string' and string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')
end
-- Returns epoch-end as a decimal string, or nil plus an error for malformed state.
local function persistedEpochEnd(count, start, duration)
  if not count or not start or not duration then return nil, 'malformed budget state' end
  -- #185 F-185-19: the count is a canonical non-negative integer, like every other persisted counter.
  if not validNonNegativeInteger(count) or not validNonNegativeInteger(start) or not validPositiveDuration(duration) then return nil, 'malformed budget state' end
  if compareDecimalStrings(duration, '9007199254740991') > 0 then return nil, 'budget expiry exceeds Redis Lua exact integer range' end
  return addDecimalStrings(start, duration)
end
if redis.call('EXISTS', KEYS[1]) == 0 then return {} end
local count = redis.call('HGET', KEYS[1], 'count')
local start = redis.call('HGET', KEYS[1], 'epochStart')
local duration = redis.call('HGET', KEYS[1], 'epochDuration')
if redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed budget state') end
local storedEnd, endError = persistedEpochEnd(count, start, duration)
if storedEnd == nil then return redis.error_reply(endError) end
LUA;

    private const BUDGET_GET = self::BUDGET_VALIDATE . "\n" . <<<'LUA'
if compareDecimalStrings(nowStr, storedEnd) >= 0 then
  redis.call('DEL', KEYS[1])
  return {}
end
return {redis.call('HGET', KEYS[1], 'count'), start}
LUA;

    /**
     * #185 F-185-26 (DEC-032): BUDGET_GET for Operational Read. The same validation (BUDGET_VALIDATE), and a budget past
     * its epoch is absent, but nothing is deleted: the read writes nothing. Simple also uses this read for its DEC-014 preflight.
     */
    private const BUDGET_PEEK = self::BUDGET_VALIDATE . "\n" . <<<'LUA'
if compareDecimalStrings(nowStr, storedEnd) >= 0 then return {} end
return {redis.call('HGET', KEYS[1], 'count'), start}
LUA;

    private const BUDGET_SEED = self::LUA_TIME_PRELUDE . "\n" . self::DIRECT_STATE_MUTATION_PLAN . "\n" . <<<'LUA'
local exactIntegerMax = 9007199254740991
local resetBoundaryMax = #ARGV == 9 and ARGV[8] or nil
-- DEC-017: `epochStart` is a canonical non-negative PHP-int Unix timestamp. It
-- is compared and added as a decimal string, so a value above 2^53 is handled
-- exactly instead of being narrowed through `tonumber()`.
local function validNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')))
end
local function validPositiveDuration(value)
  return type(value) == 'string' and string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')
end
-- Returns epoch-end as a decimal string, or nil plus an error for malformed state.
local function persistedEpochEnd(count, start, duration)
  if not count or not start or not duration then return nil, 'malformed budget state' end
  -- #185 F-185-19: the count is a canonical non-negative integer, like every other persisted counter.
  if not validNonNegativeInteger(count) or not validNonNegativeInteger(start) or not validPositiveDuration(duration) then return nil, 'malformed budget state' end
  if compareDecimalStrings(duration, '9007199254740991') > 0 then return nil, 'budget expiry exceeds Redis Lua exact integer range' end
  return addDecimalStrings(start, duration)
end
-- #185 F-185-24: the amount is a canonical positive PHP integer, checked before any write, as in BUDGET_INCREMENT.
if ARGV[4] == nil or string.match(ARGV[4], '^[1-9]%d*$') == nil or #ARGV[4] > 19 or (#ARGV[4] == 19 and ARGV[4] > '9223372036854775807') then return redis.error_reply('malformed budget amount') end
local count = redis.call('HGET', KEYS[1], 'count')
local start = redis.call('HGET', KEYS[1], 'epochStart')
local duration = redis.call('HGET', KEYS[1], 'epochDuration')
local exists = redis.call('EXISTS', KEYS[1])
if exists == 1 and redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed budget state') end
local storedEnd = nil
if exists == 1 then
  local endError
  storedEnd, endError = persistedEpochEnd(count, start, duration)
  if storedEnd == nil then return redis.error_reply(endError) end
end
if exists == 1 and compareDecimalStrings(nowStr, storedEnd) < 0 then
  -- #185 F-185-25: the same classified overflow on the seeded path's active epoch; #230: judged against the caller's native `int` (ARGV[7]) before the write.
  if compareDecimalStrings(count, ARGV[7]) > 0 or compareDecimalStrings(addDecimalStrings(count, ARGV[4]), ARGV[7]) > 0 then return redis.error_reply('budget count overflow') end
  -- Current wins even if the caller observed a viable Previous before this script.
  if resetBoundaryMax and compareDecimalStrings(addDecimalStrings(start, ARGV[1]), resetBoundaryMax) > 0 then return {'reset-boundary-out-of-range'} end
  if compareDecimalStrings(start, ARGV[7]) > 0 then return {'native-budget-epoch-start-out-of-range'} end
  local increment = planDirect('HINCRBY', KEYS[1], 'count', ARGV[4])
  increment.overflow = 'budget count overflow'
  local refused = executeDirectPlan()
  if refused then return refused end
  return {addDecimalStrings(count, ARGV[4]), start}
end
-- The seed is consulted only once no active Current epoch is authoritative;
-- only then does its epoch start have to be a valid semantic timestamp.
local epochDuration = tonumber(ARGV[1])
if not validNonNegativeInteger(ARGV[2]) or not epochDuration or epochDuration <= 0 or epochDuration ~= math.floor(epochDuration) then return redis.error_reply('malformed seed expiry') end
if epochDuration > exactIntegerMax then return redis.error_reply('seed expiry exceeds Redis Lua exact integer range') end
local seedEnd = addDecimalStrings(ARGV[2], ARGV[1])
if compareDecimalStrings(nowStr, seedEnd) < 0 then
  if not validNonNegativeInteger(ARGV[3]) then return redis.error_reply('malformed budget seed count') end
  if ARGV[6] == '1' then return redis.error_reply('seeded budget count overflow') end
  if not validNonNegativeInteger(ARGV[5]) or ARGV[5] ~= addDecimalStrings(ARGV[3], ARGV[4]) then return redis.error_reply('malformed budget seed count') end
  if compareDecimalStrings(ARGV[3], ARGV[7]) > 0 or compareDecimalStrings(ARGV[5], ARGV[7]) > 0 then return redis.error_reply('seeded budget count overflow') end
  if resetBoundaryMax and compareDecimalStrings(seedEnd, resetBoundaryMax) > 0 then return {'reset-boundary-out-of-range'} end
  local remaining = subtractDecimalStrings(seedEnd, nowStr)
  if not ttlBackendRepresentable(remaining) then return redis.error_reply('seed expiry exceeds Redis backend expiry representability') end
  if exists == 1 then
    planDirectExpiry({}, 'EXPIRE', KEYS[1], remaining)
    planDirect('DEL', KEYS[1])
  end
  planDirect('HSET', KEYS[1], 'count', ARGV[5], 'epochStart', ARGV[2], 'epochDuration', ARGV[1])
  planDirectExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], remaining)
  local refused = executeDirectPlan()
  if refused then return refused end
  return {ARGV[5], ARGV[2]}
end
if epochDuration > exactIntegerMax - now then return redis.error_reply('budget expiry exceeds Redis Lua exact integer range') end
if resetBoundaryMax and compareDecimalStrings(addDecimalStrings(nowStr, ARGV[1]), resetBoundaryMax) > 0 then return {'reset-boundary-out-of-range'} end
if exists == 1 then
  planDirectExpiry({}, 'EXPIRE', KEYS[1], ARGV[1])
  planDirect('DEL', KEYS[1])
end
planDirect('HSET', KEYS[1], 'count', ARGV[4], 'epochStart', now, 'epochDuration', ARGV[1])
planDirectExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], ARGV[1])
local refused = executeDirectPlan()
if refused then return refused end
return {ARGV[4], now}
LUA;

    /**
     * Direct correlation DISTINCT/WATCH and their rotated variants build one actual ordered mutation plan.
     * Redis 7+ preflights its exact commands/keys/arguments before the first mutation; native NOPERM names only command
     * and plan position, with no retry/fallback or partial ACL mutation. The overlay hides acl_check_cmd and keeps DEC-042
     * as its final-save authority. Only required branch operations are planned; replies use validated pre-state and the
     * known mutation result, without a permission check for a read no longer needed. Each expiry carries an independent
     * snapshot of the keys created before that point, retaining DEC-043's bounded cleanup, not rollback for other errors.
     */
    private const CORRELATION_MUTATION_PLAN = self::LUA_TIME_PRELUDE . "\n" . <<<'LUA'
local correlationOps = {}
local function planCorrelation(command, ...)
  local op = {command, ...}
  correlationOps[#correlationOps + 1] = op
  return op
end
local function planCorrelationExpiry(created, command, ...)
  local op = planCorrelation(command, ...)
  op.created = {}
  for _, key in ipairs(created) do op.created[#op.created + 1] = key end
  return op
end
local function executeCorrelationPlan()
  if redis.acl_check_cmd then
    for index, op in ipairs(correlationOps) do
      if not redis.acl_check_cmd(unpack(op)) then
        return redis.error_reply('NOPERM correlation mutation: the account may not run ' .. op[1] .. ' (plan step ' .. index .. ' of ' .. #correlationOps .. ')')
      end
    end
  end
  for _, op in ipairs(correlationOps) do
    if op[1] == 'PEXPIREAT' and op.apply then
      if not op.apply(op) then return redis.error_reply(expiryError) end
    elseif op.created then
      if not expiryApplied(op.created, unpack(op)) then return redis.error_reply(expiryError) end
    elseif op[1] == 'INCR' then
      local ok, reply = pcall(redis.call, unpack(op))
      if not ok then return redis.error_reply('watch count overflow') end
      op.reply = reply
    else
      op.reply = redis.call(unpack(op))
    end
  end
  return nil
end
LUA;

    /** Fixed distinct mutation: required TTL validation precedes a stale-pair DEL; cardinality derives from pre-count and SADD. */
    private const DISTINCT_ADD = self::CORRELATION_MUTATION_PLAN . "\n" . <<<'LUA'
local function validBackendExpiry(value)
  if type(value) ~= 'string' or value == '0' then return value == '0' end
  if string.match(value, '^[1-9]%d*$') == nil then return false end
  if #value > 16 then return false end
  if #value == 16 and value > '9223372036854775' then return false end
  return true
end
local staleCurrent = false
local exists = redis.call('EXISTS', KEYS[1])
local metaExists = redis.call('EXISTS', KEYS[2])
if exists == 1 and redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed distinct state') end
if exists == 0 and metaExists == 1 then return redis.error_reply('malformed distinct metadata') end
local count = exists == 1 and redis.call('SCARD', KEYS[1]) or 0
if exists == 1 and count == 0 then return redis.error_reply('malformed distinct state') end
if exists == 1 then
  local rawExpires = redis.call('HGET', KEYS[2], 'expiresAt')
  if not validBackendExpiry(rawExpires) then return redis.error_reply('malformed distinct metadata') end
  if redis.call('TTL', KEYS[2]) < 0 then return redis.error_reply('malformed distinct metadata') end
  -- LT-P2-03: logically expired while physically present is expired, not malformed.
  if compareDecimalStrings(rawExpires, nowStr) <= 0 then staleCurrent = true; exists = 0; count = 0 end
end
if exists == 0 and not ttlBackendRepresentable(ARGV[1]) then return redis.error_reply('correlation TTL exceeds Redis backend expiry representability') end
if staleCurrent then planCorrelation('DEL', KEYS[1], KEYS[2]) end
local addition = planCorrelation('SADD', KEYS[1], ARGV[2])
if exists == 0 then
  planCorrelationExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], ARGV[1])
  planCorrelation('HSET', KEYS[2], 'expiresAt', addDecimalStrings(nowStr, ARGV[1]))
  planCorrelationExpiry({KEYS[1], KEYS[2]}, 'EXPIRE', KEYS[2], ARGV[1])
end
local refused = executeCorrelationPlan()
if refused then return refused end
return count + addition.reply
LUA;

    /** Fixed WATCH mutation: exact next count is validated before INCR; its pcall and non-ACL overflow semantics remain. */
    private const WATCH_INCREMENT = self::CORRELATION_MUTATION_PLAN . "\n" . <<<'LUA'
local function validBackendExpiry(value)
  if type(value) ~= 'string' or value == '0' then return value == '0' end
  if string.match(value, '^[1-9]%d*$') == nil then return false end
  if #value > 16 then return false end
  if #value == 16 and value > '9223372036854775' then return false end
  return true
end
local staleCurrent = false
local stored = nil
local exists = redis.call('EXISTS', KEYS[1])
if exists == 1 and redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed watch state') end
local metaExists = redis.call('EXISTS', KEYS[2])
if exists == 0 and metaExists == 1 then return redis.error_reply('malformed watch metadata') end
if exists == 1 then
  local rawExpires = redis.call('HGET', KEYS[2], 'expiresAt')
  if not validBackendExpiry(rawExpires) then return redis.error_reply('malformed watch metadata') end
  if redis.call('TTL', KEYS[2]) < 0 then return redis.error_reply('malformed watch metadata') end
  -- #185 F-185-19: the stored count is canonical ('0' or no leading zero) before INCR or the expiry judgement.
  stored = redis.call('GET', KEYS[1])
  if not stored or (stored ~= '0' and string.match(stored, '^[1-9]%d*$') == nil) then return redis.error_reply('malformed watch value') end
  -- LT-P2-03: logically expired while physically present is expired, not malformed.
  if compareDecimalStrings(rawExpires, nowStr) <= 0 then staleCurrent = true; exists = 0 end
end
local value
if exists == 0 then
  if not ttlBackendRepresentable(ARGV[1]) then return redis.error_reply('correlation TTL exceeds Redis backend expiry representability') end
  value = 1
  if staleCurrent then planCorrelation('DEL', KEYS[1], KEYS[2]) end
  planCorrelation('SET', KEYS[1], 1)
  planCorrelationExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], ARGV[1])
  planCorrelation('HSET', KEYS[2], 'expiresAt', addDecimalStrings(nowStr, ARGV[1]))
  planCorrelationExpiry({KEYS[1], KEYS[2]}, 'EXPIRE', KEYS[2], ARGV[1])
else
  -- #230: retain the caller-native bound and exact decimal increment; never use INCR's Lua double as the reply.
  if compareDecimalStrings(stored, ARGV[2]) >= 0 then return redis.error_reply('watch count overflow') end
  value = addDecimalStrings(stored, '1')
  planCorrelation('INCR', KEYS[1])
end
local refused = executeCorrelationPlan()
if refused then return refused end
return value
LUA;

    private const WATCH_GET = <<<'LUA'
if redis.call('EXISTS', KEYS[1]) == 0 then return 0 end
if redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed watch state') end
local value = redis.call('GET', KEYS[1])
-- #185 F-185-19: a watch count is canonical ('0' or no leading zero), as the rotated increment requires (F-185-13).
if not value or (value ~= '0' and string.match(value, '^[1-9]%d*$') == nil) then return redis.error_reply('malformed watch value') end
return value
LUA;

    /**
     * Direct non-rotating bounded snapshots and observation groups plan their exact ordered writes before execution.
     * Redis 7+ checks every actual command/key/argument with acl_check_cmd before the first write; a refusal is native
     * NOPERM naming only the command and plan position. Duplicate/full bounded observations add no write operations.
     * The overlay hides acl_check_cmd and holds these same operations for DEC-042's final request preflight.
     * Only bounded snapshot EXPIRE operations carrying `created` metadata retain DEC-043's pcall judge and created-key cleanup.
     * WATCH SET EX / EXPIRE keep their previous redis.call execution and direct limits; no pcall judge or created-key cleanup
     * is added to them. Other Redis errors are not rolled back.
     */
    private const BOUNDED_SNAPSHOT_PLAN = self::LUA_TIME_PRELUDE . "\n" . <<<'LUA'
local function validBackendExpiry(value)
  if type(value) ~= 'string' or value == '0' then return value == '0' end
  if string.match(value, '^[1-9]%d*$') == nil then return false end
  if #value > 16 then return false end
  if #value == 16 and value > '9223372036854775' then return false end
  return true
end
local function readBoundedSnapshot(setKey, metaKey, capacity)
  local exists = redis.call('EXISTS', setKey) == 1
  local metaExists = redis.call('EXISTS', metaKey) == 1
  if exists and redis.call('TTL', setKey) < 0 then return nil, 'malformed bounded state' end
  if not exists and metaExists then return nil, 'malformed bounded metadata' end
  if not exists then return {exists = false, members = {}} end
  local expires = redis.call('HGET', metaKey, 'expiresAt')
  if not validBackendExpiry(expires) or redis.call('TTL', metaKey) < 0 then return nil, 'malformed bounded metadata' end
  local count = redis.call('SCARD', setKey)
  if count == 0 then return nil, 'malformed bounded state' end
  if compareDecimalStrings(expires, nowStr) <= 0 then return {exists = true, expires = expires, members = {}} end
  if count > capacity then return nil, 'malformed bounded state' end
  return {exists = true, expires = expires, members = redis.call('SMEMBERS', setKey)}
end

-- #236: the snapshot this call answers carries an `expiresAt` second the caller's PHP must hold as a native `int`; `nativeMax` is that
-- caller's `PHP_INT_MAX` (a canonical decimal). A plan whose answer is above it is a classified rejection BEFORE any write.
local function snapshotExpiryRepresentable(expires, nativeMax)
  return compareDecimalStrings(expires, nativeMax) <= 0
end

-- Plan the new snapshot from validated state. No command in this phase writes.
local function planBoundedSnapshot(setKey, metaKey, ttl, member, capacity, nativeMax)
  local state, reason = readBoundedSnapshot(setKey, metaKey, capacity)
  if not state then return nil, reason end
  local exists = state.exists
  local expires = state.expires
  local replaceExpired = exists and compareDecimalStrings(expires, nowStr) <= 0

  if not exists or replaceExpired then
    if not ttlBackendRepresentable(ttl) then return nil, 'correlation TTL exceeds Redis backend expiry representability' end
    local fresh = addDecimalStrings(nowStr, ttl)
    if not snapshotExpiryRepresentable(fresh, nativeMax) then return nil, 'snapshot expiry exceeds the caller native integer range' end
    return {members = {member}, accepted = 1, added = 1, expires = fresh, initialize = true, replaceExpired = replaceExpired}
  end

  -- An active epoch is retained, not renewed: the requested TTL is not used, and the answer is the stored `expiresAt`.
  if not snapshotExpiryRepresentable(expires, nativeMax) then return nil, 'snapshot expiry exceeds the caller native integer range' end

  local count = #state.members
  if count > capacity then return nil, 'malformed bounded state' end
  local members = state.members
  if redis.call('SISMEMBER', setKey, member) == 1 then
    return {members = members, accepted = 1, added = 0, expires = expires}
  end
  if count >= capacity then
    return {members = members, accepted = 0, added = 0, expires = expires}
  end

  table.insert(members, member)
  return {members = members, accepted = 1, added = 1, expires = expires}
end

-- Build the actual ordered operations once. `created` keeps the existing DEC-043 cleanup for a genuine expiry refusal.
local function appendBoundedSnapshot(ops, plan, setKey, metaKey, ttl, member)
  table.sort(plan.members)
  if plan.added == 1 then
    if plan.replaceExpired then ops[#ops + 1] = {'DEL', setKey, metaKey} end
    ops[#ops + 1] = {'SADD', setKey, member}
    if plan.initialize then
      ops[#ops + 1] = {'EXPIRE', setKey, ttl, created = {setKey}}
      ops[#ops + 1] = {'HSET', metaKey, 'expiresAt', plan.expires}
      ops[#ops + 1] = {'EXPIRE', metaKey, ttl, created = {setKey, metaKey}}
    end
  end
  return {#plan.members, plan.accepted, plan.added, plan.expires, unpack(plan.members)}
end

local function executeBoundedObservationPlan(ops)
  -- The request overlay deliberately hides this function: DEC-042 judges the final request save, not its held operations.
  if redis.acl_check_cmd then
    for index, op in ipairs(ops) do
      if not redis.acl_check_cmd(unpack(op)) then
        return redis.error_reply('NOPERM bounded observation: the account may not run ' .. op[1] .. ' (plan step ' .. index .. ' of ' .. #ops .. ')')
      end
    end
  end
  for _, op in ipairs(ops) do
    if op.created then
      if not expiryApplied(op.created, unpack(op)) then return redis.error_reply(expiryError) end
    else
      redis.call(unpack(op))
    end
  end
end
LUA;

    /** Plan and preflight this one direct observation before applying its unchanged write sequence. */
    private const BOUNDED_SNAPSHOT = self::BOUNDED_SNAPSHOT_PLAN . "\n" . <<<'LUA'
local plan, reason = planBoundedSnapshot(KEYS[1], KEYS[2], ARGV[1], ARGV[2], tonumber(ARGV[3]), ARGV[4])
if not plan then return redis.error_reply(reason) end
local ops = {}
local snapshot = appendBoundedSnapshot(ops, plan, KEYS[1], KEYS[2], ARGV[1], ARGV[2])
local refused = executeBoundedObservationPlan(ops)
if refused then return refused end
return snapshot
LUA;

    private const DEVICE_CAP_PAIR_STATE = <<<'LUA'
local function readPairState()
  local state = {}
  for i, key in ipairs(KEYS) do
    state[2 * i - 1] = redis.call('DUMP', key) or ''
    state[2 * i] = string.format('%.0f', redis.call('PEXPIRETIME', key))
  end
  return state
end
LUA;

    private const DEVICE_CAP_PAIR_READ = self::BOUNDED_SNAPSHOT_PLAN . "\n" . self::DEVICE_CAP_PAIR_STATE . "\n" . <<<'LUA'
local account, reason = readBoundedSnapshot(KEYS[1], KEYS[2], tonumber(ARGV[1]))
if not account then return redis.error_reply(reason) end
local source, sourceReason = readBoundedSnapshot(KEYS[3], KEYS[4], tonumber(ARGV[2]))
if not source then return redis.error_reply(sourceReason) end
return {readPairState(), {account.expires or '', unpack(account.members)}, {source.expires or '', unpack(source.members)}}
LUA;

    private const BOUNDED_OBSERVATION_READ = self::BOUNDED_SNAPSHOT_PLAN . "\n" . self::DEVICE_CAP_PAIR_STATE . "\n" . <<<'LUA'
local observation, reason = readBoundedSnapshot(KEYS[1], KEYS[2], tonumber(ARGV[1]))
if not observation then return redis.error_reply(reason) end
return {readPairState(), {observation.expires or '', unpack(observation.members)}}
LUA;

    private const WATCH_OBSERVATION_READ = self::BOUNDED_SNAPSHOT_PLAN . "\n" . self::DEVICE_CAP_PAIR_STATE . "\n" . <<<'LUA'
local exists = redis.call('EXISTS', KEYS[1]) == 1
if not exists then
  if redis.call('EXISTS', KEYS[2]) == 1 then return redis.error_reply('malformed watch metadata') end
  return {readPairState(), '', '0'}
end
if redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed watch state') end
local expires = redis.call('HGET', KEYS[2], 'expiresAt')
if not validBackendExpiry(expires) or redis.call('TTL', KEYS[2]) < 0 then return redis.error_reply('malformed watch metadata') end
local value = redis.call('GET', KEYS[1])
if not value or (value ~= '0' and string.match(value, '^[1-9]%d*$') == nil) then
  return redis.error_reply('malformed watch value')
end
return {readPairState(), expires, value}
LUA;

    /** Compare all scopes and validate required TTLs first, then preflight the one actual group plan before any scope writes. */
    private const DEVICE_CAP_COMMIT = self::BOUNDED_SNAPSHOT_PLAN . "\n" . self::DEVICE_CAP_PAIR_STATE . "\n" . <<<'LUA'
local current = readPairState()
local scopes = #KEYS / 2
local argumentsPerScope = 5
local expectedOffset = scopes * argumentsPerScope
for i, value in ipairs(current) do
  if value ~= ARGV[expectedOffset + i] then return {} end
end
for scope = 1, scopes do
  local offset = (scope - 1) * argumentsPerScope
  if ARGV[offset + 3] == '1' and not ttlBackendRepresentable(ARGV[offset + 1]) then
    return redis.error_reply('correlation TTL exceeds Redis backend expiry representability')
  end
end
local ops = {}
for scope = 1, scopes do
  local offset = (scope - 1) * argumentsPerScope
  local ttl = ARGV[offset + 1]
  local reset = ARGV[offset + 3] == '1'
  local setKey, metaKey = KEYS[2 * scope - 1], KEYS[2 * scope]
  if ARGV[offset + 5] == 'watch' then
    local value = ARGV[offset + 2]
    if reset then
      ops[#ops + 1] = {'SET', setKey, value, 'EX', ttl}
      ops[#ops + 1] = {'DEL', metaKey}
      ops[#ops + 1] = {'HSET', metaKey, 'expiresAt', addDecimalStrings(nowStr, ttl)}
      ops[#ops + 1] = {'EXPIRE', metaKey, ttl}
    else
      ops[#ops + 1] = {'SET', setKey, value, 'KEEPTTL'}
    end
  else
    appendBoundedSnapshot(ops, {
      members = {}, expires = addDecimalStrings(nowStr, ttl), accepted = 1,
      added = tonumber(ARGV[offset + 4]), initialize = reset, replaceExpired = reset
    }, setKey, metaKey, ttl, ARGV[offset + 2])
  end
end
local refused = executeBoundedObservationPlan(ops)
if refused then return refused end
return {1}
LUA;

    /**
     * Rotated distinct publication validates state, native reply expiry and the unchanged absolute bridge-expiry plan
     * before executing any Current/Bridge mutation. Active aliased Previous remains read-only; known/full semantics and
     * the successful operation order are retained. No-Previous replies derive from pre-members plus the admitted member,
     * so required SMEMBERS happens before mutation and an empty pre-state needs no SMEMBERS permission.
     */
    private const ROTATED_SNAPSHOT = self::CORRELATION_MUTATION_PLAN . "\n" . <<<'LUA'
local function validBackendExpiry(value)
  if type(value) ~= 'string' or value == '0' then return value == '0' end
  if string.match(value, '^[1-9]%d*$') == nil then return false end
  if #value > 16 then return false end
  if #value == 16 and value > '9223372036854775' then return false end
  return true
end
-- The bridge lifetime is derived in milliseconds: ARGV[6] is the caller's
-- time in milliseconds, consistent with the seconds the prelude read.
if ARGV[6] == nil or string.match(ARGV[6], '^%d+$') == nil or (#ARGV[6] > 1 and string.sub(ARGV[6], 1, 1) == '0') or #ARGV[6] > 19 or compareDecimalStrings(ARGV[6], nowMsStr) < 0 or compareDecimalStrings(subtractDecimalStrings(ARGV[6], nowMsStr), '999') > 0 then return redis.error_reply('caller time is not representable') end
nowMsStr = ARGV[6]
if not ttlBackendRepresentable(ARGV[2]) then return redis.error_reply('correlation TTL exceeds Redis backend expiry representability') end
-- #236: ARGV[7] is the caller PHP's `PHP_INT_MAX`. The `expiresAt` this call answers must not exceed it; checked below, before the
-- first write AND before any logically expired Current or bridge is deleted (deletions are deferred until every rejection has passed).
local nativeMax = ARGV[7]
local function snapshotExpiryRepresentable(expires) return compareDecimalStrings(expires, nativeMax) <= 0 end
local alias = KEYS[1] == KEYS[5]
local prevExists = redis.call('EXISTS', KEYS[5])
local prevMetaExists = redis.call('EXISTS', KEYS[6])
local prevExpiry = false
if prevExists == 0 and prevMetaExists == 1 then return redis.error_reply('malformed previous bounded metadata') end
if prevExists == 1 then
  if redis.call('TTL', KEYS[5]) < 0 or redis.call('TTL', KEYS[6]) < 0 then return redis.error_reply('malformed previous bounded state') end
  if redis.call('SCARD', KEYS[5]) == 0 then return redis.error_reply('malformed previous bounded state') end
  local rawPrevExpiry = redis.call('HGET', KEYS[6], 'expiresAt')
  if not validBackendExpiry(rawPrevExpiry) then return redis.error_reply('malformed previous bounded state') end
  prevExpiry = rawPrevExpiry
  if redis.call('SCARD', KEYS[5]) > tonumber(ARGV[5]) then return redis.error_reply('malformed previous bounded state') end
  if compareDecimalStrings(prevExpiry, nowStr) <= 0 then prevExists = 0 end
end
if prevExists == 0 then
  local exists = redis.call('EXISTS', KEYS[1])
  local metaExists = redis.call('EXISTS', KEYS[2])
  if exists == 1 and redis.call('TTL', KEYS[1]) < 0 then return redis.error_reply('malformed bounded state') end
  if exists == 0 and metaExists == 1 then return redis.error_reply('malformed current bounded metadata') end
  local currentExpiry = nil
  local staleCurrent = false
  if exists == 1 then
    local rawCurrentExpiry = redis.call('HGET', KEYS[2], 'expiresAt')
    if not validBackendExpiry(rawCurrentExpiry) then return redis.error_reply('malformed current bounded state') end
    currentExpiry = rawCurrentExpiry
    if redis.call('TTL', KEYS[2]) < 0 then return redis.error_reply('malformed current bounded state') end
    -- LT-P2-03: a logically expired current window is expired, not malformed. #236: it is only decided here; the stale pair is
    -- deleted below, after the range rejection, together with the fresh write.
    if compareDecimalStrings(currentExpiry, nowStr) <= 0 then staleCurrent = true; exists = 0; currentExpiry = nil end
  end
  local count = exists == 1 and redis.call('SCARD', KEYS[1]) or 0
  if count > tonumber(ARGV[5]) then return redis.error_reply('malformed bounded state') end
  local newExpiry = addDecimalStrings(nowStr, ARGV[2])
  local isKnown = exists == 1 and redis.call('SISMEMBER', KEYS[1], ARGV[3]) == 1
  -- The expiry this call answers: the retained Current's, or the fresh epoch's when Current is absent.
  if not snapshotExpiryRepresentable(exists == 1 and currentExpiry or newExpiry) then return redis.error_reply('snapshot expiry exceeds the caller native integer range') end
  local members = exists == 1 and redis.call('SMEMBERS', KEYS[1]) or {}
  if isKnown then
    table.sort(members)
    return {#members, 1, 0, currentExpiry, 0, unpack(members)}
  end
  if count >= tonumber(ARGV[5]) then
    table.sort(members)
    return {count, 0, 0, currentExpiry, 0, unpack(members)}
  end
  if exists == 0 then
    if staleCurrent then planCorrelation('DEL', KEYS[1], KEYS[2]) end
    planCorrelation('SADD', KEYS[1], ARGV[3])
    planCorrelationExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], ARGV[2])
    planCorrelation('HSET', KEYS[2], 'expiresAt', newExpiry)
    planCorrelationExpiry({KEYS[1], KEYS[2]}, 'EXPIRE', KEYS[2], ARGV[2])
  else planCorrelation('SADD', KEYS[1], ARGV[3]) end
  local refused = executeCorrelationPlan()
  if refused then return refused end
  members[#members + 1] = ARGV[3]; table.sort(members)
  return {#members, 1, 1, exists == 0 and newExpiry or currentExpiry, 0, unpack(members)}
end
local previous = redis.call('SMEMBERS', KEYS[5]); table.sort(previous)
-- #185 F-185-23 (LT-185-23 (b)): Current and Previous may be one key (a fingerprint-secret rotation without a key-secret
-- rotation). That case takes the general path: the live set is Previous and stays read-only; a new member is written to
-- the bridge only, the count is Previous plus bridge, and a member present in either form (ARGV[3] or ARGV[4]) in either
-- set is known (under the alias both forms carry the current key secret, so the previous form can be in the bridge).
local currentExists = redis.call('EXISTS', KEYS[1])
local bridgeExists = redis.call('EXISTS', KEYS[3])
local currentCard = currentExists == 1 and redis.call('SCARD', KEYS[1]) or 0
if (currentExists == 1 and redis.call('TTL', KEYS[1]) < 0) or (bridgeExists == 1 and redis.call('TTL', KEYS[3]) < 0) then return redis.error_reply('malformed rotated bounded state') end
if (currentExists == 1 and currentCard == 0) or (bridgeExists == 1 and redis.call('SCARD', KEYS[3]) == 0) then return redis.error_reply('malformed rotated bounded state') end
local currentMetaExists = redis.call('EXISTS', KEYS[2])
local bridgeMetaExists = redis.call('EXISTS', KEYS[4])
if currentExists == 0 and currentMetaExists == 1 then return redis.error_reply('malformed current bounded metadata') end
if bridgeExists == 0 and bridgeMetaExists == 1 then return redis.error_reply('malformed bridge metadata') end
local currentExpiry = nil
if currentExists == 1 then
  local rawCurrentExpiry = redis.call('HGET', KEYS[2], 'expiresAt')
  if not validBackendExpiry(rawCurrentExpiry) then return redis.error_reply('malformed current bounded state') end
  currentExpiry = rawCurrentExpiry
  if redis.call('TTL', KEYS[2]) < 0 then return redis.error_reply('malformed current bounded state') end
end
local bridgeExpiry = nil
if bridgeExists == 1 then
  local rawBridgeExpiry = redis.call('HGET', KEYS[4], 'expiresAt')
  if not validBackendExpiry(rawBridgeExpiry) then return redis.error_reply('malformed bridge state') end
  bridgeExpiry = rawBridgeExpiry
  if redis.call('TTL', KEYS[4]) < 0 or compareDecimalStrings(bridgeExpiry, prevExpiry) > 0 then return redis.error_reply('malformed bridge state') end
end
-- #236: Previous is live here and its `expiresAt` is what this call answers, whatever it writes: it must be representable by the caller's
-- `int` before anything is written or deleted. (Current's and the bridge's metadata are not answered; they are not restricted.)
if not snapshotExpiryRepresentable(prevExpiry) then return redis.error_reply('snapshot expiry exceeds the caller native integer range') end
-- LT-P2-03: a logically expired current window or bridge is expired, not
-- malformed. Both are writable state; the previous generation stays read-only. #236: it is only decided here. The stale pairs are
-- deleted by planCurrent / ensureBridge, after every rejection below has passed, so a rejected call deletes nothing.
local staleCurrent, staleBridge = false, false
if currentExists == 1 and compareDecimalStrings(currentExpiry, nowStr) <= 0 then staleCurrent = true; currentExists = 0; currentExpiry = nil; currentCard = 0 end
if not alias and currentCard > tonumber(ARGV[5]) then return redis.error_reply('malformed current bounded state') end
if bridgeExists == 1 and compareDecimalStrings(bridgeExpiry, nowStr) <= 0 then staleBridge = true; bridgeExists = 0; bridgeExpiry = nil end
local bridge = bridgeExists == 1 and redis.call('SMEMBERS', KEYS[3]) or {}
table.sort(bridge)
local members = {}
for _, member in ipairs(previous) do members[#members + 1] = member end
for _, member in ipairs(bridge) do members[#members + 1] = member end
for _, member in ipairs(previous) do for _, other in ipairs(bridge) do if member == other then return redis.error_reply('bridge overlaps previous state') end end end
if #members > tonumber(ARGV[5]) then return redis.error_reply('rotated bounded state exceeds capacity') end
local bridgeKnown = bridgeExists == 1 and (redis.call('SISMEMBER', KEYS[3], ARGV[3]) == 1 or redis.call('SISMEMBER', KEYS[3], ARGV[4]) == 1)
local previousKnown = false
for _, member in ipairs(previous) do if member == ARGV[4] or member == ARGV[3] then previousKnown = true end end
local known = bridgeKnown or previousKnown
local added = false
local created = {}
local function planCurrent()
  -- Under the alias Current is the Previous set itself: read-only, never written (LT-185-23 (b)).
  if alias then return true end
  if currentExists == 0 then
    if staleCurrent then planCorrelation('DEL', KEYS[1], KEYS[2]); staleCurrent = false end
    planCorrelation('SADD', KEYS[1], ARGV[3]); created[#created + 1] = KEYS[1]
    planCorrelationExpiry(created, 'EXPIRE', KEYS[1], ARGV[2])
    planCorrelation('HSET', KEYS[2], 'expiresAt', addDecimalStrings(nowStr, ARGV[2])); created[#created + 1] = KEYS[2]
    planCorrelationExpiry(created, 'EXPIRE', KEYS[2], ARGV[2])
    currentExists = 1
    currentCard = 1
  elseif currentCard < tonumber(ARGV[5]) then
    planCorrelation('SADD', KEYS[1], ARGV[3])
  end
  return true
end
-- The bridge's physical expiry is one absolute time: the earliest of Previous's expiry, Previous-metadata's expiry, the
-- authoritative Previous expiry and the requested lifetime, applied to the bridge's data and metadata keys with PEXPIREAT,
-- so neither can end after any key of Previous: a relative lifetime applied at another clock reading ended the bridge 1 ms
-- late on Redis 7.0.15. No relative expiry is ever applied to a bridge key. PEXPIRETIME and PTTL reach Lua as doubles,
-- exact only up to 2^53 - 1. A PEXPIRETIME above that is rounded to the nearest representable value, so the true expiry
-- is at most 1 ms below it below 2^54: its LOWER bound is the double minus 1, and bounding the bridge by a lower bound
-- can only end it earlier, never after Previous. Above 2^54 no bound is derived. The script clock is a lower bound of
-- `PEXPIRETIME - PTTL` taken from a key whose PTTL is exact; the remaining and requested candidates are added to it as
-- decimal strings, never `tonumber()` of a huge value. When every PTTL is above 2^53 - 1 no exact clock exists; Previous
-- then ends at least 2^53 ms after the clock, and the clock is read from TIME and checked against the rounded
-- `PEXPIRETIME - PTTL` (their error is at most 1024 ms for any expiry Redis accepts): a TIME more than 5 s away from it is
-- not trusted and the rotation is refused. The bridge's lifetime must then stay 10 s below 2^53 ms, which covers the check's
-- tolerance, so no clock reading can carry the bridge past Previous. A bridge that cannot be bounded (no exact lifetime,
-- one too close to 2^53, or an untrusted clock) fails the rotation before any Current or Bridge mutation.
local exactMsMax = '9007199254740991'
local exactMsMargin = 9007199254730991
local twoPow54 = '18014398509481984'
local function exactCandidate(decimal)
  if compareDecimalStrings(decimal, exactMsMax) <= 0 then return tonumber(decimal) end
  return nil
end
local function expiryLowerBound(at)
  if at <= 9007199254740991 then return string.format('%.0f', at), false end
  local text = string.format('%.0f', at)
  if compareDecimalStrings(text, twoPow54) < 0 then return subtractDecimalStrings(text, '1'), true end
  return nil, false
end
local function planBridgeExpiry()
  local previousPttl = redis.call('PTTL', KEYS[5])
  local previousMetaPttl = redis.call('PTTL', KEYS[6])
  if previousPttl <= 0 or previousMetaPttl <= 0 then return nil, 'malformed previous bounded state' end
  local previousAt = redis.call('PEXPIRETIME', KEYS[5])
  local previousMetaAt = redis.call('PEXPIRETIME', KEYS[6])
  if previousAt <= 0 or previousMetaAt <= 0 then return nil, 'malformed previous bounded state' end
  local previousBound, previousRounded = expiryLowerBound(previousAt)
  local metaBound, metaRounded = expiryLowerBound(previousMetaAt)
  local clock, clockRounded = nil, false
  local function offer(bound, rounded, pttl)
    if bound == nil or pttl > 9007199254740991 then return end
    local candidate = subtractDecimalStrings(bound, string.format('%.0f', pttl))
    if clock == nil or compareDecimalStrings(candidate, clock) > 0 then clock = candidate; clockRounded = rounded end
  end
  offer(previousBound, previousRounded, previousPttl)
  offer(metaBound, metaRounded, previousMetaPttl)
  local remaining = exactCandidate(subtractDecimalStrings(prevExpiry .. '000', nowMsStr))
  local requested = exactCandidate(ARGV[2] .. '000')
  if clock == nil then
    local lifetimes = {}
    if remaining ~= nil then lifetimes[#lifetimes + 1] = remaining end
    if requested ~= nil then lifetimes[#lifetimes + 1] = requested end
    if #lifetimes == 0 then return nil, 'rotated bridge lifetime exceeds Redis Lua exact integer range' end
    local lifetime = lifetimes[1]
    for _, candidate in ipairs(lifetimes) do if candidate < lifetime then lifetime = candidate end end
    if lifetime <= 0 then return nil, 'malformed previous bounded state' end
    if lifetime > exactMsMargin then return nil, 'rotated bridge lifetime exceeds Redis Lua exact integer range' end
    local reading = redis.call('TIME')
    local readingMs = tonumber(reading[1]) * 1000 + math.floor(tonumber(reading[2]) / 1000)
    if math.abs(readingMs - (previousAt - previousPttl)) > 5000 then return nil, 'rotated bridge lifetime exceeds Redis Lua exact integer range' end
    return {at = addDecimalStrings(string.format('%.0f', readingMs), string.format('%.0f', lifetime))}
  end
  local candidates = {}
  if previousBound ~= nil then candidates[#candidates + 1] = previousBound end
  if metaBound ~= nil then candidates[#candidates + 1] = metaBound end
  if remaining ~= nil then candidates[#candidates + 1] = addDecimalStrings(clock, string.format('%.0f', remaining)) end
  if requested ~= nil then candidates[#candidates + 1] = addDecimalStrings(clock, string.format('%.0f', requested)) end
  local bridgeAt = candidates[1]
  for _, candidate in ipairs(candidates) do if compareDecimalStrings(candidate, bridgeAt) < 0 then bridgeAt = candidate end end
  -- A clock taken from a rounded expiry is at most 1 ms below the true clock: require that margin before the bridge ends.
  local earliest = clockRounded and addDecimalStrings(clock, '1') or clock
  if compareDecimalStrings(bridgeAt, earliest) <= 0 then return nil, 'malformed previous bounded state' end
  return {at = bridgeAt}
end
-- Keep the bridge's original absolute-expiry judge as the execution authority.
-- Each executor reads keys/deadline/created snapshot from the actual checked operation.
local function expireBridgeKey(created, key, plan)
  return expiryApplied(created, 'PEXPIREAT', key, plan.at)
end
local function ensureBridge(plan)
  if bridgeExists == 0 then
    bridgeExpiry = prevExpiry
    if staleBridge then planCorrelation('DEL', KEYS[3], KEYS[4]); staleBridge = false end
    planCorrelation('SADD', KEYS[3], ARGV[3]); created[#created + 1] = KEYS[3]
    local dataExpiry = planCorrelationExpiry(created, 'PEXPIREAT', KEYS[3], plan.at)
    dataExpiry.apply = function(op) return expireBridgeKey(op.created, op[2], {at = op[3]}) end
    planCorrelation('HSET', KEYS[4], 'expiresAt', bridgeExpiry); created[#created + 1] = KEYS[4]
    local metaExpiry = planCorrelationExpiry(created, 'PEXPIREAT', KEYS[4], plan.at)
    metaExpiry.apply = function(op) return expireBridgeKey(op.created, op[2], {at = op[3]}) end
    bridgeExists = 1
  else
    planCorrelation('SADD', KEYS[3], ARGV[3])
  end
end
if known then
  planCurrent()
elseif #members < tonumber(ARGV[5]) then
  local bridgePlan = nil
  if bridgeExists == 0 then
    local planError
    bridgePlan, planError = planBridgeExpiry()
    if bridgePlan == nil then return redis.error_reply(planError) end
  end
  planCurrent(); ensureBridge(bridgePlan)
  added = true
  members[#members + 1] = ARGV[3]
end
local refused = executeCorrelationPlan()
if refused then return refused end
return {#members, known or added and 1 or 0, added and 1 or 0, prevExpiry, 1, unpack(members)}
LUA;

    private const LEASE = self::LUA_TIME_PRELUDE . "\n" . self::DIRECT_STATE_MUTATION_PLAN . "\n" . <<<'LUA'
local function validBackendExpiry(value)
  return type(value) == 'string' and string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')
end
local current = redis.call('GET', KEYS[1])
if current then
  local ttl = redis.call('TTL', KEYS[1])
  if ttl < 0 or not validBackendExpiry(current) then return redis.error_reply('malformed probe lease') end
  if compareDecimalStrings(current, ARGV[1]) > 0 then return 0 end
end
if not ttlBackendRepresentable(ARGV[2]) then return redis.error_reply('probe lease duration exceeds Redis backend expiry representability') end
if current then
  planDirectExpiry({}, 'EXPIRE', KEYS[1], ARGV[2])
  planDirect('SET', KEYS[1], addDecimalStrings(ARGV[1], ARGV[2]), 'KEEPTTL')
else
  planDirect('SET', KEYS[1], addDecimalStrings(ARGV[1], ARGV[2]))
  planDirectExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], ARGV[2])
end
local refused = executeDirectPlan()
if refused then return refused end
return 1
LUA;

    /**
     * Direct cycle and lifecycle publication validate and read their required state before planning the exact ordered writes.
     * Redis 7+ preflights that same list with acl_check_cmd before the first write; native NOPERM identifies only command and
     * plan position, without retry/fallback or partial publication. Current-only writes, Previous history, fixed pauses,
     * stable lifecycle identity and relative expiry authority are unchanged. The exact decimal exclusive cycle cutoff preserves
     * every validated retained cycle through pruning. Planning accounts for pause deletion/recreation
     * before extending TTLs; an unneeded expiry is omitted. The request overlay leaves ACL judgment to DEC-042's final save.
     * Existing EXPIRE pcall/created-key cleanup remains bounded as in DEC-043; other Redis errors are not rolled back.
     */
    private const HARD_BLOCK = self::LUA_EXPIRY_JUDGE . "\n" . <<<'LUA'
local lifecycleGeneration = ARGV[10] or ''
local lifecycleId = ARGV[11] or ''
-- #242: ARGV[12] is the caller's native integer maximum. The integers this script returns become native-int DTO fields, so they are
-- judged against it as exact decimals before the first write (Phase C).
local nativeMax = ARGV[12]
local function fitsNative(decimal)
  if #decimal ~= #nativeMax then return #decimal < #nativeMax end
  return decimal <= nativeMax
end
local function validPositiveInteger(value)
  return type(value) == 'string' and string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')
end
local function validPhpInteger(value)
  if type(value) ~= 'string' or string.match(value, '^%-?%d+$') == nil then return false end
  local negative = string.sub(value, 1, 1) == '-'
  local digits = negative and string.sub(value, 2) or value
  if digits == '' or (string.len(digits) > 1 and string.sub(digits, 1, 1) == '0') or (negative and digits == '0') then return false end
  local maximum = negative and '9223372036854775808' or '9223372036854775807'
  return string.len(digits) < 19 or (string.len(digits) == 19 and digits <= maximum)
end
local exactIntegerMax = 9007199254740991
-- DEC-017: persisted semantic timestamps (cycle members/scores, pause
-- start/finish/scores, hard-block `expiresAt`) are canonical non-negative
-- decimals, exact within Lua's integer range where ZSET arithmetic needs it.
local function validExactNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 16 and (string.len(value) < 16 or value <= '9007199254740991')))
end
local function validExactPositiveInteger(value)
  return type(value) == 'string' and string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 16 and (string.len(value) < 16 or value <= '9007199254740991')
end
-- DEC-017: hard-block `expiresAt` is a Hash decimal string, not a ZSET score.
-- It is canonical, non-negative, within the backend expiry range BLOCK_SET can
-- create, and is only ever compared as a decimal string, never via tonumber().
local function validHardBlockExpiry(value)
  if type(value) ~= 'string' or value == '0' then return value == '0' end
  return string.match(value, '^[1-9]%d*$') ~= nil and (#value < 16 or (#value == 16 and value <= '9223372036854775'))
end
local function validNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 19 and (string.len(value) < 19 or value <= '9223372036854775807')))
end
local function compareDecimalStrings(a, b)
  if #a ~= #b then return (#a < #b) and -1 or 1 end
  if a == b then return 0 end
  return (a < b) and -1 or 1
end
if not validExactPositiveInteger(ARGV[2]) then return redis.error_reply('hard-block expiry is not representable') end
if not validExactPositiveInteger(ARGV[6]) then return redis.error_reply('cycle boundary is not representable') end
if not validExactPositiveInteger(ARGV[8]) then return redis.error_reply('pause boundary is not representable') end
if not validExactPositiveInteger(ARGV[9]) then return redis.error_reply('pause retention boundary is not representable') end
local durationSeconds = tonumber(ARGV[2])
local cycleWindow = tonumber(ARGV[6])
local pauseSeconds = tonumber(ARGV[8])
local retention = tonumber(ARGV[9])
-- #153 phase 2: both the cycle path and the lifecycle path take the caller's
-- semantic time from ARGV[5] (DEC-016 rule 1); no Redis TIME.
if not validExactNonNegativeInteger(ARGV[5]) then return redis.error_reply('hard-block caller time is not representable') end
local now = tonumber(ARGV[5])
if now > exactIntegerMax - durationSeconds then return redis.error_reply('hard-block expiry is not representable') end
if now < -exactIntegerMax + cycleWindow then return redis.error_reply('cycle boundary is not representable') end
if now < -exactIntegerMax + retention then return redis.error_reply('pause retention boundary is not representable') end
if now > exactIntegerMax - pauseSeconds then return redis.error_reply('pause boundary is not representable') end
if lifecycleGeneration ~= '' then
  local scoreKey = KEYS[7]
  local scorePttl = redis.call('PTTL', scoreKey)
  if scoreKey == '' then return redis.error_reply('lifecycle publication requires current generated score') end
  if scorePttl == -2 then
    if KEYS[8] ~= '' then
      local previousScorePttl = redis.call('PTTL', KEYS[8])
      if previousScorePttl == -1 then return redis.error_reply('malformed lifecycle previous score state') end
      if previousScorePttl > 0 then
        local previousValue = redis.call('HGET', KEYS[8], 'value')
        local previousUpdated = redis.call('HGET', KEYS[8], 'updatedAt')
        if not previousValue or not previousUpdated then return redis.error_reply('malformed lifecycle previous score state') end
        if not validPhpInteger(previousValue) or not validNonNegativeInteger(previousUpdated) then return redis.error_reply('malformed lifecycle previous score state') end
        local previousGeneration = redis.call('HGET', KEYS[8], 'generation')
        local previousExpiry = redis.call('HGET', KEYS[8], 'expiresAt')
        if previousGeneration then
          if not validPositiveInteger(previousGeneration) then return redis.error_reply('malformed lifecycle previous score generation') end
          if not previousExpiry then return redis.error_reply('malformed lifecycle previous score expiry') end
        end
        if previousExpiry then
          if not validNonNegativeInteger(previousExpiry) or previousExpiry == '0' or compareDecimalStrings(previousExpiry, previousUpdated) < 0 then return redis.error_reply('malformed lifecycle previous score expiry') end
        end
        local previousEvidenceCount = redis.call('HEXISTS', KEYS[8], 'reentryId') + redis.call('HEXISTS', KEYS[8], 'reentryValidUntil') + redis.call('HEXISTS', KEYS[8], 'reentryGeneration')
        if previousEvidenceCount ~= 0 and previousEvidenceCount ~= 3 then return redis.error_reply('malformed lifecycle previous evidence') end
        if previousEvidenceCount == 3 then
          if not previousGeneration then return redis.error_reply('legacy previous score cannot carry lifecycle evidence') end
          local previousEvidenceId = redis.call('HGET', KEYS[8], 'reentryId')
          local previousEvidenceUntil = redis.call('HGET', KEYS[8], 'reentryValidUntil')
          local previousEvidenceGeneration = redis.call('HGET', KEYS[8], 'reentryGeneration')
          if not previousEvidenceId or string.len(previousEvidenceId) ~= 32 or string.match(previousEvidenceId, '^[a-f0-9]+$') == nil then return redis.error_reply('malformed lifecycle previous evidence id') end
          if not validNonNegativeInteger(previousEvidenceUntil) or previousEvidenceUntil == '0' or not validPositiveInteger(previousEvidenceGeneration) then return redis.error_reply('malformed lifecycle previous evidence') end
        end
      end
    end
    -- Current is absent; a structurally valid Previous is historical/read-only,
    -- not a publishable source, so this is an ordinary conflict, not a failure.
    return {0}
  end
  if scorePttl == -1 then return redis.error_reply('malformed lifecycle score physical expiry') end
  local generation = redis.call('HGET', scoreKey, 'generation'); local value = redis.call('HGET', scoreKey, 'value'); local updated = redis.call('HGET', scoreKey, 'updatedAt'); local scoreExpiry = redis.call('HGET', scoreKey, 'expiresAt')
  if not generation or not value or not updated or not scoreExpiry then return redis.error_reply('malformed lifecycle score state') end
  if not validPositiveInteger(generation) then return redis.error_reply('malformed lifecycle score generation') end
  if not validPhpInteger(value) or not validNonNegativeInteger(updated) or not validNonNegativeInteger(scoreExpiry) or scoreExpiry == '0' or compareDecimalStrings(scoreExpiry, updated) < 0 then return redis.error_reply('malformed lifecycle score state') end
  -- #185 F-185-10: structural validation (the evidence included) runs before any optimistic comparison
  -- (PunishmentLifecycleStoreInterface): malformed evidence fails whatever the expected generation or the expiry.
  local evidenceCount = redis.call('HEXISTS', scoreKey, 'reentryId') + redis.call('HEXISTS', scoreKey, 'reentryValidUntil') + redis.call('HEXISTS', scoreKey, 'reentryGeneration')
  if evidenceCount ~= 0 and evidenceCount ~= 3 then return redis.error_reply('malformed lifecycle evidence') end
  if evidenceCount == 3 then
    local evidenceId = redis.call('HGET', scoreKey, 'reentryId'); local evidenceUntil = redis.call('HGET', scoreKey, 'reentryValidUntil'); local evidenceGeneration = redis.call('HGET', scoreKey, 'reentryGeneration')
    if not evidenceId or string.len(evidenceId) ~= 32 or string.match(evidenceId, '^[a-f0-9]+$') == nil then return redis.error_reply('malformed lifecycle id') end
    if not validNonNegativeInteger(evidenceUntil) or evidenceUntil == '0' or not validPositiveInteger(evidenceGeneration) then return redis.error_reply('malformed lifecycle evidence') end
  end
  if generation ~= lifecycleGeneration then return {0} end
  -- LT-P2-02: the logical deadline alone decides; PTTL only says the score is alive.
  if compareDecimalStrings(scoreExpiry, ARGV[5]) <= 0 then return {0} end
  if lifecycleId == '' or string.len(lifecycleId) ~= 32 then return redis.error_reply('malformed lifecycle id') end
end
-- Phase A: validate every existing structure and compute merged state without writes.
local cycleCutoff = now - cycleWindow
local cyclesByMember = {}; local cycleMembers = {}
local currentCycleTtl = -1
local function readCycles(key)
  if key == '' or redis.call('EXISTS', key) == 0 then return true end
  local ttl = redis.call('TTL', key)
  if ttl < 0 then return false end
  if key == KEYS[1] then currentCycleTtl = ttl end
  if redis.call('ZCARD', key) == 0 then return false end
  for _, member in ipairs(redis.call('ZRANGE', key, 0, -1)) do
    if not validExactNonNegativeInteger(member) then return false end
    local rawScore = redis.call('ZSCORE', key, member)
    if not validExactNonNegativeInteger(rawScore) then return false end
    local score = tonumber(rawScore); local timestamp = tonumber(member)
    if score ~= timestamp then return false end
    if timestamp >= cycleCutoff and cyclesByMember[member] == nil then
      cyclesByMember[member] = timestamp; cycleMembers[#cycleMembers + 1] = member
    end
  end
  return true
end
if not readCycles(KEYS[1]) or not readCycles(KEYS[2]) then return redis.error_reply('malformed cycle history') end
local active = false
local currentLiveLevel = nil; local currentLiveExpires = nil
for _, blockKey in ipairs({KEYS[3], KEYS[4]}) do
  if blockKey ~= '' and redis.call('EXISTS', blockKey) == 1 then
    local blockPttl = redis.call('PTTL', blockKey)
    if blockPttl == -1 then return redis.error_reply('malformed hard-block state') end
    if blockPttl > 0 then
      local rawExpires = redis.call('HGET', blockKey, 'expiresAt'); local rawLevel = redis.call('HGET', blockKey, 'level')
      -- #185 F-185-19: a block level is canonical decimal text, one digit 1..6 (L1-L6), checked before tonumber().
      if not validHardBlockExpiry(rawExpires) or not rawLevel or string.match(rawLevel, '^[1-6]$') == nil then return redis.error_reply('malformed hard-block state') end
      local level = tonumber(rawLevel)
      if compareDecimalStrings(rawExpires, string.format('%.0f', now)) > 0 then
        if level >= 2 then active = true end
        if blockKey == KEYS[3] then currentLiveLevel = level; currentLiveExpires = rawExpires end
      end
    end
  end
end
local newCycle = not active
-- #185 F-185-20: a cycle member is the caller time as the canonical decimal text it arrived as (ARGV[5]); Lua's
-- tostring() formats with %.14g, so a time of 1e14 or more became "1e+14" and the next call read it as malformed.
if newCycle and cyclesByMember[ARGV[5]] == nil then cyclesByMember[ARGV[5]] = now; cycleMembers[#cycleMembers + 1] = ARGV[5] end
local cycleCount = #cycleMembers; local latestCycle = 0
for _, member in ipairs(cycleMembers) do latestCycle = math.max(latestCycle, cyclesByMember[member]) end
if cycleCount > 0 and latestCycle > exactIntegerMax - cycleWindow then return redis.error_reply('cycle boundary is not representable') end

local pausesByMember = {}; local pauseMembers = {}
local currentPauseTtl = -1; local currentPauseMembers = {}
local function readPauses(key)
  if key == '' or redis.call('EXISTS', key) == 0 then return true end
  local ttl = redis.call('TTL', key)
  if ttl < 0 then return false end
  if key == KEYS[5] then currentPauseTtl = ttl end
  for _, member in ipairs(redis.call('ZRANGE', key, 0, -1)) do
    if key == KEYS[5] then currentPauseMembers[#currentPauseMembers + 1] = member end
    local sep = string.find(member, ':')
    if not sep then return false end
    local startStr = string.sub(member, 1, sep - 1); local finishStr = string.sub(member, sep + 1)
    if not validExactNonNegativeInteger(startStr) or not validExactNonNegativeInteger(finishStr) then return false end
    local rawScore = redis.call('ZSCORE', key, member)
    if not validExactNonNegativeInteger(rawScore) then return false end
    local start = tonumber(startStr); local finish = tonumber(finishStr); local score = tonumber(rawScore)
    if finish < start or score ~= start then return false end
    if finish > now - retention and pausesByMember[member] == nil then pausesByMember[member] = {start, finish}; pauseMembers[#pauseMembers + 1] = member end
  end
  return true
end
if not readPauses(KEYS[5]) or not readPauses(KEYS[6]) then return redis.error_reply('malformed pause history') end
local pauseUntil = 0; local latestPauseUntil = 0
for _, member in ipairs(pauseMembers) do
  local finish = pausesByMember[member][2]; latestPauseUntil = math.max(latestPauseUntil, finish)
  if finish > now then pauseUntil = math.max(pauseUntil, finish) end
end
local activated = false
if newCycle and cycleCount >= tonumber(ARGV[7]) and pauseUntil == 0 then
  -- #185 F-185-20: the pause member is "start:finish" in canonical decimal text; %.0f is exact for the range checked above.
  pauseUntil = now + pauseSeconds; local member = ARGV[5] .. ':' .. string.format('%.0f', pauseUntil)
  pausesByMember[member] = {now, pauseUntil}; pauseMembers[#pauseMembers + 1] = member; latestPauseUntil = math.max(latestPauseUntil, pauseUntil); activated = true
end
if #pauseMembers > 0 and latestPauseUntil > exactIntegerMax - retention then return redis.error_reply('pause retention boundary is not representable') end
if not fitsNative(string.format('%.0f', pauseUntil)) then return redis.error_reply('hard-block result exceeds the caller native integer range') end
local expires = now + durationSeconds
local expiresStr = string.format('%.0f', expires)
-- #185 F-185-16: keep a stronger/longer live Current block, including its TTL.
local keepCurrentBlock = currentLiveLevel ~= nil and (currentLiveLevel > tonumber(ARGV[1])
  or (currentLiveLevel == tonumber(ARGV[1]) and compareDecimalStrings(currentLiveExpires, expiresStr) >= 0))
local actualBlockLevel = keepCurrentBlock and currentLiveLevel or tonumber(ARGV[1])
local actualBlockExpires = keepCurrentBlock and currentLiveExpires or expiresStr
if lifecycleGeneration ~= '' then
  if not fitsNative(actualBlockExpires) or not fitsNative(redis.call('HGET', KEYS[7], 'expiresAt')) then return redis.error_reply('hard-block result exceeds the caller native integer range') end
end

-- Phase B: derive the actual ordered operations from the validated pre-state.
-- No Redis read is replayed after execution begins. Script time is frozen, and
-- the distinct Current/Previous families cannot alias after public normalization.
local ops = {}
local function plan(command, ...) ops[#ops + 1] = {command, ...} end
local function planExpiry(created, key, seconds)
  plan('EXPIRE', key, seconds)
  ops[#ops].created = created
end
if not keepCurrentBlock then
  if redis.call('EXISTS', KEYS[3]) == 1 then
    planExpiry({}, KEYS[3], ARGV[2])
    plan('HSET', KEYS[3], 'level', ARGV[1], 'expiresAt', expiresStr)
  else
    plan('HSET', KEYS[3], 'level', ARGV[1], 'expiresAt', expiresStr)
    planExpiry({KEYS[3]}, KEYS[3], ARGV[2])
  end
end
-- Cycle insertion precedes pruning. Serialize the same exact cutoff used by
-- readCycles as a complete decimal: implicit %.14g conversion can otherwise
-- prune a retained member, or even the newly inserted cycle. The exclusive
-- bound keeps the cutoff member, so a nonempty retained Current keeps its TTL.
for _, member in ipairs(cycleMembers) do plan('ZADD', KEYS[1], cyclesByMember[member], member) end
plan('ZREMRANGEBYSCORE', KEYS[1], '-inf', '(' .. string.format('%.0f', cycleCutoff))
-- Pause pruning precedes insertion. Removing every Current member deletes
-- the key; re-adding even the same logical history creates it without a TTL.
local retainedCurrentPause = 0
for _, member in ipairs(currentPauseMembers) do
  if pausesByMember[member] == nil then plan('ZREM', KEYS[5], member)
  else retainedCurrentPause = retainedCurrentPause + 1 end
end
for _, member in ipairs(pauseMembers) do plan('ZADD', KEYS[5], pausesByMember[member][1], member) end
if #pauseMembers > 0 then
  local ttl = retainedCurrentPause > 0 and currentPauseTtl or -1
  local needed = math.max(1, latestPauseUntil + retention - now)
  if ttl < needed then planExpiry({}, KEYS[5], needed) end
end
if cycleCount > 0 then
  local needed = math.max(1, latestCycle + cycleWindow - now)
  if currentCycleTtl < needed then planExpiry({}, KEYS[1], needed) end
end
local actualId = nil; local scoreExpiry = nil
if lifecycleGeneration ~= '' then
  local scoreKey = KEYS[7]
  local storedId = redis.call('HGET', scoreKey, 'reentryId')
  local storedUntil = redis.call('HGET', scoreKey, 'reentryValidUntil')
  local storedGeneration = redis.call('HGET', scoreKey, 'reentryGeneration')
  scoreExpiry = redis.call('HGET', scoreKey, 'expiresAt')
  actualId = storedGeneration == lifecycleGeneration and storedId and storedUntil == scoreExpiry and storedId or lifecycleId
  plan('HSET', scoreKey, 'reentryId', actualId, 'reentryValidUntil', scoreExpiry, 'reentryGeneration', lifecycleGeneration)
end
-- Redis 7+: check exactly the commands, keys, arguments and order executed
-- below. The request overlay hides this check; DEC-042 owns its final save.
if redis.acl_check_cmd then
  for index, op in ipairs(ops) do
    if not redis.acl_check_cmd(unpack(op)) then
      return redis.error_reply('NOPERM hard-block publication: the account may not run ' .. op[1] .. ' (plan step ' .. index .. ' of ' .. #ops .. ')')
    end
  end
end
-- Phase C: writes only, using the same list. Existing expiry judge/created-key
-- cleanup is retained; this is no rollback for other Redis errors.
for _, op in ipairs(ops) do
  if op.created then
    if not expiryApplied(op.created, unpack(op)) then return redis.error_reply(expiryError) end
  else
    redis.call(unpack(op))
  end
end
if lifecycleGeneration ~= '' then
  return {newCycle and 1 or 0, cycleCount, activated and 1 or 0, pauseUntil, actualBlockExpires, 1, actualId, scoreExpiry, lifecycleGeneration, actualBlockLevel}
end
return {newCycle and 1 or 0, cycleCount, activated and 1 or 0, pauseUntil}
LUA;

    private const PAUSE_READ = <<<'LUA'
local exactIntegerMax = 9007199254740991
local retention = 86400
-- DEC-017: persisted semantic timestamps (cycle members/scores, pause
-- start/finish/scores, hard-block `expiresAt`) are canonical non-negative
-- decimals, exact within Lua's integer range where ZSET arithmetic needs it.
local function validExactNonNegativeInteger(value)
  return type(value) == 'string' and (value == '0' or (string.match(value, '^[1-9]%d*$') ~= nil and string.len(value) <= 16 and (string.len(value) < 16 or value <= '9007199254740991')))
end
if not validExactNonNegativeInteger(ARGV[2]) then return redis.error_reply('caller time is not representable') end
if not validExactNonNegativeInteger(ARGV[1]) then return redis.error_reply('caller from-timestamp is not representable') end
local now = tonumber(ARGV[2]); local from = tonumber(ARGV[1])
if now < -exactIntegerMax + retention then return redis.error_reply('pause retention boundary is not representable') end
if from > 0 and now < -exactIntegerMax + from then return redis.error_reply('elapsed interval is not representable') end
if from < 0 and now > exactIntegerMax + from then return redis.error_reply('elapsed interval is not representable') end
local intervals = {}
local function read(source)
  if source == '' or redis.call('EXISTS', source) == 0 then return true end
  if redis.call('TTL', source) < 0 then return false end
  for _, member in ipairs(redis.call('ZRANGE', source, 0, -1)) do
    local sep = string.find(member, ':')
    if not sep then return false end
    local startStr = string.sub(member, 1, sep - 1); local finishStr = string.sub(member, sep + 1)
    if not validExactNonNegativeInteger(startStr) or not validExactNonNegativeInteger(finishStr) then return false end
    local rawScore = redis.call('ZSCORE', source, member)
    if not validExactNonNegativeInteger(rawScore) then return false end
    local start = tonumber(startStr); local finish = tonumber(finishStr); local score = tonumber(rawScore)
    if finish < start or score ~= start then return false end
    if finish > now - retention then intervals[#intervals + 1] = {start, finish} end
  end
  return true
end
if not read(KEYS[3]) or not read(KEYS[4]) then return redis.error_reply('malformed pause history') end
table.sort(intervals, function(left, right) return left[1] < right[1] or (left[1] == right[1] and left[2] < right[2]) end)
local elapsed = 0; local active = 0; local mergedStart = nil; local mergedEnd = nil
for _, interval in ipairs(intervals) do
  local start = interval[1]; local finish = interval[2]
  if finish > now then active = math.max(active, finish) end
  local left = math.max(from, start); local right = math.min(now, finish)
  if left < right then
    if mergedStart == nil then mergedStart = left; mergedEnd = right
    elseif left <= mergedEnd then mergedEnd = math.max(mergedEnd, right)
    else elapsed = elapsed + (mergedEnd - mergedStart); mergedStart = left; mergedEnd = right end
  end
end
if mergedStart ~= nil then elapsed = elapsed + (mergedEnd - mergedStart) end
return {elapsed, active}
LUA;

    private readonly ClockInterface $fallbackClock;

    /**
     * The Host supplies the raw-command executor; this adapter owns the
     * namespace used for its keys. The namespace must match
     * [A-Za-z0-9._:-]{1,128}; an invalid namespace throws
     * RateLimiterException before the store can be used.
     *
     * The optional clock serves only the methods that receive no caller time
     * (a direct Host call of an existing contract method): it defaults to
     * `SystemClock(UTC)`, never Redis `TIME` (#153 phase 2, LT-P2-06). The
     * runtime always passes its own `now` through the caller-time methods.
     *
     * `$requestRetryBudgetMilliseconds` bounds the wall time a request evaluated through `transactRequest()` may spend
     * recalculating after its first conflict (DEC-051, superseding DEC-037); a request always gets a second evaluation.
     */
    public function __construct(
        private readonly RedisCommandExecutorInterface $redis,
        private readonly string $namespace,
        ?ClockInterface $clock = null,
        private readonly int $requestRetryBudgetMilliseconds = self::DEFAULT_REQUEST_RETRY_BUDGET_MILLISECONDS,
        ?ExecutionContextProviderInterface $executionContext = null,
    ) {
        if ($requestRetryBudgetMilliseconds < 1) {
            throw new RateLimiterException('The request retry budget must be at least one millisecond.');
        }
        if (! preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $namespace)) {
            throw new RateLimiterException('Redis namespace contains invalid characters or length.');
        }
        $this->fallbackClock = $clock ?? new SystemClock(new DateTimeZone('UTC'));
        // DEC-041: a configured provider is bound to this store at construction and retained for its lifetime.
        $this->ownDomain = $executionContext === null ? null : ContextDomain::forProvider($executionContext);
        if ($executionContext !== null) {
            OwnershipRegistry::bindAll([$this], $executionContext);
        }
    }

    /** @return list<object> */
    public function ownedResources(): array
    {
        return [$this->root()];
    }

    /**
     * F295-01 / F-G4-05: a copy of a store is its own store, so it never inherits the E1 view
     * or any transient request state or lazy request-bound helpers (`$admission`,
     * `$outcomeAdmission`, `$requestState`, `$requestBackendFailure`, `$requestOverlayFailure`) of the original.
     *
     * A copy of an E1 view stays a view of the same root (`$this->root !== null` keeps
     * `$this->e1View` cleared only on root copies). Sharing the underlying Redis executor
     * does not provide an independent Redis connection or support interleaved connection I/O.
     */
    public function __clone()
    {
        $this->admission = null;
        $this->outcomeAdmission = null;
        $this->requestState = null;
        $this->requestBackendFailure = null;
        $this->requestOverlayFailure = null;
        if ($this->root === null) {
            $this->e1View = null;
        }
    }

    /** DEC-046 (superseding DEC-044): the store this object belongs to; the store itself when it is not a view. */
    private function root(): self
    {
        return $this->root ?? $this;
    }

    /**
     * DEC-046 (superseding DEC-044), E1 contract §6.2 (a): a view of this very store bound to the E1 layout. It is a clone that points back at the root, so it shares
     * the root's request state, ownership claim and `transactRequest()`; only the physical-key function differs.
     */
    public function e1Keyspace(): static
    {
        $root = $this->root();
        if ($root->e1View === null) {
            $view = clone($root);
            $view->root = $root;
            $view->layout = self::LAYOUT_E1;
            $view->e1View = null;
            $root->e1View = $view;
        }

        return $root->e1View;
    }

    /**
     * DEC-041: admits an operation on this store (nested in the owner's call, a short-lived owner when nobody owns the store, or
     * refused) for its whole duration, including its Host crossing.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function guarded(string $entry, callable $operation): mixed
    {
        $scope = OwnershipRegistry::admit($this->root(), $entry, $this->ownDomain);
        try {
            return $operation();
        } finally {
            $scope?->release();
        }
    }

    /**
     * Implements `RateLimitStoreInterface::increment()`; the native-range rule stated there applies (#227). The script compares the
     * exact signed decimal sum with this PHP's `PHP_INT_MAX` and `PHP_INT_MIN` before it writes, so a worker whose `int` is narrower than
     * another worker's on the same Redis (a 32-bit and a 64-bit worker) rejects a score it could not read back instead of storing it. A
     * score stored by a wider worker that is outside this PHP's range is also rejected, unchanged. The script's error reply carries the
     * message `score integer overflow` for all of these cases; the reply is the part this store owns. The exception the caller receives
     * is the one its Host `RedisCommandExecutorInterface` raises for a server error reply (DEC-018: error replies propagate unchanged and
     * are not wrapped here): a `RateLimiterException` through an executor that raises it, and the client's own exception, for example
     * phpredis `RedisException`, through a native bridge. In both the rejection happens before any write, in the direct call and inside
     * `transactRequest()`, and it is not a backend outage.
     */
    public function increment(string $key, int $ttlSeconds, int $amount = 1): int
    {
        return $this->guarded('increment', fn() => $this->incrementAt($key, $ttlSeconds, $amount, $this->fallbackNow()));
    }

    public function incrementAt(string $key, int $ttlSeconds, int $amount, int $now): int
    {
        $this->positive($ttlSeconds, 'Score TTL');
        $result = $this->eval(self::SCORE_INCREMENT, [$this->key('score', $key)], [$ttlSeconds, $amount, (string) PHP_INT_MAX, (string) PHP_INT_MIN, $this->callerTime($now)]);
        return $this->integerValue($this->tuple($result, 2, 'score increment')[0], 'score value');
    }

    public function incrementIfSnapshot(string $key, int $ttlSeconds, ?int $expectedValue, ?int $expectedUpdatedAt, int $newValue): ?int
    {
        return $this->guarded('incrementIfSnapshot', fn() => $this->incrementIfSnapshotAt($key, $ttlSeconds, $expectedValue, $expectedUpdatedAt, $newValue, $this->fallbackNow()));
    }

    public function incrementIfSnapshotAt(string $key, int $ttlSeconds, ?int $expectedValue, ?int $expectedUpdatedAt, int $newValue, int $now): ?int
    {
        $this->positive($ttlSeconds, 'Score TTL');
        if (($expectedValue === null) !== ($expectedUpdatedAt === null)) {
            throw new RateLimiterException('A score snapshot has both a value and an updatedAt, or neither.');
        }
        $result = $this->eval(self::SCORE_SET_IF_SNAPSHOT, [$this->key('score', $key)], [
            $ttlSeconds,
            $expectedValue === null ? '' : (string) $expectedValue,
            $expectedUpdatedAt === null ? '' : (string) $expectedUpdatedAt,
            $newValue,
            $this->callerTime($now),
        ]);
        if ($result === []) {
            return null;
        }

        return $this->integerValue($this->tuple($result, 2, 'fenced score write')[0], 'score value');
    }

    public function replaceScore(string $key, int $value, int $ttlSeconds): ?RateLimitStateDTO
    {
        return $this->guarded('replaceScore', fn() => $this->replaceScoreAt($key, $value, $ttlSeconds, $this->fallbackNow()));
    }

    public function replaceScoreAt(string $key, int $value, int $ttlSeconds, int $now): ?RateLimitStateDTO
    {
        $this->positive($ttlSeconds, 'Score TTL');
        $result = $this->eval(self::SCORE_REPLACE, [$this->key('score', $key)], [$ttlSeconds, $value, (string) PHP_INT_MAX, (string) PHP_INT_MIN, $this->callerTime($now)]);
        if ($result === ['native-score-value-out-of-range']) {
            throw new RateLimiterException('Malformed score value.');
        }
        if ($result === ['native-score-updated-at-out-of-range']) {
            throw new RateLimiterException('Malformed score updatedAt.');
        }
        if ($result === []) {
            return null;
        }
        $tuple = $this->tuple($result, 2, 'replaced score');

        return new RateLimitStateDTO($this->integerValue($tuple[0], 'score value'), $this->integerValue($tuple[1], 'score updatedAt'));
    }

    public function get(string $key): ?RateLimitStateDTO
    {
        $result = $this->eval(self::SCORE_GET, [$this->key('score', $key)], []);
        if ($result === []) {
            return null;
        }
        $tuple = $this->tuple($result, 2, 'score state');
        return new RateLimitStateDTO(
            $this->integerValue($tuple[0], 'score value'),
            $this->integerValue($tuple[1], 'score updatedAt'),
        );
    }

    public function set(string $key, int $value, int $ttlSeconds): void
    {
        $this->guarded('set', fn() => $this->setAt($key, $value, $ttlSeconds, $this->fallbackNow()));
    }

    public function setAt(string $key, int $value, int $ttlSeconds, int $now): void
    {
        $this->positive($ttlSeconds, 'Score TTL');
        $this->eval(self::SCORE_SET, [$this->key('score', $key)], [$ttlSeconds, $value, $this->callerTime($now)]);
    }

    public function block(string $key, int $level, int $durationSeconds): void
    {
        $this->guarded('block', fn() => $this->blockAt($key, $level, $durationSeconds, $this->fallbackNow()));
    }

    public function blockAt(string $key, int $level, int $durationSeconds, int $now): void
    {
        $this->positive($durationSeconds, 'Block duration');
        $this->validateBaseBlockLevel($level);
        $this->eval(self::BLOCK_SET, [$this->key('block', $key)], [$level, $durationSeconds, $this->callerTime($now)]);
    }

    public function checkBlock(string $key): ?BlockStateDTO
    {
        return $this->guarded('checkBlock', fn() => $this->checkBlockAt($key, $this->fallbackNow()));
    }

    public function checkBlockAt(string $key, int $now): ?BlockStateDTO
    {
        return $this->blockState(self::BLOCK_GET, $key, $now);
    }

    public function peekBlock(string $key): ?BlockStateDTO
    {
        return $this->guarded('peekBlock', fn() => $this->peekBlockAt($key, $this->fallbackNow()));
    }

    /** #185 F-185-26 (DEC-032): BLOCK_PEEK validates as BLOCK_GET does and deletes nothing. */
    public function peekBlockAt(string $key, int $now): ?BlockStateDTO
    {
        return $this->blockState(self::BLOCK_PEEK, $key, $now);
    }

    private function blockState(string $script, string $key, int $now): ?BlockStateDTO
    {
        $result = $this->eval($script, [$this->key('block', $key)], [$this->callerTime($now)]);
        if ($result === []) {
            return null;
        }
        $tuple = $this->tuple($result, 2, 'block state');
        return new BlockStateDTO(
            $this->integerValue($tuple[0], 'block level'),
            $this->integerValue($tuple[1], 'block expiresAt'),
        );
    }

    public function getBudget(string $key): ?BudgetStateDTO
    {
        return $this->guarded('getBudget', fn() => $this->getBudgetAt($key, $this->fallbackNow()));
    }

    public function getBudgetAt(string $key, int $now): ?BudgetStateDTO
    {
        return $this->budgetState(self::BUDGET_GET, $key, $now);
    }

    public function peekBudget(string $key): ?BudgetStateDTO
    {
        return $this->guarded('peekBudget', fn() => $this->peekBudgetAt($key, $this->fallbackNow()));
    }

    /** #185 F-185-26 (DEC-032): BUDGET_PEEK validates as BUDGET_GET does and deletes nothing. */
    public function peekBudgetAt(string $key, int $now): ?BudgetStateDTO
    {
        return $this->budgetState(self::BUDGET_PEEK, $key, $now);
    }

    private function budgetState(string $script, string $key, int $now): ?BudgetStateDTO
    {
        $result = $this->eval($script, [$this->key('budget', $key)], [$this->callerTime($now)]);
        if ($result === []) {
            return null;
        }
        $tuple = $this->tuple($result, 2, 'budget state');
        return new BudgetStateDTO(
            $this->integerValue($tuple[0], 'budget count'),
            $this->integerValue($tuple[1], 'budget epochStart'),
        );
    }

    public function incrementBudget(string $key, int $epochDurationSeconds, int $amount = 1): BudgetStateDTO
    {
        return $this->guarded('incrementBudget', fn() => $this->incrementBudgetAt($key, $epochDurationSeconds, $amount, $this->fallbackNow()));
    }

    public function incrementBudgetAt(string $key, int $epochDurationSeconds, int $amount, int $now): BudgetStateDTO
    {
        return $this->writeBudgetAt($key, $epochDurationSeconds, $amount, $now, null, false);
    }

    public function incrementBudgetWithSeed(string $key, int $epochDurationSeconds, BudgetStateDTO $seed, int $amount = 1): BudgetStateDTO
    {
        return $this->guarded('incrementBudgetWithSeed', fn() => $this->incrementBudgetWithSeedAt($key, $epochDurationSeconds, $seed, $amount, $this->fallbackNow()));
    }

    public function incrementBudgetWithSeedAt(string $key, int $epochDurationSeconds, BudgetStateDTO $seed, int $amount, int $now): BudgetStateDTO
    {
        return $this->writeBudgetAt($key, $epochDurationSeconds, $amount, $now, $seed, false);
    }

    /**
     * DEC-014: Simple's result exposes resetAt, so check the selected epoch before any write.
     * Generic budget operations expose epochStart and count and preflight both selected native result fields.
     * The Simple reset-boundary guard retains precedence; unreturned stale Current fields are not narrowed.
     *
     * @internal Used only by the package's fixed-window limiter.
     */
    public function incrementSimpleBudgetAt(string $key, int $epochDurationSeconds, int $amount, int $now, ?BudgetStateDTO $seed = null): BudgetStateDTO
    {
        return $this->writeBudgetAt($key, $epochDurationSeconds, $amount, $now, $seed, true);
    }

    private function writeBudgetAt(string $key, int $epochDurationSeconds, int $amount, int $now, ?BudgetStateDTO $seed, bool $checkResetBoundary): BudgetStateDTO
    {
        $this->positive($epochDurationSeconds, 'Budget epoch duration');
        // #185 F-185-24: one rule for every budget increment; an amount below 1 is rejected before any write.
        $this->positive($amount, 'Budget amount');
        $keys = [$this->key('budget', $key)];
        $callerTime = $this->callerTime($now);
        $resetLimit = $checkResetBoundary ? [(string) PHP_INT_MAX] : [];

        if ($seed === null) {
            $result = $this->eval(self::BUDGET_INCREMENT, $keys, [$epochDurationSeconds, $amount, (string) PHP_INT_MAX, ...$resetLimit, $callerTime]);
            $label = 'budget increment';
        } else {
            $seededCount = $this->tryIntegerAddition($seed->count, $amount);
            $result = $this->eval(self::BUDGET_SEED, $keys, [$epochDurationSeconds, $seed->epochStart, $seed->count, $amount, $seededCount ?? 0, $seededCount === null ? 1 : 0, (string) PHP_INT_MAX, ...$resetLimit, $callerTime]);
            $label = 'seeded budget';
        }

        // A classified package refusal, independent of the Host's Redis error-reply mapping.
        if ($result === ['reset-boundary-out-of-range']) {
            throw new RateLimiterException('Simple fixed-window reset boundary must be representable as a PHP integer.');
        }

        if ($result === ['native-budget-epoch-start-out-of-range']) {
            throw new RateLimiterException('Malformed budget epochStart.');
        }

        $tuple = $this->tuple($result, 2, $label);
        return new BudgetStateDTO(
            $this->integerValue($tuple[0], 'budget count'),
            $this->integerValue($tuple[1], 'budget epochStart'),
        );
    }

    public function addDistinct(string $key, string $item, int $ttlSeconds): int
    {
        return $this->guarded('addDistinct', fn() => $this->addDistinctAt($key, $item, $ttlSeconds, $this->fallbackNow()));
    }

    public function addDistinctAt(string $key, string $item, int $ttlSeconds, int $now): int
    {
        $this->positive($ttlSeconds, 'Correlation TTL');
        return $this->integerResult($this->eval(self::DISTINCT_ADD, [$this->key('distinct', $key), $this->key('distinct-meta', $key)], [$ttlSeconds, $item, $this->callerTime($now)]), 'distinct count');
    }

    public function incrementWatchFlag(string $key, int $ttlSeconds): int
    {
        return $this->guarded('incrementWatchFlag', fn() => $this->incrementWatchFlagAt($key, $ttlSeconds, $this->fallbackNow()));
    }

    public function incrementWatchFlagAt(string $key, int $ttlSeconds, int $now): int
    {
        $this->positive($ttlSeconds, 'Correlation TTL');
        return $this->integerResult($this->eval(self::WATCH_INCREMENT, [$this->key('watch', $key), $this->key('watch-meta', $key)], [$ttlSeconds, (string) PHP_INT_MAX, $this->callerTime($now)]), 'watch count');
    }

    public function getWatchFlag(string $key): int
    {
        return $this->integerResult($this->eval(self::WATCH_GET, [$this->key('watch', $key)], []), 'watch count');
    }

    public function addDistinctBounded(string $key, string $item, int $ttlSeconds, int $maxDistinct): BoundedDistinctResultDTO
    {
        return $this->guarded('addDistinctBounded', fn() => $this->addDistinctBoundedAt($key, $item, $ttlSeconds, $maxDistinct, $this->fallbackNow()));
    }

    public function addDistinctBoundedAt(string $key, string $item, int $ttlSeconds, int $maxDistinct, int $now): BoundedDistinctResultDTO
    {
        $snapshot = $this->addDistinctBoundedWithSnapshotAt($key, $item, $ttlSeconds, $maxDistinct, $now);
        return new BoundedDistinctResultDTO($snapshot->count, $snapshot->accepted);
    }

    public function addDistinctBoundedWithSnapshot(string $key, string $item, int $ttlSeconds, int $maxDistinct): BoundedDistinctSnapshotDTO
    {
        return $this->guarded('addDistinctBoundedWithSnapshot', fn() => $this->addDistinctBoundedWithSnapshotAt($key, $item, $ttlSeconds, $maxDistinct, $this->fallbackNow()));
    }

    public function addDistinctBoundedWithSnapshotAt(string $key, string $item, int $ttlSeconds, int $maxDistinct, int $now): BoundedDistinctSnapshotDTO
    {
        $this->positive($ttlSeconds, 'Correlation TTL');
        $this->positive($maxDistinct, 'Correlation capacity');
        $result = $this->eval(self::BOUNDED_SNAPSHOT, [$this->key('distinct', $key), $this->key('distinct-meta', $key)], [$ttlSeconds, $item, $maxDistinct, (string) PHP_INT_MAX, $this->callerTime($now)]);
        return $this->snapshot($result, $item, null, $maxDistinct, (string) $now, 'bounded snapshot');
    }

    /**
     * Observe two independent, non-rotating device-cap scopes (`$accountKey` and `$sourceKey`)
     * under a single shared caller time `$now`, validating both scopes before mutation and
     * returning `[$accountSnapshot, $sourceSnapshot]` in that tuple order.
     *
     * Delegates to {@see self::commitBoundedObservationGroup()} for bounded group-conflict
     * retries (up to 3 attempts, throwing `RateLimiterException` on exhaustion).
     *
     * @return array{BoundedDistinctSnapshotDTO, BoundedDistinctSnapshotDTO}
     */
    public function addDeviceCapPairAt(
        string $accountKey,
        string $accountMember,
        int $accountCapacity,
        string $sourceKey,
        string $sourceMember,
        int $sourceCapacity,
        int $ttl,
        int $now,
    ): array {
        return $this->commitBoundedObservationGroup(function () use (
            $accountKey,
            $accountMember,
            $accountCapacity,
            $sourceKey,
            $sourceMember,
            $sourceCapacity,
            $ttl,
            $now,
        ): array {
            [$account, $source, $plan] = $this->readDeviceCapPairPlanAt(
                $accountKey,
                $accountMember,
                $accountCapacity,
                $sourceKey,
                $sourceMember,
                $sourceCapacity,
                $ttl,
                $now,
            );

            return [[$account, $source], [$plan]];
        });
    }

    /**
     * Read and plan the two device-cap observations without updating Redis.
     * The returned commit operation applies both only if their observed state still matches.
     *
     * @internal
     * @return array{BoundedDistinctSnapshotDTO, BoundedDistinctSnapshotDTO, \Closure(): bool}
     */
    public function prepareDeviceCapPairAt(
        string $accountKey,
        string $accountMember,
        int $accountCapacity,
        string $sourceKey,
        string $sourceMember,
        int $sourceCapacity,
        int $ttl,
        int $now,
    ): array {
        [$account, $source, $plan] = $this->readDeviceCapPairPlanAt(
            $accountKey,
            $accountMember,
            $accountCapacity,
            $sourceKey,
            $sourceMember,
            $sourceCapacity,
            $ttl,
            $now,
        );

        return [$account, $source, fn(): bool => $this->commitDeviceCapPlans([$plan])];
    }

    /**
     * Prepare a device-cap pair that can be committed together with other independent pairs.
     *
     * @internal
     * @return array{BoundedDistinctSnapshotDTO, BoundedDistinctSnapshotDTO, array{keys: list<string>, writes: list<int|string>, state: list<int|string|float>, now: int}}
     */
    public function readDeviceCapPairPlanAt(
        string $accountKey,
        string $accountMember,
        int $accountCapacity,
        string $sourceKey,
        string $sourceMember,
        int $sourceCapacity,
        int $ttl,
        int $now,
    ): array {
        $this->positive($ttl, 'Correlation TTL');
        $this->positive($accountCapacity, 'Account capacity');
        $this->positive($sourceCapacity, 'Source capacity');
        if ($accountKey === $sourceKey) {
            throw new RateLimiterException('Device-cap observation scopes must be distinct.');
        }

        $keys = [
            $this->key('distinct', $accountKey),
            $this->key('distinct-meta', $accountKey),
            $this->key('distinct', $sourceKey),
            $this->key('distinct-meta', $sourceKey),
        ];
        $now = $this->callerTime($now);
        $read = $this->eval(self::DEVICE_CAP_PAIR_READ, $keys, [$accountCapacity, $sourceCapacity, $now]);
        if (! is_array($read) || ! array_is_list($read) || count($read) !== 3) {
            throw new RateLimiterException('Malformed device-cap pair state response.');
        }
        $state = $this->exactTuple($read[0], 8, 'device-cap pair state');
        [$account, $initializeAccount] = $this->planDeviceCapObservation($read[1], $accountMember, $accountCapacity, $ttl, $now);
        [$source, $initializeSource] = $this->planDeviceCapObservation($read[2], $sourceMember, $sourceCapacity, $ttl, $now);
        return [$account, $source, [
            'keys' => $keys,
            'writes' => [
                $ttl, $accountMember, (int) $initializeAccount, (int) $account->added, 'bounded',
                $ttl, $sourceMember, (int) $initializeSource, (int) $source->added, 'bounded',
            ],
            'state' => $state,
            'now' => $now,
        ]];
    }

    /**
     * Prepare a non-rotating bounded observation using the same commit format as device-cap pairs.
     *
     * @internal
     * @return array{BoundedDistinctSnapshotDTO, array{keys: list<string>, writes: list<int|string>, state: list<int|string|float>, now: int}}
     */
    public function readBoundedObservationPlanAt(string $key, string $member, int $capacity, int $ttl, int $now): array
    {
        $this->positive($ttl, 'Correlation TTL');
        $this->positive($capacity, 'Correlation capacity');
        $now = $this->callerTime($now);
        $keys = [$this->key('distinct', $key), $this->key('distinct-meta', $key)];
        $read = $this->eval(self::BOUNDED_OBSERVATION_READ, $keys, [$capacity, $now]);
        if (! is_array($read) || ! array_is_list($read) || count($read) !== 2) {
            throw new RateLimiterException('Malformed bounded observation plan response.');
        }
        $state = $this->exactTuple($read[0], 4, 'bounded observation state');
        [$observation, $initialize] = $this->planDeviceCapObservation($read[1], $member, $capacity, $ttl, $now);

        return [$observation, [
            'keys' => $keys,
            'writes' => [$ttl, $member, (int) $initialize, (int) $observation->added, 'bounded'],
            'state' => $state,
            'now' => $now,
        ]];
    }

    /**
     * Plan a non-rotating watch increment from a validated snapshot.
     *
     * @internal
     * @return array{int, array{keys: list<string>, writes: list<int|string>, state: list<int|string|float>, now: int}}
     */
    public function readWatchObservationPlanAt(string $key, int $ttl, int $now): array
    {
        $this->positive($ttl, 'Watch TTL');
        $now = $this->callerTime($now);
        $keys = [$this->key('watch', $key), $this->key('watch-meta', $key)];
        $read = $this->eval(self::WATCH_OBSERVATION_READ, $keys, [$now]);
        if (! is_array($read) || ! array_is_list($read) || count($read) !== 3) {
            throw new RateLimiterException('Malformed watch observation plan response.');
        }
        $state = $this->tuple($read[0], 4, 'watch observation state');
        if (count($state) !== 4) {
            throw new RateLimiterException('Malformed watch observation state response.');
        }
        $initialize = $read[1] === '' || $this->integerValue($read[1], 'watch expiry') <= $now;
        $value = $initialize ? 1 : $this->tryIntegerAddition($this->integerValue($read[2], 'watch count'), 1);
        if ($value === null) {
            throw new RateLimiterException('watch count overflow');
        }
        if ($initialize && $this->tryIntegerAddition($now, $ttl) === null) {
            throw new RateLimiterException('Watch expiry is not representable.');
        }

        return [$value, [
            'keys' => $keys,
            'writes' => [$ttl, (string) $value, (int) $initialize, 1, 'watch'],
            'state' => $state,
            'now' => $now,
        ]];
    }

    /**
     * Evaluate a read-only group and commit the resulting bounded observation plans once,
     * retrying up to 3 attempts on conflict before throwing `RateLimiterException` (not
     * `RateLimitConcurrencyException`). The callback must be safe to repeat and must not
     * perform writes or emit signals; preparing plans does not persist state until commit.
     *
     * @internal
     * @template T
     * @param callable(): array{T, list<array{keys: list<string>, writes: list<int|string>, state: list<int|string|float>, now: int}>} $evaluate
     * @return T
     */
    public function commitBoundedObservationGroup(callable $evaluate): mixed
    {
        // DEC-041: several commands and a callback: the whole method is one call of its owner.
        return $this->guarded('commitBoundedObservationGroup', function () use ($evaluate): mixed {
            for ($attempt = 0; $attempt < 3; $attempt++) {
                [$result, $plans] = $evaluate();
                if ($this->commitDeviceCapPlans($plans)) {
                    return $result;
                }
            }

            throw new RateLimiterException('Bounded observation state changed before commit.');
        });
    }

    /**
     * Commit plans with disjoint keys and a shared request clock. An empty plan list is a
     * no-op returning `true`; `false` signals a verified state conflict before mutation.
     *
     * @internal
     * @param list<array{keys: list<string>, writes: list<int|string>, state: list<int|string|float>, now: int}> $plans
     */
    public function commitDeviceCapPlans(array $plans): bool
    {
        if ($plans === []) {
            return true;
        }

        $now = $plans[0]['now'];
        $keys = [];
        $writes = [];
        $state = [];
        foreach ($plans as $plan) {
            if ($plan['now'] !== $now) {
                throw new RateLimiterException('Device-cap plans must share the same request time.');
            }
            array_push($keys, ...$plan['keys']);
            array_push($writes, ...$plan['writes']);
            array_push($state, ...$plan['state']);
        }
        if (count(array_unique($keys)) !== count($keys)) {
            throw new RateLimiterException('Device-cap plans must use disjoint keys.');
        }

        $result = $this->eval(self::DEVICE_CAP_COMMIT, $keys, [...$writes, ...$state, $now]);
        if ($result === []) {
            return false;
        }
        if ($result !== [1] && $result !== ['1']) {
            throw new RateLimiterException('Malformed device-cap snapshot pair response.');
        }

        return true;
    }

    /** @return array{BoundedDistinctSnapshotDTO, bool} */
    private function planDeviceCapObservation(mixed $reply, string $member, int $capacity, int $ttl, int $now): array
    {
        if (! is_array($reply) || ! array_is_list($reply) || $reply === []) {
            throw new RateLimiterException('Malformed device-cap observation response.');
        }

        $rawExpiry = $reply[0];
        $expiresAt = $rawExpiry === '' ? null : $this->integerValue($rawExpiry, 'device-cap expiry');
        if ($expiresAt !== null && $expiresAt < 0) {
            throw new RateLimiterException('Malformed device-cap expiry.');
        }

        $rawMembers = array_slice($reply, 1);
        $initialize = $expiresAt === null || $expiresAt <= $now;
        if ($initialize) {
            if ($rawMembers !== []) {
                throw new RateLimiterException('Malformed device-cap observation members.');
            }
            $freshExpiresAt = $this->tryIntegerAddition($now, $ttl);
            if ($freshExpiresAt === null) {
                throw new RateLimiterException('Device-cap expiry is not representable.');
            }

            return [$this->snapshot([1, 1, 1, $freshExpiresAt, $member], $member, null, $capacity, (string) $now, 'device-cap snapshot'), true];
        }

        if ($rawMembers === []) {
            throw new RateLimiterException('Malformed device-cap observation members.');
        }

        $members = [];
        foreach ($rawMembers as $rawMember) {
            if (! is_string($rawMember) || $rawMember === '') {
                throw new RateLimiterException('Malformed device-cap observation members.');
            }
            $members[] = $rawMember;
        }
        if (count($members) > $capacity || count(array_unique($members, SORT_STRING)) !== count($members)) {
            throw new RateLimiterException('malformed bounded state');
        }
        $present = in_array($member, $members, true);
        $added = ! $present && count($members) < $capacity;
        if ($added) {
            $members[] = $member;
        }
        sort($members, SORT_STRING);

        return [$this->snapshot([
            count($members), (int) ($present || $added), (int) $added, $expiresAt, ...$members,
        ], $member, null, $capacity, (string) $now, 'device-cap snapshot'), false];
    }

    public function addDistinctAcrossRotation(string $currentKey, string $bridgeKey, string $previousKey, string $currentMember, string $previousMember, int $ttlSeconds): int
    {
        return $this->guarded('addDistinctAcrossRotation', fn() => $this->addDistinctAcrossRotationAtMilliseconds($currentKey, $bridgeKey, $previousKey, $currentMember, $previousMember, $ttlSeconds, $this->fallbackNowMilliseconds()));
    }

    public function addDistinctAcrossRotationAt(string $currentKey, string $bridgeKey, string $previousKey, string $currentMember, string $previousMember, int $ttlSeconds, int $nowMilliseconds): int
    {
        return $this->addDistinctAcrossRotationAtMilliseconds($currentKey, $bridgeKey, $previousKey, $currentMember, $previousMember, $ttlSeconds, (string) $nowMilliseconds);
    }

    public function addDistinctAcrossRotationAtMilliseconds(string $currentKey, string $bridgeKey, string $previousKey, string $currentMember, string $previousMember, int $ttlSeconds, string $nowMilliseconds): int
    {
        $snapshot = $this->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds($currentKey, $bridgeKey, $previousKey, $currentMember, $previousMember, $ttlSeconds, PHP_INT_MAX, $nowMilliseconds);
        return $snapshot->count;
    }

    public function addDistinctBoundedAcrossRotation(string $currentKey, string $bridgeKey, string $previousKey, string $currentMember, string $previousMember, int $ttlSeconds, int $maxDistinct): BoundedDistinctResultDTO
    {
        return $this->guarded('addDistinctBoundedAcrossRotation', fn() => $this->addDistinctBoundedAcrossRotationAtMilliseconds($currentKey, $bridgeKey, $previousKey, $currentMember, $previousMember, $ttlSeconds, $maxDistinct, $this->fallbackNowMilliseconds()));
    }

    public function addDistinctBoundedAcrossRotationAt(string $currentKey, string $bridgeKey, string $previousKey, string $currentMember, string $previousMember, int $ttlSeconds, int $maxDistinct, int $nowMilliseconds): BoundedDistinctResultDTO
    {
        return $this->addDistinctBoundedAcrossRotationAtMilliseconds($currentKey, $bridgeKey, $previousKey, $currentMember, $previousMember, $ttlSeconds, $maxDistinct, (string) $nowMilliseconds);
    }

    public function addDistinctBoundedAcrossRotationAtMilliseconds(string $currentKey, string $bridgeKey, string $previousKey, string $currentMember, string $previousMember, int $ttlSeconds, int $maxDistinct, string $nowMilliseconds): BoundedDistinctResultDTO
    {
        $snapshot = $this->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds($currentKey, $bridgeKey, $previousKey, $currentMember, $previousMember, $ttlSeconds, $maxDistinct, $nowMilliseconds);
        return new BoundedDistinctResultDTO($snapshot->count, $snapshot->accepted);
    }

    public function addDistinctBoundedWithSnapshotAcrossRotation(string $currentKey, string $bridgeKey, string $previousKey, string $currentMember, string $previousMember, int $ttlSeconds, int $maxDistinct): BoundedDistinctSnapshotDTO
    {
        return $this->guarded('addDistinctBoundedWithSnapshotAcrossRotation', fn() => $this->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds($currentKey, $bridgeKey, $previousKey, $currentMember, $previousMember, $ttlSeconds, $maxDistinct, $this->fallbackNowMilliseconds()));
    }

    public function addDistinctBoundedWithSnapshotAcrossRotationAt(string $currentKey, string $bridgeKey, string $previousKey, string $currentMember, string $previousMember, int $ttlSeconds, int $maxDistinct, int $nowMilliseconds): BoundedDistinctSnapshotDTO
    {
        return $this->addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds($currentKey, $bridgeKey, $previousKey, $currentMember, $previousMember, $ttlSeconds, $maxDistinct, (string) $nowMilliseconds);
    }

    public function addDistinctBoundedWithSnapshotAcrossRotationAtMilliseconds(string $currentKey, string $bridgeKey, string $previousKey, string $currentMember, string $previousMember, int $ttlSeconds, int $maxDistinct, string $nowMilliseconds): BoundedDistinctSnapshotDTO
    {
        $nowMilliseconds = $this->callerTimeMilliseconds($nowMilliseconds);
        $this->positive($ttlSeconds, 'Correlation TTL');
        $this->positive($maxDistinct, 'Correlation capacity');
        $keys = [$this->key('distinct', $currentKey), $this->key('distinct-meta', $currentKey), $this->key('distinct', $bridgeKey), $this->key('distinct-meta', $bridgeKey), $this->key('distinct', $previousKey), $this->key('distinct-meta', $previousKey)];
        $nowSeconds = CallerTimeMilliseconds::seconds($nowMilliseconds);
        $result = $this->eval(self::ROTATED_SNAPSHOT, $keys, [self::BOUNDED_SNAPSHOT, $ttlSeconds, $currentMember, $previousMember, $maxDistinct, $nowMilliseconds, (string) PHP_INT_MAX, $nowSeconds]);
        return $this->rotatedSnapshot($result, $currentMember, $previousMember, $maxDistinct, $nowSeconds, 'rotated bounded snapshot');
    }

    /** Increment one WATCH generation when keys are byte-identical; otherwise include read-only Previous. Reads the Host clock once. */
    public function incrementWatchFlagAcrossRotation(string $currentKey, string $previousKey, int $ttlSeconds): int
    {
        return $this->guarded('incrementWatchFlagAcrossRotation', fn() => $this->incrementWatchFlagAcrossRotationAt($currentKey, $previousKey, $ttlSeconds, $this->fallbackNow()));
    }

    /**
     * Increment Current WATCH with read-only Previous using the correlation actual-plan preflight. Required state and
     * the exact native-bounded decimal total are read before mutation; fresh Current needs no GET permission for its reply.
     * Byte-identical logical keys delegate once to ordinary WATCH at the same supplied time (DEC-052); there is no separate Previous.
     * INCR and its non-ACL pcall overflow behavior remain, as do fixed TTL and DEC-043's limited created-key cleanup.
     */
    public function incrementWatchFlagAcrossRotationAt(string $currentKey, string $previousKey, int $ttlSeconds, int $now): int
    {
        if ($currentKey === $previousKey) {
            return $this->incrementWatchFlagAt($currentKey, $ttlSeconds, $now);
        }

        $this->positive($ttlSeconds, 'Correlation TTL');
        $script = self::CORRELATION_MUTATION_PLAN . "\n" . <<<'LUA'
local previousText = '0'
-- #185 F-185-13: a watch count is a canonical non-negative integer ('0' or no leading zero); the store writes no other form.
local function canonicalCount(text) return type(text) == 'string' and (text == '0' or string.match(text, '^[1-9]%d*$') ~= nil) end
local function validBackendExpiry(value)
  if type(value) ~= 'string' or value == '0' then return value == '0' end
  if string.match(value, '^[1-9]%d*$') == nil then return false end
  if #value > 16 then return false end
  if #value == 16 and value > '9223372036854775' then return false end
  return true
end
local previousExists = redis.call('EXISTS', KEYS[2]); local previousMetaExists = redis.call('EXISTS', KEYS[3])
if previousExists == 0 and previousMetaExists == 1 then return redis.error_reply('malformed previous watch metadata') end
if previousExists == 1 then
  if redis.call('TTL', KEYS[2]) < 0 or redis.call('TTL', KEYS[3]) < 0 then return redis.error_reply('malformed previous watch state') end
  local rawExpiry = redis.call('HGET', KEYS[3], 'expiresAt')
  if not validBackendExpiry(rawExpiry) then return redis.error_reply('malformed previous watch state') end
  if compareDecimalStrings(rawExpiry, nowStr) > 0 then
    local text = redis.call('GET', KEYS[2])
    if not text or not canonicalCount(text) then return redis.error_reply('malformed previous watch value') end
    previousText = text
  end
end
local staleCurrent = false
local currentText = nil
local exists = redis.call('EXISTS', KEYS[1]); local currentMetaExists = redis.call('EXISTS', KEYS[4])
if exists == 0 and currentMetaExists == 1 then return redis.error_reply('malformed current watch metadata') end
if exists == 1 then
  if redis.call('TTL', KEYS[1]) < 0 or redis.call('TTL', KEYS[4]) < 0 then return redis.error_reply('malformed current watch state') end
  local rawExpiry = redis.call('HGET', KEYS[4], 'expiresAt')
  if not validBackendExpiry(rawExpiry) then return redis.error_reply('malformed current watch state') end
  local text = redis.call('GET', KEYS[1])
  currentText = text
  if not text or not canonicalCount(text) then return redis.error_reply('malformed current watch value') end
  -- LT-P2-03 (F-P2-03): logically expired while physically present is expired, not counted. #230 (F-232-01): it is only
  -- decided here, never deleted here; the stale pair is removed below, after every rejection check, together with the fresh write.
  if compareDecimalStrings(rawExpiry, nowStr) <= 0 then staleCurrent = true; exists = 0 end
end
-- #185 F-185-25: the count this call answers (Current after the increment plus Previous) must stay within the PHP
-- integer range; past it the call is a classified error before any write.
local nextCurrent = exists == 1 and addDecimalStrings(currentText, '1') or '1'
local total = addDecimalStrings(nextCurrent, previousText)
-- #230: the range is the caller's native `int` (ARGV[2], a canonical decimal), not the 64-bit range.
if compareDecimalStrings(total, ARGV[2]) > 0 then return redis.error_reply('watch count overflow') end
local value
if exists == 0 then
  if not ttlBackendRepresentable(ARGV[1]) then return redis.error_reply('correlation TTL exceeds Redis backend expiry representability') end
  value = 1
  if staleCurrent then planCorrelation('DEL', KEYS[1], KEYS[4]) end
  planCorrelation('SET', KEYS[1], value)
  planCorrelationExpiry({KEYS[1]}, 'EXPIRE', KEYS[1], ARGV[1])
  planCorrelation('HSET', KEYS[4], 'expiresAt', addDecimalStrings(nowStr, ARGV[1]))
  planCorrelationExpiry({KEYS[1], KEYS[4]}, 'EXPIRE', KEYS[4], ARGV[1])
else
  planCorrelation('INCR', KEYS[1])
end
local refused = executeCorrelationPlan()
if refused then return refused end
-- The exact prevalidated decimal total does not require a post-mutation GET of Current.
return total
LUA;
        return $this->integerResult($this->eval($script, [$this->key('watch', $currentKey), $this->key('watch', $previousKey), $this->key('watch-meta', $previousKey), $this->key('watch-meta', $currentKey)], [$ttlSeconds, (string) PHP_INT_MAX, $this->callerTime($now)]), 'rotated watch count');
    }

    public function load(string $policyName): ?CircuitBreakerStateDTO
    {
        return $this->loadWithVersion($policyName)[0];
    }

    /**
     * Loads the persisted circuit-breaker state together with its exact stored raw bytes as the opaque CAS version
     * (`''` when the Redis key is absent).
     *
     * A present key whose value is empty or rejected by {@see self::decodeCircuitState()} fails explicitly with
     * `RateLimiterException` (non-backend). Redis command errors returned via `CIRCUIT_READ` also raise
     * `RateLimiterException`, while transport/backend outages propagate as `BackendFailureException` (DEC-018).
     */
    public function loadWithVersion(string $policyName): array
    {
        $raw = $this->circuitReadResult(
            $this->eval(self::CIRCUIT_READ, [$this->key('circuit', $policyName)], []),
        );

        return $raw === null ? [null, ''] : [$this->decodeCircuitState($raw), $raw];
    }

    /**
     * Atomically saves `$state` only while the Redis circuit key is absent (for `$expectedVersion === ''`) or holds
     * valid persisted state whose exact raw bytes equal `$expectedVersion` (DEC-031, DEC-017).
     *
     * Ownership is admitted before input validation (DEC-041): an independent overlapping caller receives
     * `OverlappingRequestException` before any validation or Redis command. Incoming `$state` is then validated locally
     * in PHP (`status` in `CLOSED`/`OPEN`/`HALF_OPEN`; scalar and history timestamps non-negative native `int`),
     * throwing `RateLimiterException` before any Redis command or deferred request mutation on violation.
     *
     * Inside Redis Lua (`CIRCUIT_SAVE_IF_VERSION`), key absence (`GET == false`) is distinguished from a persisted
     * empty string (`""`), and any existing stored payload is validated against the reader's JSON/native-`int` domain
     * before comparing raw version bytes or writing. Malformed persisted state (including `""`) produces a Redis server
     * error reply even when `$expectedVersion` is stale; under DEC-018 that error propagates unchanged as whatever
     * exception the Host `RedisCommandExecutorInterface` raises for server error replies (for example
     * `RateLimiterException` from `RespRedisCommandExecutor`, or the client's native exception from a native bridge).
     * A valid stored state with different raw bytes, or a key that disappeared after reading a non-empty version,
     * returns `false` without mutating value or expiry.
     *
     * Reply handling depends on the call path (D41, DEC-051): on a direct call, `binaryFlag()` accepts only `1`/`'1'`
     * (written) and `0`/`'0'` (mismatch), rejecting any other raw reply (including bare `false`) with
     * `RateLimiterException`. Inside `transactRequest()`, a bare `false` returned by the executor in place of the outer
     * overlay envelope is rejected by `evalInRequest()` before `binaryFlag()` is reached and marks an incomplete
     * overlay step (preventing commit if caught and the callback returns normally); when a valid overlay envelope with
     * a complete read/delta set carries an invalid inner CAS reply, the delta is imported first and `binaryFlag()` then
     * rejects that inner semantic reply (which alone does not prevent conditional commit if caught), while a positive
     * `1`/`'1'` inside an open request means the write was accepted into the deferred held changes until request
     * verification and commit.
     */
    public function saveIfVersion(string $policyName, string $expectedVersion, CircuitBreakerStateDTO $state): bool
    {
        // DEC-041: admitted before validating or evaluating against held request state.
        return $this->guarded('saveIfVersion', function () use ($policyName, $expectedVersion, $state): bool {
            $this->validateCircuitStateForWrite($state);

            return $this->binaryFlag(
                $this->eval(
                    self::CIRCUIT_SAVE_IF_VERSION,
                    [$this->key('circuit', $policyName)],
                    [$expectedVersion, json_encode($state, JSON_THROW_ON_ERROR), (string) PHP_INT_MAX],
                ),
                'circuit-breaker save',
            );
        });
    }

    private function decodeCircuitState(string $raw): CircuitBreakerStateDTO
    {
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RateLimiterException('Malformed circuit-breaker state.', 0, $exception);
        }
        if (! is_array($data) || ! is_string($data['status'] ?? null) || ! is_array($data['failures'] ?? null) || ! is_array($data['reEntries'] ?? null) || ! is_int($data['lastFailure'] ?? null) || ! is_int($data['openSince'] ?? null) || ! is_int($data['lastSuccess'] ?? null) || ! is_int($data['failClosedUntil'] ?? null)) {
            throw new RateLimiterException('Malformed circuit-breaker state.');
        }
        if (! in_array($data['status'], ['CLOSED', 'OPEN', 'HALF_OPEN'], true)) {
            throw new RateLimiterException('Malformed circuit-breaker status.');
        }
        $failures = [];
        foreach ($data['failures'] as $value) {
            if (! is_int($value)) {
                throw new RateLimiterException('Malformed circuit-breaker failures.');
            } $failures[] = $value;
        }
        $reEntries = [];
        foreach ($data['reEntries'] as $value) {
            if (! is_int($value)) {
                throw new RateLimiterException('Malformed circuit-breaker re-entry state.');
            } $reEntries[] = $value;
        }
        $state = new CircuitBreakerStateDTO($data['status'], $failures, $data['lastFailure'], $data['openSince'], $data['lastSuccess'], $reEntries, $data['failClosedUntil']);
        if (! $this->circuitTimestampsNonNegative($state)) {
            throw new RateLimiterException('Malformed circuit-breaker timestamp.');
        }
        return $state;
    }

    /**
     * Persists `$state` after admitting request ownership (DEC-041) and validating the incoming state domain locally
     * in PHP (`status` in `CLOSED`/`OPEN`/`HALF_OPEN`; scalar and history timestamps non-negative native `int`,
     * DEC-017). Invalid input raises `RateLimiterException` before any Redis command or deferred request mutation.
     */
    public function save(string $policyName, CircuitBreakerStateDTO $state): void
    {
        // DEC-041: admitted before the held request state is read.
        $this->guarded('save', function () use ($policyName, $state): void {
            $this->validateCircuitStateForWrite($state);
            $raw = json_encode($state, JSON_THROW_ON_ERROR);
            if ($this->root()->requestState !== null) {
                // T-5: inside a request the write is held back and saved with it.
                $this->eval("redis.call('SET', KEYS[1], ARGV[1])\nreturn 1", [$this->key('circuit', $policyName)], [$raw]);

                return;
            }
            $this->command(['SET', $this->key('circuit', $policyName), $raw]);
        });
    }

    public function acquireProbeLease(string $policyName, int $now, int $leaseSeconds): bool
    {
        $this->nonNegativeSemanticTimestamp($now, 'Probe lease caller time');
        $this->positive($leaseSeconds, 'Probe lease duration');
        if ($this->tryIntegerAddition($now, $leaseSeconds) === null) {
            throw new RateLimiterException('Probe lease expiry is not representable.');
        }
        if ($leaseSeconds > intdiv(PHP_INT_MAX, 1000)) {
            throw new RateLimiterException('Probe lease duration exceeds Redis backend expiry representability.');
        }
        $result = $this->eval(self::LEASE, [$this->key('probe', $policyName)], [$now, $leaseSeconds, $now]);
        return $this->binaryFlag($result, 'probe lease response');
    }

    public function blockWithCycleTracking(string $currentKey, ?string $previousKey, int $level, int $durationSeconds, int $now, int $cycleWindowSeconds, int $cycleThreshold, int $pauseSeconds, int $pauseHistoryRetentionSeconds): HardBlockCycleResultDTO
    {
        $this->nonNegativeSemanticTimestamp($now, 'Hard-block caller time');
        foreach ([$durationSeconds, $cycleWindowSeconds, $cycleThreshold, $pauseSeconds, $pauseHistoryRetentionSeconds] as $value) {
            $this->positive($value, 'Hard-block cycle parameter');
        }
        $this->validateHardBlockLevel($level);
        $this->ensureRepresentableAddition($now, $durationSeconds, 'Hard-block expiry');
        $this->ensureRepresentableAddition($now, $cycleWindowSeconds, 'Cycle boundary');
        $this->ensureRepresentableAddition($now, $pauseSeconds, 'Pause expiry');
        $this->ensureRepresentableAddition($now, $pauseHistoryRetentionSeconds, 'Pause retention boundary');
        $this->ensureRepresentableSubtraction($now, $cycleWindowSeconds, 'Cycle boundary');
        $this->ensureRepresentableSubtraction($now, $pauseHistoryRetentionSeconds, 'Pause retention boundary');
        $previousKey = $previousKey === $currentKey ? null : $previousKey;
        $keys = [
            $this->key('cycle', $currentKey),
            $previousKey === null ? '' : $this->key('cycle', $previousKey),
            $this->key('block', $currentKey),
            $previousKey === null ? '' : $this->key('block', $previousKey),
            $this->key('pause', $currentKey),
            $previousKey === null ? '' : $this->key('pause', $previousKey),
        ];
        $result = $this->eval(self::HARD_BLOCK, $keys, [$level, $durationSeconds, $currentKey, $previousKey ?? '', $now, $cycleWindowSeconds, $cycleThreshold, $pauseSeconds, $pauseHistoryRetentionSeconds, '', '', (string) PHP_INT_MAX]);
        $tuple = $this->exactTuple($result, 4, 'hard-block cycle result');
        $newCycle = $this->binaryFlag($tuple[0], 'hard-block cycle flag');
        $cycleCount = $this->canonicalIntegerValue($tuple[1], 'hard-block cycle count');
        $pauseActivated = $this->binaryFlag($tuple[2], 'hard-block pause flag');
        $pauseUntil = $this->canonicalIntegerValue($tuple[3], 'hard-block pauseUntil');
        $this->assertValidCyclePauseReply($newCycle, $cycleCount, $pauseActivated, $pauseUntil, $now, $cycleThreshold, $pauseSeconds, $pauseHistoryRetentionSeconds, 'hard-block cycle result');
        return new HardBlockCycleResultDTO($newCycle, $cycleCount, $pauseActivated, $pauseUntil);
    }

    public function readDecayPauseState(string $currentKey, ?string $previousKey, int $fromTimestamp, int $now): DecayPauseStateDTO
    {
        $this->nonNegativeSemanticTimestamp($fromTimestamp, 'Decay-pause from-timestamp');
        $this->nonNegativeSemanticTimestamp($now, 'Decay-pause caller time');
        $keys = [
            $this->key('cycle', $currentKey),
            $previousKey === null ? '' : $this->key('cycle', $previousKey),
            $this->key('pause', $currentKey),
            $previousKey === null ? '' : $this->key('pause', $previousKey),
        ];
        $result = $this->eval(self::PAUSE_READ, $keys, [$fromTimestamp, $now]);
        $tuple = $this->tuple($result, 2, 'decay pause state');
        return new DecayPauseStateDTO(
            $this->integerValue($tuple[0], 'decay elapsed seconds'),
            $this->integerValue($tuple[1], 'decay active pause'),
        );
    }

    /**
     * Read one coherent current-first K4 lifecycle snapshot.
     *
     * Source selection is PTTL-positive physical Current first (a persistent
     * key with `PTTL == -1` is malformed persisted state; `PTTL <= 0` — absent
     * or finite zero remaining lifetime — falls back to read-only Previous),
     * followed by core/generation/expiry validation and then logical expiry
     * judgement on that selected source. If Current is physically live and
     * structurally valid in those fields but logically expired, the read
     * returns `null` without reselecting Previous and without inspecting
     * lifecycle evidence; a difference between logical expiry and finite
     * physical TTL is not itself corruption. Legacy state with both
     * `generation` and `expiresAt` absent derives its compatibility-read expiry
     * from Redis `PTTL` (DEC-040); generation-less state carrying a valid
     * stored `expiresAt` uses that stored expiry, whereas a present-empty or
     * non-positive `generation` field is malformed persisted state. Lifecycle
     * evidence is inspected only after the selected source passes physical
     * liveness and logical expiry checks; when the Lua script rejects
     * malformed persisted state via `redis.error_reply(...)`, a native
     * exception thrown by the Host `RedisCommandExecutorInterface` is rethrown
     * unchanged (DEC-018, non-backend failure, not wrapped into one exception
     * class — preserving that thrown object's own information without
     * guaranteeing the original Redis server error text was supplied in it),
     * whereas if the executor returns a bare `false` or any other malformed raw
     * Redis reply on this command path, the PHP decoder raises an
     * adapter-generated non-backend `RateLimiterException` that cannot recover
     * original server error text (not `BackendFailureException` and not silent
     * absence; neither outcome proves storage rollback, and inside
     * `transactRequest()` a bare `false` at the outer overlay envelope is an
     * incomplete-overlay failure while a malformed semantic reply after a
     * complete overlay delta follows DEC-051). Stale, expired,
     * active-L2+-hard-block (on Current or Previous), or generation-mismatched
     * structurally valid evidence is omitted from the returned snapshot without
     * mutation and without raising.
     */
    public function readGenerationBoundScoreState(string $currentKey, ?string $previousKey): ?GenerationBoundScoreStateDTO
    {
        return $this->guarded('readGenerationBoundScoreState', fn() => $this->readGenerationBoundScoreStateAtMilliseconds($currentKey, $previousKey, $this->fallbackNowMilliseconds()));
    }

    public function readGenerationBoundScoreStateAt(string $currentKey, ?string $previousKey, int $nowMilliseconds): ?GenerationBoundScoreStateDTO
    {
        return $this->readGenerationBoundScoreStateAtMilliseconds($currentKey, $previousKey, (string) $nowMilliseconds);
    }

    public function readGenerationBoundScoreStateAtMilliseconds(string $currentKey, ?string $previousKey, string $nowMilliseconds): ?GenerationBoundScoreStateDTO
    {
        $keys = [
            $this->key('score', $currentKey),
            $previousKey === null ? '' : $this->key('score', $previousKey),
            $this->key('block', $currentKey),
            $previousKey === null ? '' : $this->key('block', $previousKey),
        ];
        $nowMilliseconds = $this->callerTimeMilliseconds($nowMilliseconds);
        $result = $this->eval(self::LIFECYCLE_READ, $keys, [$nowMilliseconds]);
        if ($result === []) {
            return null;
        }
        $tuple = $this->exactTuple($result, 7, 'generation-bound snapshot');
        if ($tuple[0] === 1 || $tuple[0] === '1') {
            $source = GenerationBoundScoreStateDTO::SOURCE_CURRENT;
        } elseif ($tuple[0] === 2 || $tuple[0] === '2') {
            if ($previousKey === null || $previousKey === $currentKey) {
                throw new RateLimiterException('Malformed generation-bound source.');
            }
            $source = GenerationBoundScoreStateDTO::SOURCE_PREVIOUS;
        } else {
            throw new RateLimiterException('Malformed generation-bound source.');
        }
        $value = $this->canonicalIntegerValue($tuple[1], 'generation-bound score');
        $updatedAt = $this->canonicalIntegerValue($tuple[2], 'generation-bound updatedAt');
        $expiresAt = $this->canonicalIntegerValue($tuple[3], 'generation-bound expiry');
        if ($updatedAt < 0 || $expiresAt <= 0 || $expiresAt < $updatedAt || $this->compareDecimalStrings($expiresAt . '000', $nowMilliseconds) <= 0) {
            throw new RateLimiterException('Malformed generation-bound snapshot timestamps.');
        }
        if ($tuple[4] === '') {
            $generation = null;
        } else {
            $generation = $this->canonicalIntegerValue($tuple[4], 'generation-bound generation');
            if ($generation <= 0) {
                throw new RateLimiterException('Malformed generation-bound generation.');
            }
        }
        $evidence = null;
        if ($tuple[5] !== '' || $tuple[6] !== '') {
            if ($generation === null || ! is_string($tuple[5]) || preg_match('/\A[a-f0-9]{32}\z/D', $tuple[5]) !== 1) {
                throw new RateLimiterException('Malformed generation-bound evidence.');
            }
            $evidenceUntil = $this->canonicalIntegerValue($tuple[6], 'generation-bound evidence expiry');
            if ($evidenceUntil <= 0 || $evidenceUntil !== $expiresAt) {
                throw new RateLimiterException('Malformed generation-bound evidence expiry.');
            }
            $evidence = new PostPunishmentReentryStateDTO($tuple[5], $evidenceUntil);
        }
        return new GenerationBoundScoreStateDTO($source, $value, $updatedAt, $expiresAt, $generation, $evidence);
    }

    /**
     * Apply one Redis-atomic, optimistic generation-bound K4 score mutation.
     *
     * The supplied snapshot fences the current/previous namespace; an
     * ordinary stale snapshot — one that no longer matches the observed
     * state — returns an unapplied DTO, never an exception. That is distinct
     * from structurally malformed persisted state, which always raises an
     * explicit package/state exception before any mutation or clearing, regardless
     * of whether the snapshot also happens to be stale: a missing physical
     * deadline (`PTTL == -1`), a malformed core field, a stored generation
     * present but not a positive integer, a malformed or missing
     * generated-score `expiresAt` (not a positive integer or before
     * `updatedAt`), partial lifecycle evidence, and complete lifecycle
     * evidence attached to a generation-less score are all explicit
     * package/state failures. A difference between a live key's finite
     * physical TTL and its logical `expiresAt` is not itself corruption.
     * Legacy state keeps the remaining TTL its snapshot observed; applied
     * mutations write only current state, advance generation, and invalidate
     * lifecycle evidence. Absent or complete structurally valid evidence
     * follows the normal mutation path.
     *
     * A legacy source without a stored `expiresAt` (both `generation` and
     * `expiresAt` absent) is fenced by its value, `updatedAt`, and absence of
     * generation alone (#160, DEC-016 application note). The expiry the read
     * derived from its remaining life is a reading of the caller's clock, not
     * state: it is neither derived again nor compared here, so a change of
     * that key's TTL alone is not staleness, and the first applied mutation
     * writes the snapshot's `expiresAt` as the score's logical expiry. When a
     * stored `expiresAt` exists on the observed source (generated or
     * generation-less), mutation compares that stored `expiresAt` against the
     * snapshot's `expiresAt` as well. That snapshot expiry must be a canonical
     * positive integer not before the observed `updatedAt`, or the call fails
     * as a contract violation before any write. It has no upper bound:
     * bounding it would need Redis `TIME`, which DEC-016 rules out, so the
     * snapshot is the authority here exactly as it is for a generated score.
     */
    public function mutateGenerationBoundScore(string $currentKey, ?string $previousKey, ?GenerationBoundScoreStateDTO $expectedState, int $ttlSeconds, int $newValue): GenerationBoundScoreMutationDTO
    {
        return $this->guarded('mutateGenerationBoundScore', fn() => $this->mutateGenerationBoundScoreAtMilliseconds($currentKey, $previousKey, $expectedState, $ttlSeconds, $newValue, $this->fallbackNowMilliseconds()));
    }

    public function mutateGenerationBoundScoreAt(string $currentKey, ?string $previousKey, ?GenerationBoundScoreStateDTO $expectedState, int $ttlSeconds, int $newValue, int $nowMilliseconds): GenerationBoundScoreMutationDTO
    {
        return $this->mutateGenerationBoundScoreAtMilliseconds($currentKey, $previousKey, $expectedState, $ttlSeconds, $newValue, (string) $nowMilliseconds);
    }

    public function mutateGenerationBoundScoreAtMilliseconds(string $currentKey, ?string $previousKey, ?GenerationBoundScoreStateDTO $expectedState, int $ttlSeconds, int $newValue, string $nowMilliseconds): GenerationBoundScoreMutationDTO
    {
        $this->positive($ttlSeconds, 'Generation-bound score TTL');
        $nowMilliseconds = $this->callerTimeMilliseconds($nowMilliseconds);
        $expectedSource = match (true) {
            $expectedState === null => '',
            $expectedState->source === GenerationBoundScoreStateDTO::SOURCE_CURRENT => $this->key('score', $currentKey),
            $previousKey === null => "\0missing-previous",
            default => $this->key('score', $previousKey),
        };
        $result = $this->eval(
            self::LIFECYCLE_MUTATE,
            [$this->key('score', $currentKey), $previousKey === null ? '' : $this->key('score', $previousKey), $this->key('reentry-claim', $currentKey)],
            [$expectedSource, $expectedState === null ? '' : $expectedState->value, $expectedState === null ? '' : $expectedState->updatedAt, $expectedState === null || $expectedState->generation === null ? '' : $expectedState->generation, $expectedState === null ? '' : $expectedState->expiresAt, $ttlSeconds, $newValue, (string) PHP_INT_MAX, $nowMilliseconds],
        );
        if (! is_array($result) || ! array_is_list($result)) {
            throw new RateLimiterException('Malformed generation-bound mutation response.');
        }
        if (count($result) === 1 && ($result[0] === 0 || $result[0] === '0')) {
            return new GenerationBoundScoreMutationDTO(false, null);
        }
        $tuple = $this->exactTuple($result, 5, 'generation-bound mutation');
        if (! $this->binaryFlag($tuple[0], 'generation-bound mutation flag')) {
            throw new RateLimiterException('Malformed generation-bound mutation flag.');
        }
        $value = $this->canonicalIntegerValue($tuple[1], 'score value');
        $updatedAt = $this->canonicalIntegerValue($tuple[2], 'updatedAt');
        $expiresAt = $this->canonicalIntegerValue($tuple[3], 'expiresAt');
        $generation = $this->canonicalIntegerValue($tuple[4], 'generation');
        $expectedGeneration = ($expectedState === null || $expectedState->generation === null)
            ? 1
            : $this->tryIntegerAddition($expectedState->generation, 1);
        $expectedExpiry = $expectedState !== null
            ? $expectedState->expiresAt
            : $this->expectedCreateScoreExpiry($nowMilliseconds, $ttlSeconds);
        if (
            ($expectedState !== null && $expectedState->source === GenerationBoundScoreStateDTO::SOURCE_PREVIOUS && $previousKey === null)
            || $value !== $newValue
            || $updatedAt < 0
            || (string) $updatedAt !== CallerTimeMilliseconds::seconds($nowMilliseconds)
            || $expiresAt <= 0
            || $expiresAt < $updatedAt
            || $this->compareDecimalStrings($expiresAt . '000', $nowMilliseconds) <= 0
            || $expectedExpiry === null
            || $expiresAt !== $expectedExpiry
            || $expectedGeneration === null
            || $generation !== $expectedGeneration
        ) {
            throw new RateLimiterException('Malformed generation-bound mutation state.');
        }
        return new GenerationBoundScoreMutationDTO(true, new GenerationBoundScoreStateDTO(GenerationBoundScoreStateDTO::SOURCE_CURRENT, $value, $updatedAt, $expiresAt, $generation));
    }

    /**
     * Atomically publish DEC-003 cycle/pause state, an L2+ hard block, and K4
     * lifecycle evidence for the expected generation.
     *
     * Publication requires a Current generated score as its source; Previous
     * is historical, read-only input and is never itself published from.
     * `$expectedGeneration`, `$level` (L2+), and every
     * duration/window/threshold/pause/retention parameter are validated as
     * explicit contract preconditions before any Redis access.
     *
     * The caller's time owns the publication timestamps (#153 phase 2): this
     * method uses the store's fallback clock, the caller-time variant the
     * request's own time. Source-race
     * semantics distinguish ordinary optimistic conflict from structural
     * corruption: structural validation of the persisted state always runs
     * first. When a Current score exists, its generation, core fields,
     * expiry, and lifecycle evidence are validated structurally before any
     * comparison against `$expectedGeneration`; a structurally valid
     * generation that simply does not match `$expectedGeneration` then
     * returns an ordinary unapplied transition with no partial write — never
     * a backend-health failure. When no Current score exists, the absence of
     * any live source and a structurally valid Previous (generated or
     * legacy) are the same ordinary unapplied conflict, because Previous is
     * read-only history rather than a publishable source, not because
     * anything is wrong; Previous is left untouched either way. Only
     * structurally malformed persisted state raises an explicit package/state
     * failure instead of a conflict: a Current persisted without a physical
     * deadline (`PTTL == -1`), a stored Current generation present but not a
     * positive integer, a malformed core score field, a missing or malformed
     * `expiresAt` (not a positive integer or before `updatedAt`), partial
     * lifecycle evidence, a generation-less legacy score carrying complete
     * lifecycle evidence, and — only when Current is physically absent
     * (`PTTL == -2`) — a Previous persisted without a physical deadline
     * (`PTTL == -1`). A difference between a live key's finite physical TTL
     * and its logical `expiresAt` is not itself corruption. Unlike read and
     * mutation (`PTTL <= 0` fallback), publication enters Previous structural
     * validation only on Current `PTTL == -2`: `PTTL == -1` fails explicitly
     * and `PTTL == 0` stays on Current's field, evidence, generation, and
     * logical-expiry checks rather than inspecting Previous. When Current is
     * absent (`PTTL == -2`), Previous is inspected only if physically live
     * (`PTTL > 0`; a persistent Previous with `PTTL == -1` fails explicitly,
     * whereas `PTTL == 0` or absent Previous is not live and returns an
     * ordinary conflict). Unlike Current — which requires both `generation`
     * and `expiresAt` to be publishable — a physically live Previous may be a
     * structurally valid legacy score (absent `generation`, with absent or
     * valid `expiresAt` and no lifecycle evidence), still returning an ordinary
     * conflict while malformed live Previous state fails explicitly.
     *
     * An applied transition couples the block, cycle/pause accounting, score
     * expiry, and lifecycle evidence. When a stronger or same-level-longer
     * live Current hard block is retained without downgrade, the returned
     * `block` reflects that actual retained persisted block from the same
     * atomic primitive rather than the requested candidate. When the resolved Current source
     * already carries valid lifecycle evidence for this exact generation
     * (its `validUntil` still equals the score's authoritative expiry), the
     * existing lifecycle identity is preserved rather than replaced by
     * `$proposedLifecycleId`; a publication for a new generation always
     * establishes a new identity. The separate public claim owns the
     * one-shot marker.
     */
    public function blockWithPunishmentLifecycleTracking(string $currentKey, ?string $previousKey, int $expectedGeneration, string $proposedLifecycleId, int $level, int $durationSeconds, int $cycleWindowSeconds, int $cycleThreshold, int $pauseSeconds, int $pauseHistoryRetentionSeconds): PunishmentLifecycleTransitionDTO
    {
        return $this->guarded('blockWithPunishmentLifecycleTracking', fn() => $this->blockWithPunishmentLifecycleTrackingAt($currentKey, $previousKey, $expectedGeneration, $proposedLifecycleId, $level, $durationSeconds, $cycleWindowSeconds, $cycleThreshold, $pauseSeconds, $pauseHistoryRetentionSeconds, $this->fallbackNow()));
    }

    public function blockWithPunishmentLifecycleTrackingAt(string $currentKey, ?string $previousKey, int $expectedGeneration, string $proposedLifecycleId, int $level, int $durationSeconds, int $cycleWindowSeconds, int $cycleThreshold, int $pauseSeconds, int $pauseHistoryRetentionSeconds, int $now): PunishmentLifecycleTransitionDTO
    {
        $now = $this->callerTime($now);
        $this->validatePunishmentLifecycleParameters($expectedGeneration, $level, $durationSeconds, $cycleWindowSeconds, $cycleThreshold, $pauseSeconds, $pauseHistoryRetentionSeconds);
        $id = preg_match('/\A[a-f0-9]{32}\z/D', $proposedLifecycleId) === 1 ? $proposedLifecycleId : bin2hex(random_bytes(16));
        $previousKey = $previousKey === $currentKey ? null : $previousKey;
        $keys = [
            $this->key('cycle', $currentKey), $previousKey === null ? '' : $this->key('cycle', $previousKey),
            $this->key('block', $currentKey), $previousKey === null ? '' : $this->key('block', $previousKey),
            $this->key('pause', $currentKey), $previousKey === null ? '' : $this->key('pause', $previousKey),
            $this->key('score', $currentKey), $previousKey === null ? '' : $this->key('score', $previousKey),
        ];
        $result = $this->eval(self::HARD_BLOCK, $keys, [$level, $durationSeconds, $currentKey, $previousKey ?? '', $now, $cycleWindowSeconds, $cycleThreshold, $pauseSeconds, $pauseHistoryRetentionSeconds, $expectedGeneration, $id, (string) PHP_INT_MAX]);
        if (! $this->publicationInputsWithinLuaExactDomain($now, $durationSeconds, $cycleWindowSeconds, $pauseSeconds, $pauseHistoryRetentionSeconds)) {
            throw new RateLimiterException('Malformed punishment lifecycle transition response.');
        }
        if (! is_array($result) || ! array_is_list($result)) {
            throw new RateLimiterException('Malformed punishment lifecycle transition response.');
        }
        if (count($result) === 1 && ($result[0] === 0 || $result[0] === '0')) {
            return new PunishmentLifecycleTransitionDTO(false, null, null, null);
        }
        $tuple = $this->exactTuple($result, 10, 'punishment lifecycle transition');
        if (! $this->binaryFlag($tuple[5], 'punishment lifecycle transition flag')) {
            throw new RateLimiterException('Malformed punishment lifecycle transition flag.');
        }
        $newCycle = $this->binaryFlag($tuple[0], 'cycle flag');
        $cycleCount = $this->canonicalIntegerValue($tuple[1], 'cycle count');
        $pauseActivated = $this->binaryFlag($tuple[2], 'pause flag');
        $pauseUntil = $this->canonicalIntegerValue($tuple[3], 'pause expiry');
        $blockExpiry = $this->canonicalIntegerValue($tuple[4], 'block expiry');
        $actualId = $tuple[6];
        $scoreExpiry = $this->canonicalIntegerValue($tuple[7], 'score expiry');
        $publishedGeneration = $this->canonicalIntegerValue($tuple[8], 'lifecycle generation');
        $blockLevel = $this->canonicalIntegerValue($tuple[9], 'block level');
        $this->assertValidCyclePauseReply($newCycle, $cycleCount, $pauseActivated, $pauseUntil, $now, $cycleThreshold, $pauseSeconds, $pauseHistoryRetentionSeconds, 'punishment lifecycle transition');
        $requestedBlockExpiry = $this->tryIntegerAddition($now, $durationSeconds);
        if (
            ! is_string($actualId)
            || preg_match('/\A[a-f0-9]{32}\z/D', $actualId) !== 1
            || $blockExpiry <= $now
            || $this->compareDecimalStrings((string) $blockExpiry, '9223372036854775') > 0
            || $scoreExpiry <= $now
            || $publishedGeneration !== $expectedGeneration
            || $blockLevel < $level
            || $blockLevel > 6
            || ($blockLevel === $level && ($requestedBlockExpiry === null || $blockExpiry < $requestedBlockExpiry))
            || ($newCycle && (
                $blockLevel !== $level
                || $requestedBlockExpiry === null
                || $blockExpiry !== $requestedBlockExpiry
                || $this->compareDecimalStrings($this->addDecimalStrings((string) $now, (string) $cycleWindowSeconds), CallerTimeMilliseconds::MAXIMUM) > 0
            ))
        ) {
            throw new RateLimiterException('Malformed punishment lifecycle transition state.');
        }
        $cycle = new HardBlockCycleResultDTO($newCycle, $cycleCount, $pauseActivated, $pauseUntil);
        return new PunishmentLifecycleTransitionDTO(true, $cycle, new BlockStateDTO($blockLevel, $blockExpiry), new PostPunishmentReentryStateDTO($actualId, $scoreExpiry));
    }

    /**
     * Atomically record the Current-only one-shot claim marker for complete
     * lifecycle evidence after all active blocks (L1–L6) have ended.
     *
     * Before score selection, both supplied block keys (Current and Previous)
     * are checked: a persistent block key (`PTTL == -1`) fails explicitly,
     * absent or expired finite-TTL block keys (`PTTL == -2` or `PTTL == 0`) are
     * skipped without inspecting hash fields, physically live blocks
     * (`PTTL > 0`) have their hash fields validated, and any live L1–L6 block
     * suppresses the claim (`false`). For score selection, physically live
     * Current (`PTTL > 0`) is selected first, persistent Current (`PTTL == -1`)
     * fails explicitly before any fallback, and non-persistent non-positive
     * Current (`PTTL == -2` or `PTTL == 0`) falls back to read-only Previous
     * (where persistent Previous `PTTL == -1` also fails explicitly). Absent,
     * stale, logically expired (which returns `false` before inspecting
     * lifecycle evidence), generation-mismatched, or replayed evidence returns
     * `false` without changing score, generation, block, or cycle state.
     * Structural corruption on inspected state (malformed live blocks,
     * persistent keys, generated state without authoritative expiry, or
     * partial/malformed inspected evidence) triggers Lua
     * `redis.error_reply(...)`: if the Host `RedisCommandExecutorInterface`
     * throws a native exception for that Redis server error it is rethrown
     * unchanged under DEC-018 (preserving that thrown object's own information
     * without guaranteeing the original Redis server error text was supplied in
     * it), whereas if the executor returns a bare `false` or any other
     * malformed raw Redis reply on this command path the PHP decoder raises an
     * adapter-generated non-backend `RateLimiterException` that cannot recover
     * original server error text (neither outcome proves storage rollback, and
     * inside `transactRequest()` a bare `false` at the outer overlay envelope
     * is an incomplete-overlay failure while a malformed semantic reply after a
     * complete overlay delta follows DEC-051); when read-only Previous score
     * is selected as the source (and distinct from Current), any retained
     * Previous claim marker is also inspected read-only (with the same
     * malformed/inconsistent marker validation, and returning `false` without
     * modifying Previous or creating a Current marker when that identity was
     * already claimed before rotation), while writes target only the separate
     * Current-only claim marker when the claim succeeds (it is not deleted on
     * success).
     */
    public function claimPostPunishmentReentry(string $currentKey, ?string $previousKey, string $lifecycleId): bool
    {
        return $this->guarded('claimPostPunishmentReentry', fn() => $this->claimPostPunishmentReentryAtMilliseconds($currentKey, $previousKey, $lifecycleId, $this->fallbackNowMilliseconds()));
    }

    public function claimPostPunishmentReentryAt(string $currentKey, ?string $previousKey, string $lifecycleId, int $nowMilliseconds): bool
    {
        return $this->claimPostPunishmentReentryAtMilliseconds($currentKey, $previousKey, $lifecycleId, (string) $nowMilliseconds);
    }

    public function claimPostPunishmentReentryAtMilliseconds(string $currentKey, ?string $previousKey, string $lifecycleId, string $nowMilliseconds): bool
    {
        $keys = [
            $this->key('score', $currentKey),
            $previousKey === null ? '' : $this->key('score', $previousKey),
            $this->key('block', $currentKey),
            $previousKey === null ? '' : $this->key('block', $previousKey),
            $this->key('reentry-claim', $currentKey),
            $previousKey === null ? '' : $this->key('reentry-claim', $previousKey),
        ];
        $claimed = $this->binaryFlag($this->eval(self::LIFECYCLE_CLAIM, $keys, [$lifecycleId, $this->callerTimeMilliseconds($nowMilliseconds)]), 're-entry claim');
        if ($claimed && preg_match('/\A[a-f0-9]{32}\z/D', $lifecycleId) !== 1) {
            throw new RateLimiterException('Malformed re-entry claim response.');
        }

        return $claimed;
    }

    public function reserveAdmission(AdmissionReservationRequestDTO $request, int $now): AdmissionReservationResultDTO
    {
        return $this->admission()->reserve($request, $now);
    }

    public function applyAdmissionOutcome(AdmissionOutcomeDTO $outcome, int $now): void
    {
        $this->admission()->applyOutcome($outcome, $now);
    }

    public function rebindAdmissionConfig(string $budgetGroup, AdmissionSharedConfigDTO $config): void
    {
        $this->admission()->rebindConfig($budgetGroup, $config);
    }

    public function readAdmissionFence(string $key, ?string $previousKey): int
    {
        return $this->admission()->readFence($key, $previousKey);
    }

    public function bumpAdmissionFence(string $key, ?string $previousKey): int
    {
        return $this->admission()->bumpFence($key, $previousKey);
    }

    public function readBindingEpoch(string $key): int
    {
        return $this->admission()->readEpoch($key);
    }

    public function bumpBindingEpoch(string $key): int
    {
        return $this->admission()->bumpEpoch($key);
    }

    public function claimAdmissionPermit(
        string $permitId,
        string $lane,
        string $subject,
        string $operation,
        AdmissionOutcomeKindEnum $outcome,
        int $now,
    ): AdmissionPermitClaimEnum {
        return $this->admission()->claimPermit($permitId, $lane, $subject, $operation, $outcome, $now);
    }

    public function claimAdmissionPermitWithOutcome(
        string $lane,
        string $subject,
        string $operation,
        AdmissionOutcomeDTO $outcome,
        int $now,
    ): AdmissionPermitClaimEnum {
        // DEC-036 / DEC-051 item 9 (superseding DEC-037 item 7): the claim and the admission effects of an outcome are one atomic command of their own. It is
        // never held back by a request overlay, so it stays claimed when the evaluation after it is rejected or recalculated,
        // also while the request holds a circuit recovery step (#258). The caller applies it once per request.
        return $this->outcomeAdmission()->claimAdmissionPermitWithOutcome($lane, $subject, $operation, $outcome, $now);
    }

    private function outcomeAdmission(): RedisAdmissionOperations
    {
        return $this->outcomeAdmission ??= new RedisAdmissionOperations(
            new CallableRedisCommandExecutor(fn(array $command): mixed => $this->command($command)),
            $this->namespace,
        );
    }

    private function admission(): RedisAdmissionOperations
    {
        // The admission scripts go through the same request overlay as the store scripts while a request is held.
        return $this->admission ??= new RedisAdmissionOperations(
            new CallableRedisCommandExecutor(fn(array $command): mixed => $this->guarded('admission', fn(): mixed => $this->executeInRequestWhenHeld($command))),
            $this->namespace,
        );
    }

    /**
     * @param non-empty-list<int|string|float> $command
     */
    private function executeInRequestWhenHeld(array $command): mixed
    {
        if ($this->root()->requestState === null || $command[0] !== 'EVAL' || ! is_string($command[1] ?? null) || ! is_int($command[2] ?? null)) {
            return $this->command($command);
        }
        $keys = array_map('strval', array_slice($command, 3, $command[2]));
        $args = array_slice($command, 3 + $command[2]);

        return $this->evalInRequest($command[1], $keys, $args);
    }

    /**
     * Healthy only for a supported PING reply representation (DEC-018).
     *
     * BackendFailureException is unhealthy; every other throwable propagates
     * unchanged.
     */
    public function isHealthy(): bool
    {
        try {
            return $this->pingReplyIsHealthy($this->command(['PING']));
        } catch (BackendFailureException) {
            return false;
        }
    }

    /**
     * Official Redis adapter interpretation of the native PING reply: a string
     * client returns 'PONG'; ext-redis rawCommand() returns bool(true) for the
     * status reply. Strict identity only, never truthiness (DEC-018).
     */
    private function pingReplyIsHealthy(mixed $reply): bool
    {
        return $reply === 'PONG' || $reply === true;
    }

    /**
     * Strict parser for the CIRCUIT_READ tagged reply. Only the exact tuples
     * ['absent'], ['value', string], and ['error', string] are accepted. A
     * Redis command error is an explicit package failure: never absent state,
     * never BackendFailureException (DEC-015).
     */
    private function circuitReadResult(mixed $reply): ?string
    {
        if (is_array($reply) && array_is_list($reply) && $reply !== []) {
            $count = count($reply);
            if ($reply[0] === 'absent' && $count === 1) {
                return null;
            }
            if ($reply[0] === 'value' && $count === 2 && is_string($reply[1])) {
                return $reply[1];
            }
            if ($reply[0] === 'error' && $count === 2 && is_string($reply[1])) {
                throw new RateLimiterException('Redis rejected the circuit-breaker state read: ' . $reply[1]);
            }
        }
        throw new RateLimiterException('Malformed circuit-breaker response.');
    }

    private function key(string $family, string $logical): string
    {
        if ($this->layout === self::LAYOUT_E1) {
            if (! isset(self::E1_FAMILIES[$family])) {
                throw new RateLimiterException('An E1 key is not stored in this family.');
            }
            if (! E1AccountScopeKeyDeriver::hasKeyForm($logical)) {
                throw new RateLimiterException('The E1 keyspace accepts only E1 keys.');
            }

            return self::E1_PREFIX . ':' . hash('sha256', $this->namespace) . ':' . $family . ':' . hash('sha256', $logical);
        }

        return self::PREFIX . ':' . hash('sha256', $this->namespace) . ':' . $family . ':' . hash('sha256', $logical);
    }

    /**
     * @param list<string> $keys
     * @param list<int|string|float> $args
     */
    private function eval(string $script, array $keys, array $args): mixed
    {
        // DEC-041: admitted before the held request state is read, so an independent call cannot observe it.
        return $this->guarded('eval', function () use ($script, $keys, $args): mixed {
            if ($this->root()->requestState !== null) {
                return $this->evalInRequest($script, $keys, $args);
            }
            /** @var non-empty-list<int|string|float> $command */
            $command = array_merge(['EVAL', $script, count($keys)], $keys, $args);

            return $this->command($command);
        });
    }

    /**
     * Implements `RequestAtomicStoreInterface::transactRequest()`; the guarantees stated there all apply.
     *
     * Limits of this store, which belong to it and not to the interface (DEC-051, successor of DEC-037):
     *
     * - At most 32 evaluations of `$evaluate`.
     * - A random pause between evaluations that grows to 16 milliseconds.
     * - At most `requestRetryBudgetMilliseconds` (constructor argument, default 500) of recalculating, measured on a
     *   monotonic clock from the first conflict. A request always gets a second evaluation, even when the budget is
     *   already spent, and the budget is checked only before a further evaluation: an evaluation that has started
     *   runs to its end.
     *
     * A conflict is a commit that finds a read state changed, or an error from `$evaluate` over state that is no
     * longer current, provided no operational backend failure was recorded by the transaction during `$evaluate`
     * before the save. A failure recorded during that evaluation prevents state verification, re-evaluation and
     * sending the save even if the callback catches it: a later exception that ends the callback is thrown unchanged;
     * a normal callback return instead throws the first recorded backend failure. A connection failure during `PING`
     * is not recorded by the transaction: `isHealthy()` returns false and keeps its failed-health-check semantics
     * (DEC-018). This pre-save refusal does not cover a failure while awaiting a commit reply, whose outcome can be
     * unknown as described below.
     * A non-backend error from overlay dispatch or reply/delta import leaves that step's reads unproven (DEC-051).
     * Delta import is all-or-none. A normal callback return throws the first such unchanged error without verify,
     * retry or commit, even with no held writes; an observed backend failure takes precedence as above. If an error
     * ends the callback, a verified conflict in the previously trusted held set may still retry within the bounds.
     * Empty state or verify=1 throws that callback error unchanged and does not prove the failed step's unknown
     * reads current. Verify accepts only 0/'0' as conflict and 1/'1' as unchanged; any other reply throws
     * `RateLimiterException('Malformed request verify response.')` without retry. When verification is reached,
     * its own error (including an executor's unchanged Throwable) takes precedence. Pre-dispatch validation and semantic PHP
     * validation after a complete delta do not mark the request merely because they throw. Root/E1/nested/admission
     * overlay operations share the marker, cleared at each outer attempt and exit; a root clone starts clean.
     *
     * When either bound is reached none of the held writes are saved and `RateLimitConcurrencyException` is thrown.
     * An error over current state, and any `BackendFailureException`, ends the call at once and is thrown as it
     * was raised. Whether held writes were saved depends on when a `BackendFailureException` occurred: during the
     * evaluation the overlay scripts only read and buffer held writes, so none of the held writes are saved, and a
     * save that never reached Redis saves none of them; but the commit is one script that Redis applies atomically,
     * so a failure while awaiting its reply can follow a held save that was applied in full. The outcome of that commit
     * is then unknown to the caller; it is never a partial held save (`RequestAtomicityRecoveryOutageRedisTest` covers
     * both cases).
     *
     * Independent admission permit claim and outcome settlement (`claimAdmissionPermitWithOutcome()`, DEC-036 /
     * DEC-051 item 9) executes directly outside the request overlay even while a request is held: if committed, it is
     * not rolled back by a later rejection, conflict, or retry exhaustion, and is not repeated by engine re-evaluation.
     * No general rollback guarantee exists for other runtime Redis errors (such as OOM or read-only replicas) once
     * commit writes begin.
     *
     * A request with held writes is refused with a `request commit: … expiry beyond the exactly readable range …` error reply, and none of the held writes are saved, when
     * any key it read has a physical expiry at or above 2^53 milliseconds (DEC-045): Lua reads `PEXPIRETIME` as a double, which cannot hold that expiry
     * to the millisecond, so a key read under it can be neither saved back literally nor proven unchanged. The refusal comes after the fingerprint
     * comparison, so a key whose state changed is still a conflict first (DEC-051, superseding DEC-037), and before the write plan is validated and its first write.
     * Reads, including the legacy lifecycle read (DEC-040), and a request that writes nothing are not affected. Any smaller expiry, and a key without
     * one, is saved exactly as it was.
     *
     * A Redis ACL refusal of a command of the save is raised before the first write as a `NOPERM request commit: …` error reply (DEC-042): a
     * server error reply, not a `BackendFailureException`, never retried here, with none of the held writes saved.
     *
     * @template T
     * @param callable(): T $evaluate
     * @return T
     * @throws RateLimitConcurrencyException when 32 evaluations or the time budget were used without a save
     */
    public function transactRequest(callable $evaluate): mixed
    {
        // DEC-041: admitted before the callback runs and before the held request state is inspected, whether or not a request is
        // open, so a direct transaction without writes (which sends no command) cannot slip past the command-level check.
        return $this->guarded('transactRequest', fn(): mixed => $this->runRequest($evaluate));
    }

    private function runRequest(callable $evaluate): mixed
    {
        if ($this->root()->requestState !== null) {
            return $evaluate();
        }

        // The monotonic sample stays as hrtime() returns it: where PHP_INT_SIZE is 4 it is a float, and a native-integer
        // cast of it wraps, so the elapsed time against a later uncast sample would be meaningless (#217).
        $retryingSince = null;
        for ($attempt = 0; $attempt < self::REQUEST_ATTEMPTS; $attempt++) {
            if ($retryingSince !== null && $attempt > 1 && $this->retryBudgetSpent($retryingSince)) {
                break;
            }
            $this->root()->requestState = [];
            $this->root()->requestBackendFailure = null;
            $this->root()->requestOverlayFailure = null;
            try {
                $result = $evaluate();
                $lost = $this->lostBackend();
                if ($lost !== null) {
                    // A step lost the backend and went on without it (the circuit breaker keeps its own state in
                    // memory then): what the request holds is incomplete, so none of it is saved.
                    throw $lost;
                }
                $incomplete = $this->incompleteOverlay();
                $state = $this->heldRequestState();
            } catch (BackendFailureException $exception) {
                throw $exception;
            } catch (OverlappingRequestException $exception) {
                // DEC-041: an overlapping call is refused, never retried and never classified as a conflict over stale state.
                throw $exception;
            } catch (\Throwable $exception) {
                if ($this->lostBackend() !== null) {
                    // An observed backend failure forbids conflict retry; preserve the later callback error's provenance.
                    throw $exception;
                }
                $state = $this->heldRequestState();
                $this->root()->requestState = null;
                // A step that read keys at different moments can see a combination no single moment held and
                // report it as malformed. Only a conflict in trusted held state justifies retry; verify=1 cannot
                // prove the unknown reads of an incomplete step current, so the callback's error still reaches its caller.
                if ($state !== [] && ! $this->root()->requestStateIsCurrent($state)) {
                    $retryingSince ??= hrtime(true);
                    $this->backOff($attempt);
                    continue;
                }

                throw $exception;
            } finally {
                $this->root()->requestState = null;
                $this->root()->requestOverlayFailure = null;
            }
            if ($incomplete !== null) {
                // Outside the callback catch path: a normal return cannot turn an incomplete attempt into conflict retry.
                throw $incomplete;
            }
            if ($this->commitRequest($state)) {
                return $result;
            }
            $retryingSince ??= hrtime(true);
            $this->backOff($attempt);
        }

        throw new RateLimitConcurrencyException('Request state kept changing; the request was not saved.');
    }

    /**
     * Run one store script against the request overlay: no write reaches Redis,
     * and the changed or newly read key states are published together after the complete delta validates.
     * The outer reply must be an exact 2-element list `[deltaJson, innerResult]` (D68); `deltaJson` is decoded with
     * `$associative = false` so non-empty JSON objects (including sequential numeric keys) and object-shaped pairs are
     * rejected while empty `{}`/`[]` deltas remain valid, every pair key must be declared in `$keys` and unique within
     * the delta, and an internal `{"incomplete":true}` marker from a `pcall`-wrapped live-load failure (D67) raises an
     * adapter-constructed non-backend `RateLimiterException` without importing any delta (distinct from an executor-thrown
     * exception, which propagates unchanged per DEC-018). Dispatch or import failures retain the same first Throwable for this
     * outer attempt (DEC-051); pre-dispatch serialization is outside that boundary. Backend failure keeps its separate
     * first-backend precedence.
     *
     * @param list<string> $keys
     * @param list<int|string|float> $args
     */
    private function evalInRequest(string $script, array $keys, array $args): mixed
    {
        $held = [];
        foreach (array_unique($keys) as $key) {
            if (isset($this->root()->requestState[$key])) {
                $held[] = [$key, $this->root()->requestState[$key]];
            }
        }
        /** @var non-empty-list<int|string|float> $command */
        $command = array_merge(
            ['EVAL', RedisRequestOverlay::wrap($script), count($keys)],
            $keys,
            $args,
            [json_encode($held, JSON_THROW_ON_ERROR)],
        );
        try {
            $reply = $this->command($command);
            if (! is_array($reply) || ! array_is_list($reply) || count($reply) !== 2 || ! is_string($reply[0])) {
                throw new RateLimiterException('Malformed request overlay response.');
            }
            // Decode with associative=false to preserve JSON array vs JSON object distinction (D68).
            $decoded = json_decode($reply[0], false, 512, JSON_THROW_ON_ERROR);
            if ($decoded instanceof \stdClass) {
                $props = get_object_vars($decoded);
                if ($props === ['incomplete' => true]) {
                    $inner = $reply[1];
                    if (is_array($inner) && array_is_list($inner) && count($inner) === 2 && $inner[0] === 'error' && is_string($inner[1])) {
                        throw new RateLimiterException($inner[1]);
                    }
                    throw new RateLimiterException('Incomplete request overlay read set.');
                }
                if ($props !== []) {
                    throw new RateLimiterException('Malformed request overlay changes.');
                }
                $changes = [];
            } elseif (is_array($decoded)) {
                $changes = $decoded;
            } else {
                throw new RateLimiterException('Malformed request overlay changes.');
            }
            // Publish only a completely validated delta. Its valid prefix is not a trusted read set on failure.
            $allowedKeys = array_flip($keys);
            $seenKeys = [];
            $next = $this->heldRequestState();
            foreach ($changes as $change) {
                if (
                    ! is_array($change)
                    || count($change) !== 2
                    || ! is_string($change[0] ?? null)
                    || ! is_string($change[1] ?? null)
                    || ! isset($allowedKeys[$change[0]])
                    || isset($seenKeys[$change[0]])
                ) {
                    throw new RateLimiterException('Malformed request overlay change.');
                }
                $seenKeys[$change[0]] = true;
                $next[$change[0]] = $change[1];
            }
            $this->root()->requestState = $next;

            return $reply[1];
        } catch (BackendFailureException $exception) {
            $this->root()->requestBackendFailure ??= $exception;

            throw $exception;
        } catch (\Throwable $exception) {
            $this->root()->requestOverlayFailure ??= $exception;

            throw $exception;
        }
    }

    /** T-5: read through a method because steps of the evaluation set it behind the caller's back. */
    private function lostBackend(): ?BackendFailureException
    {
        return $this->root()->requestBackendFailure;
    }

    /** Read through a method because evaluation steps can record this failure behind the caller's back. */
    private function incompleteOverlay(): ?\Throwable
    {
        return $this->root()->requestOverlayFailure;
    }

    /** @return array<string, string> */
    private function heldRequestState(): array
    {
        return $this->root()->requestState ?? [];
    }

    /**
     * Pause a random moment before a request is calculated again, so requests that conflicted do not conflict again
     * in step. The pause grows with the attempt up to 16 ms.
     */
    private function backOff(int $attempt): void
    {
        usleep(random_int(0, 500 * (1 << min($attempt, 5))));
    }

    private function retryBudgetSpent(int|float $startedAt): bool
    {
        return (hrtime(true) - $startedAt) / 1_000_000 >= $this->requestRetryBudgetMilliseconds;
    }

    /**
     * Whether the supplied trusted held set still matches its read fingerprints. Writes nothing.
     * It need not include unknown reads of an incomplete step. Only 1/'1' means unchanged and 0/'0'
     * proves a conflict; any other reply is refused without retry. Executor errors propagate unchanged.
     *
     * @param array<string, string> $state
     */
    private function requestStateIsCurrent(array $state): bool
    {
        $held = [];
        foreach ($state as $key => $json) {
            $held[] = [$key, $json];
        }
        $result = $this->eval(RedisRequestOverlay::commitScript(), array_map('strval', array_keys($state)), [json_encode($held, JSON_THROW_ON_ERROR), 'verify']);

        if ($result === 1 || $result === '1') {
            return true;
        }
        if ($result === 0 || $result === '0') {
            return false;
        }

        throw new RateLimiterException('Malformed request verify response.');
    }

    /**
     * Save a finished request over a complete trusted read set (DEC-051).
     *
     * No commit command is sent when no held key is dirty; otherwise one script
     * compares every key the request read, checks write-plan ACL and expiry
     * preconditions before the first write (DEC-042, DEC-045), returns `false`
     * on verified conflict without writing, and applies all dirty entries in
     * one batch when all read keys still match. No rollback is promised if
     * Redis errors after writes begin, and a lost commit reply leaves an
     * unknown outcome.
     *
     * @param array<string, string> $state
     */
    private function commitRequest(array $state): bool
    {
        $changed = false;
        foreach ($state as $json) {
            $entry = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($entry) && ($entry['d'] ?? 0) === 1) {
                $changed = true;
                break;
            }
        }
        if (! $changed) {
            return true;
        }

        $held = [];
        foreach ($state as $key => $json) {
            $held[] = [$key, $json];
        }
        $result = $this->eval(RedisRequestOverlay::commitScript(), array_map('strval', array_keys($state)), [json_encode($held, JSON_THROW_ON_ERROR)]);
        if ($result === 1 || $result === '1') {
            return true;
        }
        if ($result === 0 || $result === '0') {
            return false;
        }

        throw new RateLimiterException('Malformed request commit response.');
    }

    /**
     * Preserve the executor's explicit failure provenance. A Host executor
     * must raise BackendFailureException for a known operational outage;
     * unknown throwables, server replies, and malformed protocol/state errors
     * remain unchanged rather than being reclassified here.
     *
     * @param non-empty-list<int|string|float> $command
     */
    private function command(array $command): mixed
    {
        // DEC-041: every Redis command is admitted first (a direct capability call is a short-lived owner for the command), and
        // the executor is a Host crossing of the owning call.
        return $this->guarded('command', fn(): mixed => OwnershipRegistry::crossing($this->root(), function () use ($command): mixed {
            try {
                return $this->redis->execute($command);
            } catch (BackendFailureException $exception) {
                throw $exception;
            }
        }));
    }

    /** DEC-017 and #215: the caller's time in milliseconds is a canonical non-negative decimal within Lua's exact range. */
    private function callerTimeMilliseconds(string $milliseconds): string
    {
        return CallerTimeMilliseconds::validate($milliseconds);
    }

    /** DEC-017: the caller's semantic time is a non-negative Unix timestamp. */
    private function callerTime(int $now): int
    {
        $this->nonNegativeSemanticTimestamp($now, 'Caller time');

        return $now;
    }

    /** The time of an existing contract method called directly: the store's clock, never Redis `TIME`. */
    private function fallbackNow(): int
    {
        // DEC-041: the store's own clock is a Host crossing of the call that owns this store (the owner is taken by the caller first).
        return OwnershipRegistry::crossing($this->root(), fn(): int => $this->fallbackClock->now()->getTimestamp());
    }

    /** The same fallback time, in milliseconds, for the operations that derive millisecond lifetimes. */
    private function fallbackNowMilliseconds(): string
    {
        return CallerTimeMilliseconds::fromInstant(OwnershipRegistry::crossing($this->root(), fn(): \DateTimeImmutable => $this->fallbackClock->now()));
    }

    private function positive(int $value, string $label): void
    {
        if ($value <= 0) {
            throw new RateLimiterException($label . ' must be positive.');
        }
    }

    /**
     * D48 / DEC-017: enforce the same circuit-breaker state value domain on
     * write paths as {@see self::decodeCircuitState()} enforces on load.
     */
    private function validateCircuitStateForWrite(CircuitBreakerStateDTO $state): void
    {
        if (! in_array($state->status, ['CLOSED', 'OPEN', 'HALF_OPEN'], true)) {
            throw new RateLimiterException('Malformed circuit-breaker status.');
        }
        foreach ([$state->lastFailure, $state->openSince, $state->lastSuccess, $state->failClosedUntil] as $timestamp) {
            if ($timestamp < 0) {
                throw new RateLimiterException('Circuit-breaker timestamps must be non-negative Unix timestamps.');
            }
        }
        $this->validateCircuitTimestampList($state->failures);
        $this->validateCircuitTimestampList($state->reEntries);
    }

    /**
     * @param array<mixed> $timestamps
     */
    private function validateCircuitTimestampList(array $timestamps): void
    {
        foreach ($timestamps as $timestamp) {
            if (! is_int($timestamp) || $timestamp < 0) {
                throw new RateLimiterException('Circuit-breaker timestamps must be non-negative Unix timestamps.');
            }
        }
    }

    /**
     * DEC-017: every circuit-breaker temporal field is a non-negative Unix
     * timestamp; `0` stays valid where circuit semantics already use it.
     */
    private function circuitTimestampsNonNegative(CircuitBreakerStateDTO $state): bool
    {
        foreach ([$state->lastFailure, $state->openSince, $state->lastSuccess, $state->failClosedUntil, ...$state->failures, ...$state->reEntries] as $timestamp) {
            if ($timestamp < 0) {
                return false;
            }
        }
        return true;
    }

    /**
     * DEC-017: a semantic Unix timestamp is non-negative.
     */
    private function nonNegativeSemanticTimestamp(int $value, string $label): void
    {
        if ($value < 0) {
            throw new RateLimiterException($label . ' must be a non-negative Unix timestamp.');
        }
    }

    private function ensureRepresentableAddition(int $left, int $right, string $label): void
    {
        if ($this->tryIntegerAddition($left, $right) === null
            || $left < -self::LUA_EXACT_INTEGER_MAX
            || $left > self::LUA_EXACT_INTEGER_MAX
            || $right < -self::LUA_EXACT_INTEGER_MAX
            || $right > self::LUA_EXACT_INTEGER_MAX
            || ($right > 0 && $left > self::LUA_EXACT_INTEGER_MAX - $right)
            || ($right < 0 && $left < -self::LUA_EXACT_INTEGER_MAX - $right)
        ) {
            throw new RateLimiterException($label . ' is not representable.');
        }
    }

    private function ensureRepresentableSubtraction(int $left, int $right, string $label): void
    {
        if ($this->tryIntegerSubtraction($left, $right) === null
            || $left < -self::LUA_EXACT_INTEGER_MAX
            || $left > self::LUA_EXACT_INTEGER_MAX
            || $right < -self::LUA_EXACT_INTEGER_MAX
            || $right > self::LUA_EXACT_INTEGER_MAX
            || ($right > 0 && $left < -self::LUA_EXACT_INTEGER_MAX + $right)
            || ($right < 0 && $left > self::LUA_EXACT_INTEGER_MAX + $right)
        ) {
            throw new RateLimiterException($label . ' is not representable.');
        }
    }

    private function validateBaseBlockLevel(int $level): void
    {
        if ($level < 1 || $level > 6) {
            throw new RateLimiterException('Block level must be between L1 and L6.');
        }
    }

    private function validateHardBlockLevel(int $level): void
    {
        if ($level < 2 || $level > 6) {
            throw new RateLimiterException('Hard-block level must be between L2 and L6.');
        }
    }

    private function validatePunishmentLifecycleParameters(int $expectedGeneration, int $level, int $durationSeconds, int $cycleWindowSeconds, int $cycleThreshold, int $pauseSeconds, int $pauseHistoryRetentionSeconds): void
    {
        if ($expectedGeneration <= 0) {
            throw new RateLimiterException('Expected lifecycle generation must be positive.');
        }
        $this->validateHardBlockLevel($level);
        foreach ([
            'Block duration' => $durationSeconds,
            'Cycle window' => $cycleWindowSeconds,
            'Cycle threshold' => $cycleThreshold,
            'Pause duration' => $pauseSeconds,
            'Pause history retention' => $pauseHistoryRetentionSeconds,
        ] as $label => $value) {
            $this->positive($value, $label);
        }
    }

    private function integerResult(mixed $value, string $label): int
    {
        return $this->integerValue($value, $label . ' response');
    }

    private function integerValue(mixed $value, string $label): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            if (! preg_match('/\A-?\d+\z/D', $value)) {
                throw new RateLimiterException('Malformed ' . $label . '.');
            }
            $negative = str_starts_with($value, '-');
            $digits = ltrim($negative ? substr($value, 1) : $value, '0');
            $digits = $digits === '' ? '0' : $digits;
            $maximum = $negative
                ? (PHP_INT_SIZE === 8 ? '9223372036854775808' : '2147483648')
                : (string) PHP_INT_MAX;
            if (strlen($digits) > strlen($maximum) || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
                throw new RateLimiterException('Malformed ' . $label . '.');
            }
            return (int) $value;
        }
        throw new RateLimiterException('Malformed ' . $label . '.');
    }

    private function tryIntegerAddition(int $left, int $right): ?int
    {
        if (($right > 0 && $left > PHP_INT_MAX - $right) || ($right < 0 && $left < PHP_INT_MIN - $right)) {
            return null;
        }
        return $left + $right;
    }

    private function tryIntegerSubtraction(int $left, int $right): ?int
    {
        if (($right < 0 && $left > PHP_INT_MAX + $right) || ($right > 0 && $left < PHP_INT_MIN + $right)) {
            return null;
        }
        return $left - $right;
    }

    private function canonicalIntegerValue(mixed $value, string $label): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A(?:0|-?[1-9]\d*)\z/D', $value) === 1) {
            return $this->integerValue($value, $label);
        }

        throw new RateLimiterException('Malformed ' . $label . '.');
    }

    /**
     * Exact base-10 ordering of two canonical non-negative decimal strings.
     *
     * Callers must supply canonical non-negative decimal digit strings (no
     * sign, no leading zeros except `'0'`). Comparing length before
     * lexicographic order avoids narrowing through PHP native integer width or
     * floating-point conversion on 32-bit and 64-bit workers.
     *
     * @return int Negative if `$left < $right`, zero if equal, positive if `$left > $right`.
     */
    private function compareDecimalStrings(string $left, string $right): int
    {
        $lengthComparison = strlen($left) <=> strlen($right);
        if ($lengthComparison !== 0) {
            return $lengthComparison;
        }

        return strcmp($left, $right);
    }

    /**
     * Derive the exact `createCurrent` score expiry `ceil((nowMs + ttlSeconds * 1000) / 1000)`
     * for `LIFECYCLE_MUTATE` when `$expectedState === null`.
     *
     * Expects a validated canonical non-negative millisecond decimal string
     * (`0..9007199254740991`) and positive `$ttlSeconds`. Computes checked
     * whole-second addition plus subsecond ceiling without multiplying 32-bit
     * timestamps, and enforces Lua's exact millisecond sum bound (`2^53 - 1`)
     * and native PHP `int` representability; returns `null` when no valid
     * applied create-from-empty reply can be represented.
     */
    private function expectedCreateScoreExpiry(string $nowMilliseconds, int $ttlSeconds): ?int
    {
        $nowSeconds = filter_var(CallerTimeMilliseconds::seconds($nowMilliseconds), FILTER_VALIDATE_INT);
        if (! is_int($nowSeconds)) {
            return null;
        }
        $baseExpiry = $this->tryIntegerAddition($nowSeconds, $ttlSeconds);
        if ($baseExpiry === null) {
            return null;
        }
        $subsecond = (int) substr($nowMilliseconds, -min(3, strlen($nowMilliseconds)));
        $sumMs = $baseExpiry === 0
            ? (string) $subsecond
            : $baseExpiry . str_pad((string) $subsecond, 3, '0', STR_PAD_LEFT);
        if ($this->compareDecimalStrings($sumMs, CallerTimeMilliseconds::MAXIMUM) > 0) {
            return null;
        }

        return $subsecond > 0 ? $this->tryIntegerAddition($baseExpiry, 1) : $baseExpiry;
    }

    /**
     * Check whether `HARD_BLOCK` preflight inputs stay within Lua's exact
     * integer domain (`0..9007199254740991`, including `now + durationSeconds`
     * and `now + pauseSeconds`) without imposing 32-bit native narrowing on an
     * unused requested candidate expiry when a stronger block is retained.
     */
    private function publicationInputsWithinLuaExactDomain(
        int $now,
        int $durationSeconds,
        int $cycleWindowSeconds,
        int $pauseSeconds,
        int $pauseHistoryRetentionSeconds,
    ): bool {
        return $this->compareDecimalStrings((string) $now, CallerTimeMilliseconds::MAXIMUM) <= 0
            && $this->compareDecimalStrings((string) $durationSeconds, CallerTimeMilliseconds::MAXIMUM) <= 0
            && $this->compareDecimalStrings((string) $cycleWindowSeconds, CallerTimeMilliseconds::MAXIMUM) <= 0
            && $this->compareDecimalStrings((string) $pauseSeconds, CallerTimeMilliseconds::MAXIMUM) <= 0
            && $this->compareDecimalStrings((string) $pauseHistoryRetentionSeconds, CallerTimeMilliseconds::MAXIMUM) <= 0
            && $this->compareDecimalStrings($this->addDecimalStrings((string) $now, (string) $durationSeconds), CallerTimeMilliseconds::MAXIMUM) <= 0
            && $this->compareDecimalStrings($this->addDecimalStrings((string) $now, (string) $pauseSeconds), CallerTimeMilliseconds::MAXIMUM) <= 0;
    }

    /**
     * Exact base-10 addition of two canonical non-negative decimal strings.
     *
     * Callers must supply canonical non-negative decimal digit strings; the
     * result is returned as an exact decimal string without narrowing through
     * native PHP integer width (preserving exact comparison on both 32-bit and
     * 64-bit workers).
     */
    private function addDecimalStrings(string $left, string $right): string
    {
        $i = strlen($left) - 1;
        $j = strlen($right) - 1;
        $carry = 0;
        $digits = [];
        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $sum = $carry;
            if ($i >= 0) {
                $sum += ord($left[$i]) - 48;
                $i--;
            }
            if ($j >= 0) {
                $sum += ord($right[$j]) - 48;
                $j--;
            }
            $digits[] = (string) ($sum % 10);
            $carry = intdiv($sum, 10);
        }

        return implode('', array_reverse($digits));
    }

    /**
     * Validate deterministic DEC-003 cycle and decay-pause invariants on a
     * decoded `HARD_BLOCK` reply for both `blockWithCycleTracking()` and
     * `blockWithPunishmentLifecycleTrackingAt()`.
     *
     * Enforces non-negative `$cycleCount` (and `>= 1` when `$newCycle` is
     * true), `$pauseUntil === 0` or strictly `> $now`, Lua's ZSET pause
     * retention bound (`$pauseUntil + $pauseHistoryRetentionSeconds <= 2^53 - 1`),
     * mandatory pause presence/activation when `$newCycle && $cycleCount >= $cycleThreshold`,
     * and exact `$pauseUntil === $now + $pauseSeconds` (non-overflowing) when
     * `$pauseActivated` is true.
     *
     * @throws RateLimiterException When the decoded reply contradicts any invariant.
     */
    private function assertValidCyclePauseReply(
        bool $newCycle,
        int $cycleCount,
        bool $pauseActivated,
        int $pauseUntil,
        int $now,
        int $cycleThreshold,
        int $pauseSeconds,
        int $pauseHistoryRetentionSeconds,
        string $label,
    ): void {
        if ($cycleCount < 0 || ($newCycle && $cycleCount < 1)) {
            throw new RateLimiterException('Malformed ' . $label . '.');
        }
        if ($pauseUntil < 0 || ($pauseUntil > 0 && $pauseUntil <= $now)) {
            throw new RateLimiterException('Malformed ' . $label . '.');
        }
        if ($pauseUntil > 0 && $this->compareDecimalStrings($this->addDecimalStrings((string) $pauseUntil, (string) $pauseHistoryRetentionSeconds), CallerTimeMilliseconds::MAXIMUM) > 0) {
            throw new RateLimiterException('Malformed ' . $label . '.');
        }
        if ($newCycle && $cycleCount >= $cycleThreshold && ! $pauseActivated && $pauseUntil === 0) {
            throw new RateLimiterException('Malformed ' . $label . '.');
        }
        if ($pauseActivated) {
            $expectedPauseUntil = $this->tryIntegerAddition($now, $pauseSeconds);
            if (! $newCycle || $cycleCount < $cycleThreshold || $pauseUntil <= $now || $expectedPauseUntil === null || $pauseUntil !== $expectedPauseUntil) {
                throw new RateLimiterException('Malformed ' . $label . '.');
            }
        }
    }

    private function binaryFlag(mixed $value, string $label): bool
    {
        if ($value === 1 || $value === '1') {
            return true;
        }
        if ($value === 0 || $value === '0') {
            return false;
        }

        throw new RateLimiterException('Malformed ' . $label . '.');
    }

    /** @return list<int|string|float> */
    private function exactTuple(mixed $value, int $length, string $label): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) !== $length) {
            throw new RateLimiterException('Malformed ' . $label . ' response.');
        }

        return $this->tuple($value, $length, $label);
    }

    /** @return list<int|string|float> */
    private function tuple(mixed $value, int $minimum, string $label): array
    {
        if (! is_array($value) || count($value) < $minimum) {
            throw new RateLimiterException('Malformed ' . $label . ' response.');
        }
        $tuple = [];
        foreach (array_values($value) as $part) {
            if (! is_int($part) && ! is_string($part) && ! is_float($part)) {
                throw new RateLimiterException('Malformed ' . $label . ' response.');
            }
            $tuple[] = $part;
        }
        return $tuple;
    }

    /**
     * Validate a raw `ROTATED_SNAPSHOT` Lua reply, distinguishing its ordinary-state
     * branch (`rotated = 0`, where Previous is absent/expired and only `$currentMember`
     * semantics apply) from its live-Previous rotated branch (`rotated = 1`).
     */
    private function rotatedSnapshot(
        mixed $value,
        string $currentMember,
        string $previousMember,
        int $maxDistinct,
        string $nowSeconds,
        string $label,
    ): BoundedDistinctSnapshotDTO {
        if (! is_array($value) || ! array_is_list($value) || count($value) < 6) {
            throw new RateLimiterException('Malformed ' . $label . ' response.');
        }

        $rotated = $this->binaryFlag($value[4], $label . ' rotated flag');
        $normalized = [$value[0], $value[1], $value[2], $value[3], ...array_slice($value, 5)];

        return $this->snapshot(
            $normalized,
            $currentMember,
            $rotated ? $previousMember : null,
            $maxDistinct,
            $nowSeconds,
            $label,
        );
    }

    /**
     * Validate a raw bounded-snapshot Lua reply against the bounded correlation
     * contract before publishing a DTO, count, or acceptance flag (DEC-018 / D70).
     */
    private function snapshot(
        mixed $value,
        string $currentMember,
        ?string $previousMember,
        int $maxDistinct,
        string $nowSeconds,
        string $label,
    ): BoundedDistinctSnapshotDTO {
        if (! is_array($value) || ! array_is_list($value) || count($value) < 5) {
            throw new RateLimiterException('Malformed ' . $label . ' response.');
        }

        $count = $this->integerValue($value[0], $label . ' count');
        $accepted = $this->binaryFlag($value[1], $label . ' accepted flag');
        $added = $this->binaryFlag($value[2], $label . ' added flag');
        $expiresAt = $this->integerValue($value[3], $label . ' expiresAt');

        $members = [];
        foreach (array_slice($value, 4) as $rawMember) {
            if (! is_string($rawMember) || $rawMember === '') {
                throw new RateLimiterException('Malformed ' . $label . ' members.');
            }
            $members[] = $rawMember;
        }

        if ($count < 1
            || $count > $maxDistinct
            || $count !== count($members)
            || $expiresAt <= 0
            || $this->compareDecimalStrings((string) $expiresAt, $nowSeconds) <= 0
            || (! $accepted && ($added || $count !== $maxDistinct))) {
            throw new RateLimiterException('Malformed ' . $label . ' response.');
        }

        if (count(array_unique($members, SORT_STRING)) !== $count) {
            throw new RateLimiterException('Malformed ' . $label . ' members.');
        }

        $currentRepresented = in_array($currentMember, $members, true);
        $previousRepresented = $previousMember !== null && in_array($previousMember, $members, true);
        $sameLogicalMember = $previousMember !== null && $currentMember === $previousMember;

        if (! $accepted && ($currentRepresented || $previousRepresented)) {
            throw new RateLimiterException('Malformed ' . $label . ' members.');
        }

        if ($added) {
            if (! $currentRepresented || ($previousRepresented && ! $sameLogicalMember)) {
                throw new RateLimiterException('Malformed ' . $label . ' members.');
            }
        } elseif ($accepted) {
            $representedOnce = $currentRepresented || $previousRepresented;
            $representedTwice = $currentRepresented && $previousRepresented && ! $sameLogicalMember;
            if (! $representedOnce || $representedTwice) {
                throw new RateLimiterException('Malformed ' . $label . ' members.');
            }
        }

        return new BoundedDistinctSnapshotDTO($count, $accepted, $added, $members, $expiresAt);
    }
}
