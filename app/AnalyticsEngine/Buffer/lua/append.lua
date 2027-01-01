-- Stores events and updates the live read model in one atomic step.
--
-- KEYS[1] health hash      KEYS[2] live epoch       KEYS[3] manifest (base name)
-- KEYS[4] memory pressure  KEYS[5] losses           KEYS[6] retired epochs
-- KEYS[7] time live counting of active users began  KEYS[8] late events waiting
-- KEYS[9..] referenced by index
--
-- ARGV[1] JSON:
--   e  events:  s stream   n max length   w length above which sheddable events are not stored
--               x sheddable (0/1)  c critical (0/1)  d dedupe key (0: none)  t its ttl
--               f dataset    h hour it occurred   l hour if it arrived late, else 0
--               p payload    k how often replayed
--               o live operations of this event alone, for events that may be duplicates
--   o  live operations of all other events together (see LiveProjector): only
--      sheddable events, which are counted whether or not they are stored
-- ARGV[2] 1 while live counting is configured
--
-- Live counters belong to an epoch: "{key}@{epoch}". Losing one of them, or the
-- epoch itself, starts a new epoch. Each stored event carries the epoch it was
-- counted in ("g", 0: not counted), so a reader can add to the counters exactly
-- the events that are not in them. Nothing here relies on clocks agreeing.
--
-- Returns one status per event:
--   1 stored   2 duplicate, ignored   3 shed: counted live, not stored, entered as a loss
--   4 no room: nothing was changed for this event, send it again later

local input = cjson.decode(ARGV[1])
local time = redis.call('TIME')
local seconds = tonumber(time[1])
local pressure = tonumber(redis.call('GET', KEYS[4]) or '0')
local live = ARGV[2] == '1' and pressure < 2
local epoch = redis.call('GET', KEYS[2])

-- 1. Reads only: what will be done, and whether every counter is still there.
local manifest = epoch and (KEYS[3] .. '@' .. epoch)
local fresh = {}   -- counters to create: key => ttl
local damaged = epoch and redis.call('EXISTS', manifest) == 0

local function inspect(ops)
  for _, op in ipairs(ops) do
    if op[1] == 'h' or op[1] == 'b' or op[1] == 'u' then
      local key = KEYS[op[2]]
      if fresh[key] == nil then
        fresh[key] = false
        local name = key .. '@' .. epoch
        if redis.call('EXISTS', name) == 0 then
          local expires = redis.call('ZSCORE', manifest, name)
          if expires and tonumber(expires) > seconds then damaged = true end
          fresh[key] = op[3]
        end
      end
    end
  end
end

local statuses, lengths = {}, {}
local seen = {}
for i, event in ipairs(input.e) do
  if event.d > 0 and (seen[event.d] or redis.call('EXISTS', KEYS[event.d]) == 1) then
    statuses[i] = 2
  else
    local length = lengths[event.s] or redis.call('XLEN', KEYS[event.s])
    local shed = event.x == 1 and event.c == 0 and (length >= event.w or pressure >= 1)
    if length >= event.n or shed then
      statuses[i] = (event.c == 1 or event.d > 0) and 4 or 3
    else
      statuses[i] = 1
      length = length + 1
      if event.d > 0 then seen[event.d] = true end
    end
    lengths[event.s] = length
  end
end
if live and epoch and not damaged then
  inspect(input.o)
  for i, event in ipairs(input.e) do
    if event.o and statuses[i] == 1 then inspect(event.o) end
  end
end

-- 2. Writes. The first one fails as a whole when Redis is out of memory.
if epoch and (damaged or not live) then
  redis.call('ZADD', KEYS[6], seconds, epoch)
  redis.call('HINCRBY', KEYS[1], damaged and 'live_resets' or 'live_stops', 1)
end
if live and (not epoch or damaged) then
  local now = seconds * 1000 + math.floor(tonumber(time[2]) / 1000)
  epoch = string.format('%.0f', math.max(now, tonumber(epoch or '0') + 1))
  redis.call('SET', KEYS[2], epoch)
  manifest = KEYS[3] .. '@' .. epoch
  redis.call('ZADD', manifest, '+inf', '#')
  fresh = {}
  inspect(input.o)
  for i, event in ipairs(input.e) do
    if event.o and statuses[i] == 1 then inspect(event.o) end
  end
elseif not live and epoch then
  redis.call('DEL', KEYS[2], KEYS[7])
  epoch = false
end

local function apply(ops)
  for _, op in ipairs(ops) do
    local kind, key, ttl = op[1], KEYS[op[2]], op[3]
    if kind == 'h' or kind == 'b' or kind == 'u' then
      if fresh[key] then
        redis.call('ZADD', manifest, seconds + fresh[key], key .. '@' .. epoch)
        fresh[key] = false
      end
      key = key .. '@' .. epoch
    elseif kind == 's' then
      key = key .. '@' .. epoch
    end

    if kind == 'h' or kind == 's' then
      for field, by in pairs(op[4]) do redis.call('HINCRBY', key, field, by) end
    elseif kind == 'b' then
      for member, measures in pairs(op[4]) do
        if redis.call('HEXISTS', key, member) == 0 then
          -- The bare member field marks a member as known; "#" counts members.
          if tonumber(redis.call('HGET', key, '#') or '0') >= op[5] then
            member = '__other__'
          else
            redis.call('HSET', key, member, 1)
            redis.call('HINCRBY', key, '#', 1)
          end
        end
        for measure, by in pairs(measures) do redis.call('HINCRBY', key, member .. '\31' .. measure, by) end
      end
    elseif kind == 'u' then
      redis.call('PFADD', key, unpack(op[4]))
    elseif kind == 'a' then
      -- GT: a late event must not make a user look less recently active.
      for member, score in pairs(op[4]) do redis.call('ZADD', key, 'GT', score, member) end
      redis.call('ZREMRANGEBYSCORE', key, '-inf', op[5])
    elseif kind == 'g' then
      if redis.call('HEXISTS', key, op[4]) == 1 or redis.call('HLEN', key) < op[6] then
        redis.call('HSET', key, op[4], op[5])
      end
    end
    redis.call('EXPIRE', key, ttl)
  end
end

local tally = {}
local function count(name, by) tally[name] = (tally[name] or 0) + by end

if live then
  redis.call('SET', KEYS[7], seconds, 'NX')
  apply(input.o)
end
for i, event in ipairs(input.e) do
  local status = statuses[i]
  if status == 1 then
    local fields = {'e', event.p, 'g', live and epoch or '0'}
    if event.l > 0 then
      fields[#fields + 1] = 'l'
      fields[#fields + 1] = event.l
      redis.call('HINCRBY', KEYS[8], event.f .. '|' .. event.l, 1)
    end
    redis.call('XADD', KEYS[event.s], '*', unpack(fields))
    if live and event.o then apply(event.o) end
    if event.d > 0 then redis.call('SET', KEYS[event.d], 1, 'EX', event.t) end
    count('accepted:' .. event.f, 1)
  elseif status == 2 then
    -- Whoever keeps sending it still does not know: keep remembering.
    redis.call('EXPIRE', KEYS[event.d], event.t)
    count('duplicates:' .. event.f, 1)
  elseif status == 3 then
    redis.call('HINCRBY', KEYS[5], event.h .. '|' .. event.f .. '|shed', 1)
    count('shed:' .. event.f, 1)
  else
    count('refused:' .. event.f, 1)
  end
end
for name, by in pairs(tally) do redis.call('HINCRBY', KEYS[1], name, by) end
redis.call('HSET', KEYS[1], 'last_received_at', seconds)

return statuses
