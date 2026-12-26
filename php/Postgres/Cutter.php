<?php

declare(strict_types=1);

namespace Databases\Postgres;

/**
 * Cuts SQL of PostgreSQL into statements, line by line, so that a file of any size needs little room. Only where a statement ends is
 * decided here, never what it does: the server takes one at a time and refuses anything else.
 */
final class Cutter
{
    private string $text = '';

    /** "" outside; "'" in a text; "e" in a text with backslashes; '"' in a name; "$…$" in a text of that kind; "*" in a comment. */
    private string $in = '';

    private int $comment = 0;

    private int $round = 0;

    /** Functions may hold a body of SQL between BEGIN ATOMIC and END, with semicolons of their own. */
    private int $body = 0;

    /** @var list<string> the first words of the statement */
    private array $words = [];

    /** @return list<string> the statements that end in this piece. Give whole lines. */
    public function add(string $piece): array
    {
        $done = [];
        $at = $from = 0;
        $end = strlen($piece);
        while ($at < $end) {
            if ($this->in !== '') {
                $at = $this->inside($piece, $at);

                continue;
            }
            $at += strcspn($piece, "'\"\$-/();\\abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8A\x8B\x8C\x8D\x8E\x8F\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9A\x9B\x9C\x9D\x9E\x9F\xA0\xA1\xA2\xA3\xA4\xA5\xA6\xA7\xA8\xA9\xAA\xAB\xAC\xAD\xAE\xAF\xB0\xB1\xB2\xB3\xB4\xB5\xB6\xB7\xB8\xB9\xBA\xBB\xBC\xBD\xBE\xBF\xC0\xC1\xC2\xC3\xC4\xC5\xC6\xC7\xC8\xC9\xCA\xCB\xCC\xCD\xCE\xCF\xD0\xD1\xD2\xD3\xD4\xD5\xD6\xD7\xD8\xD9\xDA\xDB\xDC\xDD\xDE\xDF\xE0\xE1\xE2\xE3\xE4\xE5\xE6\xE7\xE8\xE9\xEA\xEB\xEC\xED\xEE\xEF\xF0\xF1\xF2\xF3\xF4\xF5\xF6\xF7\xF8\xF9\xFA\xFB\xFC\xFD\xFE\xFF", $at);
            if ($at >= $end) {
                break;
            }
            $sign = $piece[$at];
            if ($sign === ';' && $this->round <= 0 && $this->body === 0) {
                $this->text .= substr($piece, $from, $at - $from);
                if (trim($this->text) !== '' && $this->words !== []) {
                    $done[] = trim($this->text);
                }
                $this->text = '';
                $this->words = [];
                $this->round = 0;
                $from = ++$at;
            } elseif ($sign === "'") {
                $this->in = "'";
                $at++;
            } elseif ($sign === '"') {
                $this->in = '"';
                $at++;
            } elseif ($sign === '(' || $sign === ')') {
                $this->round += $sign === '(' ? 1 : -1;
                $at++;
            } elseif ($sign === '-' && ($piece[$at + 1] ?? '') === '-') {
                $at += strcspn($piece, "\n", $at);
            } elseif ($sign === '/' && ($piece[$at + 1] ?? '') === '*') {
                $this->in = '*';
                $this->comment = 1;
                $at += 2;
            } elseif ($sign === '$' && preg_match('/\G\$(?:[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)?\$/', $piece, $found, 0, $at) === 1) {
                $this->in = $found[0];
                $at += strlen($found[0]);
            } elseif (preg_match('/\G[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*/', $piece, $found, 0, $at) === 1) {
                $at += strlen($found[0]);
                if (($found[0] === 'E' || $found[0] === 'e') && ($piece[$at] ?? '') === "'") {
                    $this->in = 'e';
                    $at++;

                    continue;
                }
                $this->word(strtoupper($found[0]));
            } else {
                $at++;
            }
        }
        $this->text .= substr($piece, $from);

        return $done;
    }

    private function word(string $word): void
    {
        if (count($this->words) < 6) {
            $this->words[] = $word;
        }
        if (($this->words[0] ?? '') === 'CREATE' && array_intersect(array_slice($this->words, 1, 3), ['FUNCTION', 'PROCEDURE']) !== []) {
            if ($word === 'BEGIN' || ($word === 'CASE' && $this->body > 0)) {
                $this->body++;
            } elseif ($word === 'END' && $this->body > 0) {
                $this->body--;
            }
        }
    }

    /** Goes to the end of what was opened, or of the piece. */
    private function inside(string $piece, int $at): int
    {
        $end = strlen($piece);
        switch ($this->in) {
            case "'": case '"':
                $stop = strpos($piece, $this->in, $at);
                // A doubled sign closes and opens at once: that comes to the same.
                if ($stop === false) {
                    return $end;
                }
                $this->in = '';

                return $stop + 1;
            case 'e':
                $at += strcspn($piece, "'\\", $at);
                if ($at >= $end) {
                    return $end;
                }
                if ($piece[$at] === '\\') {
                    return min($end, $at + 2);
                }
                if (($piece[$at + 1] ?? '') === "'") {
                    return $at + 2;
                }
                $this->in = '';

                return $at + 1;
            case '*':
                if (preg_match('~/\*|\*/~', $piece, $found, PREG_OFFSET_CAPTURE, $at) !== 1) {
                    return $end;
                }
                $this->comment += $found[0][0] === '/*' ? 1 : -1;
                if ($this->comment === 0) {
                    $this->in = '';
                }

                return $found[0][1] + 2;
            default:
                $stop = strpos($piece, $this->in, $at);
                if ($stop === false) {
                    return $end;
                }
                $stop += strlen($this->in);
                $this->in = '';

                return $stop;
        }
    }

    /** What is left at the end, without a semicolon. */
    public function rest(): ?string
    {
        $text = trim($this->text);
        $words = $this->words;
        $this->text = '';
        $this->words = [];

        return $text === '' || $words === [] ? null : $text;
    }

    /** Whether nothing has begun: only here a line can be something else than SQL. */
    public function between(): bool
    {
        return $this->in === '' && $this->words === [];
    }

    public function size(): int
    {
        return strlen($this->text);
    }

    /** @return list<string> */
    public static function all(string $sql): array
    {
        $cutter = new self;
        $all = $cutter->add($sql);
        $rest = $cutter->rest();

        return $rest === null ? $all : [...$all, $rest];
    }

    /** The first words, in capitals, without comments. @return list<string> */
    public static function words(string $sql, int $most = 6): array
    {
        $sql = (string) preg_replace('~^(?:\s+|--[^\n]*(?:\n|$)|/\*.*?\*/|\()+~s', '', $sql);

        return array_slice(array_map(strtoupper(...), preg_split('/[^A-Za-z_]+/', substr($sql, 0, 400), $most + 1, PREG_SPLIT_NO_EMPTY) ?: []), 0, $most);
    }
}
