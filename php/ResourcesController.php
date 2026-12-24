<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;

final class ResourcesController
{
    use Guards;

    public function index(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view', 'file.read', 'file.read-content');
        $files = new ServerFiles($server);
        $base = Resources::base($files);
        $cfg = Resources::cfg($files, $base);
        $state = (new Console($server))->state();
        $info = $state === 'running' ? Web::ask($server, 'info.json') : null;
        $scan = Resources::scan($server, $files, $base);
        $system = array_keys(array_filter($files->in(Resources::SYSTEM), fn (array $one): bool => $one['folder']));
        // One file that server.cfg reads as well is read too, so that its starts are not missed.
        $included = [];
        foreach (array_slice($cfg->includes(), 0, 3) as $name) {
            if (Archive::safe($name) && str_ends_with($name, '.cfg')) {
                $included = [...$included, ...array_map(fn (array $one): array => ['name' => $one['name'], 'ours' => false], (new Cfg((string) $files->text($base.$name, 500_000)))->starts())];
            }
        }
        $judged = Resources::judge($scan['resources'], [...$included, ...$cfg->starts()], isset($info['resources']) ? (array) $info['resources'] : null, $system,
            in_array(strtolower($cfg->value('onesync') ?? 'off'), ['on', 'legacy', 'true', '1'], true) ? 'on' : 'off', Artifacts::installed($server, $files, $info ?? []));

        return new JsonResponse($judged + [
            'state' => $state,
            'categories' => $scan['categories'],
            'other' => $scan['other'],
            'more' => $scan['more'],
            'taken' => $cfg->taken(),
            'starts' => array_values(array_map(fn (array $one): string => $one['name'], array_filter($cfg->starts(), fn (array $one): bool => $one['ours']))),
            'byHand' => count(array_filter($cfg->starts(), fn (array $one): bool => ! $one['ours'])),
            'copies' => Installer::copies($files),
            'trash' => Installer::intoTrash($server, $base.'resources/x'),
            'txadmin' => Place::txAdmin($server),
        ]);
    }

    public function power(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'resources', 'control.console');
        $sent = $request->validate(['do' => ['required', 'in:start,stop,restart,ensure,refresh'], 'name' => ['required_unless:do,refresh', 'string', 'max:64']]);
        $console = new Console($server);
        throw_unless($console->state() === 'running', new Refused('offline', 409));
        $name = $sent['do'] === 'refresh' ? '' : Names::resource($sent['name']);
        $console->say(...$sent['do'] === 'refresh' ? ['refresh'] : [$sent['do'].' '.$name]);
        $this->log($server, $sent['do'], ['name' => $name]);

        return new JsonResponse(['ok' => true]);
    }

    /** "Start with the server", on or off. A line written by hand is not ours to remove. */
    public function ensure(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'resources', 'file.read', 'file.read-content', 'file.update', 'file.create');
        $sent = $request->validate(['name' => ['required', 'string', 'max:64'], 'on' => ['required', 'boolean']]);
        $name = Names::resource($sent['name']);
        Edit::cfg($server, function (Cfg $cfg) use ($name, $sent): void {
            if ($sent['on']) {
                $cfg->ensure($name);
            } else {
                throw_if($cfg->forget($name) === 0, new Refused('by_hand', 409));
            }
        });
        $this->log($server, $sent['on'] ? 'ensure' : 'unensure', ['name' => $name]);

        return $this->index($request, $server);
    }

    public function order(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'resources', 'file.read', 'file.read-content', 'file.update');
        $names = $request->validate(['names' => ['required', 'array', 'max:600'], 'names.*' => ['string', 'max:64']])['names'];
        Edit::cfg($server, fn (Cfg $cfg) => $cfg->order(array_map(Names::resource(...), array_values($names))));
        $this->log($server, 'order');

        return $this->index($request, $server);
    }

    public function manage(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'resources', 'file.read', 'file.read-content', 'file.update', 'file.create');
        $take = (bool) $request->validate(['take' => ['required', 'boolean']])['take'];
        Edit::cfg($server, fn (Cfg $cfg) => $take ? $cfg->take() : $cfg->give());
        $this->log($server, $take ? 'takeover' : 'giveback');

        return $this->index($request, $server);
    }

    /** @return array{0: ServerFiles, 1: string} the files, and the path of one resource that really is there */
    private function one(Server $server, string $path): array
    {
        $files = new ServerFiles($server);
        $base = Resources::base($files);
        $found = array_find(Resources::scan($server, $files, $base)['resources'], fn (array $one): bool => $one['path'] === $path);

        return [$files, $found !== null ? $found['path'] : throw new Refused('gone', 404)];
    }

    public function remove(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'install', 'file.read', 'file.read-content', 'file.update', 'file.delete', 'file.create');
        [, $path] = $this->one($server, (string) $request->validate(['path' => ['required', 'string', 'max:300']])['path']);
        $done = Installer::remove($server, $path, $request->user()->can('control.console', $server));
        $this->log($server, 'remove', ['name' => ServerFiles::leaf($path)]);

        return new JsonResponse($done);
    }

    public function restore(Request $request, Server $server, string $copy): JsonResponse
    {
        $this->may($request, $server, 'install', 'file.read', 'file.read-content', 'file.update', 'file.delete', 'file.create');
        $done = Installer::restore($server, $copy, $request->user()->can('control.console', $server));
        $this->log($server, 'restore', ['name' => $done['name']]);

        return new JsonResponse($done);
    }

    /** Fetch from an address, or look at an uploaded archive. Nothing is put in place yet. */
    public function look(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'install', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'file.archive');
        $sent = $request->validate(['url' => ['required_without:file', 'nullable', 'string', 'max:500'], 'file' => ['nullable', 'string', 'max:120', 'regex:/^[\w\-][\w.\- ]*\.zip$/iD']]);
        if (! empty($sent['url'])) {
            throw_unless((bool) Allowed::limit($server, 'address', true), new Refused('plan', 403));
            throw_unless(str_starts_with($sent['url'], 'https://'), new Refused('https'));
        }
        $old = Work::now($server);
        if (($old['status'] ?? '') === 'ask') {
            $files = new ServerFiles($server);
            $files->has(Installer::ASIDE."/{$old['id']}") && $files->remove(Installer::ASIDE."/{$old['id']}");
        }

        return new JsonResponse(Work::begin($server, $request->user(), 'look', empty($sent['url']) ? ['file' => $sent['file']] : ['url' => $sent['url']]));
    }

    /** Makes the folder an upload goes into; the upload itself goes to the node with the panel's own signed address. */
    public function room(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'install', 'file.create');
        (new ServerFiles($server))->folder(Installer::ASIDE);

        return new JsonResponse(['folder' => '/'.Installer::ASIDE, 'most' => Installer::most($server)]);
    }

    public function place(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'install', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete');
        $sent = $request->validate([
            'id' => ['required', 'string'], 'take' => ['required', 'array', 'min:1', 'max:60'],
            'take.*.key' => ['required', 'string', 'regex:/^r\d{1,2}$/D'], 'take.*.category' => ['nullable', 'string', 'max:150'],
            'replace' => ['required', 'boolean'], 'ensure' => ['required', 'boolean'],
        ]);
        $job = Work::now($server);
        throw_unless(($job['status'] ?? '') === 'ask' && $job['id'] === $sent['id'], new Refused('gone', 409));
        $found = array_column($job['found'], null, 'key');
        $take = [];
        foreach ($sent['take'] as $one) {
            $category = (string) ($one['category'] ?? '');
            $category === '' || array_all(explode('/', $category), fn (string $part): bool => preg_match(Names::CATEGORY, $part) === 1) || throw new Refused('category');
            // The name is the one that was looked at, never one that is sent now.
            $take[] = ['key' => $one['key'], 'name' => ($found[$one['key']] ?? throw new Refused('gone', 409))['name'], 'category' => $category];
        }
        throw_if(count(array_unique(array_column($take, 'name'))) !== count($take), new Refused('twice'));
        $done = Installer::place($server, $job['id'], $take, $sent['replace'], $sent['ensure'], $request->user()->can('control.console', $server));
        Work::forget($server);
        $this->log($server, 'install', ['name' => implode(', ', [...$done['added'], ...$done['updated']])]);

        return new JsonResponse($done);
    }
}
