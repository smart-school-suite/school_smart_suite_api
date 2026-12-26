-- Finishes a batch: its records leave the buffer, some possibly to the dead letters.
-- Does nothing when another worker already finished it.
--
-- KEYS[1] stream  KEYS[2] leases  KEYS[3] batches  KEYS[4] state
-- KEYS[5] dead letters  KEYS[6] health
-- ARGV[1] batch id  ARGV[2] dataset  ARGV[3] reason for the dead letters
-- ARGV[4] dead letter max length  ARGV[5] number of dead ids
-- ARGV[6..] dead ids, then stored ids

local raw = redis.call('HGET', KEYS[3], ARGV[1])
if not raw then return 0 end
local batch = cjson.decode(raw)
local dead = tonumber(ARGV[5])

for i = 6, 5 + dead do
  local entry = redis.call('XRANGE', KEYS[1], ARGV[i], ARGV[i])[1]
  if entry then
    redis.call('XADD', KEYS[5], 'MAXLEN', '~', ARGV[4], '*', 'e', entry[2][2], 'reason', ARGV[3], 'batch', ARGV[1])
  end
end
for i = 6, #ARGV, 1000 do
  redis.call('XDEL', KEYS[1], unpack(ARGV, i, math.min(i + 999, #ARGV)))
end

redis.call('ZREM', KEYS[2], ARGV[1])
redis.call('HDEL', KEYS[3], ARGV[1])
redis.call('HINCRBY', KEYS[4], 'inflight', -batch.count)

local time = redis.call('TIME')
local stored = #ARGV - 5 - dead
if stored > 0 then
  redis.call('HINCRBY', KEYS[6], 'stored:' .. ARGV[2], stored)
  redis.call('HSET', KEYS[6], 'last_stored_at:' .. ARGV[2], time[1])
end
if dead > 0 then redis.call('HINCRBY', KEYS[6], 'dead:' .. ARGV[2], dead) end
return 1
