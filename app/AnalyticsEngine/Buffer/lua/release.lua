-- Gives a batch back, to be claimed again after a delay.
--
-- KEYS[1] leases  KEYS[2] batches
-- ARGV[1] batch id  ARGV[2] delay (ms)  ARGV[3] 1: this attempt does not count
-- ARGV[4] error, kept for analytics:status

local raw = redis.call('HGET', KEYS[2], ARGV[1])
if not raw then return 0 end
local batch = cjson.decode(raw)
if ARGV[3] == '1' then batch.attempt = batch.attempt - 1 end
batch.error = ARGV[4]
redis.call('HSET', KEYS[2], ARGV[1], cjson.encode(batch))
local time = redis.call('TIME')
redis.call('ZADD', KEYS[1], time[1] * 1000 + math.floor(time[2] / 1000) + ARGV[2], ARGV[1])
return 1
