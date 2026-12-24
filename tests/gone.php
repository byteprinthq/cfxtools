<?php

// A folder too full to list is asked for its manifest by name. The one that is not there is answered with a plain 500 by Wings 1.13,
// not with a 404. The node is played by the test. Inside a panel: php gone.php (nothing is written, no server is asked)
declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use ToolsforFiveM\ServerFiles;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'ToolsforFiveM\\')) {
        require dirname(__DIR__).'/php/'.str_replace('\\', '/', substr($class, 14)).'.php';
    }
}, prepend: true);

$server = (new Server)->forceFill(['uuid' => '00000000-0000-4000-8000-000000000001']);
$server->setRelation('node', Node::query()->firstOrFail());
$status = 500;
Http::fake(function () use (&$status) {
    return Http::response(['error' => 'An unexpected error was encountered'], $status);
});

$wrong = $asked = 0;
foreach ([500, 404] as $status) {
    $asked++;
    try {
        $got = (new ServerFiles($server))->direct('resources/x/fxmanifest.lua', 1000);
    } catch (Throwable $problem) {
        $got = $problem::class;
    }
    if ($got !== null) {
        $wrong++;
        echo "wanted nothing for an answer $status, got $got\n";
    }
}
$status = 502;
$asked++;
try {
    (new ServerFiles($server))->direct('resources/x/fxmanifest.lua', 1000);
    $wrong++;
    echo "wanted trouble of the node to stay trouble\n";
} catch (Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException) {
}
echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
