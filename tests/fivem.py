"""A pretended FXServer, for tests. It is NOT FiveM and was never compared with a running one.

It behaves as the documentation and the source describe: server.cfg with ensure/start/set/exec, resources with
fxmanifest.lua, /info.json, /dynamic.json and /players.json (names only with sv_playersToken), the console commands
ensure/start/stop/restart/refresh/status/say/clientkick/add_ace and, when cfxtl-people is started, its commands
(written again here in Python from share/cfxtl-people/server.lua). Extra for tests: join <name>, leave <id>.
"""
import json, os, re, shlex, sys, threading, time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

home = Path("/home/container")
port = int(os.environ.get("SERVER_PORT", "30120"))
convars = {"sv_maxclients": "30"}
ensures, started, players = [], [], {}
next_id = [1]
BUILT_IN = ["chat", "monitor", "sessionmanager", "hardcap", "rconlog"]


def say(text):
    print(text, flush=True)


def words(line):
    lex = shlex.shlex(line, posix=True)
    lex.whitespace_split = True
    lex.commenters = "#"
    lex.escape = ""
    try:
        return list(lex)
    except ValueError:
        return []


def found():
    all = {}
    for manifest in (home / "resources").rglob("fxmanifest.lua"):
        all[manifest.parent.name] = manifest.parent
    return all


def needs(folder):
    text = (folder / "fxmanifest.lua").read_text(errors="replace")
    block = re.search(r"dependenc(?:y|ies)\s*\{([^}]*)\}", text)
    one = re.findall(r"^dependency\s+['\"]([^'\"]+)", text, re.M)
    return (re.findall(r"['\"]([^'\"]+)['\"]", block.group(1)) if block else []) + one


def start(name):
    if name.startswith("["):
        for folder in found().values():
            if name in folder.relative_to(home / "resources").parts:
                start(folder.name)
        return
    if name in started:
        return
    all = found()
    if name not in all:
        if name in BUILT_IN:
            started.append(name)
            return say(f"Started resource {name}")
        return say(f"Couldn't find resource {name}.")
    for need in needs(all[name]):
        if not need.startswith("/"):
            start(need)
            if need not in started:
                return say(f"Couldn't start resource {name}.")
    started.append(name)
    say(f"Started resource {name}")


def stop(name):
    if name in started:
        started.remove(name)
        say(f"Stopping resource {name}")


def bans(write=None):
    path = home / "resources/[cfxtools]/cfxtl-people/bans.json"
    if write is not None:
        path.write_text(json.dumps(write))
    try:
        return json.loads(path.read_text())
    except (OSError, ValueError):
        return []


def command(line, from_cfg=False):
    w = words(line)
    if not w:
        return
    name, args = w[0].lower(), w[1:]
    if name in ("set", "sets", "setr") and len(args) > 1:
        convars[args[0].lower()] = args[1]
    elif name in ("sv_maxclients", "onesync", "sv_licensekey", "sv_hostname", "gamename") and args:
        convars[name] = args[0]
    elif name in ("ensure", "start") and args:
        if from_cfg:
            ensures.append(args[0])
        else:
            start(args[0])
    elif name == "stop" and args:
        stop(args[0])
    elif name == "restart" and args:
        stop(args[0])
        start(args[0])
    elif name == "exec" and args and (home / args[0]).is_file():
        read(home / args[0])
    elif name == "refresh":
        say(f"Found {len(found())} resources")
    elif name in ("add_ace", "add_principal", "remove_ace", "remove_principal"):
        say(f"ok {name} {' '.join(args)}")
    elif name in ("endpoint_add_tcp", "endpoint_add_udp"):
        pass
    elif from_cfg:
        return
    elif name == "link":
        (home / "server.cfg").rename(home / "server.real.cfg")
        (home / "server.cfg").symlink_to("server.real.cfg")
    elif name == "many" and args:
        folder = home / args[0]
        folder.mkdir(parents=True, exist_ok=True)
        for n in range(int(args[1]) if len(args) > 1 else 20000):
            (folder / f"f{n:05}.ytd").touch()
        say(f"made {args[0]}")
    elif name == "deaf":
        (home / "deaf").write_text("")
    elif name == "hear":
        (home / "deaf").unlink(missing_ok=True)
    elif name == "cfxtl_ban" and (home / "deaf").is_file():
        say("cfxtl: bans.json could not be written")
    elif name == "unlink":
        (home / "server.cfg").unlink()
        (home / "server.real.cfg").rename(home / "server.cfg")
    elif name == "quit":
        say("Server shutting down")
        os._exit(0)
    elif name == "version":
        say('"version" is "FXServer-master SERVER v1.0.0.12000 linux"')
    elif name == "say" and "chat" in started:
        say(f"console: {' '.join(args)}")
    elif name == "status" and "rconlog" in started:
        for number, p in players.items():
            say(f"{number} {p['identifiers'][0]} {p['name']} 127.0.0.1:{50000 + number} {p['ping']}")
    elif name == "clientkick" and "rconlog" in started and args:
        gone = players.pop(int(args[0]), None)
        say(f"dropped {gone['name']}: {' '.join(args[1:])}" if gone else "no such player")
    elif name == "join" and args:
        number = next_id[0]
        next_id[0] += 1
        ids = [f"license:{abs(hash(args[0])):040x}"[:48], f"fivem:{1000 + number}"]
        for ban in bans():
            if set(ids) & set(ban.get("ids", [])) and (ban.get("until", 0) == 0 or ban["until"] > time.time()):
                return say(f"refused {args[0]}: banned")
        players[number] = {"id": number, "name": " ".join(args), "identifiers": ids, "ping": 40 + number, "endpoint": "127.0.0.1"}
        say(f"joined {number} {' '.join(args)}")
    elif name == "leave" and args:
        players.pop(int(args[0]), None)
    elif name.startswith("cfxtl_") and "cfxtl-people" in started:
        ours(name, args)
    else:
        say(f"No such command {name}.")


def ours(name, args):
    if name == "cfxtl_reload":
        return say(f"cfxtl: {len(bans())} bans")
    player = players.get(int(args[0])) if args and args[0].isdigit() else None
    if not player:
        return say("cfxtl: no such player")
    if name == "cfxtl_kick":
        players.pop(player["id"])
        say(f"cfxtl: kicked {player['id']} ({' '.join(args[1:])})")
    elif name == "cfxtl_tell":
        say(f"cfxtl: told {player['id']}: {' '.join(args[1:])}")
    elif name == "cfxtl_ban":
        minutes = int(args[1])
        bans(bans() + [{"id": f"{int(time.time())}-{player['id']}", "name": player["name"], "ids": player["identifiers"], "reason": " ".join(args[2:]),
                        "until": int(time.time()) + minutes * 60 if minutes else 0, "at": int(time.time()), "by": "console"}])
        players.pop(player["id"])
        say(f"cfxtl: banned {player['id']}")


def read(path):
    for line in path.read_text(errors="replace").splitlines():
        command(line, True)


class Web(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        if self.path == "/info.json":
            data = {"server": "FXServer-master SERVER v1.0.0.12000 linux", "resources": ["hardcap", *[r for r in started if r != "hardcap"]], "vars": {}}
        elif self.path == "/dynamic.json":
            data = {"clients": len(players), "sv_maxclients": convars.get("sv_maxclients")}
        elif self.path == "/players.json":
            token = convars.get("sv_playerstoken")
            if token and self.headers.get("X-Players-Token") == token:
                data = list(players.values())
            else:
                data = [{"endpoint": "127.0.0.1", "id": 0, "identifiers": [], "name": "Player", "ping": 0} for _ in players]
        else:
            self.send_error(404)
            return
        body = json.dumps(data).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)


if (home / "server.cfg").is_file():
    read(home / "server.cfg")
for name in ensures:
    start(name)
server = ThreadingHTTPServer(("0.0.0.0", port), Web)
threading.Thread(target=server.serve_forever, daemon=True).start()
if (home / "slow").is_file():
    time.sleep(int((home / "slow").read_text() or 0))
say("Server license key authentication succeeded. Welcome!")
for line in sys.stdin:
    command(line.strip())
