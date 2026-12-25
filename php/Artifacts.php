<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * The server program ("artifacts"): which build is here, which ones Cfx.re names, and changing it in place. The egg only
 * fetches on a reinstall, which also writes into server.cfg and resources/; here just the folder alpine/ is exchanged.
 */
final class Artifacts
{
    public const string LIST = 'https://changelogs-live.fivem.net/api/changelog/versions/linux/server';

    private const string PLACES = '#^https://(cfx-downloads\.akamaized\.net/prod/[0-9a-f-]{36}|runtime\.fivem\.net/artifacts/fivem/build_proot_linux/master/\d+-[0-9a-f]+)/fx\.tar\.xz$#D';

    private const string KEEP = ServerFiles::OURS.'/artifacts';

    private const string FETCH = ServerFiles::OURS.'/dl';

    /** @return array{channels: array<string, array{build: int, url: string}>, ends: array<int, string>}|null */
    public static function official(): ?array
    {
        $cached = Cache::get('cfxtools:official');
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $raw = Http::withHeaders(['User-Agent' => 'Byteprint-CfxTools/1.0'])->timeout(6)->connectTimeout(3)->get(self::LIST)->throw()->json();
            $found = self::read((array) $raw);
        } catch (Throwable) {
            $found = ['channels' => []];
        }
        if ($found['channels'] === []) {
            // Not reached, or in a form nobody knows: the last list that was good, asked again in five minutes.
            $found = Cache::get('cfxtools:official:good');
            $found === null || Cache::put('cfxtools:official', $found, 300);

            return $found;
        }
        Cache::put('cfxtools:official', $found, 3600);
        Cache::put('cfxtools:official:good', $found, 90 * 86400);

        return $found;
    }

    /** @param array<mixed> $raw */
    public static function read(array $raw): array
    {
        $channels = [];
        foreach (['recommended', 'optional', 'latest'] as $channel) {
            $url = (string) ($raw["{$channel}_download"] ?? '');
            $build = (string) ($raw[$channel] ?? '');
            // Only the two places the builds come from: the download host the list names now, and the older one.
            if (ctype_digit($build) && preg_match(self::PLACES, $url) === 1) {
                $channels[$channel] = ['build' => (int) $build, 'url' => $url];
            }
        }
        $ends = [];
        foreach ((array) ($raw['support_policy_eol'] ?? $raw['support_policy'] ?? []) as $build => $date) {
            is_string($date) && $ends[(int) $build] = $date;
        }

        return ['channels' => $channels, 'ends' => $ends];
    }

    /** @return array{build: int|null, previous: string|null, previousBuild: int|null} */
    public static function state(ServerFiles $files): array
    {
        $said = (array) json_decode((string) $files->text(self::KEEP.'/state.json', 4000), true);
        $previous = (string) ($said['previous'] ?? '');

        return [
            'build' => is_int($said['build'] ?? null) ? $said['build'] : null,
            'previous' => preg_match(Names::FOLDER, $previous) === 1 && $files->has(self::KEEP."/$previous/alpine") ? $previous : null,
            'previousBuild' => is_int($said['previousBuild'] ?? null) ? $said['previousBuild'] : null,
        ];
    }

    public static function build(string $said): ?int
    {
        return preg_match('/v1\.0\.0\.(\d{3,6})\b/', $said, $m) === 1 ? (int) $m[1] : null;
    }

    /** What runs here: what the server says, else what we put there ourselves. */
    public static function installed(Server $server, ?ServerFiles $files = null, ?array $info = null, bool $ask = false): ?int
    {
        $info ??= Web::ask($server, 'info.json');
        $build = self::build((string) ($info['server'] ?? ''));
        if ($build === null && $ask && (new Console($server))->state() === 'running') {
            $build = self::build(implode("\n", (new Console($server))->answer('version', 2)));
        }

        return $build ?? self::state($files ?? new ServerFiles($server))['build'];
    }

    /** @param string $channel recommended, optional, latest, or "previous" */
    public static function change(Server $server, string $channel): int
    {
        $console = new Console($server);
        throw_unless($console->state() === 'offline', new Refused('running', 409));
        $files = new ServerFiles($server);
        throw_unless($files->has('alpine'), new Refused('no_alpine', 409));
        $state = self::state($files);
        $now = self::installed($server, $files, []);

        if ($channel === 'previous') {
            $from = self::KEEP."/{$state['previous']}/alpine";
            throw_if($state['previous'] === null, new Refused('gone', 404));
            $build = $state['previousBuild'];
        } else {
            $wanted = self::official()['channels'][$channel] ?? throw new Refused('unreachable');
            $build = $wanted['build'];
            $answer = Outside::to($wanted['url'], 10)->head($wanted['url']);
            throw_unless($answer->status() === 200, new Refused('answered', 422, ['status' => $answer->status()]));
            $files->in(self::FETCH) === [] || $files->remove(self::FETCH);
            $files->pull($wanted['url'], self::FETCH, 'fx.tar.xz');
            $files->unpack(self::FETCH, 'fx.tar.xz');
            throw_unless($files->has(self::FETCH.'/alpine'), new Refused('not_zip'));
            $from = self::FETCH.'/alpine';
        }
        // Looked at again: fetching takes a while, and somebody may have started the server.
        throw_unless($console->state() === 'offline', new Refused('running', 409));
        $copy = now()->format('Ymd-His').'-'.($now ?? 'unknown');
        $files->move('alpine', self::KEEP."/$copy/alpine");
        try {
            $files->move($from, 'alpine');
        } catch (Throwable $problem) {
            $files->move(self::KEEP."/$copy/alpine", 'alpine');
            throw $problem;
        }
        $files->write(self::KEEP.'/state.json', (string) json_encode(['build' => $build, 'previous' => $copy, 'previousBuild' => $now]));
        // One way back is kept; what is older goes.
        $old = array_diff(array_keys($files->in(self::KEEP)), [$copy, 'state.json']);
        $old === [] || $files->remove(...array_map(fn (string $name): string => self::KEEP."/$name", array_values($old)));
        $files->in(self::FETCH) === [] || $files->remove(self::FETCH);

        return (int) $build;
    }
}
