<?php

declare(strict_types=1);

namespace ToolsforFiveM;

/** ace and principal in words. We only ever write "allow" and memberships, so nothing here can take a right from anybody. */
final class Rights
{
    /** What a person may do, and the permissions of the server that say so. */
    public const array ABILITIES = [
        'kick' => ['command.clientkick', 'command.cfxtl_kick'],
        'ban' => ['command.cfxtl_ban', 'command.cfxtl_reload'],
        'message' => ['command.say', 'command.cfxtl_tell'],
        'resources' => ['command.refresh', 'command.ensure', 'command.start', 'command.stop', 'command.restart'],
        'everything' => ['command'],
    ];

    /**
     * @return array{rules: list<array{who: string, can: string, object: string, ours: bool, allow: bool}>, members: list<array{who: string, name: string, group: string, ours: bool}>}
     */
    public static function read(Cfg $cfg): array
    {
        $aces = $members = [];
        foreach ($cfg->commands() as ['words' => $w, 'note' => $note, 'ours' => $ours]) {
            $command = strtolower($w[0]);
            if ($command === 'add_ace' && isset($w[2])) {
                $aces["$w[1] $w[2]"] = ['who' => $w[1], 'object' => $w[2], 'ours' => $ours, 'allow' => strtolower($w[3] ?? 'allow') !== 'deny'];
            } elseif ($command === 'remove_ace' && isset($w[2])) {
                unset($aces["$w[1] $w[2]"]);
            } elseif ($command === 'add_principal' && isset($w[2])) {
                $members["$w[1] $w[2]"] = ['who' => $w[1], 'name' => $ours ? $note : '', 'group' => $w[2], 'ours' => $ours];
            } elseif ($command === 'remove_principal' && isset($w[2])) {
                unset($members["$w[1] $w[2]"]);
            }
        }
        // Permissions that together are one ability are one line.
        $rules = [];
        foreach ($aces as $ace) {
            $can = array_find_key(self::ABILITIES, fn (array $objects): bool => in_array($ace['object'], $objects, true)) ?? '';
            $key = $ace['who'].'|'.($can ?: $ace['object']).'|'.(int) $ace['allow'].(int) $ace['ours'];
            $rules[$key] ??= ['who' => $ace['who'], 'can' => $can, 'object' => $ace['object'], 'ours' => $ace['ours'], 'allow' => $ace['allow']];
        }

        return ['rules' => array_values($rules), 'members' => array_values($members)];
    }

    private static function who(string $who): string
    {
        return preg_match(Names::WHO, $who) === 1 ? $who : throw new Refused('who');
    }

    /** @return list<string> what the console is told as well */
    public static function allow(Cfg $cfg, string $who, string $can, ?string $object): array
    {
        self::who($who);
        $objects = self::ABILITIES[$can] ?? [preg_match(Names::ACE, (string) $object) === 1 ? (string) $object : throw new Refused('ace')];
        $lines = array_map(fn (string $one): string => "add_ace $who $one allow", $objects);
        array_map($cfg->add(...), $lines);

        return $lines;
    }

    /** @return list<string> */
    public static function disallow(Cfg $cfg, string $who, string $can, ?string $object): array
    {
        self::who($who);
        $objects = self::ABILITIES[$can] ?? [(string) $object];
        $gone = [];
        $cfg->drop(function (array $w) use ($who, $objects, &$gone): bool {
            $hit = $w[0] === 'add_ace' && ($w[1] ?? '') === $who && in_array($w[2] ?? '', $objects, true);
            $hit && $gone[] = "remove_ace $who {$w[2]} allow";

            return $hit;
        });
        throw_if($gone === [], new Refused('by_hand', 409));

        return $gone;
    }

    /** @return list<string> */
    public static function join(Cfg $cfg, string $who, string $group, string $name): array
    {
        self::who($who);
        throw_unless(str_starts_with($group, 'group.') && preg_match(Names::WHO, $group) === 1 && $who !== $group, new Refused('who'));
        // The same person under a new name replaces the line.
        $cfg->drop(fn (array $w): bool => $w[0] === 'add_principal' && ($w[1] ?? '') === $who && ($w[2] ?? '') === $group);
        $name = trim(Console::words($name, 40));
        $cfg->add("add_principal $who $group".($name === '' ? '' : " # $name"));

        return ["add_principal $who $group"];
    }

    /** @return list<string> */
    public static function leave(Cfg $cfg, string $who, string $group): array
    {
        self::who($who);
        $count = $cfg->drop(fn (array $w): bool => $w[0] === 'add_principal' && ($w[1] ?? '') === $who && ($w[2] ?? '') === $group);
        throw_if($count === 0, new Refused('by_hand', 409));

        return ["remove_principal $who $group"];
    }
}
