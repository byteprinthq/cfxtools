<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Support\Str;
use Pterodactyl\Models\Server;

/** Who is there, and what can be done about it, with the plain server and with our small resource. */
final class People
{
    /**
     * @return array{how: string, players: list<array{id: int, name: string, ping: int, identifiers: list<string>}>, count: int|null}
     *   how: web (names over HTTP), console (the rconlog resource), hidden (only a number), none (no answer)
     */
    public static function online(Server $server, ?string $token, bool $console): array
    {
        $web = $token !== null && $token !== '' ? Web::ask($server, 'players.json', $token) : Web::ask($server, 'players.json');
        if ($web !== null) {
            $named = self::fromJson($web);
            if ($named !== null) {
                return ['how' => 'web', 'players' => $named, 'count' => count($named)];
            }
        }
        if ($console && (new Console($server))->state() === 'running') {
            $lines = (new Console($server))->answer('status', 2);
            $found = self::fromStatus($lines);
            if ($found !== []) {
                return ['how' => 'console', 'players' => $found, 'count' => count($found)];
            }
        }

        return $web !== null ? ['how' => 'hidden', 'players' => [], 'count' => count($web)] : ['how' => 'none', 'players' => [], 'count' => null];
    }

    /** Null when the server answered with made-up entries: without the right token everybody is "Player" with id 0. */
    public static function fromJson(array $data): ?array
    {
        $all = [];
        foreach (array_slice($data, 0, 2048) as $one) {
            if (! is_array($one) || (int) ($one['id'] ?? 0) <= 0) {
                return null;
            }
            $all[] = ['id' => (int) $one['id'], 'name' => mb_substr(Console::words((string) ($one['name'] ?? ''), 60), 0, 60), 'ping' => (int) ($one['ping'] ?? -1),
                'identifiers' => array_slice(array_values(array_filter((array) ($one['identifiers'] ?? []), fn (mixed $id): bool => is_string($id) && preg_match('/^(license|license2|fivem|steam|discord|xbl|live):[A-Za-z0-9]{1,64}$/D', $id) === 1)), 0, 8)];
        }

        return $all;
    }

    /** Lines of `status` (resource rconlog): "id identifier name address:port ping". @param list<string> $lines */
    public static function fromStatus(array $lines): array
    {
        $all = [];
        foreach ($lines as $line) {
            if (preg_match('/(?:^|\s)(\d{1,6}) ((?:license|license2|steam|fivem|ip):\S+) (.*) \S+:\d+ (-?\d+)$/', $line, $m) === 1) {
                $all[(int) $m[1]] = ['id' => (int) $m[1], 'name' => Console::words($m[3], 60), 'ping' => (int) $m[4], 'identifiers' => str_starts_with($m[2], 'ip:') ? [] : [$m[2]]];
            }
        }

        return array_values($all);
    }

    public static function bansPath(ServerFiles $files): string
    {
        return Resources::base($files).'resources/[cfxtools]/'.Sets::OURS.'/bans.json';
    }

    public static function ours(ServerFiles $files): bool
    {
        return $files->has(Resources::base($files).'resources/[cfxtools]/'.Sets::OURS.'/server.lua');
    }

    /** The file is there and is not a list of bans. It is left alone, and the page says so. */
    public static function broken(ServerFiles $files): bool
    {
        $text = trim((string) $files->text(self::bansPath($files), 3_000_000));
        $all = json_decode($text, true);

        return $text !== '' && ! (is_array($all) && array_all($all, fn (mixed $one): bool => is_array($one)));
    }

    /** @return list<array{id: string, name: string, ids: list<string>, reason: string, until: int, at: int, by: string}> running bans, newest first */
    public static function bans(ServerFiles $files): array
    {
        $all = [];
        foreach ((array) json_decode((string) $files->text(self::bansPath($files), 3_000_000), true) as $one) {
            if (! is_array($one)) {
                continue;
            }
            $until = (int) ($one['until'] ?? 0);
            if (preg_match('/^[\w\-]{1,40}$/D', (string) ($one['id'] ?? '')) === 1 && ($until === 0 || $until > time())) {
                $all[] = ['id' => (string) $one['id'], 'name' => (string) ($one['name'] ?? ''), 'ids' => array_values(array_filter((array) ($one['ids'] ?? []), is_string(...))),
                    'reason' => (string) ($one['reason'] ?? ''), 'until' => $until, 'at' => (int) ($one['at'] ?? 0), 'by' => (string) ($one['by'] ?? '')];
            }
        }

        return array_reverse($all);
    }

    public static function lift(Server $server, string $ban): void
    {
        $files = new ServerFiles($server);
        $path = self::bansPath($files);
        $all = json_decode((string) $files->text($path, 3_000_000), true);
        $left = array_values(array_filter((array) $all, fn (mixed $one): bool => ($one['id'] ?? null) !== $ban));
        throw_if(self::broken($files), new Refused('bans_broken', 409));
        throw_if(! is_array($all) || count($left) === count($all), new Refused('gone', 404));
        $files->write($path, (string) json_encode($left, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $console = new Console($server);
        $console->state() === 'running' && $console->say('cfxtl_reload');
    }

    public static function token(): string
    {
        return Str::random(40);
    }
}
