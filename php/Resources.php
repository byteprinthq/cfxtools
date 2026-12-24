<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/** What lies under resources/, what server.cfg starts of it, and what does not go together. */
final class Resources
{
    /** Stock resources that come with the server program itself and have no folder under resources/. */
    private const array BUILT_IN = ['chat', 'monitor', 'sessionmanager', 'sessionmanager-rdr3', 'hardcap', 'rconlog', 'webpack', 'yarn'];

    public const string SYSTEM = 'alpine/opt/cfx-server/citizen/system_resources';

    private const int MOST = 500;

    private const int SECONDS = 20;

    /** The folder that holds server.cfg and resources/, with a slash behind it when it is not the root. */
    public static function base(ServerFiles $files): string
    {
        $root = $files->in('');

        return ! isset($root['server.cfg']) && isset($root['server-data']) && $files->has('server-data/server.cfg') ? 'server-data/' : '';
    }

    public static function cfg(ServerFiles $files, ?string $base = null): Cfg
    {
        return new Cfg((string) $files->text(($base ?? self::base($files)).'server.cfg', 2_000_000));
    }

    /** @return array{resources: list<array<string, mixed>>, categories: list<string>, other: list<string>, more: bool} */
    public static function scan(Server $server, ServerFiles $files, string $base): array
    {
        $found = [];
        $categories = $other = [];
        $more = false;
        $until = microtime(true) + self::SECONDS;
        $walk = function (string $path, int $depth) use (&$walk, &$found, &$categories, &$other, &$more, $files, $server, $base, $until): void {
            foreach ($files->in($base.'resources'.$path) as $name => $entry) {
                if (! $entry['folder'] || str_starts_with($name, '.')) {
                    continue;
                }
                if (count($found) >= self::MOST || microtime(true) > $until) {
                    $more = true;

                    return;
                }
                $here = "$path/$name";
                if (str_starts_with($name, '[') && str_ends_with($name, ']')) {
                    $categories[] = substr($here, 1);
                    $depth < 4 && $walk($here, $depth + 1);

                    continue;
                }
                try {
                    $inside = $files->in($base.'resources'.$here);
                    $manifest = $inside['fxmanifest.lua'] ?? $inside['__resource.lua'] ?? null;
                    unset($inside);
                } catch (Refused) {
                    $manifest = null;
                    foreach (['fxmanifest.lua', '__resource.lua'] as $file) {
                        $text = $files->direct($base.'resources'.$here.'/'.$file, 200_000);
                        if ($text !== null) {
                            $manifest = ['name' => $file, 'size' => strlen($text), 'changed' => sha1($text)];
                            Cache::put('cfxtools:manifest:'.$server->id.':'.sha1("$here|{$manifest['size']}|{$manifest['changed']}"), Manifest::read($text), 60);

                            break;
                        }
                    }
                }
                if ($manifest === null) {
                    $other[] = substr($here, 1);

                    continue;
                }
                $read = Cache::remember(
                    'cfxtools:manifest:'.$server->id.':'.sha1("$here|{$manifest['size']}|{$manifest['changed']}"),
                    3600,
                    fn (): array => Manifest::read((string) $files->text($base.'resources'.$here.'/'.$manifest['name'], 200_000)),
                );
                $found[] = ['folder' => $name, 'category' => substr($path, 1), 'path' => substr($here, 1), 'old' => $manifest['name'] === '__resource.lua', 'title' => $read['name']] + $read;
            }
        };
        $walk('', 0);

        return ['resources' => $found, 'categories' => $categories, 'other' => $other, 'more' => $more];
    }

    /**
     * Puts together what is there, what is started and what is wrong.
     *
     * @param  list<array<string, mixed>>  $resources
     * @param  list<array{name: string, ours: bool}>  $starts
     * @param  list<string>|null  $running  null: not known
     * @param  list<string>  $system
     * @return array{resources: list<array<string, mixed>>, missing: list<string>, problems: list<array<string, string>>}
     */
    public static function judge(array $resources, array $starts, ?array $running, array $system, string $onesync, ?int $build): array
    {
        $system = [...self::BUILT_IN, ...$system];
        $folders = array_count_values(array_column($resources, 'folder'));
        $provided = array_merge([], ...array_column($resources, 'gives'));
        // What "ensure" reaches, and in which order: a name, or a whole category.
        $order = [];
        foreach ($starts as $start) {
            foreach ($resources as $one) {
                $hit = $one['folder'] === $start['name'] || in_array($start['name'], explode('/', (string) $one['category']), true);
                if ($hit) {
                    $order[$one['folder']] ??= ['place' => count($order) + 1, 'ours' => $start['ours'], 'by' => $start['name']];
                }
            }
            if (! isset($folders[$start['name']]) && in_array($start['name'], $system, true)) {
                $order[$start['name']] ??= ['place' => count($order) + 1, 'ours' => $start['ours'], 'by' => $start['name']];
            }
        }
        $problems = [];
        foreach ($resources as $n => $one) {
            $start = $order[$one['folder']] ?? null;
            $wrong = [];
            foreach ($one['needs'] as $need) {
                if (str_starts_with($need, '/')) {
                    if ($need === '/onesync' && $onesync === 'off') {
                        $wrong[] = ['key' => 'needs_onesync'];
                    } elseif ($build !== null && preg_match('/^\/server:(\d+)/', $need, $m) && $build < (int) $m[1]) {
                        $wrong[] = ['key' => 'needs_build', 'other' => $m[1]];
                    }
                } elseif (! isset($folders[$need]) && ! in_array($need, $provided, true) && ! in_array($need, $system, true)) {
                    $wrong[] = ['key' => 'needs_missing', 'other' => $need];
                }
            }
            if (($folders[$one['folder']] ?? 0) > 1) {
                $wrong[] = ['key' => 'double'];
            }
            $resources[$n] += [
                'ensured' => $start !== null, 'place' => $start['place'] ?? null, 'ours' => $start['ours'] ?? null, 'by' => $start['by'] ?? null,
                'running' => $running === null ? null : in_array($one['folder'], $running, true), 'wrong' => $wrong,
            ];
            // Only what is meant to run is worth a warning at the top.
            foreach ($start === null ? [] : $wrong as $problem) {
                $problems[] = $problem + ['name' => $one['folder']];
            }
        }
        $names = [...array_keys($folders), ...$system];
        $categories = array_merge([], ...array_map(fn (array $one): array => explode('/', (string) $one['category']), $resources));
        $missing = array_values(array_unique(array_filter(array_column($starts, 'name'), fn (string $name): bool => ! in_array($name, $names, true) && ! in_array($name, $categories, true))));
        usort($resources, fn (array $a, array $b): int => [$a['place'] ?? PHP_INT_MAX, $a['folder']] <=> [$b['place'] ?? PHP_INT_MAX, $b['folder']]);

        return ['resources' => $resources, 'missing' => $missing, 'problems' => $problems];
    }

    /** Lines of the console that say a resource did not start. @param list<string> $lines @return list<array{name: string, line: string}> */
    public static function failures(array $lines): array
    {
        $found = [];
        foreach ($lines as $line) {
            if (preg_match('/(?:(?:Couldn\'t|Could not|Failed to) (?:find|start|load) resource |Error (?:loading|parsing) (?:script|resource) .*? in (?:resource )?|SCRIPT ERROR: @)[\'"]?([A-Za-z0-9_\-]+(?:\.[A-Za-z0-9_\-]+)*)/i', $line, $m)) {
                $found[$m[1]] = ['name' => $m[1], 'line' => mb_substr(Secrets::hide($line), 0, 400)];
            }
        }

        return array_values($found);
    }
}
