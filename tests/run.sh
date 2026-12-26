#!/usr/bin/env bash
# tests/run.sh <panel>   (byteprint-live1, byteprint-all, ...). The extension must be installed there.
# Makes its own image, egg, server and people, runs every part, takes away only what it made.
# One line for each part; a code other than 0 when anything was wrong or did not run.
set -u; cd "$(dirname "$0")/.."; export MSYS_NO_PATHCONV=1
panel=${1:?usage: tests/run.sh <panel>}; box=$panel-panel-1; fail=0
docker exec "$box" test -f /app/extensions/cfxtools/extension.json || { echo "cfxtools is not installed on $panel"; exit 2; }
docker image inspect byteprint-cfxtools-test:1 >/dev/null 2>&1 || docker build -q -t byteprint-cfxtools-test:1 tests >/dev/null || { echo "image: did not build"; exit 2; }
docker exec "$box" rm -rf /tmp/cfxtl-t && docker exec "$box" mkdir -p /tmp/cfxtl-t || exit 2
tar -cf - php tests share zrzur.json | docker exec -i "$box" tar -C /tmp/cfxtl-t -xf - || { echo "copying: failed"; exit 2; }

part() {
    name=$1; shift
    out=$("$@" 2>&1); code=$?
    last=$(printf '%s\n' "$out" | grep -E '[0-9]+ asked, [0-9]+ wrong' | tail -1)
    if [ "$code" -eq 0 ] && [[ $last == *" asked, 0 wrong"* ]]; then
        echo "$name: ${last%% asked*} right"
        printf '%s\n' "$out" | grep '^skipped' || true
    else
        echo "$name: FAILED (exit $code)"
        printf '%s\n' "$out" | grep -E -m8 'wanted|^[A-Za-z]*(Exception|Error):'
        printf '%s\n' "$out" | tail -15
        fail=1
    fi
}
# The time limits are inside the panel, so that nothing goes on there after this ends.
part units docker exec "$box" timeout 200 php /tmp/cfxtl-t/tests/units.php
part gone docker exec "$box" timeout 100 php /tmp/cfxtl-t/tests/gone.php
part page timeout 60 node tests/here.mjs
part lua timeout 100 python tests/lua.py "$panel-cache-1"
# Where the panel reaches a game server of its node. On Docker Desktop by name. Where that name does not exist, the game is published on the
# address of the game network, which containers reach and the outside does not.
game=127.0.0.1; reach=${REACH:-host.docker.internal}
if ! docker exec "$box" getent hosts "$reach" >/dev/null 2>&1; then
    game=$(docker network inspect pterodactyl_nw -f '{{(index .IPAM.Config 0).Gateway}}' 2>/dev/null); reach=$game
fi
part panel docker exec -e REACH="$reach" -e GAME_IP="$game" "$box" timeout 1800 php /tmp/cfxtl-t/tests/panel.php
[ $fail -eq 0 ] || docker exec "$box" timeout 200 php /tmp/cfxtl-t/tests/panel.php clean >/dev/null 2>&1
exit $fail
