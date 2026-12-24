<?php

declare(strict_types=1);

namespace Databases;

/**
 * Cuts a statement into its words the way MySQL and MariaDB do, so that what we think it does is what it does.
 * It counts on the modes Link sets: a double quote begins a text, a backslash protects the next character.
 */
final class Words
{
    public const int WORD = 0;

    public const int NAME = 1;

    public const int TEXT = 2;

    public const int VARIABLE = 3;

    public const int NUMBER = 4;

    public const int SIGN = 5;

    private const int GAP = 6;

    /**
     * Opens the comments that count as statement on some versions: what this database would read stays, the rest goes. Afterwards
     * there is only one way to read the text.
     */
    public static function plain(string $sql, int $version, bool $maria): string
    {
        if (! str_contains($sql, '/*!') && ! str_contains($sql, '/*M!')) {
            return $sql;
        }
        $plain = '';
        $open = 0;
        $length = strlen($sql);
        for ($at = 0; $at < $length;) {
            if ($open > 0 && substr_compare($sql, '*/', $at, 2) === 0) {
                $open--;
                $at += 2;
                $plain .= ' ';

                continue;
            }
            if (preg_match('~\G/\*(M?)!(\d{5,6})?~', $sql, $found, 0, $at) !== 1) {
                [, $end] = self::next($sql, $at, $length);
                // Inside an opened comment a sign may touch its end, as in "2*/".
                $plain .= substr($sql, $at, $end - $at);
                $at = $end;

                continue;
            }
            $least = (int) ($found[2] ?? 0);
            $counts = $found[1] === 'M' ? $maria && $version >= $least : $version >= $least && ! ($maria && $least >= 50700 && $least <= 99999);
            $at += strlen($found[0]);
            $plain .= ' ';
            if ($counts) {
                $open++;
            } else {
                $at = self::skip($sql, $at, $length);
            }
        }

        return $plain;
    }

    /** The end of a comment that does not count, with the ones inside it. */
    private static function skip(string $sql, int $at, int $length): int
    {
        for ($deep = 1; $deep > 0;) {
            if (preg_match('~/\*|\*/~', $sql, $found, PREG_OFFSET_CAPTURE, $at) !== 1) {
                return $length;
            }
            $deep += $found[0][0] === '/*' ? 1 : -1;
            $at = $found[0][1] + 2;
        }

        return $at;
    }

    /**
     * @return list<array{int, string, int}> kind, text (words in capitals, names without their quotes), and where it begins
     */
    public static function of(string $sql, int $most = PHP_INT_MAX): array
    {
        $words = [];
        $length = strlen($sql);
        for ($at = 0; $at < $length;) {
            [$kind, $end] = self::next($sql, $at, $length);
            if ($kind !== self::GAP) {
                $text = substr($sql, $at, $end - $at);
                $words[] = [$kind, match ($kind) {
                    self::WORD => strtoupper($text),
                    self::NAME => str_replace('``', '`', substr($text, 1, -1)),
                    default => $text,
                }, $at];
                if (count($words) >= $most) {
                    break;
                }
            }
            $at = $end;
        }

        return $words;
    }

    /** @return array{int, int} kind and end of what begins here */
    private static function next(string $sql, int $at, int $length): array
    {
        $first = $sql[$at];
        if (ctype_space($first)) {
            return [self::GAP, $at + strspn($sql, " \t\n\r\v\f", $at)];
        }
        if ($first === "'" || $first === '"') {
            return [self::TEXT, self::quoted($sql, $at, $length)];
        }
        if ($first === '`') {
            return [self::NAME, self::quoted($sql, $at, $length)];
        }
        if ($first === '#' || ($first === '-' && preg_match('/\G--(?=[\x00-\x20]|$)/D', $sql, $_, 0, $at) === 1)) {
            return [self::GAP, $at + strcspn($sql, "\n", $at)];
        }
        if ($first === '/' && substr_compare($sql, '/*', $at, 2) === 0) {
            $end = strpos($sql, '*/', $at + 2);

            return [self::GAP, $end === false ? $length : $end + 2];
        }
        if ($first === '@') {
            preg_match('/\G@{1,2}(?:[\w$.\x80-\xff]+)?/', $sql, $found, 0, $at);
            $end = $at + strlen($found[0]);
            if (strlen($found[0]) <= 2 && $end < $length && str_contains('`\'"', $sql[$end])) {
                $end = self::quoted($sql, $end, $length);
            }

            return [self::VARIABLE, $end];
        }
        if (preg_match('/\G(?:0[xb][0-9a-f]+\b|\d+(?:\.\d*)?(?:e[+-]?\d+)?(?![\w$\x80-\xff])|\.\d+(?:e[+-]?\d+)?)/i', $sql, $found, 0, $at) === 1) {
            return [self::NUMBER, $at + strlen($found[0])];
        }
        if (preg_match('/\G[\w$\x80-\xff]+/', $sql, $found, 0, $at) === 1) {
            return [self::WORD, $at + strlen($found[0])];
        }

        return [self::SIGN, $at + 1];
    }

    private static function quoted(string $sql, int $at, int $length): int
    {
        $quote = $sql[$at];
        $stop = $quote === '`' ? '`' : $quote.'\\';
        for ($at++; $at < $length;) {
            $at += strcspn($sql, $stop, $at);
            if ($at >= $length) {
                break;
            }
            if ($sql[$at] === '\\') {
                $at += 2;
            } elseif ($at + 1 < $length && $sql[$at + 1] === $quote) {
                $at += 2;
            } else {
                return $at + 1;
            }
        }

        return $length;
    }
}
