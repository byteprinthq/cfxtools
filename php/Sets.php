<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Support\Str;
use Pterodactyl\Models\Server;

/**
 * Starting sets. Nothing of other people is inside this extension: their files come from their own repository at the moment
 * the button is pressed, under their licence. Only "people" is ours and ships with the extension.
 */
final class Sets
{
    /** `parts`: address of an archive, the resources to take from it (null: all). `ensure`: what server.cfg then starts, in order. */
    public const array ALL = [
        'base' => [
            'parts' => [['https://github.com/citizenfx/cfx-server-data/archive/refs/heads/master.zip', ['mapmanager', 'spawnmanager', 'basic-gamemode']]],
            'ensure' => ['mapmanager', 'chat', 'spawnmanager', 'sessionmanager', 'basic-gamemode', 'hardcap', 'rconlog'],
            'home' => 'https://github.com/citizenfx/cfx-server-data', 'licence' => null, 'needs' => [],
        ],
        'people' => ['parts' => [], 'ensure' => ['cfxtl-people'], 'home' => null, 'licence' => 'MIT', 'needs' => []],
        'ox' => [
            'parts' => [
                ['https://github.com/overextended/oxmysql/releases/latest/download/oxmysql.zip', ['oxmysql']],
                ['https://github.com/overextended/ox_lib/releases/latest/download/ox_lib.zip', ['ox_lib']],
            ],
            'ensure' => ['oxmysql', 'ox_lib'],
            'home' => 'https://github.com/overextended', 'licence' => 'LGPL-3.0', 'needs' => ['database'],
        ],
        'esx' => [
            'parts' => [['https://github.com/esx-framework/esx_core/archive/refs/heads/main.zip', null]],
            'ensure' => [], 'home' => 'https://github.com/esx-framework/esx_core', 'licence' => null, 'needs' => ['database', 'recipe'],
        ],
        'qbcore' => [
            'parts' => [['https://github.com/qbcore-framework/qb-core/archive/refs/heads/main.zip', ['qb-core']]],
            'ensure' => [], 'home' => 'https://github.com/qbcore-framework/txAdminRecipe', 'licence' => 'GPL-3.0', 'needs' => ['database', 'recipe'],
        ],
    ];

    public const string OURS = 'cfxtl-people';

    private const array OUR_FILES = ['fxmanifest.lua', 'server.lua'];

    /** @return array{added: list<string>, kept: list<string>, wait: bool, starting: bool} */
    public static function install(Server $server, string $set, bool $console): array
    {
        Edit::check($server);
        $about = self::ALL[$set] ?? throw new Refused('value');
        $files = new ServerFiles($server);
        $base = Resources::base($files);
        $there = array_column(Resources::scan($server, $files, $base)['resources'], 'folder');
        $added = $kept = [];
        if ($set === 'people') {
            $path = $base.'resources/[cfxtools]/'.self::OURS;
            foreach (self::OUR_FILES as $name) {
                $files->write("$path/$name", (string) file_get_contents(dirname(__DIR__).'/share/'.self::OURS.'/'.$name));
            }
            $added = [self::OURS];
        }
        foreach ($about['parts'] as [$url, $only]) {
            $only = $only === null ? null : array_values(array_diff($only, $there));
            if ($only === []) {
                continue;
            }
            $id = 'set-'.Str::lower(Str::random(8));
            // What is there already is never touched by a set.
            $take = [];
            foreach (Installer::stage($server, $id, $url, null, $only) as $one) {
                in_array($one['name'], $there, true) ? $kept[] = $one['name'] : $take[] = $one;
            }
            if ($take === []) {
                (new ServerFiles($server))->remove(Installer::ASIDE."/$id");

                continue;
            }
            $added = [...$added, ...Installer::place($server, $id, $take, false, false, $console)['added']];
        }
        Edit::cfg($server, fn (Cfg $cfg) => array_map($cfg->ensure(...), $about['ensure']));
        $talk = new Console($server);
        // What already runs is not restarted by setting up what is around it.
        $start = array_values(array_diff($about['ensure'], array_diff($talk->started() ?? [], $added)));
        $wait = $talk->pass($console, ['refresh', ...array_map(fn (string $name): string => "ensure $name", $start)]);

        return ['added' => $added, 'kept' => $kept, 'wait' => $wait, 'starting' => $wait && $talk->state() === 'starting'];
    }
}
