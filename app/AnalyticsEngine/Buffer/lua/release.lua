-- Gives a batch back, to be claimed again after a delay. Ignored when the lease
-- ran out meanwhile and another worker has the batch.
--
-- KEYS[1] leases  KEYS[2] batches  KEYS[3] health  KEYS[4] a key that never exists
-- ARGV[1] batch id  ARGV[2] delay (ms)  ARGV[3] 1: this attempt does not count
-- ARGV[4] error  ARGV[5] claim number this worker holds  ARGV[6] dataset

local raw = redis.call('HGET', KEYS[2], ARGV[1])
if not raw then return 0 end
local batch = cjson.decode(raw)
if batch.claims ~= tonumber(ARGV[5]) then return 0 end
redis.call('DEL', KEYS[4])
local time = redis.call('TIME')

if ARGV[3] == '1' then batch.attempt = batch.attempt - 1 end
batch.error = ARGV[4]
batch.failed_at = batch.failed_at or tonumber(time[1])
-- The first failure and the last few: enough to see what happened.
local errors = batch.errors or {}
errors[#errors + 1] = {at = tonumber(time[1]), error = ARGV[4]}
if #errors > 5 then table.remove(errors, 2) end
batch.errors = errors

redis.call('HSET', KEYS[2], ARGV[1], cjson.encode(batch))
redis.call('ZADD', KEYS[1], time[1] * 1000 + math.floor(time[2] / 1000) + ARGV[2], ARGV[1])
redis.call('HINCRBY', KEYS[3], (ARGV[3] == '1' and 'unavailable:' or 'rejected:') .. ARGV[6], 1)
return 1
