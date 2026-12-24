<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Support\Facades\Http;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * The questions FXServer answers over HTTP on its own game port: /info.json, /dynamic.json, /players.json.
 * The address is the server's own allocation (or the host the panel's owner named), never one a user of a server chose.
 */
final class Web
{
    /** @return array<mixed>|null null: no answer */
    public static function ask(Server $server, string $path, ?string $token = null): ?array
    {
        $allocation = $server->allocation;
        if ($allocation === null) {
            return null;
        }
        $host = trim((string) (Extensions::settings('cfxtools')->get('reach') ?? ''))
            ?: (preg_match('/^(0\.0\.0\.0|::|127\.)/', $allocation->ip) === 1 ? $server->node->fqdn : $allocation->ip);
        $host = str_contains($host, ':') ? '['.trim($host, '[]').']' : $host;
        try {
            $answer = Http::withHeaders(array_filter(['User-Agent' => 'Byteprint-CfxTools/1.0', 'X-Players-Token' => $token]))
                ->connectTimeout(2)->timeout(3)
                ->withOptions(['allow_redirects' => false, 'proxy' => '', 'progress' => function ($all, $done): void {
                    throw_if($done > 3_000_000, \RuntimeException::class, 'too much');
                }])
                ->get("http://$host:{$allocation->port}/$path");
            $data = $answer->successful() ? $answer->json() : null;

            return is_array($data) ? $data : null;
        } catch (Throwable) {
            return null;
        }
    }
}
