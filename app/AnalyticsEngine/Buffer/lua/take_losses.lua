-- Sets the loss counters aside for export, under one id until they are deleted
-- (drop_losses.lua), so a repeated export is recognised.
--
-- KEYS[1] losses  KEYS[2] losses being exported  ARGV[1] id for a new export

if redis.call('EXISTS', KEYS[2]) == 0 then
  if redis.call('EXISTS', KEYS[1]) == 0 then return {} end
  redis.call('RENAME', KEYS[1], KEYS[2])
  redis.call('HSET', KEYS[2], '#', ARGV[1])
end
return redis.call('HGETALL', KEYS[2])
