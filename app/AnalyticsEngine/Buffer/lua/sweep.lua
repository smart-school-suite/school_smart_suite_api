-- Deletes counters of ended epochs, a few at a time, and forgets expired ones.
--
-- KEYS[1] retired epochs  KEYS[2] manifest (base name)  KEYS[3] live epoch
-- ARGV[1] most keys to delete
-- Returns the number of keys deleted.

local now = tonumber(redis.call('TIME')[1])
local epoch = redis.call('GET', KEYS[3])
if epoch then redis.call('ZREMRANGEBYSCORE', KEYS[2] .. '@' .. epoch, '-inf', now - 60) end

local retired = redis.call('ZRANGE', KEYS[1], 0, 0)[1]
if not retired then return 0 end
local manifest = KEYS[2] .. '@' .. retired
local names = redis.call('ZRANGE', manifest, 0, ARGV[1] - 1)
if #names > 0 then
  redis.call('UNLINK', unpack(names))
  redis.call('ZREM', manifest, unpack(names))
end
if redis.call('EXISTS', manifest) == 0 then redis.call('ZREM', KEYS[1], retired) end
return #names
