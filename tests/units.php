<?php

// What is calculated and parsed, without a server. docker cp . <panel>:/tmp/cfxtl-t && docker exec <panel> php /tmp/cfxtl-t/tests/units.php
declare(strict_types=1);

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'ToolsforFiveM\\') && is_file($file = __DIR__.'/../php/'.substr($class, 14).'.php')) {
        require $file;
    }
}, prepend: true);

use Illuminate\Support\Facades\Http;
use ToolsforFiveM\{Archive, Artifacts, Cfg, Console, Download, Manifest, Names, Outside, People, Refused, Resources, Rights, Secrets};

set_exception_handler(function (Throwable $problem): never {
    echo get_class($problem), ': ', $problem->getMessage(), ' at ', $problem->getFile(), ':', $problem->getLine(), "\n";
    exit(1);
});
$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$refused = function (callable $do): ?string {
    try {
        $do();

        return null;
    } catch (Refused $no) {
        return $no->key;
    }
};

// server.cfg: what a person wrote stays byte for byte.
foreach (["# mine\r\nensure chat # talk\r\nsv_hostname \"a # b\"\r\n", "ensure a\nensure b; ensure c\n  ensure d\nexec more.cfg", '', "no end"] as $n => $text) {
    $is("untouched $n", $text, (new Cfg($text))->text());
}
$text = "# mine\r\nendpoint_add_tcp \"0.0.0.0:30120\"\r\nensure chat # talk\r\nensure [maps]\r\nensure a; ensure b\r\nexec more.cfg\r\n";
$cfg = new Cfg($text);
$cfg->ensure('speed');
$is('added inside the marks', $text.Cfg::BEGIN."\r\nensure speed\r\n".Cfg::END."\r\n", $cfg->text());
$is('forget gives the file back', 1, $cfg->forget('speed'));
$is('exactly as before', $text, $cfg->text());
$cfg = new Cfg($text);
$is('take', 2, $cfg->take());
$is('order kept', ['chat', '[maps]', 'a', 'b'], array_column($cfg->starts(), 'name'));
$again = new Cfg($cfg->text());
$is('taken', true, $again->taken());
$again->order(['[maps]', 'chat']);
$is('reordered', ['[maps]', 'chat', 'a', 'b'], array_column($again->starts(), 'name'));
$again->give();
$is('given back exactly', $text, $again->text());
$is('order of other names', 'changed', $refused(fn () => (new Cfg(''))->order(['x'])));
$is('lone mark is theirs', Cfg::BEGIN."\nensure x\n", (new Cfg(Cfg::BEGIN."\nensure x\n"))->text());
$is('value forms', ['48', 'on', 'x y', null], [(new Cfg('sv_maxclients 32; sv_maxClients 48'))->value('sv_maxclients'), (new Cfg('set onesync on'))->value('onesync'), (new Cfg('sets tags "x y" // c'))->value('tags'), (new Cfg('#set onesync on'))->value('onesync')]);
$is('stop takes a start back', ['b'], array_column((new Cfg("ensure a\nensure b\nstop a"))->starts(), 'name'));

// Names and words
foreach (['ok-name_1.2', '[cars]'] as $good) {
    $is("name $good", null, $refused(fn () => Names::resource($good)));
}
foreach (['a b', "a\nquit", 'a;quit', '../x', '-x', '.x', 'a"', 'a$b', '', str_repeat('a', 65), 'ä'] as $bad) {
    $is('bad name '.json_encode($bad), 'name', $refused(fn () => Names::resource($bad)));
}
$is('words', "a 'b', quit c/ d", Console::words("a \"b\"; quit\r\nc\\\u{202E} d^"));
$is('long words', 120, mb_strlen(Console::words(str_repeat('ي', 500))));

// Manifest
$m = Manifest::read("fx_version 'cerulean'\ngame 'gta5'\n-- version 'no'\n--[[ author 'no' ]]\nname \"My 'car'\"\nversion('1.2')\nauthor 'Ann'\ndependencies {\n 'ox_lib', '/onesync', \"/server:5000\" }\ndependency 'es'\nclient_scripts { 'name', 'x.lua' }\nprovide 'old'\nexports { name = 'no' }");
$is('manifest', ["My 'car'", '1.2', 'Ann', ['es', 'ox_lib', '/onesync', '/server:5000'], ['old']], [$m['name'], $m['version'], $m['author'], array_values(array_unique([...array_intersect($m['needs'], ['es']), ...array_diff($m['needs'], ['es'])])), $m['gives']]);
$is('broken manifest', '', Manifest::read("name 'never closed\n{{{{ \0 \\")['name']);

// What goes together
$one = fn (string $folder, array $needs = [], string $category = '', array $gives = []): array => ['folder' => $folder, 'category' => $category, 'path' => $folder, 'needs' => $needs, 'gives' => $gives];
$j = Resources::judge([$one('a', ['b', 'gone', '/onesync', '/server:9000', 'chat']), $one('b', [], '[x]'), $one('c', [], '[x]'), $one('c'), $one('d', ['old']), $one('e', [], '', ['old'])],
    [['name' => 'a', 'ours' => true], ['name' => '[x]', 'ours' => false], ['name' => 'd', 'ours' => true], ['name' => 'nothing', 'ours' => true], ['name' => 'chat', 'ours' => false]], ['a'], [], 'off', 8000);
$a = $j['resources'][0];
$is('order', ['a', 'b', 'c', 'c', 'd', 'e'], array_column($j['resources'], 'folder'));
$is('problems of a', ['needs_missing', 'needs_onesync', 'needs_build'], array_column($a['wrong'], 'key'));
$is('double', ['double'], array_column($j['resources'][2]['wrong'], 'key'));
$is('provided', [], $j['resources'][4]['wrong']);
$is('missing', ['nothing'], $j['missing']);
$is('running', [true, false], [$a['running'], $j['resources'][1]['running']]);
$is('failures', ['bad-one', 'x', 'y'], array_column(Resources::failures(["Couldn't start resource bad-one.", 'SCRIPT ERROR: @x/a.lua:1: oops', 'Error loading script s.lua in resource y:', 'all fine']), 'name'));
$is('secrets covered', 'set sv_licenseKey •••• and •••• mysql://•••• sv_playersToken=••••', Secrets::hide('set sv_licenseKey abc123 and cfxk_AbC123 mysql://u:p@h/db sv_playersToken="t t"'));

// Permissions: only allow, only ours is taken back.
$cfg = new Cfg("add_ace group.admin command allow\n");
Rights::join($cfg, 'identifier.license:abc', 'group.moderator', "Alma\"; quit\n");
Rights::allow($cfg, 'group.moderator', 'kick', null);
$is('lines', ["add_principal identifier.license:abc group.moderator # Alma', quit", 'add_ace group.moderator command.clientkick allow', 'add_ace group.moderator command.cfxtl_kick allow'], $cfg->ours());
$read = Rights::read($cfg);
$is('one rule per ability', ['everything', 'kick'], array_column($read['rules'], 'can'));
$is('the name', "Alma', quit", $read['members'][0]['name']);
$is('never deny', false, str_contains($cfg->text(), 'deny'));
$is('hand rule stays', 'by_hand', $refused(fn () => Rights::disallow($cfg, 'group.admin', 'everything', null)));
$is('take away', ['remove_ace group.moderator command.clientkick allow', 'remove_ace group.moderator command.cfxtl_kick allow'], Rights::disallow($cfg, 'group.moderator', 'kick', null));
foreach (['builtin.everyone', 'identifier.license:a b', "group.a\nquit", 'group.', 'x'] as $who) {
    $is("who $who", 'who', $refused(fn () => Rights::allow($cfg, $who, 'kick', null)));
}
$is('own ace', 'ace', $refused(fn () => Rights::allow($cfg, 'group.a', 'own', 'command.x; quit')));

// People
$is('status', [['id' => 3, 'name' => 'Ann B', 'ping' => 42, 'identifiers' => ['license:ab']]], People::fromStatus(['3 license:ab Ann B 10.0.0.1:5000 42', 'noise']));
$is('anonymous', null, People::fromJson([['id' => 0, 'name' => 'Player']]));
$is('named, ip dropped', ['license:ab'], People::fromJson([['id' => 1, 'name' => 'A', 'ping' => 1, 'identifiers' => ['license:ab', 'ip:1.2.3.4', 5]]])[0]['identifiers']);

// Builds
$now = 'https://cfx-downloads.akamaized.net/prod/01a23105-a67f-78e3-9b08-b9484342f464/fx.tar.xz';
$found = Artifacts::read(['recommended' => '38435', 'recommended_download' => $now, 'optional' => '38435', 'optional_download' => 'https://cfx-downloads.akamaized.net.evil.example/prod/01a23105-a67f-78e3-9b08-b9484342f464/fx.tar.xz',
    'latest' => '38790', 'latest_download' => 'https://evil.example/fx.tar.xz', 'support_policy_eol' => ['38435' => '2030-01-01']]);
$is('only the named places', ['recommended'], array_keys($found['channels']));
$is('build', [38435, 7290, null], [$found['channels']['recommended']['build'], Artifacts::build('FXServer-master SERVER v1.0.0.7290 linux'), Artifacts::build('hello')]);

// Addresses
foreach (['127.0.0.1', '10.1.2.3', '192.168.0.1', '169.254.1.1', '100.64.0.1', '::1', 'fc00::1', '::ffff:10.0.0.1', '0.0.0.0'] as $ip) {
    $is("private $ip", false, Outside::isPublic($ip));
}
$is('public', true, Outside::isPublic('140.82.121.3'));
$is('direct zip', ['https://example.com/a/my-res-1.2.zip', 'my-res'], Download::resolve('https://example.com/a/my-res-1.2.zip'));
$tmp = sys_get_temp_dir().'/cfxtl-u-'.getmypid();
@mkdir($tmp);
foreach (['http://example.com/a.zip' => 'https', 'https://127.0.0.1/a.zip' => 'private', 'https://u:p@example.com/a.zip' => 'https'] as $url => $why) {
    $is("refused $url", $why, $refused(fn () => Download::to($url, "$tmp/d", 1000)));
}
Http::fake(['api.github.com/repos/o/r/releases/latest' => Http::response(['assets' => [['name' => 'r.ZIP', 'browser_download_url' => 'https://github.com/o/r/releases/download/1/r.zip']]]),
    'api.github.com/repos/o/none/releases/latest' => Http::response([], 404), 'api.github.com/*' => Http::response([], 403),
    'https://github.com/o/big' => Http::response(str_repeat('a', 5000)), 'https://github.com/o/hop' => Http::response('', 302, ['Location' => 'http://127.0.0.1/x'])]);
$is('release asset', 'https://github.com/o/r/releases/download/1/r.zip', Download::resolve('https://github.com/o/r')[0]);
$is('no release', ['https://github.com/o/none/archive/HEAD.zip', 'none'], Download::resolve('https://github.com/o/none.git'));
$is('busy', 'github_busy', $refused(fn () => Download::resolve('https://github.com/o/limit')));
$is('redirect into the house', 'https', $refused(fn () => Download::to('https://github.com/o/hop', "$tmp/d", 1000)));
$is('too big', 'too_big', $refused(fn () => Download::to('https://github.com/o/big', "$tmp/d", 1000)));

// Archives
$zip = function (array $files, ?string $link = null) use ($tmp): string {
    $path = "$tmp/".bin2hex(random_bytes(4)).'.zip';
    $z = new ZipArchive;
    $z->open($path, ZipArchive::CREATE);
    foreach ($files as $name => $content) {
        $z->addFromString($name, $content);
    }
    if ($link !== null) {
        $z->addFromString($link, '/etc/passwd');
        $z->setExternalAttributesName($link, ZipArchive::OPSYS_UNIX, 0120777 << 16);
    }
    $z->close();

    return $path;
};
$prepare = fn (string $from, int $most = 1_000_000, ?array $only = null) => Archive::prepare($from, "$tmp/out.zip", $most, 'fallback', $only);
$good = $prepare($zip(['pack-main/README.md' => 'x', 'pack-main/[core]/one/fxmanifest.lua' => "version '2'", 'pack-main/[core]/one/s/a.lua' => 'a', 'pack-main/[core]/one/test/fxmanifest.lua' => '', 'pack-main/two/__resource.lua' => '']));
$is('found', [['one', '[core]', '2', 3], ['two', '', '', 1]], array_map(fn (array $f): array => [$f['name'], $f['category'], $f['version'], $f['files']], $good));
$z = new ZipArchive;
$z->open("$tmp/out.zip");
$names = [];
for ($i = 0; $i < $z->numFiles; $i++) {
    $names[] = $z->getNameIndex($i);
}
sort($names);
$is('clean archive', ['r0/fxmanifest.lua', 'r0/s/a.lua', 'r0/test/fxmanifest.lua', 'r1/__resource.lua'], $names);
$z->close();
$is('top of a repository', 'my-res', $prepare($zip(['my-res-1.4.2/fxmanifest.lua' => '']))[0]['name']);
$is('no folder at all', 'fallback', $prepare($zip(['fxmanifest.lua' => '']))[0]['name']);
$is('only', ['two'], array_column($prepare($zip(['a/one/fxmanifest.lua' => '', 'a/two/fxmanifest.lua' => '']), only: ['two']), 'name'));
$is('link', 'link', $refused(fn () => $prepare($zip(['a/fxmanifest.lua' => ''], 'a/l'))));
foreach (['../x', 'a/../../x', '/etc/x', 'C:/x', 'a\\..\\..\\x', "a/\nx"] as $bad) {
    $is('climbs '.json_encode($bad), 'unsafe', $refused(fn () => $prepare($zip(['a/fxmanifest.lua' => '', $bad => 'x']))));
}
$is('bomb', 'too_big', $refused(fn () => $prepare($zip(['a/fxmanifest.lua' => '', 'a/b' => str_repeat('0', 4000)]), 1000)));
$is('nothing to use', 'no_resource', $refused(fn () => $prepare($zip(['a/readme' => 'x']))));
file_put_contents("$tmp/no.zip", 'not a zip');
$is('not a zip', 'not_zip', $refused(fn () => $prepare("$tmp/no.zip")));
Illuminate\Support\Facades\File::deleteDirectory($tmp);

// The audit: names, the console, clashes and what is left out, temporary folders.
@mkdir(sys_get_temp_dir().'/cfxtl-u-'.getmypid());
foreach (['My Car', 'سيارة', "x;say INJECTED", '[maps] old', "-x"] as $name) {
    $is("folder ".json_encode($name), [true, false], [Names::segment($name), Names::speakable($name)]);
}
foreach (['', '.', '..', 'a/b', 'a\\b', "a\nb"] as $bad) {
    $is('no segment '.json_encode($bad), false, Names::segment($bad));
}
$is('leaf of other letters', 'سيارة', ToolsforFiveM\ServerFiles::leaf('[cars]/سيارة'));
$no = new Refused('x');
$is('a no is not reported', true, $no->report());
$tmp = sys_get_temp_dir().'/cfxtl-a-'.getmypid();
@mkdir($tmp);
$left = [];
Archive::prepare($zip(['good/fxmanifest.lua' => '', 'My Car/fxmanifest.lua' => '']), "$tmp/out.zip", 1_000_000, 'f', null, $left);
$is('left out is named', ['My Car'], $left);
$is('nothing but bad names', 'bad_names', $refused(fn () => $prepare($zip(['My Car/fxmanifest.lua' => '', 'b;c/fxmanifest.lua' => '']))));
$is('file and folder', 'clash', $refused(fn () => $prepare($zip(['r/fxmanifest.lua' => '', 'r/a' => 'x', 'r/a/b' => 'y']))));
$old = storage_path('app/cfxtools-'.str_repeat('a', 20));
$new = storage_path('app/cfxtools-'.str_repeat('b', 20));
foreach ([$old, $new] as $folder) {
    Illuminate\Support\Facades\File::ensureDirectoryExists($folder);
}
touch($old, time() - 7200);
ToolsforFiveM\Installer::tidy();
clearstatcache();
$is('old work folder goes, a fresh one stays', [false, true], [is_dir($old), is_dir($new)]);
rmdir($new);
// The job asks first: with no work folder it does not run.
$schedule = new Illuminate\Console\Scheduling\Schedule();
app(Pterodactyl\Services\Extensions\ExtensionConsoleRegistry::class)->schedule($schedule);
$job = collect($schedule->events())->first(fn ($event): bool => $event->description === 'cfxtools:tidy');
$is('no work folder, no job', false, $job->filtersPass(app()));
mkdir($new);
$is('a work folder, the job runs', true, $job->filtersPass(app()));
rmdir($new);
$is('not at the full hour with all the others', false, str_starts_with($job->expression, '0 '));
Illuminate\Support\Facades\File::deleteDirectory($tmp);

// A start line goes back to where it was.
$block = fn (string ...$lines): string => implode("\n", [Cfg::BEGIN, ...$lines, Cfg::END])."\n";
$back = function (string $cfg, array $before, array $after): array {
    $one = new Cfg($cfg);
    $one->ensureAt('x', $before, $after);

    return array_column($one->starts(), 'name');
};
$is('after the one before', ['a', 'x', 'b'], $back($block('ensure a', 'ensure b'), ['a'], ['b']));
$is('the nearest of those before', ['a', 'b', 'x', 'c'], $back($block('ensure a', 'ensure b', 'ensure c'), ['a', 'b'], ['c']));
$is('first of all', ['x', 'a', 'b'], $back($block('ensure a', 'ensure b'), [], ['a', 'b']));
$is('the one before is gone', ['x', 'b'], $back($block('ensure b'), ['gone'], ['b']));
$is('nothing of it left', ['a', 'x'], $back($block('ensure a'), ['q'], ['r']));
$is('our part was emptied, hand lines after it', ['h', 'x', 'z'], $back("ensure h\nensure z\n", ['h'], ['z']));
$is('already there', ['a', 'x'], $back($block('ensure a', 'ensure x'), [], ['a']));

// A line of a kind that is no longer offered stays byte for byte, is listed, and can be taken back.
$old = "add_ace identifier.discord:123456 command.clientkick allow\n".Cfg::BEGIN."\nadd_principal identifier.discord:123456 group.moderator # Alma\n".Cfg::END."\n";
$cfg = new Cfg($old);
$is('old line untouched', $old, $cfg->text());
$is('old member listed', ['identifier.discord:123456'], array_column(Rights::read($cfg)['members'] ?? [], 'who'));
Rights::leave($cfg, 'identifier.discord:123456', 'group.moderator');
$is('old member can be taken out, the hand line stays', "add_ace identifier.discord:123456 command.clientkick allow\n", $cfg->text());

echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
