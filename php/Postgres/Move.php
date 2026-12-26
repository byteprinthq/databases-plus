<?php

declare(strict_types=1);

namespace Databases\Postgres;

use Closure;
use Databases\Base;
use Databases\Mover;
use Databases\Trouble;
use Databases\Wire\Postgres;
use Throwable;

final class Move implements Mover
{
    /** Longer than one line of a large row, and still nothing that fills the memory. */
    private const int LONGEST = 32 << 20;

    /** Seconds one statement may take, such as an index over a large table. */
    private const int STATEMENT = 600;

    /** They belong to the host or to the people of the other one, and a database is never made or left from inside a file. */
    private const array SKIP = ['BEGIN', 'START', 'COMMIT', 'END', 'ROLLBACK', 'ABORT', 'SAVEPOINT', 'RELEASE', 'GRANT', 'REVOKE', 'VACUUM', 'ANALYZE', 'CLUSTER', 'LISTEN', 'NOTIFY', 'LOAD', 'CHECKPOINT', 'REASSIGN'];

    /** The tables of another host. */
    public function __construct(private readonly ?Base $base, private readonly ?Postgres $from = null) {}

    private function open(): Postgres
    {
        $wire = $this->from ?? Look::open($this->base ?? throw Trouble::say('unknown'), self::STATEMENT);
        $wire->seconds(self::STATEMENT + 15);

        return $wire;
    }

    public function write(Closure $put, Closure $beat, array $want = []): array
    {
        $wire = $this->open();
        $wire->run('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $left = (new Dump($wire))->write($put, $beat, $want['only'] ?? null, $want['what'] ?? 'both');
        $wire->run('COMMIT');

        return $left;
    }

    /** @param Closure(string, string): void $put @param list<string>|null $only */
    public function csv(Closure $put, Closure $beat, ?array $only, bool $excel): void
    {
        $wire = $this->open();
        $wire->run('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
        (new Dump($wire))->csv($put, $beat, $only, $excel);
        $wire->run('COMMIT');
    }

    /** All or nothing: whatever goes wrong, the database is as it was before. */
    public function read(Closure $take, Closure $beat, bool $fresh = false): array
    {
        $wire = $this->open();
        $wire->run('BEGIN');
        try {
            if ($fresh) {
                $this->wipe($wire, $beat);
            }
            $done = $this->pour($wire, $take, $beat);
            if ($done['ran'] === 0) {
                throw Trouble::say('nothing_in_it');
            }
            // A rule that is only looked at now still can say no.
            $wire->run('COMMIT');
        } catch (Throwable $error) {
            rescue(fn () => $wire->run('ROLLBACK'), report: false);
            throw $error;
        }

        return $done;
    }

    public function clear(Closure $beat): void
    {
        $wire = $this->open();
        $wire->run('BEGIN');
        $this->wipe($wire, $beat);
        $wire->run('COMMIT');
    }

    /** Everything its user made. Rights of the readers on what comes later stay. */
    private function wipe(Postgres $wire, Closure $beat): void
    {
        $schemas = array_column($wire->run("SELECT nspname FROM pg_namespace WHERE nspname NOT LIKE 'pg\\_%' AND nspname NOT IN ('information_schema', 'public') AND pg_has_role(nspowner, 'USAGE')")['rows'], 0);
        foreach ($schemas as $schema) {
            $wire->run('DROP SCHEMA '.Postgres::name((string) $schema).' CASCADE');
            $beat();
        }
        $free = "AND NOT EXISTS (SELECT 1 FROM pg_depend x WHERE x.objid = o.oid AND x.deptype IN ('e','i'))";
        $lists = [
            "SELECT format('DROP %s IF EXISTS %I.%I CASCADE', CASE o.relkind WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' WHEN 'S' THEN 'SEQUENCE' WHEN 'f' THEN 'FOREIGN TABLE' ELSE 'TABLE' END, n.nspname, o.relname) FROM pg_class o JOIN pg_namespace n ON n.oid = o.relnamespace WHERE n.nspname = 'public' AND o.relkind IN ('r','p','v','m','S','f') $free ORDER BY o.relkind = 'S'",
            "SELECT 'DROP ' || CASE o.prokind WHEN 'a' THEN 'AGGREGATE' ELSE 'ROUTINE' END || ' IF EXISTS ' || o.oid::regprocedure || ' CASCADE' FROM pg_proc o JOIN pg_namespace n ON n.oid = o.pronamespace WHERE n.nspname = 'public' $free",
            "SELECT format('DROP TYPE IF EXISTS %I.%I CASCADE', n.nspname, o.typname) FROM pg_type o JOIN pg_namespace n ON n.oid = o.typnamespace LEFT JOIN pg_class c ON c.oid = o.typrelid WHERE n.nspname = 'public' AND (o.typtype IN ('e','d','r') OR c.relkind = 'c') $free",
        ];
        foreach ($lists as $list) {
            foreach ($wire->run($list)['rows'] as [$drop]) {
                $wire->run((string) $drop);
                $beat();
            }
        }
    }

    /** @return array{ran: int, skipped: int} */
    private function pour(Postgres $wire, Closure $take, Closure $beat): array
    {
        $cutter = new Cutter;
        $left = '';
        $ended = false;
        $line = 1;
        $ran = $skipped = 0;
        // Whole lines, some at once where nothing special can stand between them.
        $more = function () use (&$left, &$ended, $take): bool {
            $piece = $ended ? '' : $take(256 * 1024);
            $ended = $ended || $piece === '';
            $left .= $piece;
            if (strlen($left) > self::LONGEST) {
                throw Trouble::say('statement_too_long', ['line' => 1, 'size' => 32]);
            }

            return ! $ended;
        };
        $next = function () use (&$left, &$line, $more): ?string {
            while (($end = strpos($left, "\n")) === false) {
                if (! $more()) {
                    $last = $left;
                    $left = '';

                    return $last === '' ? null : $last;
                }
            }
            $one = substr($left, 0, $end + 1);
            $left = substr($left, $end + 1);
            $line++;

            return $one;
        };
        $more();
        if (str_starts_with($left, 'PGDMP')) {
            throw Trouble::say('pg_custom_format');
        }
        if (str_starts_with($left, "\u{FEFF}")) {
            $left = substr($left, 3);
        }
        try {
            while (($one = $next()) !== null) {
                if ($cutter->between() && str_starts_with($one, '\\')) {
                    // Words for the program psql, such as \connect or \restrict.
                    $skipped++;

                    continue;
                }
                foreach ($cutter->add($one) as $sql) {
                    $beat();
                    $words = Cutter::words($sql, 40);
                    if ($words[0] === 'COPY' && in_array('STDIN', $words, true)) {
                        $this->rows($wire, $sql, $next, $beat, $line);
                        $ran++;
                    } else {
                        $this->statement($wire, $sql, $words) ? $ran++ : $skipped++;
                    }
                }
                if ($cutter->size() > self::LONGEST) {
                    throw Trouble::say('statement_too_long', ['line' => $line, 'size' => 32]);
                }
            }
            if (($sql = $cutter->rest()) !== null) {
                $this->statement($wire, $sql, Cutter::words($sql, 40)) ? $ran++ : $skipped++;
            }
        } catch (Throwable $error) {
            $why = Trouble::from($error);
            throw isset($why->about['halts']) ? $why : new Trouble(\Databases\Rules::say('at_line', ['line' => $line, 'size' => 32]).' '.$why->getMessage(), $why->status, $why->about);
        }

        return ['ran' => $ran, 'skipped' => $skipped];
    }

    /** @param list<string> $words */
    private function statement(Postgres $wire, string $sql, array $words): bool
    {
        $two = "$words[0] ".($words[1] ?? '');
        if (in_array($words[0], self::SKIP, true) || in_array($two, ['ALTER DEFAULT', 'ALTER DATABASE', 'ALTER ROLE', 'ALTER USER', 'ALTER SYSTEM', 'CREATE DATABASE', 'CREATE ROLE', 'CREATE USER', 'CREATE TABLESPACE', 'DROP DATABASE', 'DROP ROLE', 'DROP USER', 'SET ROLE', 'SET SESSION', 'SECURITY LABEL', 'CREATE PUBLICATION', 'CREATE SUBSCRIPTION', 'CREATE EVENT', 'COPY FROM'], true)
            || ($words[0] === 'ALTER' && preg_match('/\sOWNER\s+TO\s+("[^"]*"|\S+)\s*$/i', $sql) === 1) || in_array($two, ['COMMENT ON'], true) && in_array($words[2] ?? '', ['EXTENSION', 'DATABASE', 'ROLE', 'SCHEMA'], true)
            || preg_match('/^\s*CREATE\s+SCHEMA\s+"?public"?\s*$/i', $sql) === 1) {
            return false;
        }
        // A newer or older pg_dump sets what this host does not know, and names extensions that are not here or are there already.
        if ($words[0] === 'SET' || in_array($two, ['CREATE EXTENSION', 'SELECT PG_CATALOG'], true) && ! str_contains(strtolower($sql), 'setval')) {
            if (preg_match('/^\s*SET\s+(statement_timeout|lock_timeout|idle_in_transaction_session_timeout|transaction_timeout|idle_session_timeout)\b/i', $sql) === 1) {
                return false;
            }
            $wire->run('SAVEPOINT here');
            try {
                $wire->run($sql);
                $wire->run('RELEASE here');

                return true;
            } catch (\Databases\Wire\Fault $fault) {
                if ($fault->kind !== 'said') {
                    throw $fault;
                }
                $wire->run('ROLLBACK TO here');

                return false;
            }
        }
        $wire->run($sql);

        return true;
    }

    private function rows(Postgres $wire, string $sql, Closure $next, Closure $beat, int &$line): void
    {
        $count = 0;
        $over = false;
        $wire->in($sql, function () use ($next, $beat, &$count, &$over): ?string {
            $piece = '';
            while (! $over && strlen($piece) < 65536) {
                $one = $next();
                if ($one === null || rtrim($one, "\r\n") === '\\.') {
                    $over = true;
                    break;
                }
                $piece .= $one;
            }
            if (++$count % 8 === 0) {
                $beat();
            }

            return $piece === '' ? null : $piece;
        });
    }
}
