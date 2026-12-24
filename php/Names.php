<?php

declare(strict_types=1);

namespace ToolsforFiveM;

/** What may stand in a command or in server.cfg. Anything else is refused, never "cleaned". */
final class Names
{
    public const string RESOURCE = '/^(?![.\-])[A-Za-z0-9_.\-]{1,64}$|^\[[A-Za-z0-9_.\- ]{1,48}\]$/D';

    public const string FOLDER = '/^(?!\.)[A-Za-z0-9_.\-]{1,64}$/D';

    public const string CATEGORY = '/^\[[A-Za-z0-9_.\-]{1,48}\]$/D';

    // "discord" is not offered anywhere, but lines that already stand in a server.cfg must still be read and taken back.
    public const string WHO = '/^(identifier\.(license|license2|fivem|steam|discord|xbl|live|ip):[A-Za-z0-9.]{1,64}|group\.[a-z0-9_\-]{1,32})$/D';

    public const string ACE = '/^[A-Za-z0-9_.\-]{1,64}$/D';

    /** What can be said to the console: no space, quote, ";" or line break can get into a command through it. */
    public const string SPOKEN = '/^(?![.\-])[A-Za-z0-9_.\-]{1,64}$|^\[[A-Za-z0-9_.\-]{1,48}\]$/D';

    public static function speakable(string $name): bool
    {
        return preg_match(self::SPOKEN, $name) === 1;
    }

    /** One part of a path that is really a part: any sign a folder may carry, never one that climbs. */
    public static function segment(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..' && strlen($name) <= 255 && preg_match('/[\x00-\x1f\x7f\/\\\\]/', $name) !== 1;
    }

    public static function resource(string $name): string
    {
        return preg_match(self::RESOURCE, $name) === 1 ? $name : throw new Refused('name');
    }
}
