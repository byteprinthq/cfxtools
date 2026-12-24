<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;

/** The overview, the builds, the starting sets and the state of a job. */
final class ServerController
{
    use Guards;

    public function here(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.cfxtools.view', $server), 403);

        return new JsonResponse(['fits' => Place::fits($server)]);
    }

    public function overview(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view', 'file.read', 'file.read-content');
        $console = new Console($server);
        $state = $console->state();
        $files = new ServerFiles($server);
        $base = Resources::base($files);
        $has = $files->has($base.'server.cfg');
        $cfg = Resources::cfg($files, $base);
        $info = $state === 'running' ? Web::ask($server, 'info.json') : null;
        $dynamic = $state === 'running' ? Web::ask($server, 'dynamic.json') : null;
        $build = Artifacts::installed($server, $files, $info ?? []);
        $official = Artifacts::official();
        $recommended = $official['channels']['recommended']['build'] ?? null;

        $slots = (int) ($cfg->value('sv_maxclients') ?? Place::variable($server, 'MAX_PLAYERS') ?? 0);
        $onesync = strtolower($cfg->value('onesync') ?? 'off');
        $onesync = in_array($onesync, ['on', 'legacy', 'true', '1'], true) ? ($onesync === 'legacy' ? 'legacy' : 'on') : 'off';
        $key = (string) ($cfg->value('sv_licenseKey') ?? '');
        $variable = (string) (Place::variable($server, 'FIVEM_LICENSE') ?? Place::variable($server, 'CFX_LICENSE') ?? '');
        $keySet = ($key !== '' && ! str_contains($key, '{{')) || $variable !== '';

        $scan = Resources::scan($server, $files, $base);
        $system = array_keys(array_filter($files->in(Resources::SYSTEM), fn (array $one): bool => $one['folder']));
        $judged = Resources::judge($scan['resources'], $cfg->starts(), isset($info['resources']) ? (array) $info['resources'] : null, $system, $onesync, $build);

        $warnings = [];
        $warn = function (string $key, string $kind, array $with = [], ?string $line = null) use (&$warnings): void {
            $warnings[] = ['key' => $key, 'kind' => $kind, 'values' => (object) $with, 'line' => $line];
        };
        $txAdmin = Place::txAdmin($server);
        $has || $warn($files->linked($base.'server.cfg') ? 'cfg_link' : 'no_cfg', 'bad');
        $keySet || $warn('no_key', 'bad');
        $port = $server->allocation?->port;
        if ($has && $port !== null) {
            $ports = [];
            foreach ($cfg->commands() as ['words' => $w]) {
                if (in_array(strtolower($w[0]), ['endpoint_add_tcp', 'endpoint_add_udp'], true) && preg_match('/:(\d+)$/', $w[1] ?? '', $m)) {
                    $ports[strtolower(substr($w[0], -3))][] = (int) $m[1];
                }
            }
            foreach (['tcp', 'udp'] as $protocol) {
                if (! in_array($port, $ports[$protocol] ?? [], true)) {
                    $warn('port', 'bad', ['protocol' => strtoupper($protocol), 'port' => $port]);
                }
            }
        }
        $slots > 32 && $onesync === 'off' && $warn('onesync', 'bad', ['slots' => $slots]);
        $slots > 64 && $onesync === 'legacy' && $warn('onesync_legacy', 'bad', ['slots' => $slots]);
        Place::redm($server) && $cfg->value('gamename') !== 'rdr3' && $warn('gamename', 'bad');
        $failed = $state === 'offline' ? [] : Resources::failures($console->lines());
        foreach ($failed as $one) {
            $warn('failed', 'bad', ['name' => $one['name']], $request->user()->can('control.console', $server) ? $one['line'] : null);
        }
        foreach (array_slice($judged['missing'], 0, 8) as $name) {
            $warn('ensure_missing', 'warn', ['name' => $name]);
        }
        foreach (array_slice($judged['problems'], 0, 12) as $problem) {
            $warn($problem['key'], 'warn', ['name' => $problem['name'], 'other' => $problem['other'] ?? '']);
        }
        $txAdmin && $warn('txadmin', 'note', ['port' => Place::variable($server, 'TXHOST_TXA_PORT') ?? '40120']);
        $recommended !== null && $build !== null && $build < $recommended && $warn('old_build', 'warn', ['build' => $recommended]);
        $ends = $build !== null ? ($official['ends'][$build] ?? null) : null;
        $ends !== null && strtotime($ends) < time() && $warn('build_ended', 'bad', ['build' => $build]);

        return new JsonResponse([
            'state' => $state,
            'players' => isset($dynamic['clients']) ? (int) $dynamic['clients'] : null,
            'slots' => $slots,
            'build' => $build,
            'recommended' => $recommended,
            'key' => $keySet,
            'onesync' => $onesync,
            'redm' => Place::redm($server),
            'txadmin' => $txAdmin,
            'resources' => count($scan['resources']),
            'ensured' => count(array_filter($judged['resources'], fn (array $one): bool => $one['ensured'])),
            'warnings' => $warnings,
        ]);
    }

    public function versions(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view', 'file.read', 'file.read-content');
        $files = new ServerFiles($server);
        $official = Artifacts::official();
        $state = Artifacts::state($files);
        $build = Artifacts::installed($server, $files, null, $request->user()->can('control.console', $server));

        return new JsonResponse([
            'build' => $build,
            'ends' => $build !== null ? ($official['ends'][$build] ?? null) : null,
            'channels' => $official === null ? null : array_map(fn (array $one): array => ['build' => $one['build'], 'ends' => $official['ends'][$one['build']] ?? null], $official['channels']),
            'previous' => $state['previous'] === null ? null : ['build' => $state['previousBuild']],
            'state' => (new Console($server))->state(),
            'here' => $files->has('alpine'),
            'allowed' => (bool) Allowed::limit($server, 'versions', true),
            'variable' => Place::variable($server, 'FIVEM_VERSION') ?? Place::variable($server, 'CFX_VERSION'),
        ]);
    }

    public function version(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'versions', 'file.read', 'file.create', 'file.update', 'file.delete', 'file.archive');
        $sent = $request->validate(['channel' => ['required', 'in:recommended,optional,latest,previous']]);
        throw_unless((bool) Allowed::limit($server, 'versions', true), new Refused('plan', 403));
        throw_unless((new Console($server))->state() === 'offline', new Refused('running', 409));

        return new JsonResponse(Work::begin($server, $request->user(), 'version', $sent));
    }

    public function sets(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view', 'file.read', 'file.read-content');
        $files = new ServerFiles($server);
        $base = Resources::base($files);
        $there = array_column(Resources::scan($server, $files, $base)['resources'], 'folder');
        $starts = array_column(Resources::cfg($files, $base)->starts(), 'name');
        $sets = [];
        foreach (Sets::ALL as $id => $set) {
            $needs = array_merge(...array_map(fn (array $part): array => $part[1] ?? [], $set['parts'])) ?: ($id === 'people' ? [Sets::OURS] : []);
            $sets[] = [
                'id' => $id, 'home' => $set['home'], 'licence' => $set['licence'], 'needs' => $set['needs'], 'ensure' => $set['ensure'], 'fetches' => $set['parts'] !== [],
                'there' => $needs !== [] ? array_diff($needs, $there) === [] && array_diff($set['ensure'], $starts) === [] : in_array('es_extended', $there, true),
            ];
        }

        return new JsonResponse(['sets' => $sets, 'address' => (bool) Allowed::limit($server, 'address', true)]);
    }

    public function set(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'install', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'file.archive', 'control.console');
        $sent = $request->validate(['set' => ['required', 'in:'.implode(',', array_keys(Sets::ALL))]]);
        // Fetching from an address is what a plan can close; our own resource comes from the panel.
        throw_if(Sets::ALL[$sent['set']]['parts'] !== [] && ! Allowed::limit($server, 'address', true), new Refused('plan', 403));

        return new JsonResponse(Work::begin($server, $request->user(), 'set', $sent));
    }

    public function job(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');
        $job = Work::now($server);
        $may = fn (string $right): bool => $request->user()->can($right, $server);
        // What was found in an archive and what lies on the server are names of files.
        if ($job !== null && ! ($may('ext.cfxtools.'.Work::RIGHTS[$job['kind']]) && $may('file.read') && $may('file.read-content'))) {
            $job = array_intersect_key($job, ['id' => 0, 'kind' => 0, 'status' => 0, 'at' => 0]);
        }

        return new JsonResponse(['job' => $job]);
    }

    public function dismiss(Request $request, Server $server): JsonResponse
    {
        $job = Work::now($server);
        $this->may($request, $server, Work::RIGHTS[$job['kind'] ?? ''] ?? 'view');
        if ($job !== null && $job['status'] !== 'running') {
            if ($job['kind'] === 'look' && $job['status'] === 'ask') {
                $files = new ServerFiles($server);
                $files->has(Installer::ASIDE."/{$job['id']}") && $files->remove(Installer::ASIDE."/{$job['id']}");
            }
            Work::forget($server);
        }

        return new JsonResponse(['ok' => true]);
    }
}
