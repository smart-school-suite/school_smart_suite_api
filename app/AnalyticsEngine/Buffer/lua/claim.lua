-- Hands one batch to one worker.
--
-- A batch is a contiguous range of the stream, recorded in the same step that
-- claims it. Every later attempt gets exactly the same records under the same
-- batch id, which is what lets ClickHouse recognise a repeated insert.
--
-- KEYS[1] stream  KEYS[2] leases (batch id by time it may be claimed again)
-- KEYS[3] batches (batch id => JSON)  KEYS[4] state (cursor, inflight)
-- ARGV[1] id for a new batch  ARGV[2] batch size  ARGV[3] flush interval (ms)
-- ARGV[4] lease (ms)  ARGV[5] 1: flush whatever waits
--
-- Returns nil or {batch id, attempt, entries}.

local time = redis.call('TIME')
local now = time[1] * 1000 + math.floor(time[2] / 1000)

-- 1. A batch whose retry is due, or whose worker disappeared.
local due = redis.call('ZRANGEBYSCORE', KEYS[2], '-inf', now, 'LIMIT', 0, 1)[1]
if due then
  local raw = redis.call('HGET', KEYS[3], due)
  if raw then
    local batch = cjson.decode(raw)
    batch.attempt = batch.attempt + 1
    redis.call('HSET', KEYS[3], due, cjson.encode(batch))
    redis.call('ZADD', KEYS[2], now + ARGV[4], due)
    return {due, batch.attempt, redis.call('XRANGE', KEYS[1], batch.first, batch.last)}
  end
  redis.call('ZREM', KEYS[2], due)
end

-- 2. A new batch, once enough records wait or the oldest has waited long enough.
local cursor = redis.call('HGET', KEYS[4], 'cursor') or '0-0'
local oldest = redis.call('XRANGE', KEYS[1], '(' .. cursor, '+', 'COUNT', 1)[1]
if not oldest then return nil end

local waiting = redis.call('XLEN', KEYS[1]) - tonumber(redis.call('HGET', KEYS[4], 'inflight') or '0')
local age = now - tonumber(string.match(oldest[1], '^(%d+)'))
if ARGV[5] ~= '1' and waiting < tonumber(ARGV[2]) and age < tonumber(ARGV[3]) then return nil end

local entries = redis.call('XRANGE', KEYS[1], '(' .. cursor, '+', 'COUNT', ARGV[2])
local batch = {first = entries[1][1], last = entries[#entries][1], count = #entries, attempt = 1}
redis.call('HSET', KEYS[3], ARGV[1], cjson.encode(batch))
redis.call('ZADD', KEYS[2], now + ARGV[4], ARGV[1])
redis.call('HSET', KEYS[4], 'cursor', batch.last)
redis.call('HINCRBY', KEYS[4], 'inflight', batch.count)
return {ARGV[1], 1, entries}
