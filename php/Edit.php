<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/** One change of server.cfg at a time, read right before it is written. */
final class Edit
{
    /** Refuses now what writing would refuse later: for whoever moves files before writing. */
    public static function check(Server $server): void
    {
        self::cfg($server, fn (Cfg $cfg): null => null);
    }

    /**
     * @template T
     *
     * @param  callable(Cfg): T  $change
     * @return T
     */
    public static function cfg(Server $server, callable $change): mixed
    {
        return Cache::lock('cfxtools:cfg:'.$server->id, 30)->block(10, function () use ($server, $change): mixed {
            $files = new ServerFiles($server);
            $path = Resources::base($files).'server.cfg';
            // Writing would follow the link to somewhere this page knows nothing about.
            throw_if($files->linked($path), new Refused('cfg_link', 409));
            $old = $files->text($path, 2_000_000);
            // A file that is there but cannot be read must never be written over with an empty one.
            throw_if($old === null && $files->has($path), new Refused('cfg_read', 409));
            $cfg = new Cfg((string) $old);
            $result = $change($cfg);
            $cfg->text() === (string) $old || $files->write($path, $cfg->text());

            return $result;
        });
    }
}
