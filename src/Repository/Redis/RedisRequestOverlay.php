<?php

declare(strict_types=1);

namespace Maatify\RateLimiter\Repository\Redis;

/**
 * Lua building blocks of the request-atomic transaction used by
 * {@see RedisFullCapabilityStore::transactRequest()} (DEC-050, superseding DEC-037).
 *
 * Overlaid store scripts executed within one `transactRequest()` attempt run
 * against a request overlay (independent commands such as `PING` and standalone
 * admission outcome claims remain outside the overlay): `redis.call` /
 * `redis.pcall` are replaced by an implementation that reads live state once
 * per key, keeps later reads and writes of that attempt in the overlay, and
 * issues no write command during evaluation. If a live-state load fails inside
 * a `redis.pcall`-wrapped call (such as `CIRCUIT_READ` hitting an unsupported
 * key type or ACL refusal) and the script returns a tagged result, the overlay
 * emits an explicit `{"incomplete":true}` marker inside the normal 2-element
 * `[deltaJson, result]` envelope instead of a partial delta so PHP records an
 * incomplete-overlay failure (DEC-050, D67); an uncaught script/live-load
 * error or top-level Redis error table exits directly as a Redis error reply
 * instead of an envelope. Serialized entries containing non-UTF-8 raw bytes
 * are transported inside an ASCII hex envelope carrying the dirty flag `d`,
 * and decoded back to exact bytes on subsequent steps and at commit (D104).
 * When an evaluation returns normally, is eligible to save after backend and
 * incomplete-overlay failure checks (DEC-050), and has at least one dirty held
 * entry over a complete trusted read set, one commit script compares every key
 * the request read with the state it was built on, validates the write plan and
 * ACL/expiry preconditions (DEC-041, DEC-044), and only if all of them still
 * match applies the held changes in one batch. No rollback is promised if Redis
 * errors after writes begin, and a lost commit reply leaves an unknown outcome.
 *
 * @internal
 */
final class RedisRequestOverlay
{
    /**
     * Helpers shared by the overlay and the commit script. A key state is
     * `{t = 'n'|'s'|'h'|'e'|'z', v = value, x = absolute expiry in ms or nil,
     * o = fingerprint of the live state it was read from}`.
     */
    private const COMMON = <<<'LUA'
local __real = redis
local function __isValidUtf8(s)
  local i, len = 1, #s
  while i <= len do
    local b1 = string.byte(s, i)
    if b1 < 0x80 then
      i = i + 1
    elseif b1 >= 0xC2 and b1 <= 0xDF then
      local b2 = string.byte(s, i + 1)
      if not b2 or b2 < 0x80 or b2 > 0xBF then return false end
      i = i + 2
    elseif b1 >= 0xE0 and b1 <= 0xEF then
      local b2, b3 = string.byte(s, i + 1, i + 2)
      if not b2 or not b3 or b2 < 0x80 or b2 > 0xBF or b3 < 0x80 or b3 > 0xBF then return false end
      if (b1 == 0xE0 and b2 < 0xA0) or (b1 == 0xED and b2 > 0x9F) then return false end
      i = i + 3
    elseif b1 >= 0xF0 and b1 <= 0xF4 then
      local b2, b3, b4 = string.byte(s, i + 1, i + 3)
      if not b2 or not b3 or not b4 or b2 < 0x80 or b2 > 0xBF or b3 < 0x80 or b3 > 0xBF or b4 < 0x80 or b4 > 0xBF then return false end
      if (b1 == 0xF0 and b2 < 0x90) or (b1 == 0xF4 and b2 > 0x8F) then return false end
      i = i + 4
    else
      return false
    end
  end
  return true
end
local function __toHex(s)
  return (string.gsub(s, '.', function(c) return string.format('%02x', string.byte(c)) end))
end
local function __fromHex(s)
  if type(s) ~= 'string' or (#s % 2) ~= 0 or string.match(s, '^[0-9a-fA-F]*$') == nil then
    error({err = 'ERR malformed request overlay entry encoding'})
  end
  return (string.gsub(s, '..', function(cc) return string.char(tonumber(cc, 16)) end))
end
local function __encodeEntry(e)
  local raw = cjson.encode(e)
  if __isValidUtf8(raw) then
    return raw
  end
  return cjson.encode({d = e.d or 0, h = __toHex(raw)})
end
local function __decodeEntry(raw)
  local env = cjson.decode(raw)
  if type(env) == 'table' and env.t == nil and type(env.h) == 'string' then
    return cjson.decode(__fromHex(env.h))
  end
  return env
end
local function __ser(t, v, x)
  local parts = {t}
  if t == 's' then
    parts[2] = v
  elseif t == 'h' or t == 'z' or t == 'e' then
    local names = {}
    for name in pairs(v) do names[#names + 1] = name end
    table.sort(names)
    for _, name in ipairs(names) do
      parts[#parts + 1] = #name .. ':' .. name
      if t ~= 'e' then
        local value = v[name]
        parts[#parts + 1] = #value .. ':' .. value
      end
    end
  end
  parts[#parts + 1] = x or '-'
  return table.concat(parts, '\0')
end
local function __loadLive(key)
  if __real.call('EXISTS', key) == 0 then return {t = 'n', o = 'n'}, false end
  local kind = __real.call('TYPE', key)
  if type(kind) == 'table' then kind = kind.ok end
  local e = {}
  local ms = __real.call('PEXPIRETIME', key)
  if ms >= 0 then e.x = string.format('%.0f', ms) end
  if kind == 'string' then
    e.t = 's'
    e.v = __real.call('GET', key)
  elseif kind == 'hash' then
    e.t = 'h'
    e.v = {}
    local flat = __real.call('HGETALL', key)
    e.f = {}
    for i = 1, #flat, 2 do e.v[flat[i]] = flat[i + 1]; e.f[#e.f + 1] = flat[i] end
  elseif kind == 'set' then
    e.t = 'e'
    e.v = {}
    for _, member in ipairs(__real.call('SMEMBERS', key)) do e.v[member] = true end
  elseif kind == 'zset' then
    e.t = 'z'
    e.v = {}
    local flat = __real.call('ZRANGE', key, 0, -1, 'WITHSCORES')
    for i = 1, #flat, 2 do e.v[flat[i]] = flat[i + 1] end
  else
    -- A type the overlay does not model is answered as Redis answers a script that reads a key of the wrong type: with the
    -- WRONGTYPE code. A message without a Redis error code reaches phpredis as an untyped RedisException instead of the reply
    -- the store classifies as a RateLimiterException.
    error({err = 'WRONGTYPE Operation against a key holding the wrong kind of value'})
  end
  e.o = __real.sha1hex(__ser(e.t, e.v, e.x))
  -- The second value tells whether the expiry reached Lua as a double that may be rounded (>= 2^53 ms): the commit refuses to rewrite such a key (DEC-044).
  return e, ms >= 9007199254740992
end
LUA;

    /**
     * Runs before the wrapped store script. Reads the overlay payload off the
     * end of ARGV so the script sees exactly the arguments it was written for.
     */
    private const OVERLAY_HEAD = <<<'LUA'
local __payload = cjson.decode(ARGV[#ARGV])
ARGV[#ARGV] = nil
local __clock = __real.call('TIME')
local __nowMs = tonumber(__clock[1]) * 1000 + math.floor(tonumber(__clock[2]) / 1000)
local __nowMsStr = string.format('%.0f', __nowMs)
local __int64Max = '9223372036854775807'
local __wrongType = 'WRONGTYPE Operation against a key holding the wrong kind of value'
local __notInteger = 'ERR value is not an integer or out of range'

local __E = {}
local __declared = {}
local __incompleteLoad = false
for _, key in ipairs(KEYS) do __declared[key] = true end
for _, pair in ipairs(__payload) do __E[pair[1]] = __decodeEntry(pair[2]) end

local function __cmpDec(a, b)
  if #a ~= #b then return (#a < #b) and -1 or 1 end
  if a == b then return 0 end
  return (a < b) and -1 or 1
end
local function __addDec(a, b)
  local ra, rb = a:reverse(), b:reverse()
  local out, carry = {}, 0
  local n = math.max(#ra, #rb)
  for i = 1, n do
    local s = (tonumber(ra:sub(i, i)) or 0) + (tonumber(rb:sub(i, i)) or 0) + carry
    carry = s >= 10 and 1 or 0
    out[i] = tostring(s % 10)
  end
  if carry == 1 then out[n + 1] = '1' end
  local rev = {}
  for i = #out, 1, -1 do rev[#rev + 1] = out[i] end
  return table.concat(rev)
end
local function __subDec(a, b)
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
-- Exact signed 64-bit addition of two canonical decimal strings; nil on overflow.
local function __signedAdd(a, b)
  local an, bn = string.sub(a, 1, 1) == '-', string.sub(b, 1, 1) == '-'
  local ad, bd = an and string.sub(a, 2) or a, bn and string.sub(b, 2) or b
  local negative, magnitude
  if an == bn then
    negative, magnitude = an, __addDec(ad, bd)
  elseif __cmpDec(ad, bd) >= 0 then
    negative, magnitude = an, __subDec(ad, bd)
  else
    negative, magnitude = bn, __subDec(bd, ad)
  end
  if magnitude == '0' then return '0' end
  if __cmpDec(magnitude, negative and '9223372036854775808' or __int64Max) > 0 then return nil end
  return (negative and '-' or '') .. magnitude
end
local function __int64(raw, message)
  if type(raw) ~= 'string' or string.match(raw, '^%-?%d+$') == nil then error({err = message}) end
  local negative = string.sub(raw, 1, 1) == '-'
  local digits = negative and string.sub(raw, 2) or raw
  if (#digits > 1 and string.sub(digits, 1, 1) == '0') or (negative and digits == '0')
    or __cmpDec(digits, negative and '9223372036854775808' or __int64Max) > 0 then error({err = message}) end
  return raw
end
local function __str(value)
  if type(value) == 'number' then return string.format('%.17g', value) end
  return value
end
local function __ent(key)
  if not __declared[key] then error({err = 'request overlay: key is not declared in KEYS: ' .. tostring(key)}) end
  local e = __E[key]
  if e == nil then
    local prevIncomplete = __incompleteLoad
    __incompleteLoad = true
    e = __loadLive(key)
    __incompleteLoad = prevIncomplete
    e.new = true
    __E[key] = e
  end
  if e.t ~= 'n' and e.x ~= nil and tonumber(e.x) <= __nowMs then
    e.t = 'n'; e.v = nil; e.f = nil; e.x = nil
  end
  return e
end
local function __touch(e) e.d = 1; e.mod = true end
local function __need(e, t)
  if e.t ~= 'n' and e.t ~= t then error({err = __wrongType}) end
end
local function __create(e, t)
  if e.t == 'n' then
    e.t = t
    e.v = (t == 's') and '' or {}
    if t == 'h' then e.f = {} end
    e.x = nil
  end
end
local function __drop(e)
  e.t = 'n'; e.v = nil; e.f = nil; e.x = nil
  __touch(e)
end
local function __emptied(e)
  if e.t ~= 'n' and e.t ~= 's' and next(e.v) == nil then __drop(e) end
end
local function __parseInt(raw)
  raw = __str(raw)
  if type(raw) ~= 'string' or string.match(raw, '^%-?%d+$') == nil then error({err = __notInteger}) end
  local negative = string.sub(raw, 1, 1) == '-'
  local digits = negative and string.sub(raw, 2) or raw
  if (#digits > 1 and string.sub(digits, 1, 1) == '0') or (negative and digits == '0') then error({err = __notInteger}) end
  if #digits > 19 or (#digits == 19 and digits > __int64Max) then error({err = __notInteger}) end
  return negative, digits
end
local function __setExpiry(e, raw, unitMs, name)
  local negative, digits = __parseInt(raw)
  if e.t == 'n' then return 0 end
  if negative or digits == '0' then __drop(e); return 1 end
  local ms = (unitMs == 1000) and (digits .. '000') or digits
  local absolute = __addDec(ms, __nowMsStr)
  if __cmpDec(ms, __int64Max) > 0 or __cmpDec(absolute, __int64Max) > 0 then
    error({err = "ERR invalid expire time in '" .. name .. "' command"})
  end
  e.x = absolute
  __touch(e)
  return 1
end
-- PEXPIREAT: the expiry is the given absolute time in milliseconds; a time at or before now removes the key, as in Redis.
local function __setExpiryAt(e, raw)
  local negative, digits = __parseInt(raw)
  if e.t == 'n' then return 0 end
  if negative or __cmpDec(digits, __nowMsStr) <= 0 then __drop(e); return 1 end
  e.x = digits
  __touch(e)
  return 1
end
local function __rangeBound(raw, isMin)
  raw = __str(raw)
  if raw == '-inf' then return -math.huge, false end
  if raw == '+inf' or raw == 'inf' then return math.huge, false end
  local exclusive = string.sub(raw, 1, 1) == '('
  local number = tonumber(exclusive and string.sub(raw, 2) or raw)
  if number == nil then error({err = 'ERR min or max is not a float'}) end
  return number, exclusive
end
local function __sortedMembers(e)
  local members = {}
  for member in pairs(e.v) do members[#members + 1] = member end
  table.sort(members, function(a, b)
    local sa, sb = tonumber(e.v[a]), tonumber(e.v[b])
    if sa ~= sb then return sa < sb end
    return a < b
  end)
  return members
end

local __commands = {}
__commands.EXISTS = function(...)
  local count = 0
  for _, key in ipairs({...}) do
    if __ent(key).t ~= 'n' then count = count + 1 end
  end
  return count
end
__commands.DEL = function(...)
  local count = 0
  for _, key in ipairs({...}) do
    local e = __ent(key)
    if e.t ~= 'n' then count = count + 1; __drop(e) end
  end
  return count
end
__commands.GET = function(key)
  local e = __ent(key); __need(e, 's')
  if e.t == 'n' then return false end
  return e.v
end
__commands.SET = function(key, value, ...)
  local e = __ent(key)
  local nx, keepTtl, ttl = false, false, nil
  local opts = {...}
  local i = 1
  while i <= #opts do
    local opt = string.upper(__str(opts[i]))
    if opt == 'NX' then nx = true
    elseif opt == 'KEEPTTL' then keepTtl = true
    elseif opt == 'EX' then i = i + 1; ttl = opts[i]
    else error({err = 'ERR syntax error'}) end
    i = i + 1
  end
  if nx and e.t ~= 'n' then return false end
  local previousExpiry = e.x
  e.t = 's'; e.v = __str(value); e.x = nil
  if keepTtl then e.x = previousExpiry end
  __touch(e)
  if ttl ~= nil then __setExpiry(e, ttl, 1000, 'set') end
  return {ok = 'OK'}
end
__commands.HGET = function(key, field)
  local e = __ent(key); __need(e, 'h')
  if e.t == 'n' then return false end
  local value = e.v[__str(field)]
  if value == nil then return false end
  return value
end
__commands.HEXISTS = function(key, field)
  local e = __ent(key); __need(e, 'h')
  if e.t == 'n' or e.v[__str(field)] == nil then return 0 end
  return 1
end
__commands.HSET = function(key, ...)
  local pairsList = {...}
  if #pairsList == 0 or #pairsList % 2 ~= 0 then error({err = "ERR wrong number of arguments for 'hset' command"}) end
  local e = __ent(key); __need(e, 'h')
  __create(e, 'h')
  local added = 0
  for i = 1, #pairsList, 2 do
    local field = __str(pairsList[i])
    if e.v[field] == nil then added = added + 1; e.f[#e.f + 1] = field end
    e.v[field] = __str(pairsList[i + 1])
  end
  __touch(e)
  return added
end
__commands.HINCRBY = function(key, field, amount)
  local e = __ent(key); __need(e, 'h')
  field = __str(field)
  local step = __int64(__str(amount), __notInteger)
  local current = '0'
  if e.t ~= 'n' and e.v[field] ~= nil then current = __int64(e.v[field], 'ERR hash value is not an integer') end
  local result = __signedAdd(current, step)
  if result == nil then error({err = 'ERR increment or decrement would overflow'}) end
  __create(e, 'h')
  if e.v[field] == nil then e.f[#e.f + 1] = field end
  e.v[field] = result
  __touch(e)
  return tonumber(result)
end
__commands.INCR = function(key)
  local e = __ent(key); __need(e, 's')
  local current = '0'
  if e.t ~= 'n' then current = __int64(e.v, __notInteger) end
  local result = __signedAdd(current, '1')
  if result == nil then error({err = 'ERR increment or decrement would overflow'}) end
  __create(e, 's')
  e.v = result
  __touch(e)
  return tonumber(result)
end
__commands.HDEL = function(key, ...)
  local e = __ent(key); __need(e, 'h')
  if e.t == 'n' then return 0 end
  local removed = 0
  for _, field in ipairs({...}) do
    field = __str(field)
    if e.v[field] ~= nil then
      e.v[field] = nil
      removed = removed + 1
      for i, name in ipairs(e.f) do
        if name == field then table.remove(e.f, i); break end
      end
    end
  end
  if removed > 0 then __touch(e); __emptied(e) end
  return removed
end
__commands.SADD = function(key, ...)
  local e = __ent(key); __need(e, 'e')
  __create(e, 'e')
  local added = 0
  for _, member in ipairs({...}) do
    member = __str(member)
    if e.v[member] == nil then e.v[member] = true; added = added + 1 end
  end
  if added > 0 then __touch(e) end
  return added
end
__commands.SCARD = function(key)
  local e = __ent(key); __need(e, 'e')
  if e.t == 'n' then return 0 end
  local count = 0
  for _ in pairs(e.v) do count = count + 1 end
  return count
end
__commands.SMEMBERS = function(key)
  local e = __ent(key); __need(e, 'e')
  local members = {}
  if e.t == 'n' then return members end
  for member in pairs(e.v) do members[#members + 1] = member end
  table.sort(members)
  return members
end
__commands.SISMEMBER = function(key, member)
  local e = __ent(key); __need(e, 'e')
  if e.t == 'n' or e.v[__str(member)] == nil then return 0 end
  return 1
end
__commands.ZADD = function(key, ...)
  local args = {...}
  local onlyLess = false
  if #args > 0 and type(args[1]) == 'string' and string.upper(args[1]) == 'LT' then
    onlyLess = true
    table.remove(args, 1)
  end
  if #args == 0 or #args % 2 ~= 0 then error({err = "ERR syntax error"}) end
  local e = __ent(key); __need(e, 'z')
  __create(e, 'z')
  local added = 0
  for i = 1, #args, 2 do
    local score = tonumber(__str(args[i]))
    if score == nil then error({err = 'ERR value is not a valid float'}) end
    local member = __str(args[i + 1])
    local current = e.v[member]
    if current == nil then
      added = added + 1
      e.v[member] = string.format('%.17g', score)
      __touch(e)
    elseif not onlyLess or score < tonumber(current) then
      if tonumber(current) ~= score then
        e.v[member] = string.format('%.17g', score)
        __touch(e)
      end
    end
  end
  __emptied(e)
  return added
end
__commands.ZSCORE = function(key, member)
  local e = __ent(key); __need(e, 'z')
  if e.t == 'n' then return false end
  local score = e.v[__str(member)]
  if score == nil then return false end
  return score
end
__commands.ZCARD = function(key)
  local e = __ent(key); __need(e, 'z')
  if e.t == 'n' then return 0 end
  local count = 0
  for _ in pairs(e.v) do count = count + 1 end
  return count
end
__commands.ZRANGE = function(key, first, last, withScores)
  local e = __ent(key); __need(e, 'z')
  if e.t == 'n' then return {} end
  if tonumber(__str(first)) ~= 0 or tonumber(__str(last)) ~= -1 then error({err = 'request overlay supports only ZRANGE key 0 -1'}) end
  local members = __sortedMembers(e)
  if withScores == nil then return members end
  if string.upper(__str(withScores)) ~= 'WITHSCORES' then error({err = 'ERR syntax error'}) end
  local flat = {}
  for _, member in ipairs(members) do flat[#flat + 1] = member; flat[#flat + 1] = e.v[member] end
  return flat
end
__commands.ZRANGEBYSCORE = function(key, min, max, ...)
  local e = __ent(key); __need(e, 'z')
  if e.t == 'n' then return {} end
  local low, lowExclusive = __rangeBound(min, true)
  local high, highExclusive = __rangeBound(max, false)
  local withScores, offset, count = false, 0, -1
  local opts = {...}
  local i = 1
  while i <= #opts do
    local opt = string.upper(__str(opts[i]))
    if opt == 'WITHSCORES' then withScores = true
    elseif opt == 'LIMIT' then offset = tonumber(__str(opts[i + 1])); count = tonumber(__str(opts[i + 2])); i = i + 2
    else error({err = 'ERR syntax error'}) end
    i = i + 1
  end
  local out, seen = {}, 0
  for _, member in ipairs(__sortedMembers(e)) do
    local score = tonumber(e.v[member])
    local aboveLow = lowExclusive and score > low or (not lowExclusive and score >= low)
    local belowHigh = highExclusive and score < high or (not highExclusive and score <= high)
    if aboveLow and belowHigh then
      seen = seen + 1
      if seen > offset and (count < 0 or #out / (withScores and 2 or 1) < count) then
        out[#out + 1] = member
        if withScores then out[#out + 1] = e.v[member] end
      end
    end
  end
  return out
end
__commands.ZCOUNT = function(key, min, max)
  local e = __ent(key); __need(e, 'z')
  if e.t == 'n' then return 0 end
  local low, lowExclusive = __rangeBound(min, true)
  local high, highExclusive = __rangeBound(max, false)
  local total = 0
  for _, raw in pairs(e.v) do
    local score = tonumber(raw)
    local aboveLow = lowExclusive and score > low or (not lowExclusive and score >= low)
    local belowHigh = highExclusive and score < high or (not highExclusive and score <= high)
    if aboveLow and belowHigh then total = total + 1 end
  end
  return total
end
__commands.HMGET = function(key, ...)
  local e = __ent(key); __need(e, 'h')
  local out = {}
  for i, field in ipairs({...}) do
    local value = (e.t ~= 'n') and e.v[__str(field)] or nil
    out[i] = (value == nil) and false or value
  end
  return out
end
__commands.TYPE = function(key)
  local e = __ent(key)
  local names = {n = 'none', s = 'string', h = 'hash', e = 'set', z = 'zset'}
  return {ok = names[e.t]}
end
__commands.ZREM = function(key, ...)
  local e = __ent(key); __need(e, 'z')
  if e.t == 'n' then return 0 end
  local removed = 0
  for _, member in ipairs({...}) do
    member = __str(member)
    if e.v[member] ~= nil then e.v[member] = nil; removed = removed + 1 end
  end
  if removed > 0 then __touch(e); __emptied(e) end
  return removed
end
__commands.ZREMRANGEBYSCORE = function(key, min, max)
  local e = __ent(key); __need(e, 'z')
  if e.t == 'n' then return 0 end
  local low, lowExclusive = __rangeBound(min, true)
  local high, highExclusive = __rangeBound(max, false)
  local removed = 0
  for member, raw in pairs(e.v) do
    local score = tonumber(raw)
    local aboveLow = lowExclusive and score > low or (not lowExclusive and score >= low)
    local belowHigh = highExclusive and score < high or (not highExclusive and score <= high)
    if aboveLow and belowHigh then e.v[member] = nil; removed = removed + 1 end
  end
  if removed > 0 then __touch(e); __emptied(e) end
  return removed
end
__commands.PEXPIRETIME = function(key)
  local e = __ent(key)
  if e.t == 'n' then return -2 end
  if e.x == nil then return -1 end
  return tonumber(e.x)
end
__commands.PTTL = function(key)
  local e = __ent(key)
  if e.t == 'n' then return -2 end
  if e.x == nil then return -1 end
  return tonumber(e.x) - __nowMs
end
__commands.TTL = function(key)
  local e = __ent(key)
  if e.t == 'n' then return -2 end
  if e.x == nil then return -1 end
  return math.floor((tonumber(e.x) - __nowMs + 500) / 1000)
end
__commands.EXPIRE = function(key, seconds) return __setExpiry(__ent(key), seconds, 1000, 'expire') end
__commands.PEXPIRE = function(key, millis) return __setExpiry(__ent(key), millis, 1, 'pexpire') end
__commands.PEXPIREAT = function(key, millis) return __setExpiryAt(__ent(key), millis) end
__commands.TIME = function() return {__clock[1], __clock[2]} end
__commands.DUMP = function(key)
  local e = __ent(key)
  if e.t == 'n' then return false end
  return __ser(e.t, e.v, e.x)
end

local function __call(name, ...)
  local command = __commands[string.upper(__str(name))]
  if command == nil then error({err = 'request overlay does not support command ' .. tostring(name)}) end
  return command(...)
end
local __overlayRedis = setmetatable({
  -- #270: an overlaid store script never issues a real expiry command, so its refusals are never classified by the
  -- account's permission: the direct-call judge (`expiryApplied`) sees no `acl_check_cmd` here. DEC-041 owns the ACL check.
  acl_check_cmd = false,
  call = __call,
  pcall = function(name, ...)
    local ok, reply = pcall(__call, name, ...)
    if ok then return reply end
    if type(reply) == 'table' and reply.err then return reply end
    return {err = tostring(reply)}
  end,
}, {__index = __real})
LUA;

    private const OVERLAY_TAIL = <<<'LUA'
if type(__ov_result) == 'table' and __ov_result.err then return __ov_result end
if __ov_result == nil then __ov_result = false end
if __incompleteLoad then
  return {cjson.encode({incomplete = true}), __ov_result}
end
local __delta = {}
for key, e in pairs(__E) do
  if e.new or e.mod then
    e.new = nil
    e.mod = nil
    __delta[#__delta + 1] = {key, __encodeEntry(e)}
  end
end
return {cjson.encode(__delta), __ov_result}
LUA;

    /**
     * KEYS: every key of the request; ARGV[1]: JSON `[[key, state], ...]`.
     * Returns 0 and writes nothing when any key no longer matches the state
     * it was read from; otherwise applies every changed key and returns 1.
     * With ARGV[2] = 'verify' it only answers whether every key still matches.
     *
     * After comparison and the exact-expiry guard, all changed entries validate before plan execution. ZSET scores
     * retain their original bytes and must be full decimal/scientific values or emitted explicit infinities accepted
     * by Redis, without NaN, overflow to infinity or nonzero-mantissa underflow to zero; nonzero subnormals remain valid.
     * HASH field order must be a contiguous string list containing each value-map field exactly once. Validation
     * preserves the accepted order, arguments and batching; its refusal is the existing malformed-plan server error.
     *
     * After the comparison and the validation, and before the first write, the write plan (the exact commands, keys, arguments, order and batches
     * the save will issue) is checked, command by command, with `redis.acl_check_cmd` (Redis 7.0), and the same plan is then executed. A command
     * the account may not run refuses the whole save with a `NOPERM request commit: …` error reply that names the command and its position, never a
     * key or a value (DEC-041). The check answers the ACL question only; it is not a rollback for any other Redis error.
     */
    private const COMMIT = <<<'LUA'
local __payload = cjson.decode(ARGV[1])
local __clock = __real.call('TIME')
local __nowMs = tonumber(__clock[1]) * 1000 + math.floor(tonumber(__clock[2]) / 1000)
local __declared = {}
for _, key in ipairs(KEYS) do __declared[key] = true end
local __entries = {}
for _, pair in ipairs(__payload) do
  if not __declared[pair[1]] then return redis.error_reply('request commit: key is not declared in KEYS') end
  __entries[#__entries + 1] = {pair[1], __decodeEntry(pair[2])}
end
local __unreadable = {}
for index, entry in ipairs(__entries) do
  local live, rounded = __loadLive(entry[1])
  if live.o ~= entry[2].o then return 0 end
  __unreadable[index] = rounded
end
if ARGV[2] == 'verify' then return 1 end
-- #287 (DEC-044): Lua reads a key's expiry as a double, exact only below 2^53 ms, so such an expiry can neither be saved back to the millisecond nor
-- proven unchanged by the fingerprint above. When the request writes anything, every key it read must be provably unchanged: one whose expiry is at or
-- above that range refuses the save here, after the fingerprints matched (a changed state is a conflict first, DEC-050, superseding DEC-037), before the plan is validated (a
-- plan derived from a rounded value must not be judged) and before the first write. A request that writes nothing is not refused (reads, DEC-039).
local __writes = false
for _, entry in ipairs(__entries) do
  if entry[2].d == 1 then __writes = true end
end
if __writes then
  for index in ipairs(__entries) do
    if __unreadable[index] then
      return redis.error_reply('request commit: a key of the request has an expiry beyond the exactly readable range (2^53 ms); nothing was saved')
    end
  end
end
-- The whole plan is validated before the first write: a script error after a write has started cannot be undone.
local function __validScore(raw)
  -- Redis/Lua emit decimal/scientific scores or explicit infinities. Validate their full bytes, not Lua's more permissive strtod alone.
  if raw == 'inf' or raw == '+inf' or raw == '-inf' then return true end
  local unsigned = string.gsub(raw, '^[+-]', '')
  local mantissa = string.match(unsigned, '^(.-)[eE][+-]?%d+$') or unsigned
  if not string.match(mantissa, '^%d+%.?%d*$') and not string.match(mantissa, '^%.%d+$') then return false end
  local number = tonumber(raw)
  if number == nil or number ~= number or number == math.huge or number == -math.huge then return false end
  -- Redis string2d accepts nonzero subnormals, but refuses ERANGE underflow to zero. Exponent digits do not make a zero mantissa nonzero.
  if number == 0 and string.find(mantissa, '[1-9]') then return false end
  return true
end
for _, entry in ipairs(__entries) do
  local e = entry[2]
  if e.d == 1 then
    local valid = e.t == 'n' or e.t == 's' or e.t == 'h' or e.t == 'e' or e.t == 'z'
    if valid and e.t == 's' and type(e.v) ~= 'string' then valid = false end
    if valid and (e.t == 'h' or e.t == 'e' or e.t == 'z') then
      if type(e.v) ~= 'table' or next(e.v) == nil then valid = false else
        for name, value in pairs(e.v) do
          if type(name) ~= 'string' then valid = false end
          if e.t == 'h' and type(value) ~= 'string' then valid = false end
          if e.t == 'z' and (type(value) ~= 'string' or not __validScore(value)) then valid = false end
          if e.t == 'e' and value ~= true then valid = false end
        end
      end
    end
    if valid and e.t == 'h' then
      local ordered, seen = 0, {}
      if type(e.f) ~= 'table' then valid = false else
        for index, field in pairs(e.f) do
          ordered = ordered + 1
          if type(index) ~= 'number' or index < 1 or index % 1 ~= 0 or type(field) ~= 'string' or e.v[field] == nil or seen[field] then
            valid = false
          else
            seen[field] = true
          end
        end
        for index = 1, ordered do if e.f[index] == nil then valid = false end end
        local total = 0
        for _ in pairs(e.v) do total = total + 1 end
        if total ~= ordered then valid = false end
      end
    end
    if valid and e.x ~= nil and (type(e.x) ~= 'string' or string.match(e.x, '^[1-9]%d*$') == nil or #e.x > 19 or (#e.x == 19 and e.x > '9223372036854775807')) then valid = false end
    if not valid then return redis.error_reply('request commit: malformed plan for ' .. entry[1]) end
  end
end
-- The write plan: the exact command sequence the save will issue, with its real keys, arguments, order and batches. It is built first, from the
-- validated entries, so that what is checked for permission below is what is executed afterwards, not a description of it (#261, DEC-041).
local __ops = {}
local function __batches(command, key, flat)
  local i = 1
  while i <= #flat do
    local op = {command, key}
    for j = i, math.min(i + 199, #flat) do op[#op + 1] = flat[j] end
    __ops[#__ops + 1] = op
    i = i + 200
  end
end
for _, entry in ipairs(__entries) do
  local key, e = entry[1], entry[2]
  if e.d == 1 then
    __ops[#__ops + 1] = {'DEL', key}
    if e.t == 's' then
      __ops[#__ops + 1] = {'SET', key, e.v}
    elseif e.t == 'h' then
      local flat = {}
      for _, field in ipairs(e.f) do flat[#flat + 1] = field; flat[#flat + 1] = e.v[field] end
      __batches('HSET', key, flat)
    elseif e.t == 'e' then
      local flat = {}
      for member in pairs(e.v) do flat[#flat + 1] = member end
      __batches('SADD', key, flat)
    elseif e.t == 'z' then
      local flat = {}
      for member, score in pairs(e.v) do flat[#flat + 1] = score; flat[#flat + 1] = member end
      __batches('ZADD', key, flat)
    end
    if e.t ~= 'n' and e.x ~= nil then
      if tonumber(e.x) <= __nowMs then __ops[#__ops + 1] = {'DEL', key} else __ops[#__ops + 1] = {'PEXPIREAT', key, e.x} end
    end
  end
end
-- The whole plan is checked against the account's ACL before the first write: a command the account may not run refuses the save with a NOPERM
-- error reply, with nothing written, deleted or re-expired. The message names the command and its position in the plan, never a key or a value.
for index, op in ipairs(__ops) do
  if not redis.acl_check_cmd(unpack(op)) then
    return redis.error_reply('NOPERM request commit: the account may not run ' .. op[1] .. ' (plan step ' .. index .. ' of ' .. #__ops .. ')')
  end
end
for _, op in ipairs(__ops) do __real.call(unpack(op)) end
return 1
LUA;

    /** Wrap a store script so it runs against the request overlay. */
    public static function wrap(string $script): string
    {
        return self::COMMON . "\n" . self::OVERLAY_HEAD . "\n"
            . "local __ov_result = (function(redis)\n" . $script . "\nend)(__overlayRedis)\n"
            . self::OVERLAY_TAIL;
    }

    public static function commitScript(): string
    {
        return self::COMMON . "\n" . self::COMMIT;
    }
}
