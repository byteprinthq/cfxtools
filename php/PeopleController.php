<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;

final class PeopleController
{
    use Guards;

    public function index(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'people', 'file.read', 'file.read-content');
        $files = new ServerFiles($server);
        $cfg = Resources::cfg($files);
        $state = (new Console($server))->state();
        $token = $cfg->value('sv_playersToken');
        $online = $state === 'running' ? People::online($server, $token, $request->user()->can('control.console', $server)) : ['how' => 'off', 'players' => [], 'count' => null];

        return new JsonResponse($online + [
            'state' => $state,
            'token' => $token !== null && $token !== '',
            'ours' => People::ours($files),
            'bans' => People::bans($files),
            'broken' => People::broken($files),
            'txadmin' => Place::txAdmin($server),
        ]);
    }

    /** Lets the server give the names to whoever knows the token: the panel. The token is never shown. */
    public function names(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'people', 'file.read', 'file.read-content', 'file.update', 'file.create', 'control.console');
        $token = Edit::cfg($server, function (Cfg $cfg): string {
            $token = (string) $cfg->value('sv_playersToken');
            if (preg_match('/^[A-Za-z0-9]{8,80}$/D', $token) !== 1) {
                $token = People::token();
                $cfg->add('set sv_playersToken "'.$token.'"');
            }

            return $token;
        });
        $console = new Console($server);
        $console->state() === 'running' && $console->say('set sv_playersToken "'.$token.'"');
        $this->log($server, 'token');

        return $this->index($request, $server);
    }

    public function act(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'people', 'control.console');
        $sent = $request->validate([
            'do' => ['required', 'in:kick,message,ban,unban'],
            'id' => ['nullable', 'integer', 'between:1,999999'], 'ban' => ['nullable', 'string', 'regex:/^[\w\-]{1,40}$/D'],
            'name' => ['nullable', 'string', 'max:80'], 'text' => ['nullable', 'string', 'max:200'],
            'minutes' => ['nullable', 'integer', 'in:0,60,1440,4320,10080,43200'],
        ]);
        $do = $sent['do'];
        $id = (int) ($sent['id'] ?? 0);
        $text = Console::words($sent['text'] ?? '');
        $files = new ServerFiles($server);
        $ours = People::ours($files);
        $console = new Console($server);
        $name = Console::words($sent['name'] ?? '', 60) ?: ($id > 0 ? "#$id" : '');

        if ($do === 'unban') {
            $this->may($request, $server, 'people', 'file.read', 'file.read-content', 'file.update');
            People::lift($server, (string) ($sent['ban'] ?? ''));
        } else {
            throw_unless($console->state() === 'running', new Refused('offline', 409));
            throw_if($do !== 'message' && $id === 0, new Refused('value'));
            throw_if($do === 'message' && $text === '', new Refused('text'));
            throw_if(! $ours && ($do === 'ban' || ($do === 'message' && $id > 0)), new Refused('needs_ours', 409));
            if ($do === 'ban') {
                $before = count(People::bans($files));
                $console->say(rtrim("cfxtl_ban $id ".(int) ($sent['minutes'] ?? 0)." \"$text\""));
                // The console gives no answer to count on; the list of bans is.
                for ($n = 0; $n < 8 && count(People::bans($files)) <= $before; $n++) {
                    usleep(400_000);
                }
                throw_unless(count(People::bans($files)) > $before, new Refused('silent', 409));
            } elseif ($do === 'kick') {
                // Ours says its own word in the server's language; the stock command needs one.
                $word = $text ?: Console::words((string) trans('ext-cfxtools::ui.ingame.kicked', [], (string) $request->user()->language));
                $console->say($ours ? rtrim("cfxtl_kick $id ".($text === '' ? '' : "\"$text\"")) : "clientkick $id \"$word\"");
            } else {
                $console->say($id > 0 ? "cfxtl_tell $id \"$text\"" : "say $text");
            }
        }
        $this->log($server, $do === 'message' && $id === 0 ? 'message_all' : $do, ['name' => $do === 'message' && $id === 0 ? '' : $name]);
        if ($do === 'ban') {
            Zrzur::event('player_banned', $server, ['server' => $server->name, 'name' => $name, 'who' => $request->user()->username], url("/server/{$server->uuidShort}/cfxtools"));
        }

        return new JsonResponse(['ok' => true]);
    }
}
