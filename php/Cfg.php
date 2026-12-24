<?php

declare(strict_types=1);

namespace ToolsforFiveM;

/**
 * server.cfg. What a person wrote by hand stays byte for byte; we only write between our two marks. The one exception is
 * asked for by name ("manage the start list"): the hand-written ensure lines are then commented out with a mark of their own,
 * and giving the list back removes exactly that mark again.
 */
final class Cfg
{
    public const string BEGIN = '## cfxtools begin (Tools for FiveM writes the lines down to "cfxtools end")';

    public const string END = '## cfxtools end';

    public const string WAS = '#cfxtools-was# ';

    /** @var list<string> lines before our part, our lines, lines after it; each line keeps its own end */
    private array $before;

    /** @var list<string> without line ends */
    private array $ours = [];

    /** @var list<string> */
    private array $after = [];

    private readonly string $eol;

    public function __construct(string $text)
    {
        $this->eol = str_contains($text, "\r\n") ? "\r\n" : "\n";
        preg_match_all('/[^\n]*\n|[^\n]+$/D', $text, $found);
        $lines = $found[0];
        $begin = $end = null;
        foreach ($lines as $n => $line) {
            if (str_starts_with($line, '## cfxtools begin') && $begin === null) {
                $begin = $n;
            } elseif ($begin !== null && rtrim($line) === self::END) {
                $end = $n;
                break;
            }
        }
        if ($begin === null || $end === null) {
            // A lone mark is somebody's edit: everything is theirs then.
            $this->before = $lines;

            return;
        }
        $this->before = array_slice($lines, 0, $begin);
        $this->ours = array_map(fn (string $line): string => rtrim($line, "\r\n"), array_slice($lines, $begin + 1, $end - $begin - 1));
        $this->after = array_slice($lines, $end + 1);
    }

    public function text(): string
    {
        $top = implode('', $this->before);
        $block = '';
        if ($this->ours !== []) {
            $top .= $top !== '' && ! str_ends_with($top, "\n") ? $this->eol : '';
            $block = implode($this->eol, [self::BEGIN, ...$this->ours, self::END]).$this->eol;
        }

        return $top.$block.implode('', $this->after);
    }

    /**
     * The commands of one line, as the console reads them: ";" parts them, "#" and "//" start a remark.
     *
     * @return array{0: list<list<string>>, 1: string} the commands and the remark
     */
    public static function split(string $line): array
    {
        $commands = [[]];
        $word = null;
        $quoted = false;
        $note = '';
        $line = rtrim($line, "\r\n");
        for ($i = 0, $length = strlen($line); $i <= $length; $i++) {
            $c = $line[$i] ?? "\0";
            if ($quoted && $c !== '"' && $c !== "\0") {
                $word .= $c;

                continue;
            }
            if ($c === '"') {
                $quoted = ! $quoted;
                $word ??= '';

                continue;
            }
            $remark = $word === null && ($c === '#' || ($c === '/' && ($line[$i + 1] ?? '') === '/'));
            if ($c === ' ' || $c === "\t" || $c === ';' || $c === "\0" || $remark) {
                if ($word !== null) {
                    $commands[array_key_last($commands)][] = $word;
                    $word = null;
                }
                if ($remark) {
                    $note = trim(substr($line, $i + ($c === '#' ? 1 : 2)));
                    break;
                }
                if ($c === ';') {
                    $commands[] = [];
                }

                continue;
            }
            $word .= $c;
        }

        return [array_values(array_filter($commands)), $note];
    }

    /** Every command of the file in the order it runs. @return list<array{words: list<string>, note: string, ours: bool}> */
    public function commands(): array
    {
        $all = [];
        foreach ([[$this->before, false], [$this->ours, true], [$this->after, false]] as [$lines, $ours]) {
            foreach ($lines as $line) {
                [$commands, $note] = self::split($line);
                foreach ($commands as $words) {
                    $all[] = ['words' => $words, 'note' => $note, 'ours' => $ours];
                }
            }
        }

        return $all;
    }

    /** A variable of the game, however it was set; the last one counts. */
    public function value(string $name): ?string
    {
        $found = null;
        foreach ($this->commands() as ['words' => $words]) {
            if (in_array(strtolower($words[0]), ['set', 'sets', 'setr', 'seta'], true)) {
                array_shift($words);
            }
            if (isset($words[1]) && strcasecmp($words[0], $name) === 0) {
                $found = $words[1];
            }
        }

        return $found;
    }

    /** @return list<array{name: string, ours: bool}> what is started with the server, in order */
    public function starts(): array
    {
        $all = [];
        foreach ($this->commands() as ['words' => $words, 'ours' => $ours]) {
            if (in_array(strtolower($words[0]), ['ensure', 'start'], true) && isset($words[1])) {
                $all[] = ['name' => $words[1], 'ours' => $ours];
            } elseif (strtolower($words[0]) === 'stop' && isset($words[1])) {
                $all = array_values(array_filter($all, fn (array $one): bool => $one['name'] !== $words[1]));
            }
        }

        return $all;
    }

    /** @return list<string> the files this one reads as well */
    public function includes(): array
    {
        $all = [];
        foreach ($this->commands() as ['words' => $words]) {
            if (strtolower($words[0]) === 'exec' && isset($words[1])) {
                $all[] = $words[1];
            }
        }

        return $all;
    }

    /** @return list<string> */
    public function ours(): array
    {
        return $this->ours;
    }

    public function add(string $line): void
    {
        if (! in_array($line, $this->ours, true)) {
            $this->ours[] = $line;
        }
    }

    /** @param callable(list<string>): bool $which gets the words of each of our lines */
    public function drop(callable $which): int
    {
        $count = count($this->ours);
        $this->ours = array_values(array_filter($this->ours, function (string $line) use ($which): bool {
            $words = self::split($line)[0][0] ?? null;

            return $words === null || ! $which($words);
        }));

        return $count - count($this->ours);
    }

    public function ensure(string $name): void
    {
        if (! in_array($name, array_column($this->starts(), 'name'), true)) {
            $this->add("ensure $name");
        }
    }

    /**
     * Puts a start line back where it was: after the nearest of those that stood before it and are still there,
     * else before the nearest of those that stood after it, else at the end.
     *
     * @param  list<string>  $before  names started before it, first first
     * @param  list<string>  $after  names started after it
     */
    public function ensureAt(string $name, array $before, array $after): void
    {
        if (in_array($name, array_column($this->starts(), 'name'), true)) {
            return;
        }
        $at = function (string $other): ?int {
            foreach ($this->ours as $n => $line) {
                $words = self::split($line)[0][0] ?? [];
                if (in_array(strtolower($words[0] ?? ''), ['ensure', 'start'], true) && ($words[1] ?? '') === $other) {
                    return $n;
                }
            }

            return null;
        };
        foreach (array_reverse($before) as $other) {
            if (($n = $at($other)) !== null) {
                array_splice($this->ours, $n + 1, 0, ["ensure $name"]);

                return;
            }
        }
        foreach ($after as $other) {
            if (($n = $at($other)) !== null) {
                array_splice($this->ours, $n, 0, ["ensure $name"]);

                return;
            }
        }
        // Our part was emptied and so is gone: it is opened again in front of what came after.
        if ($this->ours === []) {
            foreach ($after as $other) {
                foreach ($this->before as $n => $line) {
                    $words = self::split($line)[0][0] ?? [];
                    if (in_array(strtolower($words[0] ?? ''), ['ensure', 'start'], true) && ($words[1] ?? '') === $other) {
                        $this->after = [...array_slice($this->before, $n), ...$this->after];
                        $this->before = array_slice($this->before, 0, $n);
                        $this->ours = ["ensure $name"];

                        return;
                    }
                }
            }
        }
        $this->add("ensure $name");
    }

    public function forget(string $name): int
    {
        return $this->drop(fn (array $words): bool => in_array($words[0], ['ensure', 'start'], true) && ($words[1] ?? '') === $name);
    }

    /** @param list<string> $names our start lines, in the new order; the other lines stay where they are */
    public function order(array $names): void
    {
        $places = array_keys(array_filter($this->ours, fn (string $line): bool => preg_match('/^(ensure|start) \S/', $line) === 1));
        $now = array_map(fn (int $n): string => self::split($this->ours[$n])[0][0][1], $places);
        $sorted = [$now, $names];
        sort($sorted[0]);
        sort($sorted[1]);
        throw_unless($sorted[0] === $sorted[1], new Refused('changed', 409));
        foreach (array_values($places) as $n => $place) {
            $this->ours[$place] = "ensure $names[$n]";
        }
    }

    public function taken(): bool
    {
        return array_any([...$this->before, ...$this->after], fn (string $line): bool => str_starts_with($line, self::WAS));
    }

    /** The hand-written start lines move into our part, at the place of the last of them. */
    public function take(): int
    {
        $moved = [];
        $last = null;
        foreach ($this->before as $n => $line) {
            [$commands] = self::split($line);
            if (count($commands) === 1 && in_array(strtolower($commands[0][0]), ['ensure', 'start'], true) && preg_match(Names::RESOURCE, $commands[0][1] ?? '') === 1) {
                $moved[] = "ensure {$commands[0][1]}";
                $this->before[$n] = self::WAS.$line;
                $last = $n;
            }
        }
        if ($last === null) {
            return 0;
        }
        $this->after = [...array_slice($this->before, $last + 1), ...$this->after];
        $this->before = array_slice($this->before, 0, $last + 1);
        $this->ours = array_values(array_unique([...$moved, ...$this->ours]));

        return count($moved);
    }

    public function give(): void
    {
        foreach (['before', 'after'] as $side) {
            foreach ($this->{$side} as $n => $line) {
                if (str_starts_with($line, self::WAS)) {
                    $this->{$side}[$n] = substr($line, strlen(self::WAS));
                    $this->forget(self::split($this->{$side}[$n])[0][0][1] ?? '');
                }
            }
        }
    }
}
