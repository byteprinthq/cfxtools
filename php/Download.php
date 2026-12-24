<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Support\Facades\Http;
use Throwable;

/** An archive from an address a person typed: https only, never into a private network, every redirect checked anew. */
final class Download
{
    /** @return array{0: string, 1: string} the address of the archive, and a name for a resource that lies at its top */
    public static function resolve(string $url): array
    {
        $url = trim($url);
        if (preg_match('#^https://github\.com/([\w.\-]+)/([\w.\-]+?)(?:\.git)?(?:/releases(?:/latest|/tag/([\w.\-]+))?)?/?$#D', $url, $m) !== 1) {
            $name = preg_match('#^https://github\.com/[\w.\-]+/([\w.\-]+)/(?:archive|releases/download)/#', $url, $g) === 1
                ? $g[1] : pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME);

            return [$url, Archive::named($name, 'resource')];
        }
        [, $owner, $repo] = $m;
        $tag = $m[3] ?? '';
        $api = "https://api.github.com/repos/$owner/$repo/releases/".($tag === '' ? 'latest' : "tags/$tag");
        try {
            $answer = Outside::to($api, 15)->acceptJson()->get($api);
        } catch (Throwable) {
            throw new Refused('unreachable');
        }
        throw_if(in_array($answer->status(), [403, 429], true), new Refused('github_busy'));
        foreach ((array) $answer->json('assets') as $asset) {
            if (str_ends_with(strtolower((string) ($asset['name'] ?? '')), '.zip')) {
                return [(string) $asset['browser_download_url'], Archive::named($repo, 'resource')];
            }
        }
        // No release, or a release without an archive: the sources as they are.
        $ref = $tag === '' ? 'HEAD' : "refs/tags/$tag";

        return ["https://github.com/$owner/$repo/archive/$ref.zip", Archive::named($repo, 'resource')];
    }

    /** @param int $most bytes */
    public static function to(string $url, string $path, int $most): void
    {
        $until = microtime(true) + 45;
        for ($hop = 0; $hop < 6; $hop++) {
            try {
                $answer = Outside::to($url, max(5, (int) ($until - microtime(true))))->withOptions([
                    'sink' => $path,
                    'progress' => function ($all, $done) use ($most): void {
                        throw_if($all > $most || $done > $most, new Refused('too_big', 422, ['size' => intdiv($most, 1_048_576)]));
                    },
                ])->get($url);
            } catch (Throwable $problem) {
                for ($inner = $problem; $inner; $inner = $inner->getPrevious()) {
                    throw_if($inner instanceof Refused, $inner);
                }
                throw new Refused(str_contains($problem->getMessage(), 'private network') ? 'private' : (str_contains($problem->getMessage(), 'https') ? 'https' : 'unreachable'));
            }
            if (in_array($answer->status(), [301, 302, 303, 307, 308], true)) {
                $next = (string) $answer->header('Location');
                $url = str_starts_with($next, '/') ? 'https://'.parse_url($url, PHP_URL_HOST).$next : $next;

                continue;
            }
            throw_unless($answer->successful(), new Refused('answered', 422, ['status' => $answer->status()]));
            clearstatcache();
            // A faked or very fast answer never passes the progress callback.
            throw_if(filesize($path) > $most, new Refused('too_big', 422, ['size' => intdiv($most, 1_048_576)]));

            return;
        }
        throw new Refused('unreachable');
    }
}
