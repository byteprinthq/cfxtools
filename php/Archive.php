<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Takes an archive from anywhere and builds a clean one that holds only resources: no links, no paths that climb out,
 * nothing bigger than allowed. Resource n lies in the folder "rn" of the new archive.
 */
final class Archive
{
    private const int FILES = 6000;

    /**
     * @param  list<string>|null  $only  names of resources to take; null: all
     * @return list<array<string, mixed>>
     */
    public static function prepare(string $from, string $to, int $most, string $fallback, ?array $only = null, array &$left = []): array
    {
        $zip = new ZipArchive;
        throw_unless($zip->open($from, ZipArchive::RDONLY) === true, new Refused('not_zip'));
        $work = $to.'.d';
        try {
            throw_if($zip->numFiles > self::FILES, new Refused('many_files', 422, ['count' => self::FILES]));
            $files = $folders = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = str_replace('\\', '/', (string) $stat['name']);
                $zip->getExternalAttributesIndex($i, $system, $attributes);
                throw_if($system === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === 0120000, new Refused('link'));
                throw_unless(self::safe($name), new Refused('unsafe'));
                if (str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/')) {
                    $folders[rtrim($name, '/')] = true;
                    continue;
                }
                $total += $stat['size'];
                $files[$name] = [$i, (int) $stat['size']];
            }
            throw_if($total > $most * 3, new Refused('too_big', 422, ['size' => intdiv($most * 3, 1_048_576)]));

            foreach (array_keys($files) as $name) {
                for ($at = strrpos($name, '/'); $at !== false; $at = strrpos(substr($name, 0, $at), '/')) {
                    $folders[substr($name, 0, $at)] = true;
                }
            }
            // One name cannot be a file and a folder at once.
            $clash = array_key_first(array_intersect_key($files, $folders));
            throw_if($clash !== null, new Refused('clash', 422, ['name' => mb_substr((string) $clash, 0, 200)]));

            $roots = [];
            foreach (array_keys($files) as $name) {
                if (in_array(basename($name), ['fxmanifest.lua', '__resource.lua'], true)) {
                    $roots[] = str_contains($name, '/') ? dirname($name).'/' : '';
                }
            }
            $roots = array_values(array_unique($roots));
            sort($roots);
            // A resource inside a resource belongs to it.
            $roots = array_values(array_filter($roots, fn (string $root): bool => ! array_any($roots, fn (string $other): bool => $other !== $root && str_starts_with($root, $other))));
            throw_if($roots === [], new Refused('no_resource'));
            $tops = array_unique(array_map(fn (string $name): string => explode('/', $name)[0], array_keys($files)));
            $wrapper = count($tops) === 1 && array_all(array_keys($files), fn (string $name): bool => str_contains($name, '/')) ? $tops[array_key_first($tops)].'/' : null;

            $found = [];
            $new = new ZipArchive;
            throw_unless($new->open($to, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, new Refused('not_zip'));
            foreach ($roots as $root) {
                $segments = array_values(array_filter(explode('/', rtrim($root, '/')), strlen(...)));
                $name = $root === '' || $root === $wrapper ? self::named($root === '' ? $fallback : rtrim($root, '/'), $fallback) : (string) end($segments);
                if ($only !== null && ! in_array($name, $only, true)) {
                    continue;
                }
                if (preg_match(Names::FOLDER, $name) !== 1) {
                    $left[] = mb_substr($name, 0, 80);

                    continue;
                }
                $key = 'r'.count($found);
                $bytes = $count = 0;
                $manifest = '';
                foreach ($files as $path => [$i, $size]) {
                    if (! str_starts_with($path, $root)) {
                        continue;
                    }
                    $relative = substr($path, strlen($root));
                    $local = "$work/$key/$relative";
                    File::ensureDirectoryExists(dirname($local));
                    $in = $zip->getStreamIndex($i);
                    $out = fopen($local, 'wb');
                    // One more than it says it holds: an archive that lies about its size is refused.
                    $written = $in && $out ? stream_copy_to_stream($in, $out, $size + 1) : false;
                    $in && fclose($in);
                    $out && fclose($out);
                    throw_unless($written === $size, new Refused('not_zip'));
                    $new->addFile($local, "$key/$relative");
                    $bytes += $size;
                    $count++;
                    if ($relative === 'fxmanifest.lua' || ($manifest === '' && $relative === '__resource.lua')) {
                        $manifest = $local;
                    }
                }
                $read = Manifest::read((string) file_get_contents($manifest, false, null, 0, 200_000));
                $categories = array_values(array_filter($segments, fn (string $part): bool => preg_match(Names::CATEGORY, $part) === 1));
                $found[] = ['key' => $key, 'name' => $name, 'category' => implode('/', array_slice($categories, 0, 3)), 'title' => $read['name'], 'version' => $read['version'],
                    'author' => $read['author'], 'needs' => $read['needs'], 'files' => $count, 'bytes' => $bytes];
                throw_if(count($found) > 60, new Refused('many_files', 422, ['count' => 60]));
            }
            throw_if($found === [] && $left !== [], new Refused('bad_names', 422, ['names' => mb_substr(implode(', ', $left), 0, 200)]));
            throw_if($found === [], new Refused('no_resource'));
            throw_unless($new->close(), new Refused('not_zip'));
            $new = null;

            return $found;
        } finally {
            $zip->close();
            isset($new) && $new->close();
            File::deleteDirectory($work);
        }
    }

    public static function safe(string $name): bool
    {
        return $name !== '' && strlen($name) <= 400 && $name[0] !== '/' && preg_match('/[\x00-\x1f\x7f:]/', $name) !== 1
            && array_all(explode('/', $name), fn (string $part): bool => $part !== '..' && $part !== '.' && strlen($part) <= 200);
    }

    /** "ox_lib-main" or "es_extended-1.2.0" are the folder names of downloads, not of resources. */
    public static function named(string $folder, string $fallback): string
    {
        $name = (string) preg_replace('/-(main|master|HEAD|v?\d[\w.]*|[0-9a-f]{7,40})$/i', '', ServerFiles::leaf($folder));

        return preg_match(Names::FOLDER, $name) === 1 ? $name : $fallback;
    }
}
