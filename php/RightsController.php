<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;

final class RightsController
{
    use Guards;

    public function index(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'permissions', 'file.read', 'file.read-content');
        $files = new ServerFiles($server);

        return new JsonResponse(Rights::read(Resources::cfg($files)) + ['ours' => People::ours($files), 'txadmin' => Place::txAdmin($server)]);
    }

    public function change(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'permissions', 'file.read', 'file.read-content', 'file.update', 'file.create');
        $sent = $request->validate([
            'do' => ['required', 'in:allow,disallow,join,leave'], 'who' => ['required', 'string', 'max:100'],
            'can' => ['nullable', 'in:own,'.implode(',', array_keys(Rights::ABILITIES))], 'object' => ['nullable', 'string', 'max:64'],
            'group' => ['nullable', 'string', 'max:48'], 'name' => ['nullable', 'string', 'max:60'],
        ]);
        $told = Edit::cfg($server, fn (Cfg $cfg): array => match ($sent['do']) {
            'allow' => Rights::allow($cfg, $sent['who'], (string) ($sent['can'] ?? 'own'), $sent['object'] ?? null),
            'disallow' => Rights::disallow($cfg, $sent['who'], (string) ($sent['can'] ?? 'own'), $sent['object'] ?? null),
            'join' => Rights::join($cfg, $sent['who'], (string) ($sent['group'] ?? ''), (string) ($sent['name'] ?? '')),
            'leave' => Rights::leave($cfg, $sent['who'], (string) ($sent['group'] ?? '')),
        });
        $console = new Console($server);
        if ($console->state() === 'running' && $request->user()->can('control.console', $server)) {
            $console->say(...$told);
        }
        $this->log($server, $sent['do'], ['name' => Console::words((string) ($sent['name'] ?? ''), 40) ?: preg_replace('/^identifier\.discord:/', '#', $sent['who'])]);

        return $this->index($request, $server);
    }
}
