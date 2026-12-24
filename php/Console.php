<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;

/** Says something to the server and reads what it says. */
final readonly class Console
{
    public function __construct(private Server $server) {}

    public function state(): string
    {
        $state = ((array) json_decode((string) json_encode(Daemon::server($this->server)->details()), true))['state'] ?? null;
        // Files move only while it is off, so an answer without a state must never count as "off".
        throw_unless(is_string($state) && $state !== '', \RuntimeException::class, 'The node did not say how the server is.');

        return $state;
    }

    public function say(string ...$commands): void
    {
        foreach (array_values($commands) as $place => $command) {
            // Whatever a name or a reason held: one call, one line, one command.
            throw_if(preg_match('/[\x00-\x1f\x7f;]|\p{Zl}|\p{Zp}/u', $command) !== 0, new Refused('value'));
            // The usual image hands over what arrives together as one command, so each goes alone.
            $place > 0 && usleep(250_000);
            try {
                Daemon::server($this->server)->commands($command);
            } catch (DaemonConnectionException $problem) {
                throw $problem->getStatusCode() === 502 ? new Refused('offline', 409) : $problem;
            }
        }
    }

    /** Running, or on the way there. */
    public function live(): bool
    {
        return in_array($this->state(), ['running', 'starting'], true);
    }

    /**
     * Says what follows from a change of files, only for a person who may use the console.
     *
     * @param  list<string>  $commands
     * @return bool true: the server runs or starts and was not told, so the change may only arrive at its next start
     */
    public function pass(bool $may, array $commands): bool
    {
        $state = $this->state();
        // A server that is still starting does not take commands reliably: nothing is sent, and the page says so.
        if ($state === 'starting') {
            return true;
        }
        if ($state !== 'running') {
            return false;
        }
        $may && $this->say(...$commands);

        return ! $may;
    }

    /** @return list<string>|null the resources the server says are started; null: not known */
    public function started(): ?array
    {
        $info = $this->state() === 'running' ? Web::ask($this->server, 'info.json') : null;

        return isset($info['resources']) ? array_values(array_filter((array) $info['resources'], is_string(...))) : null;
    }

    /** Words of a person, made fit to stand between quotes in one command: no quote, no new line, no ";" and nothing hidden. */
    public static function words(string $text, int $most = 120): string
    {
        $text = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', mb_scrub($text));
        $text = str_replace(['"', ';', '\\', '^'], ["'", ',', '/', ''], $text);

        return trim(mb_substr((string) preg_replace('/\s+/u', ' ', $text), 0, $most));
    }

    /** @return list<string> the last lines, without colours */
    public function lines(): array
    {
        $all = [];
        foreach (Daemon::server($this->server)->logs(100) as $line) {
            foreach (preg_split('/\r?\n|\r/', (string) $line) ?: [] as $one) {
                $all[] = rtrim((string) preg_replace('/\x1b\[[0-9;?]*[A-Za-z]|\^\d/', '', $one));
            }
        }

        return $all;
    }

    /** What the console says after a command, as far as it comes within a few seconds. @return list<string> */
    public function answer(string $command, int $seconds = 3): array
    {
        $before = $this->lines();
        $this->say($command);
        $until = microtime(true) + $seconds;
        $fresh = [];
        do {
            usleep(400_000);
            $after = $this->lines();
            for ($same = min(count($before), count($after)); $same > 0 && array_slice($before, -$same) !== array_slice($after, 0, $same); $same--);
            $new = array_slice($after, $same);
            if ($new !== [] && $new === $fresh) {
                return $new;
            }
            $fresh = $new;
        } while (microtime(true) < $until);

        return $fresh;
    }
}
