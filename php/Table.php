<?php

declare(strict_types=1);

namespace Databases;

/** A table or view as the database describes it. What a person names is looked up here first, so only what is there gets into a statement. */
final class Table
{
    private const array BINARY = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'vector'];

    private const array NUMBERS = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double', 'year'];

    private const array SHAPES = ['geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection', 'geomcollection'];

    /**
     * @param  array<string, array{name: string, type: string, kind: string, null: bool, default: string|null, extra: string, made: bool, counts: bool, about: bool, comment: string, collation: string|null, charset: string|null}>  $columns
     * @param  list<string>  $key  the columns of its primary key, in order
     */
    private function __construct(public readonly string $name, public readonly bool $view, public readonly array $columns, public readonly array $key) {}

    public static function find(Link $link, string $name): self
    {
        $found = $link->all('SELECT TABLE_NAME AS name, TABLE_TYPE AS type FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$name]);
        // The comparison of the database may be more generous than ours.
        $one = array_find($found, fn (array $row): bool => $row['name'] === $name) ?? $found[0] ?? null;
        if ($one === null) {
            throw Trouble::say('table_gone', status: 404);
        }
        $name = (string) $one['name'];
        $columns = [];
        foreach ($link->all('SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, DATA_TYPE AS kind, IS_NULLABLE AS can_null, COLUMN_DEFAULT AS standard, EXTRA AS extra, COLUMN_COMMENT AS comment, COLLATION_NAME AS collation_name, CHARACTER_SET_NAME AS charset_name, GENERATION_EXPRESSION AS made FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$name]) as $row) {
            $columns[(string) $row['name']] = [
                'name' => (string) $row['name'], 'type' => (string) $row['type'], 'kind' => self::kind(strtolower((string) $row['kind'])), 'null' => $row['can_null'] === 'YES',
                'default' => $row['standard'], 'extra' => (string) $row['extra'], 'made' => ($row['made'] ?? '') !== '', 'counts' => str_contains(strtolower((string) $row['extra']), 'auto_increment'),
                // The database shows fewer digits of these than it keeps, so what is shown does not find the row again.
                'about' => in_array(strtolower((string) $row['kind']), ['float', 'double'], true),
                'comment' => (string) $row['comment'], 'collation' => $row['collation_name'], 'charset' => $row['charset_name'],
            ];
        }
        $key = array_column($link->all("SELECT COLUMN_NAME AS name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX", [$name]), 'name');

        return new self($name, str_contains((string) $one['type'], 'VIEW'), $columns, array_values(array_filter($key, is_string(...))));
    }

    /** @return 'text'|'number'|'binary'|'bits'|'shape'|'date'|'choice'|'choices'|'json' */
    private static function kind(string $type): string
    {
        return match (true) {
            in_array($type, self::BINARY, true) => 'binary',
            in_array($type, self::NUMBERS, true) => 'number',
            in_array($type, self::SHAPES, true) => 'shape',
            in_array($type, ['date', 'datetime', 'timestamp', 'time'], true) => 'date',
            $type === 'bit' => 'bits', $type === 'enum' => 'choice', $type === 'set' => 'choices', $type === 'json' => 'json',
            default => 'text',
        };
    }

    /** A column of the key, so that its value names the same row again: binary ones in hex, FLOAT and DOUBLE with all their digits. */
    public function keyed(string $name): string
    {
        $column = $this->columns[$name];
        $name = Link::name($name);

        return match (true) {
            $column['kind'] === 'binary' => "HEX($name)", $column['kind'] === 'bits' => "BIN($name + 0)", $column['about'] => "$name + 0e0", default => $name
        };
    }

    /** Such a number as the database reads it without rounding, or null when it is none. */
    public static function exact(string $value): ?string
    {
        return preg_match('/^-?\d{1,400}(?:\.\d{1,400})?(e[+-]?\d{1,3})?$/Di', $value, $found) === 1 ? $value.(isset($found[1]) ? '' : 'e0') : null;
    }

    public function sql(): string
    {
        return Link::name($this->name);
    }

    /** @return array{name: string, type: string, kind: string, null: bool, default: string|null, extra: string, made: bool, counts: bool, about: bool, comment: string, collation: string|null, charset: string|null} */
    public function column(string $name): array
    {
        return $this->columns[$name] ?? throw Trouble::say('column_gone', ['name' => mb_strimwidth($name, 0, 80, '…')]);
    }

    /**
     * Everything in the database, tables first.
     *
     * @return list<array{name: string, view: bool, type: string, engine: string|null, rows: int|null, size: int|null, collation: string|null, comment: string}>
     */
    public static function all(Link $link): array
    {
        return array_map(fn (array $row): array => [
            'name' => (string) $row['name'], 'view' => str_contains((string) $row['type'], 'VIEW'), 'type' => (string) $row['type'], 'engine' => $row['engine'],
            'rows' => $row['row_count'] === null ? null : (int) $row['row_count'], 'size' => $row['size'] === null ? null : (int) $row['size'], 'collation' => $row['collation_name'],
            // For a view the word "VIEW" stands here.
            'comment' => $row['comment'] === 'VIEW' ? '' : (string) $row['comment'],
        ], $link->all("SELECT TABLE_NAME AS name, TABLE_TYPE AS type, ENGINE AS engine, TABLE_ROWS AS row_count, DATA_LENGTH + INDEX_LENGTH AS size, TABLE_COLLATION AS collation_name, TABLE_COMMENT AS comment FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_TYPE LIKE '%VIEW%', TABLE_NAME"));
    }
}
