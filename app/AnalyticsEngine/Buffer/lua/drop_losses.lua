-- KEYS[1] losses being exported  ARGV[1] id of the export that is done
if redis.call('HGET', KEYS[1], '#') == ARGV[1] then return redis.call('DEL', KEYS[1]) end
return 0
