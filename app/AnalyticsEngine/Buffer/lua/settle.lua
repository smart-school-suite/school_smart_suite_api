-- Finishes a batch: its records leave the buffer, some possibly to the dead letters.
-- Does nothing when another worker already finished it.
--
-- KEYS[1] stream  KEYS[2] leases  KEYS[3] batches  KEYS[4] state
-- KEYS[5] dead letters  KEYS[6] health  KEYS[7] late events  KEYS[8] losses
-- KEYS[9] a key that never exists
-- ARGV[1] batch id  ARGV[2] dataset  ARGV[3] dead letter max length
-- ARGV[4] JSON: reasons (record id => reason), late (hour => records),
--   stored, duplicates, insert_ms, lag_ms
-- ARGV[5..] ids of all records of the batch

local raw = redis.call('HGET', KEYS[3], ARGV[1])
if not raw then return 0 end
local batch = cjson.decode(raw)
local result = cjson.decode(ARGV[4])
local time = redis.call('TIME')
redis.call('DEL', KEYS[9]) -- allows the writes below when Redis is full, see claim.lua

local dead, dropped = 0, {}
for id, reason in pairs(result.reasons) do
  local entry = redis.call('XRANGE', KEYS[1], id, id)[1]
  if entry then
    local fields = entry[2]
    for _, extra in ipairs({'reason', reason, 'batch', ARGV[1], 'attempts', batch.attempt, 'failed_at', time[1],
      'first_failed_at', batch.failed_at or time[1], 'errors', cjson.encode(batch.errors or {})}) do
      fields[#fields + 1] = extra
    end
    -- Full: the oldest makes room, and that is a loss like any other.
    if redis.call('XLEN', KEYS[5]) >= tonumber(ARGV[3]) then
      local oldest = redis.call('XRANGE', KEYS[5], '-', '+', 'COUNT', 1)[1]
      redis.call('XDEL', KEYS[5], oldest[1])
      local hour = math.floor(tonumber(string.match(oldest[1], '^(%d+)')) / 3600000) * 3600
      redis.call('HINCRBY', KEYS[8], string.format('%d', hour) .. '|' .. ARGV[2] .. '|dead_letters_full', 1)
      redis.call('HINCRBY', KEYS[6], 'dead_dropped:' .. ARGV[2], 1)
    end
    redis.call('XADD', KEYS[5], '*', unpack(fields))
    dead = dead + 1
  end
end
for i = 5, #ARGV, 1000 do
  redis.call('XDEL', KEYS[1], unpack(ARGV, i, math.min(i + 999, #ARGV)))
end
redis.call('ZREM', KEYS[2], ARGV[1])
redis.call('HDEL', KEYS[3], ARGV[1])
redis.call('HINCRBY', KEYS[4], 'inflight', -batch.count)
for hour, records in pairs(result.late) do
  local field = ARGV[2] .. '|' .. hour
  if redis.call('HINCRBY', KEYS[7], field, -records) <= 0 then redis.call('HDEL', KEYS[7], field) end
end

local function add(name, by) if by > 0 then redis.call('HINCRBY', KEYS[6], name .. ':' .. ARGV[2], by) end end
add('stored', result.stored)
add('deduplicated', result.duplicates)
add('dead', dead)
if result.stored > 0 then
  add('inserts', 1)
  add('insert_ms', result.insert_ms)
  redis.call('HSET', KEYS[6], 'last_stored_at:' .. ARGV[2], time[1], 'last_lag_ms:' .. ARGV[2], result.lag_ms)
end
return 1
