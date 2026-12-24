<?php

declare(strict_types=1);

namespace ToolsforFiveM;

/** fxmanifest.lua (and the old __resource.lua), read without running it: only words written out count. */
final class Manifest
{
    /** @return array{name: string, version: string, author: string, about: string, needs: list<string>, gives: list<string>, games: list<string>} */
    public static function read(string $lua): array
    {
        $said = [];
        $key = null;
        $depth = 0;
        preg_match_all('/--\[(=*)\[.*?\]\1\]|--[^\n]*|\[(=*)\[(.*?)\]\2\]|"((?:[^"\\\\\n]++|\\\\.)*+)"|\'((?:[^\'\\\\\n]++|\\\\.)*+)\'|([A-Za-z_]\w*)|([{}()])|(\S)/s', substr($lua, 0, 200_000), $words, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($words as $word) {
            $text = $word[3] ?? $word[4] ?? $word[5] ?? null;
            if ($text !== null) {
                if ($key !== null) {
                    $said[$key][] = mb_substr(Console::words(stripslashes($text), 200), 0, 200);
                }
            } elseif (($word[6] ?? null) !== null) {
                if ($depth === 0) {
                    $key = $word[6];
                }
            } elseif (($word[7] ?? null) !== null) {
                $depth = max(0, $depth + (str_contains('{(', $word[7]) ? 1 : -1));
            }
        }
        $all = fn (string ...$keys): array => array_values(array_unique(array_merge([], ...array_map(fn (string $k): array => $said[$k] ?? [], $keys))));
        $one = fn (string $k): string => $said[$k][0] ?? '';

        return [
            'name' => $one('name'), 'version' => $one('version'), 'author' => $one('author'), 'about' => $one('description'),
            'needs' => array_slice($all('dependency', 'dependencies'), 0, 40), 'gives' => array_slice($all('provide', 'provides'), 0, 20), 'games' => $all('game', 'games'),
        ];
    }
}
