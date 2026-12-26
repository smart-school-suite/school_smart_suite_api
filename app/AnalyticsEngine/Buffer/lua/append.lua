-- Stores events and updates the live read model, all or nothing per event.
--
-- KEYS[1] health hash   KEYS[2] live epoch   KEYS[3..] keys referenced by index
-- ARGV[1] JSON list of events:
--   s stream key       n max length     w length above which sheddable events are not stored
--   x sheddable (0/1)  c critical (0/1) d dedupe key (0: none)  t dedupe ttl
--   f dataset name     p payload        o live operations (see LiveProjector)
-- ARGV[2] now, in seconds   ARGV[3] 1 while live counting is on
--
-- Returns one status per event:
--   1 stored   2 duplicate, ignored   3 shed: counted live but not stored
--   4 refused: critical event and no room; nothing was changed, try again later

local events = cjson.decode(ARGV[1])
local result = {}

-- Without an epoch the reader takes everything from ClickHouse, so time during
-- which nothing was counted is never read as zero.
if ARGV[3] == '1' then redis.call('SET', KEYS[2], ARGV[2], 'NX') else redis.call('DEL', KEYS[2]) end

local function apply(op)
  local kind, key, ttl = op[1], KEYS[op[2]], op[3]
  if kind == 'h' then
    for field, by in pairs(op[4]) do redis.call('HINCRBY', key, field, by) end
  elseif kind == 'b' then
    local member = op[4]
    if redis.call('HEXISTS', key, member) == 0 then
      -- The bare member field marks a member as known; "#" counts members.
      if tonumber(redis.call('HGET', key, '#') or '0') >= op[6] then
        member = '__other__'
      else
        redis.call('HSET', key, member, 1)
        redis.call('HINCRBY', key, '#', 1)
      end
    end
    for measure, by in pairs(op[5]) do redis.call('HINCRBY', key, member .. '\31' .. measure, by) end
  elseif kind == 'u' then
    redis.call('PFADD', key, op[4])
  elseif kind == 'a' then
    -- GT: a late event must not make a user look less recently active.
    redis.call('ZADD', key, 'GT', op[5], op[4])
    redis.call('ZREMRANGEBYSCORE', key, '-inf', op[6])
  elseif kind == 'g' then
    if redis.call('HEXISTS', key, op[4]) == 1 or redis.call('HLEN', key) < op[6] then
      redis.call('HSET', key, op[4], op[5])
    end
  end
  redis.call('EXPIRE', key, ttl)
end

for i, event in ipairs(events) do
  local status = 1
  if event.d > 0 and redis.call('EXISTS', KEYS[event.d]) == 1 then
    status = 2
    redis.call('HINCRBY', KEYS[1], 'duplicates:' .. event.f, 1)
  else
    local length = redis.call('XLEN', KEYS[event.s])
    if length >= event.n or (event.x == 1 and event.c == 0 and length >= event.w) then
      status = event.c == 1 and 4 or 3
      redis.call('HINCRBY', KEYS[1], (status == 4 and 'refused:' or 'shed:') .. event.f, 1)
    else
      redis.call('XADD', KEYS[event.s], '*', 'e', event.p)
      redis.call('HINCRBY', KEYS[1], 'accepted:' .. event.f, 1)
    end
    if status ~= 4 then
      for _, op in ipairs(event.o) do apply(op) end
      if event.d > 0 then redis.call('SET', KEYS[event.d], 1, 'EX', event.t) end
    end
  end
  result[i] = status
end

return result
