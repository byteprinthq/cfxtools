<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Files\DeletesFiles;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

/** Puts resources on a server: first unpacked aside, where they can be looked at, then moved into place. What was there stays as a copy. */
final class Installer
{
    public const string ASIDE = ServerFiles::OURS.'/in';

    public const string OLD = ServerFiles::OURS.'/old';

    /** Copies of one resource that are kept; older ones are deleted. */
    public const int COPIES = 3;

    /** The largest archive of this server, in bytes. */
    public static function most(Server $server): int
    {
        $set = (int) (Extensions::settings('cfxtools')->get('mb') ?? 100);

        return (int) Allowed::limit($server, 'mb', $set) * 1_048_576;
    }

    /**
     * Fetches an archive (or takes the one that was uploaded), cleans it and unpacks it aside.
     *
     * @param  list<string>|null  $only
     * @return list<array<string, mixed>>
     */
    public static function stage(Server $server, string $id, ?string $url, ?string $uploaded, ?array $only = null, array &$left = []): array
    {
        $files = new ServerFiles($server);
        $most = self::most($server);
        self::tidy();
        $work = storage_path('app/cfxtools-'.Str::random(20));
        File::ensureDirectoryExists($work);
        try {
            if ($url !== null) {
                [$address, $fallback] = Download::resolve($url);
                Download::to($address, "$work/from.zip", $most);
            } else {
                $at = self::ASIDE."/$uploaded";
                $there = $files->in(self::ASIDE)[(string) $uploaded] ?? throw new Refused('upload_gone');
                throw_if($there['size'] > $most, new Refused('too_big', 422, ['size' => intdiv($most, 1_048_576)]));
                file_put_contents("$work/from.zip", (string) $files->text($at, $most));
                $files->remove($at);
                $fallback = Archive::named(pathinfo((string) $uploaded, PATHINFO_FILENAME), 'resource');
            }
            $found = Archive::prepare("$work/from.zip", "$work/clean.zip", $most, $fallback, $only, $left);
            $folder = self::ASIDE."/$id";
            $files->write("$folder/pack.zip", (string) file_get_contents("$work/clean.zip"));
            $files->unpack($folder, 'pack.zip');
            $files->remove("$folder/pack.zip");

            return $found;
        } finally {
            File::deleteDirectory($work);
        }
    }

    /** One small question before the hour: is a work folder there at all? */
    public static function left(): bool
    {
        return File::glob(storage_path('app/cfxtools-*')) !== [];
    }

    /** Work folders on the panel's disk that a stopped job left behind. */
    public static function tidy(): void
    {
        foreach (File::directories(storage_path('app')) as $folder) {
            // A job lives 85 seconds, so an hour old one belongs to nobody. It may be gone by now.
            if (preg_match('/^cfxtools-[A-Za-z0-9]{20}$/D', ServerFiles::leaf(str_replace('\\', '/', $folder))) === 1 && (int) @filemtime($folder) < time() - 3600) {
                File::deleteDirectory($folder);
            }
        }
    }

    /**
     * @param  list<array{key: string, name: string, category: string}>  $take
     * @param  bool  $console  whether the person may use the console
     * @return array{added: list<string>, updated: list<string>, wait: bool, starting: bool}
     */
    public static function place(Server $server, string $id, array $take, bool $replace, bool $ensure, bool $console): array
    {
        $files = new ServerFiles($server);
        $base = Resources::base($files);
        $there = [];
        foreach (Resources::scan($server, $files, $base)['resources'] as $one) {
            $there[$one['folder']] = $one['path'];
        }
        // Everything is looked at before anything moves.
        foreach ($take as $one) {
            throw_unless($files->has(self::ASIDE."/$id/{$one['key']}"), new Refused('gone', 409));
            throw_if(isset($there[$one['name']]) && ! $replace, new Refused('exists', 409, ['name' => $one['name']]));
            throw_if(! isset($there[$one['name']]) && $files->has($base.'resources/'.trim($one['category'].'/'.$one['name'], '/')), new Refused('folder', 409, ['name' => $one['name']]));
        }
        $ensure && array_any($take, fn (array $one): bool => ! isset($there[$one['name']])) && Edit::check($server);
        $talk = new Console($server);
        $running = $talk->started();
        $added = $updated = [];
        foreach ($take as $one) {
            $name = $one['name'];
            $target = $there[$name] ?? trim($one['category'].'/'.$name, '/');
            $copy = isset($there[$name]) ? self::keep($files, $base, $target) : null;
            try {
                $files->move(self::ASIDE."/$id/{$one['key']}", $base.'resources/'.$target);
            } catch (\Throwable $problem) {
                $copy !== null && $files->move(self::OLD."/$copy/$name", $base.'resources/'.$target);
                throw $problem;
            }
            isset($there[$name]) ? $updated[] = $name : $added[] = $name;
            self::prune($files, $name);
        }
        $files->remove(self::ASIDE."/$id");
        if ($ensure && $added !== []) {
            Edit::cfg($server, fn (Cfg $cfg) => array_map($cfg->ensure(...), $added));
        }
        // An update is loaded again only when it was running: what was stopped stays stopped.
        $again = [...($ensure ? $added : []), ...array_values(array_intersect($updated, $running ?? []))];
        $wait = $talk->pass($console, ['refresh', ...array_map(fn (string $name): string => "ensure $name", array_values(array_filter($again, Names::speakable(...))))]);
        // Not known what runs: an updated one is left as it is until the server starts again.
        $wait = $wait || ($updated !== [] && $running === null && $talk->live());

        return ['added' => $added, 'updated' => $updated, 'wait' => $wait, 'starting' => $wait && $talk->state() === 'starting'];
    }

    /** Moves a resource out of resources/ into a copy, with a note of where it came from and whether it was started with the server. */
    public static function keep(ServerFiles $files, string $base, string $path): string
    {
        $copy = now()->format('Ymd-His').'-'.Str::lower(Str::random(4));
        $name = ServerFiles::leaf($path);
        $cfg = Resources::cfg($files, $base);
        $order = array_column($cfg->starts(), 'name');
        $place = array_search($name, $order, true);
        // The neighbours in the start order, so that it can be put back between them.
        $before = $place === false ? [] : array_values(array_filter(array_slice($order, max(0, $place - 100), min($place, 100)), Names::speakable(...)));
        $after = $place === false ? [] : array_values(array_filter(array_slice($order, $place + 1, 100), Names::speakable(...)));
        $ensured = $cfg->forget($name) > 0;
        $files->write(self::OLD."/$copy/about.json", (string) json_encode(['name' => $name, 'path' => $path, 'ensured' => $ensured, 'before' => $before, 'after' => $after], JSON_UNESCAPED_UNICODE));
        $files->move($base.'resources/'.$path, self::OLD."/$copy/$name");

        return $copy;
    }

    /** @return list<array{id: string, name: string, path: string, at: string, ensured: bool, before: list<string>, after: list<string>}> newest first */
    public static function copies(ServerFiles $files): array
    {
        $all = [];
        $beside = fn (mixed $names): array => array_values(array_filter((array) $names, fn (mixed $one): bool => is_string($one) && Names::speakable($one)));
        $folders = array_keys($files->in(self::OLD));
        rsort($folders);
        foreach (array_slice($folders, 0, 200) as $id) {
            $about = json_decode((string) $files->text(self::OLD."/$id/about.json", 40_000), true);
            $name = is_array($about) ? (string) ($about['name'] ?? '') : '';
            $path = is_array($about) ? (string) ($about['path'] ?? '') : '';
            // The note is a file on the server, so it is believed only as far as it names one folder and a way to it.
            if (Names::segment($name) && array_all(explode('/', $path), Names::segment(...)) && ServerFiles::leaf($path) === $name && $files->has(self::OLD."/$id/$name")) {
                $at = \DateTimeImmutable::createFromFormat('!Ymd-His', substr((string) $id, 0, 15), new \DateTimeZone(config('app.timezone')));
                $all[] = ['id' => (string) $id, 'name' => $name, 'path' => $path, 'at' => $at ? $at->format(DATE_ATOM) : '', 'ensured' => ($about['ensured'] ?? false) === true,
                    'before' => $beside($about['before'] ?? []), 'after' => $beside($about['after'] ?? [])];
            }
        }

        return $all;
    }

    private static function prune(ServerFiles $files, string $name): void
    {
        $old = array_slice(array_values(array_filter(self::copies($files), fn (array $one): bool => $one['name'] === $name)), self::COPIES);
        $old === [] || $files->remove(...array_map(fn (array $one): string => self::OLD."/{$one['id']}", $old));
    }

    /** @return array{name: string, wait: bool, starting: bool} */
    public static function restore(Server $server, string $id, bool $console): array
    {
        $files = new ServerFiles($server);
        $base = Resources::base($files);
        $one = array_values(array_filter(self::copies($files), fn (array $c): bool => $c['id'] === $id))[0] ?? throw new Refused('gone', 404);
        $name = $one['name'];
        $talk = new Console($server);
        $was = in_array($name, $talk->started() ?? [], true);
        $said = Names::speakable($name);
        // A server.cfg that cannot be written is found out before anything has moved.
        $one['ensured'] && $said && Edit::check($server);
        // What stands there now becomes a copy itself, so that going back can be undone as well.
        $files->has($base.'resources/'.$one['path']) && self::keep($files, $base, $one['path']);
        $files->move(self::OLD."/$id/$name", $base.'resources/'.$one['path']);
        $files->remove(self::OLD."/$id");
        $one['ensured'] && $said && Edit::cfg($server, fn (Cfg $cfg) => $cfg->ensureAt($name, $one['before'], $one['after']));
        $wait = $talk->pass($console, $said && ($was || $one['ensured']) ? ['refresh', "ensure $name"] : ['refresh']);

        $wait = $wait || (! $said && $talk->live());

        return ['name' => $name, 'wait' => $wait, 'starting' => $wait && $talk->state() === 'starting'];
    }

    /** Only when Trash really keeps it: what its rules leave out it would delete for good, so then we keep our own copy. */
    public static function intoTrash(Server $server, string $path): bool
    {
        try {
            return class_exists(\Trash\Rules::class) && Extensions::enabled()->has('trash')
                && \Trash\Rules::covers($server) && ! \Trash\Place::fits($path, (array) \Trash\Rules::get('names'));
        } catch (\Throwable $trouble) {
            report($trouble);

            return false;
        }
    }

    /**
     * Into the trash of the extension Trash when it is there, else into a copy of ours.
     *
     * @return array{trash: bool, wait: bool, starting: bool}
     */
    public static function remove(Server $server, string $path, bool $console): array
    {
        $files = new ServerFiles($server);
        $base = Resources::base($files);
        $name = ServerFiles::leaf($path);
        $talk = new Console($server);
        // The name is a folder on the server and could say anything, so only a plain one is ever said.
        $said = Names::speakable($name);
        $wait = $said && $talk->pass($console, ["stop $name"]);
        $trash = self::intoTrash($server, trim($base.'resources/'.$path, '/'));
        if ($trash) {
            $folder = trim($base.'resources/'.ServerFiles::above($path), '/');
            app(DeletesFiles::class)->delete($server, '/'.$folder, [$name]);
        } else {
            self::keep($files, $base, $path);
            self::prune($files, $name);
        }
        if (Resources::cfg($files, $base)->forget($name) > 0) {
            Edit::cfg($server, fn (Cfg $cfg) => $cfg->forget($name));
        }
        $wait = $talk->pass($console, ['refresh']) || $wait || (! $said && $talk->live());

        return ['trash' => $trash, 'wait' => $wait, 'starting' => $wait && $talk->state() === 'starting'];
    }
}
