<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Pterodactyl\Services\Daemon\FilesClient;

/** The files of one server, through the node. Paths are always seen from the root of the server. */
final class ServerFiles
{
    /** Everything of ours lies in here, so that a person can find it and remove it. */
    public const string OURS = '.cfxtools';

    /** More than this in one folder is not listed: the panel's memory is for everybody. */
    public const int MOST_ENTRIES = 50_000;

    public const int MOST_ANSWER = 24 * 1024 * 1024;

    private readonly FilesClient $files;

    /** @var array{0: string, 1: array<string, array{name: string, size: int, changed: string, folder: bool}>}|null the last folder listed, only that one */
    private ?array $last = null;

    /** @var array<string, true> folders that were seen */
    private array $known = ['' => true];

    public function __construct(private readonly Server $server)
    {
        $this->files = Daemon::server($server)->files();
    }

    /** @var array<string, true> links that were seen */
    private array $links = [];

    /** The last part of a path. Not basename(): that may eat letters that are not Latin. */
    public static function leaf(string $path): string
    {
        $path = trim($path, '/');
        $at = strrpos($path, '/');

        return $at === false ? $path : substr($path, $at + 1);
    }

    public function linked(string $path): bool
    {
        $this->in(self::above($path));

        return isset($this->links[trim($path, '/')]);
    }

    /** @return array<string, array{name: string, size: int, changed: string, folder: bool}> empty when the folder is not there */
    public function in(string $folder): array
    {
        $folder = trim($folder, '/');
        if (! $this->there($folder)) {
            return [];
        }
        if (($this->last[0] ?? null) === $folder) {
            return $this->last[1];
        }
        $this->last = null;
        $all = [];
        foreach ($this->listing($folder) as $file) {
            if (! is_array($file) || ! is_string($file['name'] ?? null)) {
                continue;
            }
            $name = $file['name'];
            // A link could lead anywhere, so it is not ours to move or read.
            if (($file['symlink'] ?? false) === true) {
                $this->links[ltrim("$folder/$name", '/')] = true;

                continue;
            }
            $all[$name] = ['name' => $name, 'size' => (int) ($file['size'] ?? 0), 'changed' => (string) ($file['modified'] ?? ''), 'folder' => ($file['file'] ?? true) === false];
            if ($all[$name]['folder']) {
                $this->known[ltrim("$folder/$name", '/')] = true;
            }
        }
        $this->last = [$folder, $all];

        return $all;
    }

    /**
     * The node's list as it comes. getDirectory() of the panel checks every entry with the validator,
     * which needs more memory than a worker has when a folder holds some thousands of files.
     *
     * @return array<mixed>
     */
    private function listing(string $folder): array
    {
        try {
            $body = DaemonConnection::forNode($this->server->node)->request('GET', "/api/servers/{$this->server->uuid}/files/list-directory", ['query' => ['directory' => '/'.$folder]])->body();
        } catch (DaemonConnectionException $problem) {
            throw_unless($this->missing($problem, $folder), $problem);

            return [];
        }
        $big = new Refused('too_many', 422, ['folder' => '/'.$folder]);
        throw_if(strlen($body) > self::MOST_ANSWER, $big);
        $list = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        throw_unless(is_array($list), \RuntimeException::class, 'The node did not send a list.');
        throw_if(count($list) > self::MOST_ENTRIES, $big);

        return $list;
    }

    /** The node writes an error into its log for every folder that is not there. So from the root on, one after the other. */
    private function there(string $folder): bool
    {
        if (! isset($this->known[$folder])) {
            $this->in(str_contains($folder, '/') ? dirname($folder) : '');
        }

        return isset($this->known[$folder]);
    }

    public function has(string $path): bool
    {
        return isset($this->in(self::above($path))[self::leaf($path)]);
    }

    public function text(string $path, int $most = 1_000_000): ?string
    {
        $path = trim($path, '/');
        // The node breaks off when it is asked to read a folder, which looks as if it were away.
        if ($this->in(self::above($path))[self::leaf($path)]['folder'] ?? true) {
            return null;
        }
        try {
            return $this->files->getContent('/'.$path, $most);
        } catch (DaemonConnectionException $problem) {
            throw_unless($this->missing($problem, $path), $problem);

            return null;
        }
    }

    /** For a folder too full to list: its manifest asked for by name. */
    public function direct(string $path, int $most): ?string
    {
        try {
            return $this->files->getContent('/'.trim($path, '/'), $most);
        } catch (DaemonConnectionException $problem) {
            // Wings 1.13 says 500 for a file that is not there, and this folder cannot be listed to make sure.
            throw_unless(in_array($problem->getStatusCode(), [400, 404, 500], true), $problem);

            return null;
        }
    }

    public static function above(string $path): string
    {
        $path = trim($path, '/');

        return str_contains($path, '/') ? dirname($path) : '';
    }

    /** Wings answers 404 for what is not there, but 500 when already a folder above it is missing. */
    private function missing(DaemonConnectionException $problem, string $path): bool
    {
        if (in_array($problem->getStatusCode(), [400, 404], true)) {
            return true;
        }

        return $path !== '' && $problem->getStatusCode() === 500 && ! isset($this->in(self::above($path))[self::leaf($path)]);
    }

    public function write(string $path, string $content): void
    {
        $this->folder(self::above($path));
        $this->files->putContent('/'.$path, $content);
        $this->last = null;
    }

    /** With every folder above it. */
    public function folder(string $path): void
    {
        $above = '';
        foreach (array_filter(explode('/', trim($path, '/')), strlen(...)) as $part) {
            if (! $this->there($above.$part)) {
                $this->files->createDirectory($part, '/'.$above);
                $this->last = null;
                $this->known[$above.$part] = true;
            }
            $above .= "$part/";
        }
    }

    public function move(string $from, string $to): void
    {
        $this->folder(self::above($to));
        $this->files->renameFiles('/', [['from' => trim($from, '/'), 'to' => trim($to, '/')]]);
        $this->known = ['' => true];
        $this->last = null;
    }

    public function unpack(string $folder, string $file): void
    {
        $this->files->decompressFile('/'.trim($folder, '/'), $file);
        $this->known = ['' => true];
        $this->last = null;
    }

    /** The node fetches the address itself. */
    public function pull(string $url, string $folder, string $name): void
    {
        $this->folder($folder);
        $this->files->pull($url, '/'.trim($folder, '/'), ['filename' => $name, 'foreground' => true, 'timeout' => 75]);
        $this->last = null;
    }

    public function remove(string ...$paths): void
    {
        $this->files->deleteFiles('/', array_map(fn (string $path): string => trim($path, '/'), array_values($paths)));
        $this->known = ['' => true];
        $this->last = null;
    }
}
