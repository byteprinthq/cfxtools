-- Part of "Tools for FiveM" (Byteprint, by Zrzur), MIT.
-- All commands are restricted: the console may use them, and in the game only who has "add_ace ... command.<name> allow".

local RESOURCE = GetCurrentResourceName()
local bans = {}
-- What could not be read, held until a copy of it lies on the disk.
local unread = nil

-- The words players see, chosen by the convar "cfxtl_language" or else by "locale" (sets locale "de-DE").
local WORDS = {
    en = { kicked = 'Kicked', staff = 'Staff', server = 'Server', forever = 'You are banned for good.', untill = 'You are banned until :date UTC.', banned = 'Banned: ', reason = 'no reason given' },
    ar = { kicked = 'تم طردك', staff = 'الفريق', server = 'الخادم', forever = 'أنت محظور نهائيًا.', untill = 'أنت محظور حتى :date UTC.', banned = 'تم حظرك: ', reason = 'دون ذكر السبب' },
    de = { kicked = 'Vom Server entfernt', staff = 'Team', server = 'Server', forever = 'Du bist dauerhaft gesperrt.', untill = 'Du bist bis :date UTC gesperrt.', banned = 'Gesperrt: ', reason = 'kein Grund genannt' },
    fr = { kicked = 'Expulsé', staff = 'Équipe', server = 'Serveur', forever = 'Vous êtes banni définitivement.', untill = 'Vous êtes banni jusqu’au :date UTC.', banned = 'Banni : ', reason = 'aucune raison donnée' },
    es = { kicked = 'Expulsado', staff = 'Equipo', server = 'Servidor', forever = 'Tienes el acceso prohibido para siempre.', untill = 'Tienes el acceso prohibido hasta el :date UTC.', banned = 'Acceso prohibido: ', reason = 'sin motivo indicado' },
    ru = { kicked = 'Вы отключены от сервера', staff = 'Команда сервера', server = 'Сервер', forever = 'Вы заблокированы навсегда.', untill = 'Вы заблокированы до :date UTC.', banned = 'Блокировка: ', reason = 'причина не указана' },
    zh = { kicked = '你已被移出服务器', staff = '管理团队', server = '服务器', forever = '你已被永久封禁。', untill = '你已被封禁至 :date UTC。', banned = '已封禁：', reason = '未说明原因' },
}

local function words()
    local language = GetConvar('cfxtl_language', GetConvar('locale', 'en'))
    return WORDS[string.lower(string.sub(language, 1, 2))] or WORDS.en
end

local FILE, GOOD = 'bans.json', 'bans.good.json'
-- Bans that could not be written yet: a reload must not forget them.
local pending = {}
local loaded = false

-- The list in a file's text; nil when it is no list of bans.
local function parse(raw)
    if string.match(raw, '^%s*$') then return {} end
    local ok, data = pcall(json.decode, raw)
    if not ok or type(data) ~= 'table' then return nil end
    for _, ban in pairs(data) do
        if type(ban) ~= 'table' then return nil end
    end
    return data
end

-- Written beside and renamed over, so that a stop half way leaves a whole file. Where renaming is not possible, written over.
local function write(name, text)
    if not SaveResourceFile(RESOURCE, name .. '.new', text, -1) then return false end
    local done = pcall(function()
        local folder = GetResourcePath(RESOURCE) .. '/'
        if not os.rename(folder .. name .. '.new', folder .. name) then
            -- Windows does not rename onto a file that is there.
            os.remove(folder .. name)
            assert(os.rename(folder .. name .. '.new', folder .. name))
        end
    end)
    if done then return true end
    if not SaveResourceFile(RESOURCE, name, text, -1) then return false end
    SaveResourceFile(RESOURCE, name .. '.new', '', -1)
    return true
end

local function load()
    local raw = LoadResourceFile(RESOURCE, FILE)
    -- Stopped between removing and renaming: the new file is the list.
    raw = raw or LoadResourceFile(RESOURCE, FILE .. '.new') or ''
    local data = parse(raw)
    if data then
        bans, unread = data, nil
        if LoadResourceFile(RESOURCE, GOOD) ~= raw and not write(GOOD, raw) then
            print('cfxtl: the safety copy ' .. GOOD .. ' could not be written.')
        end
    else
        unread = raw
        if loaded then
            print('cfxtl: bans.json cannot be read. It is left as it is; the bans read before stay in force.')
        else
            local good = parse(LoadResourceFile(RESOURCE, GOOD) or 'none')
            bans = good or {}
            print(good and 'cfxtl: bans.json cannot be read. It is left as it is; the bans of the last good copy are in force.'
                or 'cfxtl: bans.json cannot be read and there is no good copy, so nobody is kept out. Repair the file, then cfxtl_reload.')
        end
    end
    loaded = true
    local known = {}
    for _, ban in ipairs(bans) do known[ban.id or ''] = true end
    for _, ban in ipairs(pending) do
        if not known[ban.id] then bans[#bans + 1] = ban end
    end
end

local function save()
    if unread then
        local name = 'bans-unreadable-' .. os.time() .. '.json'
        if not SaveResourceFile(RESOURCE, name, unread, -1) then
            print('cfxtl: the unreadable bans.json could not be copied, so nothing is written over it.')
            return false
        end
        print('cfxtl: the unreadable bans.json is kept as ' .. name)
        unread = nil
    end
    local text = json.encode(bans)
    if not write(FILE, text) then
        print('cfxtl: bans.json could not be written.')
        return false
    end
    pending = {}
    if not write(GOOD, text) then print('cfxtl: the safety copy ' .. GOOD .. ' could not be written.') end
    return true
end

local function running(ban)
    local till = tonumber(ban['until']) or 0
    return till == 0 or till > os.time()
end

-- The ip is left out on purpose: it changes and is shared by whole households.
local function identifiers(player)
    local all = {}
    for _, id in ipairs(GetPlayerIdentifiers(player)) do
        if string.sub(id, 1, 3) ~= 'ip:' then all[#all + 1] = id end
    end
    return all
end

local function rest(args, from)
    local words = {}
    for n = from, #args do words[#words + 1] = args[n] end
    return table.concat(words, ' ')
end

local function say(source, text)
    if source == 0 then
        print(text)
    else
        TriggerClientEvent('chat:addMessage', source, { args = { words().server, text } })
    end
end

local function command(name, handler)
    RegisterCommand(name, function(source, args)
        handler(source, args)
    end, true)
end

command('cfxtl_kick', function(source, args)
    local player = args[1]
    if not player or not GetPlayerName(player) then return say(source, 'cfxtl: no such player') end
    local reason = rest(args, 2)
    DropPlayer(player, reason ~= '' and reason or words().kicked)
    say(source, 'cfxtl: kicked ' .. player)
end)

command('cfxtl_tell', function(source, args)
    local player = args[1]
    if not player or not GetPlayerName(player) then return say(source, 'cfxtl: no such player') end
    TriggerClientEvent('chat:addMessage', tonumber(player), { args = { words().staff, rest(args, 2) } })
    say(source, 'cfxtl: told ' .. player)
end)

-- cfxtl_ban <player id> <minutes, 0 for ever> <reason>
command('cfxtl_ban', function(source, args)
    local player, minutes = args[1], tonumber(args[2])
    if not player or not minutes or not GetPlayerName(player) then return say(source, 'cfxtl: cfxtl_ban <id> <minutes> <reason>') end
    local reason = rest(args, 3)
    load()
    local kept = {}
    for _, ban in ipairs(bans) do
        if running(ban) then kept[#kept + 1] = ban end
    end
    kept[#kept + 1] = {
        id = os.time() .. '-' .. math.random(100000, 999999),
        name = GetPlayerName(player),
        ids = identifiers(player),
        reason = reason,
        ['until'] = minutes > 0 and os.time() + math.floor(minutes) * 60 or 0,
        at = os.time(),
        by = source == 0 and 'console' or GetPlayerName(source),
    }
    bans = kept
    local written = save()
    if not written then pending[#pending + 1] = kept[#kept] end
    DropPlayer(player, words().banned .. (reason ~= '' and reason or words().reason))
    say(source, written and 'cfxtl: banned ' .. player or 'cfxtl: banned ' .. player .. ', but bans.json could not be written: the ban is lost when the resource stops')
end)

command('cfxtl_reload', function(source)
    load()
    if #pending > 0 then save() end
    say(source, 'cfxtl: ' .. #bans .. ' bans')
end)

AddEventHandler('playerConnecting', function(_, _, deferrals)
    local player = source
    deferrals.defer()
    Wait(0)
    for _, ban in ipairs(bans) do
        if running(ban) then
            for _, id in ipairs(identifiers(player)) do
                for _, banned in ipairs(ban.ids or {}) do
                    if id == banned then
                        local till = tonumber(ban['until']) or 0
                        local text = till == 0 and words().forever or string.gsub(words().untill, ':date', os.date('!%Y-%m-%d %H:%M', till))
                        return deferrals.done(text .. ' ' .. (ban.reason or ''))
                    end
                end
            end
        end
    end
    deferrals.done()
end)

load()
