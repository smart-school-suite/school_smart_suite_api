-- Puts dead letters back in the buffer, all or nothing per call. They keep the
-- epoch they were counted in, so they are not counted again.
--
-- KEYS[1] dead letters  KEYS[2] stream  KEYS[3] late events  KEYS[4] health
-- ARGV[1] dataset  ARGV[2] most records  ARGV[3] late before this time
-- ARGV[4..] only these ids

local entries = {}
if #ARGV > 3 then
  for i = 4, #ARGV do
    local entry = redis.call('XRANGE', KEYS[1], ARGV[i], ARGV[i])[1]
    if entry then entries[#entries + 1] = entry end
  end
else
  entries = redis.call('XRANGE', KEYS[1], '-', '+', 'COUNT', ARGV[2])
end

for _, entry in ipairs(entries) do
  local f = {}
  for i = 1, #entry[2], 2 do f[entry[2][i]] = entry[2][i + 1] end
  local hour = f.l
  if not hour then
    -- It is late by now even if it was not when it first arrived.
    hour = string.format('%d', math.floor(tonumber(string.match(entry[1], '^(%d+)')) / 3600000) * 3600)
    if tonumber(hour) >= tonumber(ARGV[3]) then hour = nil end
  end
  local fields = {'e', f.e, 'g', f.g or '0', 'k', tonumber(f.k or '0') + 1}
  if hour then
    fields[#fields + 1] = 'l'
    fields[#fields + 1] = hour
    redis.call('HINCRBY', KEYS[3], ARGV[1] .. '|' .. hour, 1)
  end
  redis.call('XADD', KEYS[2], '*', unpack(fields))
  redis.call('XDEL', KEYS[1], entry[1])
end
if #entries > 0 then redis.call('HINCRBY', KEYS[4], 'replayed:' .. ARGV[1], #entries) end
return #entries
