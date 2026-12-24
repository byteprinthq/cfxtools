<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Http\Request;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;

/** What every route needs: is this our game, may this person do it, and a line in the activity log. */
trait Guards
{
    /** The rights of ours are named short, those of the panel in full. */
    private function may(Request $request, Server $server, string $ours, string ...$panel): void
    {
        foreach (["ext.cfxtools.$ours", ...$panel] as $right) {
            abort_unless($request->user()->can($right, $server), 403);
        }
        throw_unless(Place::fits($server), new Refused('game', 404));
    }

    /** @param array<string, mixed> $about */
    private function log(Server $server, string $what, array $about = []): void
    {
        Activity::event("server:cfxtools.$what")->subject($server)->property($about + ['name' => ''])->log();
    }
}
