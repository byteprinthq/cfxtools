<?php

// Everything through the installed extension, the real panel, its queue worker and a real node, with a server of our own that runs
// the pretended FXServer (fivem.py). Nothing leaves the machine: outside addresses are answered by the test itself.
//   docker build -t byteprint-cfxtools-test:1 tests
//   bash tests/run.sh <panel>
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use ToolsforFiveM\Work;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
    }
};
$last = null;
$server = null;
$ask = function (?User $user, string $method, string $path, array $body = []) use ($app, $kernel, &$last, &$server): int {
    $app->forgetScopedInstances();
    $request = Request::create("/api/client/servers/$server->uuid/extensions/cfxtools$path", $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh());
    }
    $last = $kernel->handle($request);
    if ($last->getStatusCode() >= 500) {
        echo "$path: ", substr((string) $last->getContent(), 0, 900), "\n";
    }

    return $last->getStatusCode();
};
$json = function (?string $key = null) use (&$last): mixed {
    return data_get(json_decode((string) $last->getContent(), true), $key);
};
$until = function (callable $good, int $seconds = 180): bool {
    for ($end = time() + $seconds; time() < $end; usleep(500_000)) {
        if ($good()) {
            return true;
        }
    }

    return false;
};

const EGG = 'FiveM test (cfxtools)';
const NAME = 'Cfx test';
$clean = function (): void {
    foreach (Server::query()->where('name', NAME)->get() as $old) {
        app(DeletesServers::class)->withForce()->delete($old);
    }
    foreach (Egg::query()->where('name', EGG)->get() as $egg) {
        EggVariable::query()->where('egg_id', $egg->id)->delete();
        $egg->delete();
    }
    User::query()->where('username', 'like', 'cfxtl-%')->delete();
    Allocation::query()->where('ip_alias', 'cfxtl-test')->whereNull('server_id')->delete();
};
// A process of its own for one listing, started with the memory limit of a web request.
if (($argv[1] ?? '') === 'list') {
    $server = Server::query()->where('uuid', $argv[2])->firstOrFail();
    $count = count((new ToolsforFiveM\ServerFiles($server))->in($argv[3]));
    echo 'listed ', $count, ', peak ', memory_get_peak_usage(true) >> 20, " MB\n";
    exit(0);
}
if (($argv[1] ?? '') === 'clean') {
    $clean();
    exit("Cleaned.\n");
}
$clean();
$settings = Extensions::settings('cfxtools')->all();
$restore = function () use (&$settings): void {
    DB::table('extension_settings')->where('extension', 'cfxtools')->delete();
    $settings === [] || Extensions::settings('cfxtools')->setMany($settings);
};
set_exception_handler(function (Throwable $problem) use ($clean, $restore, $argv): never {
    echo get_class($problem), ': ', $problem->getMessage(), ' at ', $problem->getFile(), ':', $problem->getLine(), "\n";
    $restore();
    ($argv[1] ?? '') === 'keep' || $clean();
    exit(1);
});

$person = fn (string $name, bool $admin = false): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "cfxtl-$name", 'email' => "cfxtl-$name@example.test", 'name_first' => 'Cfx', 'name_last' => $name, 'password' => bcrypt(Str::random(40)), 'language' => 'en', 'root_admin' => $admin]);
[$full, $viewer, $stranger] = [$person('full'), $person('viewer'), $person('stranger')];
$egg = Egg::query()->where('name', 'Test game')->firstOrFail()->replicate();
$egg->forceFill(['uuid' => (string) Str::uuid(), 'name' => EGG, 'description' => 'A pretended FXServer.', 'docker_images' => ['Test' => '~byteprint-cfxtools-test:1'],
    'startup' => 'python /home/container/fivem.py +set sv_licenseKey {{FIVEM_LICENSE}} +exec server.cfg', 'config_startup' => '{"done": "succeeded. Welcome!"}', 'config_stop' => 'quit', 'config_files' => '{}'])->save();
foreach ([['FIVEM_LICENSE', ''], ['MAX_PLAYERS', '48'], ['TXADMIN_ENABLE', '0'], ['FIVEM_VERSION', 'recommended']] as [$name, $value]) {
    EggVariable::query()->forceCreate(['egg_id' => $egg->id, 'name' => $name, 'description' => '', 'env_variable' => $name, 'default_value' => $value, 'user_viewable' => true, 'user_editable' => true, 'rules' => 'nullable|string']);
}
$port = 47931;
$place = Allocation::query()->where('port', $port)->where('ip', getenv('GAME_IP') ?: '127.0.0.1')->first() ?? Allocation::query()->forceCreate(['node_id' => Server::query()->whereNull('status')->value('node_id') ?? Node::query()->value('id'), 'ip' => getenv('GAME_IP') ?: '127.0.0.1', 'ip_alias' => 'cfxtl-test', 'port' => $port]);
$server = app(CreatesServers::class)->create(['name' => NAME, 'description' => '', 'owner_id' => $full->id, 'egg_id' => $egg->id, 'image' => '~byteprint-cfxtools-test:1', 'startup' => $egg->startup,
    'environment' => ['FIVEM_LICENSE' => '', 'MAX_PLAYERS' => '48', 'TXADMIN_ENABLE' => '0', 'FIVEM_VERSION' => 'recommended'],
    'memory' => 256, 'swap' => 0, 'disk' => 1000, 'io' => 500, 'cpu' => 100, 'database_limit' => 0, 'allocation_limit' => 1, 'backup_limit' => 0, 'allocation_id' => $place->id]);
Subuser::query()->forceCreate(['user_id' => $viewer->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', 'file.read', 'file.read-content', 'ext.cfxtools.view']]);
$until(fn (): bool => $server->fresh()->status === null, 400);
$server = $server->fresh();
$is('installed', null, $server->status);
Extensions::settings('cfxtools')->setMany(['eggs' => [], 'mb' => 100, 'reach' => getenv('REACH') ?: 'host.docker.internal']);

$files = Daemon::server($server)->files();
$put = function (string $path, string $content) use ($files): void {
    $above = '';
    foreach (array_slice(explode('/', $path), 0, -1) as $part) {
        rescue(fn () => $files->createDirectory($part, '/'.$above), null, false);
        $above .= "$part/";
    }
    $files->putContent("/$path", $content);
};
$get = fn (string $path): ?string => rescue(fn () => $files->getContent("/$path"), null, false);
// A node that is busy may not answer at once; that is "not yet", not the end of the test.
$state = fn (): string => (string) rescue(fn () => json_decode((string) json_encode(Daemon::server($server)->details()), true)['state'] ?? '', '', false);
$manifest = fn (string $more = ''): string => "fx_version 'cerulean'\ngame 'gta5'\nversion '1.0.0'\nauthor 'Test'\n$more";
$put('fivem.py', (string) file_get_contents(__DIR__.'/fivem.py'));
$hand = "# written by hand\nendpoint_add_tcp \"0.0.0.0:30120\"\nendpoint_add_udp \"0.0.0.0:$port\"\nset sv_maxclients 48\n\nensure mapmanager   # keep me\nensure chat\nensure rconlog\nensure broken\nensure ghost\n";
$put('server.cfg', $hand);
$put('resources/[managers]/mapmanager/fxmanifest.lua', $manifest("description 'Keeps the maps'"));
$put('resources/[cars]/speed/fxmanifest.lua', $manifest("dependencies { 'mapmanager', 'notthere', '/onesync' }"));
$put('resources/[cars]/broken/fxmanifest.lua', $manifest("dependency 'alsonotthere'"));
$put('resources/notes/readme.txt', 'x');

// Who gets in, on every route.
$routes = [
    ['GET', '/here', [], 200], ['GET', '/overview', [], 200], ['GET', '/versions', [], 200], ['GET', '/sets', [], 200], ['GET', '/job', [], 200], ['DELETE', '/job', [], 200], ['GET', '/resources', [], 200],
    ['POST', '/versions', ['channel' => 'latest'], 403], ['POST', '/sets', ['set' => 'people'], 403], ['POST', '/resources/power', ['do' => 'refresh'], 403], ['PUT', '/resources/ensure', ['name' => 'speed', 'on' => true], 403],
    ['PUT', '/resources/order', ['names' => ['a']], 403], ['PUT', '/resources/manage', ['take' => true], 403], ['POST', '/resources/remove', ['path' => '[cars]/speed'], 403], ['POST', '/resources/copies/20260101-000000-abcd', [], 403],
    ['POST', '/resources/room', [], 403], ['POST', '/resources/look', ['url' => 'https://example.com/a.zip'], 403], ['POST', '/resources/place', [], 403], ['GET', '/people', [], 403], ['POST', '/people', ['do' => 'kick', 'id' => 1], 403],
    ['POST', '/people/names', [], 403], ['GET', '/permissions', [], 403], ['POST', '/permissions', ['do' => 'allow', 'who' => 'group.a', 'can' => 'kick'], 403],
];
foreach ($routes as [$method, $path, $body, $want]) {
    $is("viewer $method $path", $want, $ask($viewer, $method, $path, $body));
    $is("stranger $method $path", 404, $ask($stranger, $method, $path, $body));
    $is("nobody $method $path", 401, $ask(null, $method, $path, $body));
}

// Which servers it is for.
$ask($full, 'GET', '/here');
$is('fits', true, $json('fits'));
Extensions::settings('cfxtools')->setMany(['eggs' => ['Something else']]);
$ask($full, 'GET', '/here');
$is('does not fit', false, $json('fits'));
$is('and is closed', 404, $ask($full, 'GET', '/overview'));
Extensions::settings('cfxtools')->setMany(['eggs' => []]);

// Off: the overview and its warnings.
$is('overview', 200, $ask($full, 'GET', '/overview'));
$keys = array_column($json('warnings') ?? [], 'key');
$is('no key, wrong port, no onesync, missing', [true, true, true, true, true], [in_array('no_key', $keys), in_array('port', $keys), in_array('onesync', $keys), in_array('ensure_missing', $keys), in_array('needs_missing', $keys)]);
$is('only tcp is wrong', ['TCP'], array_values(array_map(fn (array $w): string => $w['values']['protocol'], array_filter($json('warnings'), fn (array $w): bool => $w['key'] === 'port'))));
$is('off and no key', ['offline', false, 48, 3], [$json('state'), $json('key'), $json('slots'), $json('resources')]);
$is('power while off', 409, $ask($full, 'POST', '/resources/power', ['do' => 'ensure', 'name' => 'speed']));

// The start list.
$ask($full, 'GET', '/resources');
$is('lines by hand', [false, 5, ['notes']], [$json('taken'), $json('byHand'), $json('other')]);
$is('a hand line is not switched off', 409, $ask($full, 'PUT', '/resources/ensure', ['name' => 'mapmanager', 'on' => false]));
$is('switch on', 200, $ask($full, 'PUT', '/resources/ensure', ['name' => 'speed', 'on' => true]));
$is('added in our part', $hand."## cfxtools begin (Tools for FiveM writes the lines down to \"cfxtools end\")\nensure speed\n## cfxtools end\n", $get('server.cfg'));
$is('switch off', 200, $ask($full, 'PUT', '/resources/ensure', ['name' => 'speed', 'on' => false]));
$is('the file as before', $hand, $get('server.cfg'));
$is('take over', 200, $ask($full, 'PUT', '/resources/manage', ['take' => true]));
$is('commented, not lost', true, str_contains($get('server.cfg'), '#cfxtools-was# ensure mapmanager   # keep me'));
$is('order', 200, $ask($full, 'PUT', '/resources/order', ['names' => ['chat', 'mapmanager', 'rconlog', 'broken', 'ghost']]));
$is('new order', ['chat', 'mapmanager', 'rconlog', 'broken', 'ghost'], $json('starts'));
$is('not a permutation', 409, $ask($full, 'PUT', '/resources/order', ['names' => ['chat']]));
$is('give back', 200, $ask($full, 'PUT', '/resources/manage', ['take' => false]));
$is('byte for byte', $hand, $get('server.cfg'));
foreach (["a b", "speed\nquit", 'speed; quit', '../x', 'a"'] as $bad) {
    $is('bad name '.json_encode($bad), 422, $ask($full, 'PUT', '/resources/ensure', ['name' => $bad, 'on' => true]));
}

// Ready made: our own resource.
$is('people set', 200, $ask($full, 'POST', '/sets', ['set' => 'people']));
$is('the worker does it', true, $until(function () use ($server): bool {
    return (Work::now($server)['status'] ?? '') !== 'running';
}, 200));
$is('done', ['done', ['cfxtl-people']], [Work::now($server)['status'] ?? null, Work::now($server)['added'] ?? Work::now($server)['error'] ?? null]);
$is('written', (string) file_get_contents('/app/extensions/cfxtools/share/cfxtl-people/server.lua'), $get('resources/[cfxtools]/cfxtl-people/server.lua'));
$ask($full, 'DELETE', '/job');

// An uploaded archive, in two steps.
$zipped = function (array $entries): string {
    $path = tempnam(sys_get_temp_dir(), 'cfx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
    $all = (string) file_get_contents($path);
    unlink($path);

    return $all;
};
$is('room', 200, $ask($full, 'POST', '/resources/room'));
$put('.cfxtools/in/radio-main.zip', $zipped(['radio-main/fxmanifest.lua' => $manifest("dependency 'chat'"), 'radio-main/server.lua' => 'print(1)']));
$is('look', 200, $ask($full, 'POST', '/resources/look', ['file' => 'radio-main.zip']));
$until(fn (): bool => (Work::now($server)['status'] ?? '') !== 'running', 200);
$job = Work::now($server);
$is('looked', ['ask', 'radio', null], [$job['status'] ?? null, $job['found'][0]['name'] ?? $job['error'] ?? null, $job['found'][0]['exists'] ?? null]);
$is('nothing changed yet', null, $get('resources/[added]/radio/server.lua'));
$is('wrong category', 422, $ask($full, 'POST', '/resources/place', ['id' => $job['id'], 'take' => [['key' => 'r0', 'category' => '../..']], 'replace' => false, 'ensure' => true]));
$is('put', 200, $ask($full, 'POST', '/resources/place', ['id' => $job['id'], 'take' => [['key' => 'r0', 'category' => '[added]']], 'replace' => false, 'ensure' => true]));
$is('there', 'print(1)', $get('resources/[added]/radio/server.lua'));
$is('started with the server', true, str_contains($get('server.cfg'), "\nensure radio\n"));
// The same name again: only with "replace", and the old one stays as a copy.
$put('.cfxtools/in/radio.zip', $zipped(['radio/fxmanifest.lua' => $manifest(), 'radio/server.lua' => 'print(2)']));
$ask($full, 'POST', '/resources/look', ['file' => 'radio.zip']);
$until(fn (): bool => (Work::now($server)['status'] ?? '') !== 'running', 200);
$job = Work::now($server);
$is('exists', '[added]/radio', $job['found'][0]['exists'] ?? $job['error'] ?? null);
$take = ['id' => $job['id'], 'take' => [['key' => 'r0', 'category' => '[other]']], 'ensure' => false];
$is('not without replace', 409, $ask($full, 'POST', '/resources/place', $take + ['replace' => false]));
$is('replace', 200, $ask($full, 'POST', '/resources/place', $take + ['replace' => true]));
$is('updated where it was', 'print(2)', $get('resources/[added]/radio/server.lua'));
$ask($full, 'GET', '/resources');
$is('one copy', ['radio'], array_column($json('copies'), 'name'));
$is('bring back', 200, $ask($full, 'POST', '/resources/copies/'.$json('copies.0.id')));
$is('the old one again', 'print(1)', $get('resources/[added]/radio/server.lua'));
$is('remove', 200, $ask($full, 'POST', '/resources/remove', ['path' => '[added]/radio']));
$trash = $json('trash');
echo $trash ? "Trash is installed: removed things go there.\n" : "Without Trash: a copy is kept.\n";
$is('gone, and its line', [null, false], [$get('resources/[added]/radio/server.lua'), str_contains($get('server.cfg'), 'ensure radio')]);
$is('remove what is not there', 404, $ask($full, 'POST', '/resources/remove', ['path' => '../../x']));
// What must never be fetched.
foreach (['http://example.com/a.zip', 'ftp://x/a.zip', 'file:///etc/passwd'] as $url) {
    $is("address $url", 422, $ask($full, 'POST', '/resources/look', ['url' => $url]));
}
$ask($full, 'POST', '/resources/look', ['url' => 'https://127.0.0.1/a.zip']);
$until(fn (): bool => (Work::now($server)['status'] ?? '') !== 'running', 200);
$is('private address', ['failed', 'private'], [Work::now($server)['status'] ?? null, Work::now($server)['error'] ?? null]);
$ask($full, 'DELETE', '/job');
$is('upload name', 422, $ask($full, 'POST', '/resources/look', ['file' => '../server.cfg']));

// Permissions.
$is('join', 200, $ask($full, 'POST', '/permissions', ['do' => 'join', 'who' => 'identifier.license:abc123', 'group' => 'group.moderator', 'name' => "Alma\"\nquit"]));
$is('allow', 200, $ask($full, 'POST', '/permissions', ['do' => 'allow', 'who' => 'group.moderator', 'can' => 'kick']));
$is('words', ['kick', "Alma' quit", false], [$json('rules.0.can'), $json('members.0.name'), str_contains($get('server.cfg'), "\nquit")]);
$is('take it away', 200, $ask($full, 'POST', '/permissions', ['do' => 'disallow', 'who' => 'group.moderator', 'can' => 'kick']));
$is('leave', 200, $ask($full, 'POST', '/permissions', ['do' => 'leave', 'who' => 'identifier.license:abc123', 'group' => 'group.moderator']));
$is('nothing left of it', false, str_contains($get('server.cfg'), 'abc123'));
$is('everyone is not offered', 422, $ask($full, 'POST', '/permissions', ['do' => 'allow', 'who' => 'builtin.everyone', 'can' => 'everything']));

// Running.
Daemon::server($server)->power('start');
$is('runs', true, $until(fn (): bool => $state() === 'running', 300));
if ($state() !== 'running') {
    throw new RuntimeException('The pretended server did not start; nothing after this can be tried.');
}
$until(fn (): bool => $ask($full, 'GET', '/overview') === 200 && $json('build') === 12000 && $json('players') !== null);
$ask($full, 'GET', '/overview');
$keys = array_column($json('warnings') ?? [], 'key');
$is('build and players', [12000, 0, true], [$json('build'), $json('players'), in_array('failed', $keys)]);
$is('the line of the log', true, str_contains(implode(' ', array_filter(array_column($json('warnings'), 'line'))), "Couldn't start resource broken"));
$ask($full, 'GET', '/resources');
$running = array_column($json('resources'), 'running', 'folder');
$is('running', [true, false], [$running['mapmanager'] ?? null, $running['speed'] ?? null]);
$is('start speed', 200, $ask($full, 'POST', '/resources/power', ['do' => 'ensure', 'name' => 'mapmanager']));
$is('stop', 200, $ask($full, 'POST', '/resources/power', ['do' => 'stop', 'name' => 'mapmanager']));
$until(fn (): bool => $ask($full, 'GET', '/resources') === 200 && (array_column($json('resources'), 'running', 'folder')['mapmanager'] ?? null) === false);
$is('stopped', false, array_column($json('resources'), 'running', 'folder')['mapmanager'] ?? null);

// People.
Daemon::server($server)->commands('join Alma');
usleep(400_000);
Daemon::server($server)->commands('join Benno');
sleep(1);
$count = fn (int $want): bool => $until(fn (): bool => $ask($full, 'GET', '/people') === 200 && count($json('players') ?? []) === $want);
$said = fn (string $words): bool => $until(fn (): bool => str_contains(implode("\n", rescue(fn () => Daemon::server($server)->logs(100), [], false)), $words));
$count(2);
$is('people', 200, $ask($full, 'GET', '/people'));
$is('without the token: from the console', ['console', ['Alma', 'Benno'], false], [$json('how'), array_column($json('players') ?? [], 'name'), $json('token')]);
$is('names', 200, $ask($full, 'POST', '/people/names'));
$is('with the token: over HTTP', ['web', ['Alma', 'Benno'], true], [$json('how'), array_column($json('players') ?? [], 'name'), $json('token')]);
$is('the token never leaves', false, (bool) preg_match('/[A-Za-z0-9]{40}/', (string) preg_replace('/license:[a-f0-9]+/', '', (string) $last->getContent())));
$is('message all', 200, $ask($full, 'POST', '/people', ['do' => 'message', 'text' => "hello\"; quit\n"]));
$is('message one', 200, $ask($full, 'POST', '/people', ['do' => 'message', 'id' => 1, 'text' => 'hi']));
$is('kick', 200, $ask($full, 'POST', '/people', ['do' => 'kick', 'id' => 2, 'name' => 'Benno', 'text' => 'bye']));
$is('ban', 200, $ask($full, 'POST', '/people', ['do' => 'ban', 'id' => 1, 'name' => 'Alma', 'text' => 'cheating; quit', 'minutes' => 60]));
$count(0);
$ask($full, 'GET', '/people');
$is('server still runs, nobody left, one ban', ['running', 0, ['Alma'], 'cheating, quit'], [$state(), count($json('players')), array_column($json('bans'), 'name'), $json('bans.0.reason')]);
Daemon::server($server)->commands('join Alma');
$said('refused Alma');
$ask($full, 'GET', '/people');
$is('banned stays out', 0, count($json('players')));
$is('lift', 200, $ask($full, 'POST', '/people', ['do' => 'unban', 'ban' => $json('bans.0.id')]));
Daemon::server($server)->commands('join Alma');
$count(1);
$ask($full, 'GET', '/people');
$is('back in', 1, count($json('players')));
$is('no such ban', 404, $ask($full, 'POST', '/people', ['do' => 'unban', 'ban' => 'nope']));

// Builds: nothing is fetched here; the way back is tried with folders of our own.
$is('change while running', 409, $ask($full, 'POST', '/versions', ['channel' => 'latest']));
Daemon::server($server)->power('stop');
$until(fn (): bool => $state() === 'offline', 300);
$put('alpine/marker', 'new');
$put('.cfxtools/artifacts/20260101-000000-11000/alpine/marker', 'old');
$put('.cfxtools/artifacts/state.json', '{"build":12000,"previous":"20260101-000000-11000","previousBuild":11000}');
$ask($full, 'GET', '/versions');
$is('versions', [true, 11000], [$json('here'), $json('previous.build')]);
$is('go back', 200, $ask($full, 'POST', '/versions', ['channel' => 'previous']));
$until(fn (): bool => (Work::now($server)['status'] ?? '') !== 'running', 200);
$is('went back', ['done', 11000, 'old'], [Work::now($server)['status'] ?? null, Work::now($server)['build'] ?? Work::now($server)['error'] ?? null, $get('alpine/marker')]);
$ask($full, 'DELETE', '/job');
$ask($full, 'GET', '/versions');
$is('and forward is kept', 12000, $json('previous.build'));

// The audit.
// A person who may install but has no console: a folder named like a command is removed, and nothing is said.
$installer = $person('installer');
Subuser::query()->forceCreate(['user_id' => $installer->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'file.archive', 'ext.cfxtools.view', 'ext.cfxtools.install']]);
$put('resources/x;say INJECTED/fxmanifest.lua', $manifest());
$put('resources/My Car/fxmanifest.lua', $manifest());
$put('resources/سيارة/fxmanifest.lua', $manifest());
Daemon::server($server)->power('start');
$is('runs again', true, $until(fn (): bool => $state() === 'running', 300));
$until(fn (): bool => $ask($full, 'GET', '/overview') === 200 && $json('build') === 12000);
$is('remove the injecting name', 200, $ask($installer, 'POST', '/resources/remove', ['path' => 'x;say INJECTED']));
$is('told to wait', true, $json('wait'));
sleep(1);
$is('nothing injected', false, str_contains(implode("\n", Daemon::server($server)->logs(100)), 'INJECTED'));
$trashed = ToolsforFiveM\Installer::intoTrash($server, 'resources/x');
foreach (['My Car', 'سيارة'] as $name) {
    $is("remove $name", 200, $ask($installer, 'POST', '/resources/remove', ['path' => $name]));
}
if ($trashed) {
    echo "skipped: copies made by removing (Trash is installed here and takes removed things); copies laid down by hand instead\n";
    foreach (['My Car' => false, 'سيارة' => false, 'x;say INJECTED' => false, 'speed' => true] as $name => $started) {
        $id = '20260101-00000'.count($copies ?? []).'-test';
        $copies[$name] = $id;
        $inside = $name === 'speed' ? '[cars]/speed' : $name;
        $put(".cfxtools/old/$id/about.json", (string) json_encode(['name' => $name, 'path' => $inside, 'ensured' => $started], JSON_UNESCAPED_UNICODE));
        $put(".cfxtools/old/$id/$name/fxmanifest.lua", $manifest());
        // What Trash took is in Trash; the place must be free for the copy.
        rescue(fn () => $files->deleteFiles('/resources', [$inside]), null, false);
    }
}
$ask($full, 'GET', '/resources');
$listed = array_column($json('copies'), 'id', 'name');
$is('all three can be found again', [true, true, true], [isset($listed['My Car']), isset($listed['سيارة']), isset($listed['x;say INJECTED'])]);
foreach (['My Car', 'سيارة', 'x;say INJECTED'] as $name) {
    $is("bring back $name", 200, $ask($installer, 'POST', '/resources/copies/'.($listed[$name] ?? 'none')));
    $is("$name is there", true, $get("resources/$name/fxmanifest.lua") !== null);
}
$is('still nothing injected', false, str_contains(implode("\n", Daemon::server($server)->logs(100)), 'say INJECTED'));
// The start line comes back.
if (! $trashed) {
    $ask($full, 'PUT', '/resources/ensure', ['name' => 'speed', 'on' => true]);
    $is('remove a started one', 200, $ask($full, 'POST', '/resources/remove', ['path' => '[cars]/speed']));
    $is('its line is gone', false, str_contains($get('server.cfg'), 'ensure speed'));
    $ask($full, 'GET', '/resources');
    $listed = array_column($json('copies'), 'id', 'name');
}
$is('brought back', 200, $ask($full, 'POST', '/resources/copies/'.($listed['speed'] ?? 'none')));
$is('with its line', true, str_contains($get('server.cfg'), "\nensure speed\n"));
// An update of a stopped resource does not start it.
$upload = function (string $version) use ($ask, $full, $put, $zipped, $manifest, $server, $until): array {
    $ask($full, 'POST', '/resources/room');
    $put('.cfxtools/in/later.zip', $zipped(['later/fxmanifest.lua' => $manifest(), 'later/server.lua' => $version, 'My Car/fxmanifest.lua' => '']));
    $ask($full, 'POST', '/resources/look', ['file' => 'later.zip']);
    $until(fn (): bool => (Work::now($server)['status'] ?? '') !== 'running', 200);

    return Work::now($server);
};
$job = $upload('one');
$is('left out is named', ['My Car'], $job['left'] ?? $job['error'] ?? null);
$is('viewer sees no names', [200, ['at', 'id', 'kind', 'status']], [$ask($viewer, 'GET', '/job') === 200 ? 200 : 0, collect($json('job') ?? [])->keys()->sort()->values()->all()]);
$is('place new', 200, $ask($full, 'POST', '/resources/place', ['id' => $job['id'], 'take' => [['key' => 'r0', 'category' => '']], 'replace' => false, 'ensure' => false]));
$job = $upload('two');
Daemon::server($server)->commands('stop later');
sleep(1);
$before = count(Daemon::server($server)->logs(100));
$is('update', 200, $ask($full, 'POST', '/resources/place', ['id' => $job['id'], 'take' => [['key' => 'r0', 'category' => '']], 'replace' => true, 'ensure' => true]));
sleep(1);
$ask($full, 'GET', '/resources');
$is('stopped stays stopped', false, array_column($json('resources'), 'running', 'folder')['later'] ?? null);
// Broken bans are not written over.
$bans = 'resources/[cfxtools]/cfxtl-people/bans.json';
$put($bans, 'broken{');
$ask($full, 'GET', '/people');
$is('says broken', true, $json('broken'));
$is('lift refuses', 409, $ask($full, 'POST', '/people', ['do' => 'unban', 'ban' => 'x']));
$is('left as it was', 'broken{', $get($bans));
$put($bans, '[]');
// A server.cfg that is a link.
Daemon::server($server)->commands('link');
$until(fn (): bool => $ask($full, 'GET', '/overview') === 200 && in_array('cfg_link', array_column($json('warnings') ?? [], 'key'), true));
$is('overview with a link', 200, $ask($full, 'GET', '/overview'));
$is('warns', true, in_array('cfg_link', array_column($json('warnings') ?? [], 'key'), true));
$is('resources with a link', 200, $ask($full, 'GET', '/resources'));
$is('people with a link', 200, $ask($full, 'GET', '/people'));
$is('rights with a link', 200, $ask($full, 'GET', '/permissions'));
$is('switch refuses in words', [409, 'cfg_link'], [$ask($full, 'PUT', '/resources/ensure', ['name' => 'speed', 'on' => false]), $json('error')]);
$is('rights refuse', 409, $ask($full, 'POST', '/permissions', ['do' => 'allow', 'who' => 'group.a', 'can' => 'kick']));
Daemon::server($server)->commands('unlink');
sleep(1);
// Too much at once.
foreach (range(1, Work::AN_HOUR) as $n) {
    Illuminate\Support\Facades\RateLimiter::hit("cfxtools:person:{$full->id}", 3600);
}
$is('slow down', [429, 'slow'], [$ask($full, 'POST', '/resources/look', ['url' => 'https://example.com/a.zip']), $json('error')]);
Illuminate\Support\Facades\RateLimiter::clear("cfxtools:person:{$full->id}");
$is('message to all is logged so', 200, $ask($full, 'POST', '/people', ['do' => 'message', 'text' => 'bye']));
Daemon::server($server)->power('stop');
$until(fn (): bool => $state() === 'offline', 300);
// The second audit. A resource comes back to the place in the start order it had.
$names = fn (): array => array_values(array_filter(array_column((new ToolsforFiveM\Cfg((string) $get('server.cfg')))->starts(), 'name'), fn (string $n): bool => in_array($n, ['ox_lib', 'ox_target', 'zz_last'], true)));
$newest = function (string $name) use ($ask, $full, $json): string {
    $ask($full, 'GET', '/resources');

    return array_column(array_reverse($json('copies')), 'id', 'name')[$name] ?? 'none';
};
// Takes a resource away so that a copy of ours is left: by the page, or, where Trash takes removed things, by what the page would do without it.
$drop = function (string $path) use ($ask, $full, $server, $trashed): int {
    if (! $trashed) {
        return $ask($full, 'POST', '/resources/remove', ['path' => $path]);
    }
    ToolsforFiveM\Installer::keep(new ToolsforFiveM\ServerFiles($server), '', $path);
    ToolsforFiveM\Edit::cfg($server, fn (ToolsforFiveM\Cfg $cfg) => $cfg->forget(ToolsforFiveM\ServerFiles::leaf($path)));

    return 200;
};
foreach (['ox_lib', 'ox_target', 'zz_last'] as $name) {
    $put("resources/$name/fxmanifest.lua", $manifest());
    $ask($full, 'PUT', '/resources/ensure', ['name' => $name, 'on' => true]);
}
$is('order before', ['ox_lib', 'ox_target', 'zz_last'], $names());
foreach (['ox_lib', 'ox_target', 'zz_last'] as $name) {
    $is("remove $name", 200, $drop($name));
    sleep(1);
    $is("restore $name", 200, $ask($full, 'POST', '/resources/copies/'.$newest($name)));
    $is("order after $name", ['ox_lib', 'ox_target', 'zz_last'], $names());
}
// Two gone, brought back the other way round.
$drop('ox_lib');
$drop('ox_target');
$ask($full, 'POST', '/resources/copies/'.$newest('ox_target'));
$ask($full, 'POST', '/resources/copies/'.$newest('ox_lib'));
$is('two back in order', ['ox_lib', 'ox_target', 'zz_last'], $names());

// A linked server.cfg is refused before anything moves.
Daemon::server($server)->power('start');
$until(fn (): bool => $state() === 'running', 300);
$is('remove for the link', 200, $drop('ox_lib'));
$copy = $newest('ox_lib');
Daemon::server($server)->commands('link');
$linked = fn (): bool => $ask($full, 'GET', '/overview') === 200 && in_array('cfg_link', array_column($json('warnings') ?? [], 'key'), true);
$until($linked);
$is('restore refused', [409, 'cfg_link'], [$ask($full, 'POST', "/resources/copies/$copy"), $json('error')]);
$is('nothing moved', null, $get('resources/ox_lib/fxmanifest.lua'));
$is('the copy is still there', $copy, $newest('ox_lib'));
$ask($full, 'DELETE', '/job');
$ask($full, 'POST', '/resources/room');
$put('.cfxtools/in/fresh.zip', $zipped(['fresh/fxmanifest.lua' => $manifest()]));
$ask($full, 'POST', '/resources/look', ['file' => 'fresh.zip']);
$until(fn (): bool => (Work::now($server)['status'] ?? '') !== 'running', 200);
$job = Work::now($server);
$is('place refused', [409, 'cfg_link'], [$ask($full, 'POST', '/resources/place', ['id' => $job['id'] ?? '', 'take' => [['key' => 'r0', 'category' => '']], 'replace' => false, 'ensure' => true]), $json('error')]);
$is('not placed', null, $get('resources/fresh/fxmanifest.lua'));
Daemon::server($server)->commands('unlink');
$until(fn (): bool => ! $linked());
$is('restore after the link is gone', 200, $ask($full, 'POST', "/resources/copies/$copy"));

// A ban that does not reach the file is said.
Daemon::server($server)->commands('join Alma');
Daemon::server($server)->commands('deaf');
$until(fn (): bool => $ask($full, 'GET', '/people') === 200 && count($json('players') ?? []) > 0);
$is('ban that is not written is said', [409, 'silent'], [$ask($full, 'POST', '/people', ['do' => 'ban', 'id' => (int) $json('players.0.id'), 'name' => 'Alma', 'text' => 'x', 'minutes' => 60]), $json('error')]);
Daemon::server($server)->commands('hear');
Daemon::server($server)->power('stop');
$until(fn (): bool => $state() === 'offline', 300);

// While it starts nothing is said to it, and that is said.
$put('slow', '90');
Daemon::server($server)->power('start');
$is('is starting', true, $until(fn (): bool => $state() === 'starting', 300));
$is('remove while starting', [200, true, true], [$ask($full, 'POST', '/resources/remove', ['path' => 'ox_target']), $json('wait'), $json('starting')]);
if ($trashed) {
    // Trash took it; a copy to bring back is laid down the way the page makes one without Trash.
    $put('resources/ox_target/fxmanifest.lua', $manifest());
    $drop('ox_target');
}
$is('restore while starting', [200, true, true], [$ask($full, 'POST', '/resources/copies/'.$newest('ox_target')), $json('wait'), $json('starting')]);
Daemon::server($server)->power('kill');
$until(fn (): bool => $state() === 'offline', 300);
$put('slow', '0');

// A folder with 20,000 files.
Daemon::server($server)->power('start');
$until(fn (): bool => $state() === 'running', 300);
Daemon::server($server)->commands('many resources/[cars]/speed/stream');
Daemon::server($server)->commands('many resources/flat');
Daemon::server($server)->commands('many .cfxtools/in');
$until(fn (): bool => str_contains(implode("\n", rescue(fn () => Daemon::server($server)->logs(100), [], false)), 'made .cfxtools/in'), 300);
$list = fn (string $folder): string => trim((string) shell_exec(PHP_BINARY.' -d memory_limit=128M '.escapeshellarg(__FILE__).' list '.escapeshellarg($server->uuid).' '.escapeshellarg($folder).' 2>&1'));
$said = $list('resources/flat');
$is('20,000 files listed with 128 MB', true, str_starts_with($said, 'listed 20000,'));
echo mb_substr((string) preg_replace('/\s+/', ' ', $said), 0, 200), "\n";
$is('resources page with such folders', 200, $ask($full, 'GET', '/resources'));
$is('a resource folder full of files is still read', true, in_array('speed', array_column($json('resources') ?? [], 'folder'), true));
// Through the real queue: a look into an upload beside 20,000 files.
$ask($full, 'DELETE', '/job');
$put('.cfxtools/in/many.zip', $zipped(['many/fxmanifest.lua' => $manifest()]));
$is('look beside 20,000 files', 200, $ask($full, 'POST', '/resources/look', ['file' => 'many.zip']));
$until(fn (): bool => (Work::now($server)['status'] ?? '') !== 'running', 200);
$is('the queue finished it', 'ask', Work::now($server)['status'] ?? null);
Daemon::server($server)->power('stop');
$until(fn (): bool => $state() === 'offline', 300);

// No "no" was ever noted down as a failure of the extension.
$is('no error noted on the extension', null, DB::table('extensions')->where('identifier', 'cfxtools')->value('error'));

$events = DB::table('activity_logs')->where('event', 'like', 'server:cfxtools.%')->join('activity_log_subjects', 'activity_log_id', '=', 'activity_logs.id')->where('subject_id', $server->id)->pluck('event')->map(fn (string $e): string => substr($e, 16))->unique();
$is('in the activity log', [], array_values(array_diff(['ensure', 'takeover', 'giveback', 'order', 'install', 'remove', 'restore', 'join', 'allow', 'kick', 'ban', 'unban', 'token', 'set', 'version', 'stop'], $events->all())));

$restore();
if (($argv[1] ?? '') !== 'keep') {
    $clean();
}
echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
