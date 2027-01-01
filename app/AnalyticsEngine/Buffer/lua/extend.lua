-- Prolongs the lease of a batch, and notes which of its events were already stored
-- before the first insert, so every attempt inserts the same rows. Returns 0 when
-- the batch now belongs to another worker.
--
-- KEYS[1] leases  KEYS[2] batches  KEYS[3] a key that never exists
-- ARGV[1] batch id  ARGV[2] lease (ms)  ARGV[3] claim number this worker holds
-- ARGV[4] JSON list of event ids already stored, or ''

local raw = redis.call('HGET', KEYS[2], ARGV[1])
if not raw then return 0 end
local batch = cjson.decode(raw)
if batch.claims ~= tonumber(ARGV[3]) then return 0 end
redis.call('DEL', KEYS[3])
local time = redis.call('TIME')
if ARGV[4] ~= '' then
  batch.known = ARGV[4]
  redis.call('HSET', KEYS[2], ARGV[1], cjson.encode(batch))
end
redis.call('ZADD', KEYS[1], time[1] * 1000 + math.floor(time[2] / 1000) + ARGV[2], ARGV[1])
return 1
