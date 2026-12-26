<?php

declare(strict_types=1);

namespace Databases\Postgres;

use Databases\Trouble;
use Databases\Wire\Postgres;
use stdClass;
use Throwable;

/** Rows of one table of PostgreSQL. What goes to the browser and comes back has the same form as in Databases\Rows. */
final class Rows
{
    private const int SHOWN = 300;

    private const int EDITED = 1024 * 1024;

    private const int COUNTED = 100_000;

    /** Of the whole row, whatever its columns are. */
    private const string MARK = "encode(sha256(convert_to((t.*)::text, 'UTF8')), 'hex')";

    /** @var list<string|null> values of the statement that is being put together */
    private array $values = [];

    public function __construct(private readonly Postgres $wire, private readonly Table $table) {}

    private function hold(?string $value): string
    {
        $this->values[] = $value;

        return '$'.count($this->values);
    }

    /** @return array<string, mixed> */
    private function ask(string $sql, int $most = 0): array
    {
        $values = $this->values;
        $this->values = [];

        return $this->wire->run($sql, $values, $most);
    }

    /**
     * @param  array{page: int, per: int, sort: string|null, down: bool, column: string|null, how: string, value: string|null}  $want
     * @return array<string, mixed>
     */
    public function page(array $want): array
    {
        $take = [];
        foreach ($this->table->columns as $column) {
            $name = 't.'.Postgres::name($column['name']);
            array_push($take, ...($column['kind'] === 'binary' ? ["upper(encode(substring($name FROM 1 FOR 32), 'hex'))", "octet_length($name)"] : ["left($name::text, ".self::SHOWN.')', "char_length($name::text)"]));
        }
        foreach ($this->table->key as $name) {
            $take[] = $this->keyed($name);
        }
        $order = $want['sort'] === null ? [] : ['t.'.Postgres::name($this->table->column($want['sort'])['name']).($want['down'] ? ' DESC NULLS LAST' : ' NULLS FIRST')];
        foreach ($this->table->key as $name) {
            if ($name !== $want['sort']) {
                $order[] = 't.'.Postgres::name($name);
            }
        }
        $from = "{$this->table->sql} t";
        $where = $this->filter($want['column'], $want['how'], $want['value']);
        $held = $this->values;
        $before = ($want['page'] - 1) * $want['per'];
        $answer = $this->ask('SELECT '.($take === [] ? "''" : implode(', ', $take))." FROM $from$where".($order === [] ? '' : ' ORDER BY '.implode(', ', $order)).' LIMIT '.($want['per'] + 1)." OFFSET $before");
        $count = count($this->table->columns);
        $kinds = array_column(array_values($this->table->columns), 'kind');
        $rows = array_map(fn (array $row): array => [
            'cells' => array_map(fn (int $at): string|array|null => $row[$at * 2] === null ? null : ($kinds[$at] === 'binary' ? ['x' => $row[$at * 2], 'n' => (int) $row[$at * 2 + 1]] : ((int) $row[$at * 2 + 1] > self::SHOWN ? [$row[$at * 2], (int) $row[$at * 2 + 1]] : $row[$at * 2])), $count === 0 ? [] : range(0, $count - 1)),
            'key' => $this->table->key === [] ? null : array_slice($row, $count * 2),
        ], $answer['rows']);
        $more = count($rows) > $want['per'];
        $rows = array_slice($rows, 0, $want['per']);
        $total = $before + count($rows);
        if ($more || ($rows === [] && $before > 0)) {
            $this->values = $held;
            $total = (int) $this->ask("SELECT count(*) FROM (SELECT 1 FROM $from$where LIMIT ".(self::COUNTED + 1).') counted')['rows'][0][0];
        }

        return ['columns' => array_values($this->table->columns), 'key' => $this->table->key, 'view' => $this->table->view, 'rows' => $rows, 'more' => $more, 'total' => min($total, max(self::COUNTED, $before + count($rows))), 'beyond' => $total > self::COUNTED];
    }

    private function filter(?string $only, string $how, ?string $value): string
    {
        if ($how === 'null' || $how === 'filled') {
            return $only === null ? '' : ' WHERE t.'.Postgres::name($this->table->column($only)['name']).($how === 'null' ? ' IS NULL' : ' IS NOT NULL');
        }
        if ($value === null || $value === '') {
            return '';
        }
        $columns = $only === null ? array_filter($this->table->columns, fn (array $column): bool => $column['kind'] !== 'binary') : [$this->table->column($only)];
        $parts = [];
        foreach ($columns as $column) {
            $name = 't.'.Postgres::name($column['name']);
            $text = $column['kind'] === 'binary' ? "encode($name, 'hex')" : "$name::text";
            $parts[] = match (true) {
                $how === 'has', $how === 'starts' => "$text ILIKE ".$this->hold(($how === 'has' ? '%' : '').addcslashes($value, '\\%_').'%'),
                // As a text, so that a value which does not fit the type finds nothing instead of failing.
                $how === 'is' => $text.' = '.$this->hold($column['kind'] === 'binary' ? strtolower($value) : $value),
                $only === null => "$text ".($how === 'more' ? '>' : '<').' '.$this->hold($value),
                default => "$name ".($how === 'more' ? '>' : '<').' '.$this->hold($value),
            };
        }

        return $parts === [] ? ' WHERE false' : ' WHERE ('.implode(' OR ', $parts).')';
    }

    /** A column of the key as a text that finds the row again. */
    private function keyed(string $name): string
    {
        return $this->table->columns[$name]['kind'] === 'binary' ? 'upper(encode(t.'.Postgres::name($name).", 'hex'))" : 't.'.Postgres::name($name).'::text';
    }

    /** @param array<mixed> $key */
    private function one(array $key): string
    {
        if ($this->table->key === []) {
            throw Trouble::say('no_key');
        }
        if (! array_is_list($key) || count($key) !== count($this->table->key) || ! array_all($key, fn (mixed $part): bool => is_string($part))) {
            throw Trouble::say('wrong_key');
        }

        return ' WHERE '.implode(' AND ', array_map(fn (string $name, string $part): string => 't.'.Postgres::name($name).' = '.$this->hold($this->literal($this->table->columns[$name], $this->table->columns[$name]['kind'] === 'binary' ? ['x' => $part] : $part)), $this->table->key, $key));
    }

    /** @param array<mixed> $key @return array{columns: list<array<string, mixed>>, values: object, mark: string} */
    public function read(array $key): array
    {
        $take = [];
        foreach ($this->table->columns as $column) {
            $name = 't.'.Postgres::name($column['name']);
            [$whole, $size, $most, $short] = $column['kind'] === 'binary' ? ["upper(encode($name, 'hex'))", "octet_length($name)", self::EDITED >> 4, "upper(encode(substring($name FROM 1 FOR 32), 'hex'))"] : ["$name::text", "octet_length($name::text)", self::EDITED, "left($name::text, 1000)"];
            array_push($take, "CASE WHEN $size > $most THEN $short ELSE $whole END", $size);
        }
        $found = $this->ask('SELECT '.implode(', ', [...$take, self::MARK])." FROM {$this->table->sql} t".$this->one($key).' LIMIT 1')['rows'][0] ?? throw Trouble::say('row_gone', status: 409);
        $row = new stdClass;
        $columns = [];
        foreach (array_values($this->table->columns) as $at => $column) {
            [$value, $size] = [$found[$at * 2], (int) $found[$at * 2 + 1]];
            $row->{$column['name']} = $value === null ? null : ($column['kind'] === 'binary' ? ['x' => $value, 'n' => $size] : $value);
            $columns[] = $column + ['long' => $size > ($column['kind'] === 'binary' ? self::EDITED >> 4 : self::EDITED), 'size' => $size];
        }

        return ['columns' => $columns, 'values' => $row, 'mark' => (string) $found[count($found) - 1]];
    }

    /** @param array<mixed> $given */
    public function add(array $given, ?string $was = null): void
    {
        $names = $held = [];
        $always = false;
        foreach ($given as $name => $value) {
            $column = $this->free((string) $name);
            $always = $always || $column['always'];
            $names[] = Postgres::name($column['name']);
            $held[] = $this->hold($this->literal($column, $value));
        }
        $sql = "INSERT INTO {$this->table->sql} AS t".($names === [] ? ' DEFAULT VALUES' : ' ('.implode(', ', $names).')'.($always ? ' OVERRIDING SYSTEM VALUE' : '').' VALUES ('.implode(', ', $held).')').' RETURNING '.self::MARK;
        $this->within(function () use ($sql, $was): void {
            $answer = $this->ask($sql);
            if ($answer['count'] !== 1) {
                throw Trouble::say('not_one_row', status: 409);
            }
            if ($was !== null && ! hash_equals($was, (string) $answer['rows'][0][0])) {
                throw Trouble::say('undo_not_exact', status: 409);
            }
        });
    }

    /**
     * @param  array<mixed>  $key
     * @param  array<mixed>  $given
     * @return array<string, mixed>|null what takes it back
     */
    public function change(array $key, array $given, string $mark, ?string $was = null): ?array
    {
        return $this->within(function () use ($key, $given, $mark, $was): ?array {
            $before = $this->same($key, $mark);
            $sets = [];
            foreach ($given as $name => $value) {
                $column = $this->free((string) $name);
                $sets[] = Postgres::name($column['name']).' = '.$this->hold($this->literal($column, $value));
            }
            if ($sets === []) {
                throw Trouble::say('nothing_changed');
            }
            $back = $this->table->key === [] ? [] : array_map($this->keyed(...), $this->table->key);
            $answer = $this->ask("UPDATE {$this->table->sql} AS t SET ".implode(', ', $sets).$this->one($key).' RETURNING '.implode(', ', [self::MARK, ...$back]));
            if ($answer['count'] !== 1) {
                throw Trouble::say('not_one_row', status: 409);
            }
            $row = $answer['rows'][0];
            if ($was !== null && ! hash_equals($was, (string) $row[0])) {
                throw Trouble::say('undo_not_exact', status: 409);
            }

            return $before === null ? null : ['key' => array_slice($row, 1), 'values' => array_intersect_key($before, $given), 'mark' => $row[0], 'was' => $mark];
        });
    }

    /** @param array<mixed> $key @return array<string, mixed>|null */
    public function remove(array $key, string $mark): ?array
    {
        return $this->within(function () use ($key, $mark): ?array {
            $before = $this->same($key, $mark);
            if ($this->ask("DELETE FROM {$this->table->sql} t".$this->one($key))['count'] !== 1) {
                throw Trouble::say('not_one_row', status: 409);
            }

            return $before === null ? null : ['values' => $before, 'was' => $mark];
        });
    }

    /**
     * Holds the row and looks whether it still is what the person saw. Its values, when they can travel to the browser and back.
     *
     * @param  array<mixed>  $key
     * @return array<string, mixed>|null
     */
    private function same(array $key, string $mark): ?array
    {
        $now = $this->ask('SELECT '.self::MARK.", octet_length((t.*)::text) FROM {$this->table->sql} t".$this->one($key).' FOR UPDATE')['rows'][0] ?? throw Trouble::say('row_gone', status: 409);
        if (! hash_equals((string) $now[0], $mark)) {
            throw Trouble::say('row_changed', status: 409);
        }
        if ((int) $now[1] > self::EDITED) {
            return null;
        }
        $columns = array_values(array_filter($this->table->columns, fn (array $column): bool => ! $column['made']));
        $row = $this->ask('SELECT '.implode(', ', array_map(fn (array $column): string => $this->keyed($column['name']), $columns))." FROM {$this->table->sql} t".$this->one($key))['rows'][0];
        $values = [];
        foreach ($columns as $at => $column) {
            $values[$column['name']] = $row[$at] !== null && $column['kind'] === 'binary' ? ['x' => $row[$at]] : $row[$at];
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private function free(string $name): array
    {
        $column = $this->table->column($name);

        return $column['made'] ? throw Trouble::say('not_editable', ['name' => $name]) : $column;
    }

    /** @param array<string, mixed> $column */
    private function literal(array $column, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($column['kind'] === 'binary') {
            $given = is_array($value) ? ($value['x'] ?? null) : null;

            return is_string($given) && preg_match('/^(?:[0-9a-f]{2})*$/Di', $given) === 1 ? "\\x$given" : throw Trouble::say('hex_needed');
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw Trouble::say('wrong_input');
        }

        return $value;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function within(callable $work): mixed
    {
        $this->wire->run('BEGIN');
        try {
            $result = $work();
            // A rule that is only looked at now, such as a deferred foreign key, still can say no.
            $this->wire->run('COMMIT');

            return $result;
        } catch (Throwable $error) {
            rescue(fn () => $this->wire->run('ROLLBACK'), report: false);
            throw $error;
        }
    }
}
