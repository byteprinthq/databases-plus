<?php

declare(strict_types=1);

namespace Databases;

/** Cuts a stream of SQL into statements, as the program "mysql" does: with DELIMITER, texts, names and comments. Holds one statement. */
final class Cutter
{
    private string $text = '';

    /** Where we look, and where the statement begins, both in $text. */
    private int $at = 0;

    private int $from = 0;

    /** What we are in: nothing, a quote, "-" for a comment to the end of the line, "*" for one with an end of its own. */
    private string $in = '';

    /** Whether anything but gaps and comments was seen since $from. */
    private bool $begun = false;

    /** Line of $at at the time of the last count, and up to where was counted. */
    private int $counted = 0;

    private int $begins = 1;

    /**
     * @param  int  $offset  bytes of the file before what is fed first
     * @param  int  $line  the line it begins on
     */
    public function __construct(private int $offset = 0, private int $line = 1, private string $delimiter = ';', private readonly int $most = 16 * 1024 * 1024) {}

    public function feed(string $piece): void
    {
        if ($this->from > 0) {
            $this->line();
            $this->text = substr($this->text, $this->from);
            $this->offset += $this->from;
            $this->at -= $this->from;
            $this->counted -= $this->from;
            $this->from = 0;
        }
        $this->text .= $piece;
    }

    /** Where the file goes on after what was cut so far. */
    public function offset(): int
    {
        return $this->offset + $this->from;
    }

    public function delimiter(): string
    {
        return $this->delimiter;
    }

    /** The line of the place offset() names. */
    public function line(): int
    {
        if ($this->counted < $this->from) {
            $this->line += substr_count($this->text, "\n", $this->counted, $this->from - $this->counted);
            $this->counted = $this->from;
        }

        return $this->line;
    }

    /**
     * The next statement and the line it begins on, or null when more has to be fed.
     *
     * @return array{string, int}|null
     */
    public function next(bool $last): ?array
    {
        $length = strlen($this->text);
        while ($this->at < $length) {
            if (! $this->step($length, $last)) {
                break;
            }
            if ($this->in === ';') {
                $this->in = '';

                return $this->cut($this->at - strlen($this->delimiter), $this->at);
            }
        }
        if ($last && $this->from < $length) {
            $had = $this->begun;
            $cut = $this->cut($length, $length);

            return $had ? $cut : null;
        }
        if ($length - $this->from > $this->most) {
            throw Trouble::say('statement_too_long', ['line' => $this->begins, 'size' => intdiv($this->most, 1024 * 1024)]);
        }

        return null;
    }

    /** @return array{string, int} */
    private function cut(int $end, int $next): array
    {
        $text = substr($this->text, $this->from, $end - $this->from);
        $begins = $this->begun ? $this->begins : $this->line();
        $this->from = $this->at = $next;
        $this->begun = false;

        return [$text, $begins];
    }

    private function begin(): void
    {
        if (! $this->begun) {
            $this->begun = true;
            $this->begins = $this->line() + substr_count($this->text, "\n", $this->from, $this->at - $this->from);
        }
    }

    /** Goes on by one piece. False when the next characters are needed to know what this is. */
    private function step(int $length, bool $last): bool
    {
        $text = $this->text;
        if ($this->in === '-') {
            $this->at += strcspn($text, "\n", $this->at);
            if ($this->at < $length) {
                $this->in = '';
            }

            return true;
        }
        if ($this->in === '*') {
            $end = strpos($text, '*/', $this->at);
            if ($end === false) {
                $this->at = $last ? $length : max($this->at, $length - 1);

                return $last;
            }
            $this->at = $end + 2;
            $this->in = '';

            return true;
        }
        if ($this->in !== '') {
            $this->at += strcspn($text, $this->in === '`' ? '`' : $this->in.'\\', $this->at);
            if ($this->at >= $length) {
                return true;
            }
            if ($text[$this->at] === '\\') {
                if ($this->at + 1 >= $length && ! $last) {
                    return false;
                }
                $this->at = min($length, $this->at + 2);
            } else {
                $this->at++;
                $this->in = '';
            }

            return true;
        }

        if (! $this->begun) {
            $this->at += strspn($text, " \t\r\n\v\f", $this->at);
            if ($this->at >= $length) {
                return true;
            }
            if (($text[$this->at] === 'D' || $text[$this->at] === 'd') && strncasecmp(substr($text, $this->at, 9), 'DELIMITER', min(9, $length - $this->at)) === 0) {
                $end = strpos($text, "\n", $this->at);
                if ($end === false && ! $last) {
                    return false;
                }
                $end = $end === false ? $length : $end;
                if (preg_match('/^DELIMITER[ \t]+(\S{1,16})/i', substr($text, $this->at, min(200, $end - $this->at)), $found) === 1) {
                    $this->delimiter = $found[1];
                    $this->from = $this->at = $end;

                    return true;
                }
            }
        }

        $room = $length - $this->at;
        $here = $text[$this->at];
        $size = strlen($this->delimiter);
        if ($here === $this->delimiter[0]) {
            if ($room < $size && ! $last && str_starts_with($this->delimiter, substr($text, $this->at))) {
                return false;
            }
            if ($room >= $size && substr_compare($text, $this->delimiter, $this->at, $size) === 0) {
                $this->at += $size;
                $this->in = ';';

                return true;
            }
        }
        if ($here === '-') {
            if ($room < 3 && ! $last) {
                return false;
            }
            if (preg_match('/\G--(?=[\x00-\x20]|$)/D', $text, $_, 0, $this->at) === 1) {
                $this->in = '-';

                return true;
            }
        } elseif ($here === '#') {
            $this->in = '-';

            return true;
        } elseif ($here === '/') {
            if ($room < 4 && ! $last) {
                return false;
            }
            if ($room >= 2 && $text[$this->at + 1] === '*' && ! ($room >= 3 && $text[$this->at + 2] === '!') && ! ($room >= 4 && substr_compare($text, 'M!', $this->at + 2, 2) === 0)) {
                $this->at += 2;
                $this->in = '*';

                return true;
            }
        } elseif ($here === "'" || $here === '"' || $here === '`') {
            $this->begin();
            $this->in = $here;
            $this->at++;

            return true;
        }
        $this->begin();
        // At least this one, then on to the next that could mean something.
        $this->at++;
        $this->at += strcspn($text, "'\"`#-/".$this->delimiter[0], $this->at);

        return true;
    }
}
