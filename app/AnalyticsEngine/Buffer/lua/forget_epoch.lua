-- Ends an epoch whose counters turned out to be incomplete. The next event
-- starts a new one; until then ClickHouse answers alone.
--
-- KEYS[1] live epoch  KEYS[2] retired epochs  KEYS[3] health  KEYS[4] a key that never exists
-- ARGV[1] the epoch

if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end
redis.call('DEL', KEYS[4])
redis.call('DEL', KEYS[1])
redis.call('ZADD', KEYS[2], redis.call('TIME')[1], ARGV[1])
redis.call('HINCRBY', KEYS[3], 'live_resets', 1)
return 1
