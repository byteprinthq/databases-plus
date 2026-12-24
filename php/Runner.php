<?php

declare(strict_types=1);

namespace Databases;

use Throwable;

/** Runs what a person wrote, one statement after the other, each one checked before the first is run. */
final class Runner
{
    public const int MOST = 20;

    private const int LETTERS = 2000;

    /** Bytes of one answer to the browser. */
    private const int ANSWER = 4 * 1024 * 1024;

    /** @return list<Statement> */
    public static function read(string $sql, int $version, bool $maria): array
    {
        $cutter = new Cutter(most: 1024 * 1024);
        $cutter->feed($sql);
        $statements = [];
        while (($next = $cutter->next(true)) !== null) {
            $plain = Words::plain($next[0], $version, $maria);
            if (Words::of($plain, 1) !== []) {
                $statements[] = Statement::of($plain);
            }
            if (count($statements) > self::MOST) {
                throw Trouble::say('too_many_statements', ['count' => self::MOST]);
            }
        }

        return $statements === [] ? throw Trouble::say('nothing_to_run') : $statements;
    }

    /**
     * @param  list<Statement>  $statements
     * @return array{results: list<array<string, mixed>>, trouble: string|null, details?: string|null}
     */
    public static function run(Link $link, array $statements, int $most): array
    {
        $results = [];
        $room = self::ANSWER;
        $end = microtime(true) + $link->seconds;
        foreach ($statements as $statement) {
            $began = microtime(true);
            $result = ['verb' => $statement->verb, 'text' => mb_strimwidth(trim(mb_scrub($statement->text)), 0, 200, '…')];
            if ($began > $end) {
                return ['results' => $results, 'trouble' => Rules::say('too_slow')];
            }
            try {
                $result += $statement->kind === 'read' ? self::ask($link, $statement, $most, $room) : ['changed' => self::change($link, $statement)];
            } catch (Throwable $error) {
                $error = Trouble::from($error);

                return ['results' => $results, 'details' => $error->about['details'] ?? null, 'trouble' => (count($statements) > 1 ? Rules::say('statement_number', ['number' => count($results) + 1]).' ' : '').$error->getMessage()];
            }
            // Some functions, such as SLEEP and BENCHMARK, give an answer when they are cut off, but not a true one.
            if ($statement->kind === 'read' && microtime(true) - $began >= $link->seconds) {
                return ['results' => $results, 'trouble' => Rules::say('too_slow')];
            }
            $results[] = $result + ['ms' => (int) round((microtime(true) - $began) * 1000)];
            if ($result['ended'] ?? false) {
                break;
            }
        }

        return ['results' => array_map(fn (array $result): array => array_diff_key($result, ['ended' => 1]), $results), 'trouble' => null];
    }

    /** Changes nothing: the database itself refuses to write in this transaction, whatever we thought the statement was. @return array<string, mixed> */
    private static function ask(Link $link, Statement $statement, int $most, int &$room): array
    {
        // Without a LIMIT of its own a SELECT ends here, so the database does not look for rows nobody sees.
        $link->run('SET SESSION sql_select_limit='.($most + 1));
        $link->run('START TRANSACTION READ ONLY');
        if ($statement->verb === 'SET') {
            $link->run($statement->text);
            $link->run('ROLLBACK');

            return ['changed' => null];
        }
        $answer = $link->stream($statement->text);
        $columns = [];
        for ($at = 0; $at < $answer->columnCount(); $at++) {
            $about = $answer->getColumnMeta($at) ?: [];
            $columns[] = ['name' => mb_scrub((string) ($about['name'] ?? '')), 'number' => in_array($about['native_type'] ?? '', ['TINY', 'SHORT', 'LONG', 'LONGLONG', 'INT24', 'NEWDECIMAL', 'FLOAT', 'DOUBLE'], true)];
        }
        $rows = [];
        $more = false;
        while ($columns !== [] && ($row = $answer->fetch()) !== false) {
            if (count($rows) >= $most || $room <= 0) {
                $more = true;
                break;
            }
            $cells = array_map(self::cell(...), $row);
            $room -= array_sum(array_map(fn (mixed $cell): int => is_array($cell) ? strlen((string) ($cell['x'] ?? $cell[0])) : strlen((string) $cell), $cells)) + 4 * count($cells);
            $rows[] = $cells;
        }
        if ($more) {
            // Ends the rest of the answer instead of reading it. Nothing more can run on this connection.
            $link->kill();
            rescue(fn () => $answer->closeCursor(), report: false);

            return ['columns' => $columns, 'rows' => $rows, 'more' => true, 'ended' => true];
        }
        $answer->closeCursor();
        $link->run('ROLLBACK');
        $link->run('SET SESSION sql_select_limit=DEFAULT');

        return ['columns' => $columns, 'rows' => $rows, 'more' => false];
    }

    private static function change(Link $link, Statement $statement): ?int
    {
        if (in_array($statement->verb, ['CALL', 'OPTIMIZE', 'REPAIR', 'ANALYZE', 'EXPLAIN'], true) || in_array(Words::of($statement->text, 1)[0][1] ?? '', ['ANALYZE', 'EXPLAIN'], true)) {
            $answer = $link->stream($statement->text);
            $count = $answer->rowCount();
            do {
                while ($answer->columnCount() > 0 && $answer->fetch() !== false) {
                }
            } while ($answer->nextRowset());

            return $statement->verb === 'CALL' ? $count : null;
        }
        $changed = $link->run(Statement::ownerless($statement->text));

        return $statement->kind === 'shape' || in_array($statement->verb, ['TRUNCATE', 'SET'], true) ? null : $changed;
    }

    /** @return string|array{string, int}|array{x: string, n: int}|null */
    private static function cell(?string $value): string|array|null
    {
        if ($value === null) {
            return null;
        }
        if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            return ['x' => strtoupper(bin2hex(substr($value, 0, 32))), 'n' => strlen($value)];
        }

        return strlen($value) > self::LETTERS && mb_strlen($value) > self::LETTERS ? [mb_substr($value, 0, self::LETTERS), mb_strlen($value)] : $value;
    }
}
