<?php

declare(strict_types=1);

namespace Databases\Postgres;

use Databases\Trouble;
use Databases\Wire\Postgres;

/** A table or view as PostgreSQL describes it, in the same form as Databases\Table. Outside of the schema "public" its name begins with the schema. */
final readonly class Table
{
    private const string NAMED = "CASE WHEN n.nspname = 'public' THEN c.relname ELSE n.nspname || '.' || c.relname END";

    private const string OURS = "n.nspname NOT LIKE 'pg\\_%' AND n.nspname <> 'information_schema'";

    /**
     * @param  array<string, array{name: string, type: string, kind: string, null: bool, default: string|null, extra: string, made: bool, counts: bool, about: bool, comment: string, collation: string|null, charset: string|null, always: bool}>  $columns
     * @param  list<string>  $key
     */
    private function __construct(public int $oid, public string $name, public string $sql, public bool $view, public array $columns, public array $key) {}

    /** @return list<array{name: string, view: bool, type: string, engine: string|null, rows: int|null, size: int|null, collation: string|null, comment: string}> */
    public static function all(Postgres $wire): array
    {
        return array_map(fn (array $row): array => [
            'name' => (string) $row['name'], 'view' => in_array($row['kind'], ['v', 'm'], true), 'type' => ['r' => 'BASE TABLE', 'p' => 'PARTITIONED', 'v' => 'VIEW', 'm' => 'MATERIALIZED VIEW', 'f' => 'FOREIGN'][$row['kind']] ?? '', 'engine' => null,
            'rows' => in_array($row['kind'], ['v', 'f'], true) || (int) $row['rows'] < 0 ? null : (int) $row['rows'], 'size' => in_array($row['kind'], ['v', 'f'], true) ? null : (int) $row['size'], 'collation' => null, 'comment' => (string) $row['comment'],
        ], $wire->all('SELECT '.self::NAMED." AS name, c.relkind AS kind, CASE WHEN c.relkind = 'p' THEN (SELECT COALESCE(sum(GREATEST(p.reltuples, 0)), 0) FROM pg_partition_tree(c.oid) t JOIN pg_class p ON p.oid = t.relid WHERE t.isleaf)
            ELSE COALESCE(s.n_live_tup, c.reltuples) END::bigint AS rows, CASE WHEN c.relkind = 'p' THEN (SELECT COALESCE(sum(pg_total_relation_size(t.relid)), 0) FROM pg_partition_tree(c.oid) t) ELSE pg_total_relation_size(c.oid) END::bigint AS size,
            COALESCE(obj_description(c.oid, 'pg_class'), '') AS comment FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace LEFT JOIN pg_stat_user_tables s ON s.relid = c.oid WHERE c.relkind IN ('r','p','v','m','f') AND ".self::OURS.' ORDER BY n.nspname <> \'public\', 1'));
    }

    public static function find(Postgres $wire, string $name): self
    {
        $one = $wire->all('SELECT c.oid, n.nspname AS schema, c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE '.self::NAMED." = $1 AND c.relkind IN ('r','p','v','m','f') AND ".self::OURS." ORDER BY n.nspname <> 'public' LIMIT 1", [$name])[0] ?? throw Trouble::say('table_gone', status: 404);
        $columns = [];
        foreach ($wire->all("SELECT a.attname AS name, format_type(a.atttypid, a.atttypmod) AS type, t.typname AS base, t.typtype AS typtype, NOT a.attnotnull AS can_null, pg_get_expr(d.adbin, d.adrelid) AS standard, a.attidentity AS identity, a.attgenerated AS made,
            col_description(a.attrelid, a.attnum) AS comment, CASE WHEN a.attcollation <> t.typcollation THEN (SELECT collname FROM pg_collation WHERE oid = a.attcollation) END AS collation,
            CASE WHEN t.typtype = 'e' THEN (SELECT json_agg(enumlabel ORDER BY enumsortorder) FROM pg_enum WHERE enumtypid = t.oid) END AS labels
            FROM pg_attribute a JOIN pg_type t ON t.oid = a.atttypid LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum WHERE a.attrelid = $1::oid AND a.attnum > 0 AND NOT a.attisdropped ORDER BY a.attnum", [$one['oid']]) as $row) {
            $kind = self::kind((string) $row['base'], (string) $row['typtype']);
            $labels = $kind === 'choice' ? ($row['labels'] !== null ? json_decode($row['labels'], true) : ['true', 'false']) : [];
            $columns[(string) $row['name']] = [
                'name' => (string) $row['name'], 'kind' => $kind, 'null' => $row['can_null'] === 't', 'default' => $row['made'] === '' ? $row['standard'] : null,
                // The page reads the choices out of the type, the way MySQL writes them.
                'type' => $labels === [] ? (string) $row['type'] : 'enum('.implode(',', array_map(fn (string $one): string => "'".str_replace("'", "''", $one)."'", $labels)).')',
                'extra' => $row['identity'] !== '' ? 'identity' : '', 'made' => $row['made'] !== '', 'counts' => $row['identity'] !== '' || str_starts_with((string) $row['standard'], 'nextval('), 'about' => false,
                'comment' => (string) $row['comment'], 'collation' => $row['collation'], 'charset' => null, 'always' => $row['identity'] === 'a',
            ];
        }
        $view = in_array($one['kind'], ['v', 'm'], true);
        // The primary key, or else one that is as good: unique, without gaps, over the whole table.
        $key = $view ? [] : array_column($wire->all("SELECT a.attname AS name FROM (SELECT i.indexrelid, i.indkey, i.indrelid FROM pg_index i WHERE i.indrelid = $1::oid AND i.indisunique AND i.indisvalid AND i.indpred IS NULL AND i.indexprs IS NULL
            AND NOT EXISTS (SELECT 1 FROM pg_attribute b WHERE b.attrelid = i.indrelid AND b.attnum = ANY(i.indkey) AND NOT b.attnotnull) ORDER BY i.indisprimary DESC, i.indnkeyatts, i.indexrelid LIMIT 1) k, unnest(k.indkey) WITH ORDINALITY u(num, at) JOIN pg_attribute a ON a.attnum = u.num WHERE a.attrelid = k.indrelid ORDER BY u.at", [$one['oid']]), 'name');

        return new self((int) $one['oid'], $name, Postgres::name((string) $one['schema']).'.'.Postgres::name((string) $one['name']), $view, $columns, array_values($key));
    }

    /** @return 'text'|'number'|'binary'|'date'|'choice'|'json' */
    private static function kind(string $type, string $of): string
    {
        return match (true) {
            $of === 'e', $type === 'bool' => 'choice',
            in_array($type, ['int2', 'int4', 'int8', 'numeric', 'float4', 'float8', 'oid'], true) => 'number',
            $type === 'bytea' => 'binary',
            in_array($type, ['date', 'time', 'timetz', 'timestamp', 'timestamptz'], true) => 'date',
            in_array($type, ['json', 'jsonb'], true) => 'json',
            default => 'text',
        };
    }

    /** @return array<string, mixed> */
    public function column(string $name): array
    {
        return $this->columns[$name] ?? throw Trouble::say('column_gone', ['name' => $name]);
    }

    /** @return array<string, mixed> for the page */
    public function structure(Postgres $wire): array
    {
        $indexes = array_map(fn (array $row): array => ['name' => $row['name'], 'unique' => $row['only'] === 't', 'type' => strtoupper((string) $row['method']), 'columns' => json_decode((string) $row['columns'], true)],
            $wire->all('SELECT c.relname AS name, i.indisunique AS only, m.amname AS method, (SELECT json_agg(pg_get_indexdef(i.indexrelid, k, true) ORDER BY k) FROM generate_series(1, i.indnkeyatts) k) AS columns FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_am m ON m.oid = c.relam WHERE i.indrelid = $1::oid ORDER BY i.indisprimary DESC, c.relname', [$this->oid]));
        $links = array_map(fn (array $row): array => ['name' => $row['name'], 'columns' => json_decode((string) $row['columns'], true), 'table' => $row['other'], 'others' => json_decode((string) $row['others'], true)],
            $wire->all('SELECT o.conname AS name, '.self::NAMED.' AS other, (SELECT json_agg(a.attname ORDER BY u.at) FROM unnest(o.conkey) WITH ORDINALITY u(num, at) JOIN pg_attribute a ON a.attrelid = o.conrelid AND a.attnum = u.num) AS columns,
                (SELECT json_agg(a.attname ORDER BY u.at) FROM unnest(o.confkey) WITH ORDINALITY u(num, at) JOIN pg_attribute a ON a.attrelid = o.confrelid AND a.attnum = u.num) AS others FROM pg_constraint o JOIN pg_class c ON c.oid = o.confrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE o.contype = \'f\' AND o.conrelid = $1::oid ORDER BY o.conname', [$this->oid]));
        $dump = new Dump($wire);

        return ['name' => $this->name, 'view' => $this->view, 'columns' => array_values($this->columns), 'key' => $this->key, 'indexes' => $indexes, 'links' => $links, 'made' => trim($dump->shown($this->oid))];
    }
}
