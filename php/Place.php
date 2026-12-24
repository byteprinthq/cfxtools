<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

/** Whether a server is a FiveM or RedM server, and what its egg says. */
final class Place
{
    public static function fits(Server $server): bool
    {
        $egg = $server->egg;
        $chosen = array_filter(array_map(fn (mixed $name): string => mb_strtolower(trim((string) $name)), (array) (Extensions::settings('cfxtools')->get('eggs') ?? [])));
        if ($chosen !== []) {
            return in_array(mb_strtolower($egg->name), $chosen, true);
        }
        $marks = array_map(mb_strtolower(...), [...(array) $egg->inherit_features, ...$egg->tags->map(fn ($tag): string => $tag->slug)->all()]);

        return array_intersect(['fivem', 'redm'], $marks) !== [] || self::reads($server->startup.' '.$server->image, $egg->name);
    }

    public static function reads(string $startup, string $egg): bool
    {
        return str_contains($startup, 'FXServer') || str_contains($startup, 'sv_licenseKey') || preg_match('/\b(fivem|redm)\b/i', $egg) === 1;
    }

    public static function redm(Server $server): bool
    {
        return self::variable($server, 'TXHOST_GAME_NAME') === 'redm' || preg_match('/\bredm\b/i', $server->egg->name) === 1;
    }

    /** The value of a variable of the egg for this server, null when the egg has none of that name. */
    public static function variable(Server $server, string $name): ?string
    {
        $one = $server->resolvedVariables()->firstWhere('env_variable', $name);

        return $one === null ? null : (string) ($one->server_value ?? $one->default_value);
    }

    /** With txAdmin on, the start command does not read server.cfg: txAdmin chooses the file. */
    public static function txAdmin(Server $server): bool
    {
        return in_array(self::variable($server, 'TXADMIN_ENABLE'), ['1', 'true'], true);
    }
}
