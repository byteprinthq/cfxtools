"""Runs share/cfxtl-people/server.lua for real, with the natives of FiveM stood in, inside the Lua of a Redis container.
   python tests/lua.py byteprint-live2-cache-1        (Lua 5.1; FiveM runs 5.4, and this is not FiveM)"""
import subprocess, sys
from pathlib import Path

code = (Path(__file__).parent.parent / "share/cfxtl-people/server.lua").read_text(encoding="utf-8")
stubs = r"""
local commands, events, dropped, said, files, printed = {}, {}, {}, {}, {}, {}
local names = { ['1'] = 'Alma', ['2'] = 'Benno', [1] = 'Alma', [2] = 'Benno' }
local json = { encode = cjson.encode, decode = cjson.decode }
local function GetCurrentResourceName() return 'cfxtl-people' end
local function LoadResourceFile(_, f) return files[f] end
local full = false
local function SaveResourceFile(_, f, d) if full then return false end files[f] = d return true end
local function GetResourcePath() return 'res' end
local function RegisterCommand(n, fn, restricted) commands[n] = { fn, restricted } end
local function AddEventHandler(n, fn) events[n] = fn end
local function GetPlayerName(p) return names[p] end
local function GetPlayerIdentifiers(p) return { 'license:' .. names[tonumber(p) or p], 'ip:10.0.0.1' } end
local function DropPlayer(p, r) dropped[#dropped + 1] = p .. ':' .. r end
local function TriggerClientEvent(_, to, m) said[#said + 1] = tostring(to) .. ':' .. m.args[2] end
local function Wait() end
local os = { time = function() return 1000000 end, date = function() return 'DATE' end,
    remove = function(p) files[string.sub(p, 5)] = nil return true end,
    rename = function(a, b) a, b = string.sub(a, 5), string.sub(b, 5) if files[a] == nil then return nil end files[b] = files[a] files[a] = nil return true end }
local math = { random = function() return 123456 end, floor = math.floor }
local function print(t) printed[#printed + 1] = t end
local source = 0
local language = 'en'
local function GetConvar(n, d) if n == 'locale' then return language end return d end
"""
checks = r"""
local asked, wrong = 0, {}
local function is(what, want, got) asked = asked + 1 if want ~= got then wrong[#wrong + 1] = what .. ': ' .. tostring(want) .. ' / ' .. tostring(got) end end
local function connect(p) local done = 'unset' source = p events.playerConnecting('x', nil, { defer = function() end, done = function(r) done = r or 'in' end }) return done end
for _, n in ipairs({ 'cfxtl_kick', 'cfxtl_tell', 'cfxtl_ban', 'cfxtl_reload' }) do is(n .. ' restricted', true, commands[n] and commands[n][2]) end
commands.cfxtl_kick[1](0, { '1', 'too', 'loud' }) is('kick', '1:too loud', dropped[1])
commands.cfxtl_kick[1](0, { '9' }) is('kick nobody', 1, #dropped)
commands.cfxtl_tell[1](0, { '2', 'hi', 'there' }) is('tell', '2:hi there', said[1])
is('before', 'in', connect(1))
commands.cfxtl_ban[1](0, { '1', '60', 'cheating' }) is('ban drops', '1:Banned: cheating', dropped[2])
local saved = cjson.decode(files['bans.json'])
is('saved until', 1003600, saved[1]['until']) is('no ip kept', 1, #saved[1].ids) is('by', 'console', saved[1].by)
is('banned stays out', 'You are banned until DATE UTC. cheating', connect(1))
is('the other may', 'in', connect(2))
commands.cfxtl_ban[1](0, { '2' }) is('ban without time', 1, #cjson.decode(files['bans.json']))
commands.cfxtl_ban[1](0, { '2', '0' }) is('for ever', 'You are banned for good. ', connect(2))
language = 'ar-AE' is('arabic words', 'أنت محظور نهائيًا. ', connect(2))
commands.cfxtl_kick[1](0, { '1' }) is('arabic kick', '1:تم طردك', dropped[#dropped])
language = 'xx' commands.cfxtl_kick[1](0, { '1' }) is('unknown language', '1:Kicked', dropped[#dropped]) language = 'en'
files['bans.json'] = 'broken{' commands.cfxtl_reload[1](0, {})
is('broken file keeps the bans in force', 'You are banned for good. ', connect(2))
is('and is left as it is', 'broken{', files['bans.json'])
commands.cfxtl_ban[1](0, { '1', '5', 'x' })
is('the broken one is kept beside', 'broken{', files['bans-unreadable-1000000.json'])
is('nothing lost', 3, #cjson.decode(files['bans.json']))
local function said_in_console(part) for n = #printed, 1, -1 do if string.find(tostring(printed[n]), part, 1, true) then return true end end return false end
-- A fresh start of the resource.
files = {} start()
commands.cfxtl_ban[1](0, { '1', '0', 'x' })
files['bans.json'] = 'broken{' printed = {} start()
is('broken at start: the last good copy keeps them out', 'You are banned for good. x', connect(1))
is('and it is said', true, said_in_console('last good copy'))
is('the broken file is left', 'broken{', files['bans.json'])
files = { ['bans.json'] = 'broken{' } printed = {} start()
is('no good copy: in', 'in', connect(1))
is('and no claim that bans hold', false, said_in_console('stay in force'))
is('said plainly', true, said_in_console('nobody is kept out'))
files = {} start()
full = true printed = {}
commands.cfxtl_ban[1](0, { '1', '0', 'x' })
is('a failed write is said', true, said_in_console('could not be written'))
commands.cfxtl_reload[1](0, {})
is('the ban holds over a reload', 'You are banned for good. x', connect(1))
full = false
commands.cfxtl_reload[1](0, {})
is('written when it can be', 1, files['bans.json'] and #cjson.decode(files['bans.json']) or 0)
is('nothing left beside', nil, files['bans.json.new'])
files = { ['bans.json.new'] = files['bans.json'] } start()
is('stopped between remove and rename', 'You are banned for good. x', connect(1))
files['bans.json'] = '[]' start()
is('a lifted ban does not come back', 'in', connect(1))
return asked .. ' asked, ' .. #wrong .. ' wrong ' .. table.concat(wrong, ' | ')
"""
script = stubs + "local function start()\n" + code + "\nend\nstart()\n" + checks
out = subprocess.run(["docker", "exec", "-i", sys.argv[1], "sh", "-c", 'cat > /tmp/cfxtl.lua && redis-cli --eval /tmp/cfxtl.lua; rm /tmp/cfxtl.lua'], input=script.encode(), capture_output=True)
print((out.stdout + out.stderr).decode(errors="replace").strip())
sys.exit(0 if b" 0 wrong" in out.stdout else 1)
