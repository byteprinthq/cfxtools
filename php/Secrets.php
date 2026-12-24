<?php

declare(strict_types=1);

namespace ToolsforFiveM;

/** Lines of the console may hold keys. They are covered before a line is shown, and before it is cut. */
final class Secrets
{
    public static function hide(string $line): string
    {
        return (string) preg_replace([
            '/\bcfxk_\w+/i',
            '/((?:sv_licenseKey|sv_playersToken|rcon_password|steam_webApiKey|mysql_connection_string|password|token|secret|apikey)["\']?\s*[=: ]\s*)("[^"]*"|\'[^\']*\'|\S+)/i',
            '/\b(mysql|mariadb|postgres(?:ql)?):\/\/\S+/i',
            '/https:\/\/(?:\w+\.)?discord(?:app)?\.com\/api\/webhooks\/\S+/i',
        ], ['••••', '$1••••', '$1://••••', '••••'], $line);
    }
}
