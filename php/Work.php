<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** What takes longer than a click: fetching an archive, a set, another build. One per server at a time. */
final class Work implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Below the 90 seconds after which the queue would hand the job out a second time. */
    public int $timeout = 85;

    public const int AT_ONCE = 2;

    public const int AN_HOUR = 20;

    public const array RIGHTS = ['look' => 'install', 'set' => 'install', 'version' => 'versions'];

    /** @param array<string, mixed> $with */
    public function __construct(public readonly int $server, public readonly int $user, public readonly string $kind, public readonly string $id, public readonly array $with) {}

    private static function key(int $server): string
    {
        return "cfxtools:job:$server";
    }

    /** @return array<string, mixed>|null */
    public static function now(Server $server): ?array
    {
        $job = Cache::get(self::key($server->id));
        if (is_array($job) && $job['status'] === 'running' && $job['at'] < time() - 150) {
            // The worker stopped it, or there is none.
            $job = ['status' => 'failed', 'error' => 'no_worker', 'values' => []] + $job;
        }

        return is_array($job) ? $job : null;
    }

    public static function begin(Server $server, User $user, string $kind, array $with): array
    {
        return Cache::lock("cfxtools:begin:{$server->id}", 10)->block(5, function () use ($server, $user, $kind, $with): array {
            throw_if((self::now($server)['status'] ?? '') === 'running', new Refused('busy', 409));
            self::allow($server, $user);
            $id = bin2hex(random_bytes(6));
            $job = ['id' => $id, 'kind' => $kind, 'status' => 'running', 'at' => time(), 'with' => array_diff_key($with, ['url' => 0])];
            Cache::put(self::key($server->id), $job, 3600);
            self::dispatch($server->id, $user->id, $kind, $id, $with)->onQueue('standard');

            return self::now($server) ?? $job;
        });
    }

    /** One person cannot fill the panel's disk or its queue: two jobs at once and twenty an hour. */
    private static function allow(Server $server, User $user): void
    {
        $key = "cfxtools:running:{$user->id}";
        $running = array_values(array_filter((array) Cache::get($key, []), function (mixed $id) use ($server): bool {
            $job = Cache::get(self::key((int) $id));

            return (int) $id !== $server->id && ($job['status'] ?? '') === 'running' && $job['at'] >= time() - 150;
        }));
        throw_if(count($running) >= self::AT_ONCE || RateLimiter::tooManyAttempts("cfxtools:person:{$user->id}", self::AN_HOUR), new Refused('slow', 429));
        RateLimiter::hit("cfxtools:person:{$user->id}", 3600);
        Cache::put($key, [...$running, $server->id], 3600);
    }

    public static function forget(Server $server): void
    {
        Cache::forget(self::key($server->id));
    }

    public function handle(): void
    {
        ini_set('memory_limit', '512M');
        $left = [];
        $server = Server::query()->find($this->server);
        $user = User::query()->find($this->user);
        $job = $server ? Cache::get(self::key($server->id)) : null;
        if ($server === null || ($job['id'] ?? '') !== $this->id) {
            return;
        }
        try {
            // Asked again here: rights, the plan and the suspension may have changed while the job waited.
            throw_unless($user !== null && $user->can('ext.cfxtools.'.self::RIGHTS[$this->kind], $server) && ! $server->isSuspended() && Allowed::open($server), new Refused('right', 403));
            $done = match ($this->kind) {
                'look' => ['found' => Installer::stage($server, $this->id, $this->with['url'] ?? null, $this->with['file'] ?? null, null, $left), 'left' => $left, 'status' => 'ask'],
                'set' => Sets::install($server, $this->with['set'], $user->can('control.console', $server)),
                'version' => ['build' => Artifacts::change($server, $this->with['channel'])],
            };
            if ($this->kind === 'look') {
                $files = new ServerFiles($server);
                $there = array_column(Resources::scan($server, $files, Resources::base($files))['resources'], 'path', 'folder');
                $done['found'] = array_map(fn (array $one): array => $one + ['exists' => $there[$one['name']] ?? null], $done['found']);
            }
            $this->finish($done + ['status' => 'done']);
            $this->tell($server, $user, $this->kind.'_done', ['server' => $server->name, 'build' => $done['build'] ?? 0]);
            if ($this->kind !== 'look') {
                Activity::event('server:cfxtools.'.$this->kind)->actor($user)->subject($server)->property(['name' => (string) ($this->with['set'] ?? ''), 'build' => $done['build'] ?? 0])->log();
            }
        } catch (Refused $no) {
            $this->finish(['status' => 'failed', 'error' => $no->key, 'values' => $no->with]);
            $this->tell($server, $user, 'work_failed', ['server' => $server->name]);
        } catch (Throwable $problem) {
            report($problem);
            $this->finish(['status' => 'failed', 'error' => 'node', 'values' => []]);
            $this->tell($server, $user, 'work_failed', ['server' => $server->name]);
        }
    }

    /** To the person who started it, when Zrzur Bot is there. Looking into an archive needs the page anyway. */
    private function tell(Server $server, ?User $user, string $kind, array $words): void
    {
        if ($user !== null && $this->kind !== 'look') {
            Zrzur::person($user, $kind, $words, url("/server/{$server->uuidShort}/cfxtools"));
        }
    }

    /** Killed by the worker: the person must not wait for ever. */
    public function failed(?Throwable $problem): void
    {
        $this->finish(['status' => 'failed', 'error' => 'no_worker', 'values' => []]);
    }

    /** @param array<string, mixed> $with */
    private function finish(array $with): void
    {
        $job = Cache::get(self::key($this->server));
        if (($job['id'] ?? '') === $this->id) {
            Cache::put(self::key($this->server), $with + $job, 3600);
        }
    }
}
