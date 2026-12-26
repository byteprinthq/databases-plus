<?php

declare(strict_types=1);

namespace Databases\Postgres;

use Databases\Rules;
use Databases\Trouble;
use Databases\Wire\Fault;
use Databases\Wire\Postgres;
use Throwable;

/**
 * Statements a person writes. Whether one changes something is not guessed: it runs in a transaction that cannot write, and when
 * PostgreSQL refuses for that reason, the person is asked and it runs again outside of it.
 */
final class Runner
{
    private const int LETTERS = 300;

    private const int ROOM = 4 << 20;

    /** They would lead out of the transaction that cannot write. Every statement is saved by itself anyway. */
    private const array OUT = ['BEGIN', 'START', 'COMMIT', 'END', 'ROLLBACK', 'ABORT', 'SAVEPOINT', 'RELEASE', 'PREPARE', 'DISCARD', 'LISTEN', 'UNLISTEN', 'LOAD', 'COPY'];

    private const array READS = ['SELECT', 'SHOW', 'TABLE', 'VALUES', 'EXPLAIN', 'SET', 'RESET', 'FETCH', 'WITH'];

    private const array NUMBERS = [20, 21, 23, 26, 700, 701, 1700];

    /** @return list<string> */
    public static function read(string $sql): array
    {
        $all = Cutter::all($sql);
        if ($all === []) {
            throw Trouble::say('nothing_to_run');
        }
        if (count($all) > 100) {
            throw Trouble::say('too_many_statements', ['count' => 100]);
        }
        foreach ($all as $one) {
            $words = Cutter::words($one, 3);
            $verb = $words[0] ?? '';
            // Whoever may write here could otherwise give the database a password only they know.
            if (in_array($verb, ['ALTER', 'CREATE', 'DROP'], true) && in_array($words[1] ?? '', ['ROLE', 'USER', 'GROUP'], true) && ($words[2] ?? '') !== 'MAPPING') {
                throw Trouble::say('forbidden_statement', ['verb' => "$verb $words[1]"]);
            }
            if (in_array($verb, self::OUT, true)) {
                throw Trouble::say(in_array($verb, ['LISTEN', 'UNLISTEN', 'LOAD', 'COPY', 'PREPARE', 'DISCARD'], true) ? 'forbidden_statement' : 'no_transactions', ['verb' => $verb]);
            }
        }

        return $all;
    }

    /** @param list<string> $statements @return array{ask: list<array{verb: string, what: string|null, whole: bool}>}|array{results: list<array<string, mixed>>, trouble: string|null, details: string|null} */
    public static function run(Postgres $wire, array $statements, int $most, bool $sure, int $seconds): array
    {
        $room = self::ROOM;
        $end = microtime(true) + $seconds;
        $results = [];
        foreach ($statements as $sql) {
            $began = microtime(true);
            $words = Cutter::words($sql);
            $result = ['verb' => $words[0] ?? '', 'text' => mb_strimwidth(trim(mb_scrub($sql)), 0, 200, '…')];
            if ($began > $end) {
                return ['results' => $results, 'trouble' => Rules::say('too_slow'), 'details' => null];
            }
            try {
                if (! $sure) {
                    $wire->run('BEGIN READ ONLY');
                    // From here on nobody can turn it into one that writes.
                    $wire->run('SELECT 1');
                }
                $answer = self::one($wire, $sql, $most, $room);
                if (! $sure) {
                    $wire->run('ROLLBACK');
                }
            } catch (Throwable $error) {
                if (! $sure) {
                    rescue(fn () => $wire->run('ROLLBACK'), report: false);
                    if ($error instanceof Fault && in_array($error->sign, ['25006', '25001'], true)) {
                        return ['ask' => self::changing($statements, $sql)];
                    }
                }
                $trouble = Trouble::from($error);

                return ['results' => $results, 'details' => $trouble->about['details'] ?? null, 'trouble' => (count($statements) > 1 ? Rules::say('statement_number', ['number' => count($results) + 1]).' ' : '').$trouble->getMessage()];
            }
            $results[] = $result + $answer + ['ms' => (int) round((microtime(true) - $began) * 1000)];
        }

        return ['results' => $results, 'trouble' => null, 'details' => null];
    }

    /** @return array<string, mixed> */
    private static function one(Postgres $wire, string $sql, int $most, int &$room): array
    {
        $rows = [];
        $answer = $wire->run($sql, [], $most + 1, function (array $row) use (&$rows, &$room): bool {
            $cells = array_map(self::cell(...), $row);
            $room -= array_sum(array_map(fn (mixed $cell): int => strlen(is_array($cell) ? $cell[0] : (string) $cell), $cells)) + 4 * count($cells);
            $rows[] = $cells;

            return $room > 0;
        });
        if ($answer['columns'] === []) {
            $counted = in_array(explode(' ', $answer['tag'])[0], ['INSERT', 'UPDATE', 'DELETE', 'MERGE'], true);

            return ['changed' => $counted ? $answer['count'] : null];
        }

        return ['columns' => array_map(fn (array $column): array => ['name' => $column['name'], 'number' => in_array($column['type'], self::NUMBERS, true)], $answer['columns']), 'rows' => array_slice($rows, 0, $most), 'more' => count($rows) > $most || $answer['cut']];
    }

    /** @return string|array{string, int}|null */
    private static function cell(?string $value): string|array|null
    {
        if ($value === null) {
            return null;
        }
        $value = mb_scrub($value, 'UTF-8');

        return strlen($value) > self::LETTERS && mb_strlen($value) > self::LETTERS ? [mb_substr($value, 0, self::LETTERS), mb_strlen($value)] : $value;
    }

    /** What is named in the question: the one that was refused, and all that do not look like reading. @param list<string> $all @return list<array{verb: string, what: string|null, whole: bool}> */
    private static function changing(array $all, string $refused): array
    {
        $asked = [];
        foreach ($all as $sql) {
            $words = Cutter::words($sql, 8);
            $verb = $words[0] ?? '';
            if ($sql !== $refused && in_array($verb, self::READS, true)) {
                continue;
            }
            $plain = (string) preg_replace(["/'(?:[^']|'')*'/", '~--[^\n]*|/\*.*?\*/~s'], ["''", ' '], $sql);
            $what = preg_match('/^\s*(?:INSERT\s+INTO|UPDATE(?:\s+ONLY)?|DELETE\s+FROM(?:\s+ONLY)?|TRUNCATE(?:\s+TABLE)?|MERGE\s+INTO|(?:DROP|CREATE|ALTER)\s+(?:OR\s+REPLACE\s+)?(?:[A-Z]+\s+)?(?:IF\s+(?:NOT\s+)?EXISTS\s+)?)\s*((?:"(?:[^"]|"")+"|[\w$]+)(?:\s*\.\s*(?:"(?:[^"]|"")+"|[\w$]+))?)/iu', $plain, $found) === 1 ? $found[1] : null;
            $asked[] = ['verb' => $verb, 'what' => $what, 'whole' => in_array($verb, ['DROP', 'TRUNCATE'], true) || (in_array($verb, ['DELETE', 'UPDATE'], true) && preg_match('/\bWHERE\b/i', $plain) !== 1)];
        }

        return $asked;
    }
}
