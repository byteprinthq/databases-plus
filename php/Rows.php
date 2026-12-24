<?php

declare(strict_types=1);

namespace Databases;

use stdClass;
use Throwable;

/**
 * Rows of one table. A value goes to the browser as null, as a text, as [beginning, length] when it was cut, or as {x, n} when it is
 * binary: the first bytes in hex and how many there are. It comes back as null, as a text, or as {x} in hex.
 */
final class Rows
{
    /** Letters of a value in the list, and bytes of a binary one. */
    private const int SHOWN = 300;

    private const int BYTES = 32;

    /** Bytes of a value that can be edited here. */
    private const int EDITED = 1024 * 1024;

    /** Counting stops here: on a large table it would take longer than anybody waits. */
    private const int COUNTED = 100_000;

    public function __construct(private readonly Link $link, private readonly Table $table) {}

    /**
     * @param  array{page: int, per: int, sort: string|null, down: bool, column: string|null, how: string, value: string|null}  $want
     * @return array<string, mixed>
     */
    public function page(array $want): array
    {
        $where = $this->filter($want['column'], $want['how'], $want['value']);
        $take = $names = [];
        foreach ($this->table->columns as $column) {
            $names[] = $column['name'];
            $name = Link::name($column['name']);
            [$short, $size] = match ($column['kind']) {
                'binary' => ["HEX(LEFT($name, ".self::BYTES.'))', "LENGTH($name)"],
                'bits' => ["BIN($name + 0)", 'NULL'],
                'shape' => ["LEFT(ST_AsText($name), ".self::SHOWN.')', "CHAR_LENGTH(ST_AsText($name))"],
                'text', 'json', 'choice', 'choices' => ["LEFT($name, ".self::SHOWN.')', "CHAR_LENGTH($name)"],
                default => [$name, 'NULL'],
            };
            $take[] = "$short, $size";
        }
        foreach ($this->table->key as $name) {
            $take[] = $this->table->keyed($name);
        }
        $order = [];
        if ($want['sort'] !== null) {
            $order[] = Link::name($this->table->column($want['sort'])['name']).($want['down'] ? ' DESC' : '');
        }
        foreach ($this->table->key as $name) {
            if ($name !== $want['sort']) {
                $order[] = Link::name($name);
            }
        }
        $from = $this->table->sql().$where;
        $sql = 'SELECT '.implode(', ', $take)." FROM $from".($order === [] ? '' : ' ORDER BY '.implode(', ', $order)).' LIMIT '.($want['per'] + 1).' OFFSET '.(($want['page'] - 1) * $want['per']);
        $statement = $this->link->ask($sql);
        $count = count($names);
        $rows = [];
        while (($row = $statement->fetch(\PDO::FETCH_NUM)) !== false) {
            $cells = [];
            foreach (array_values($this->table->columns) as $at => $column) {
                $cells[] = self::cell($row[$at * 2], $row[$at * 2 + 1], $column['kind'] === 'binary');
            }
            $rows[] = ['cells' => $cells, 'key' => $this->table->key === [] ? null : array_slice($row, $count * 2)];
        }
        $statement->closeCursor();
        $more = count($rows) > $want['per'];
        $rows = array_slice($rows, 0, $want['per']);
        $before = ($want['page'] - 1) * $want['per'];
        // Counted only when the end is not in sight.
        $total = ! $more && ($rows !== [] || $before === 0) ? $before + count($rows) : (int) $this->link->value("SELECT COUNT(*) FROM (SELECT 1 FROM $from LIMIT ".(self::COUNTED + 1).') AS counted');

        return ['columns' => array_values($this->table->columns), 'key' => $this->table->key, 'view' => $this->table->view, 'rows' => $rows, 'more' => $more, 'total' => min($total, max(self::COUNTED, $before + count($rows))), 'beyond' => $total > self::COUNTED];
    }

    private function filter(?string $only, string $how, ?string $value): string
    {
        if ($how === 'null' || $how === 'filled') {
            return $only === null ? '' : ' WHERE '.Link::name($this->table->column($only)['name']).($how === 'null' ? ' IS NULL' : ' IS NOT NULL');
        }
        if ($value === null || $value === '') {
            return '';
        }
        $columns = $only === null ? array_filter($this->table->columns, fn (array $column): bool => ! in_array($column['kind'], ['binary', 'shape', 'bits'], true)) : [$this->table->column($only)];
        $parts = [];
        $exact = $this->link->pdo->quote($value);
        $like = $this->link->pdo->quote(($how === 'has' ? '%' : '').addcslashes($value, '\\%_').'%');
        foreach ($columns as $column) {
            $name = Link::name($column['name']);
            if (in_array($how, ['has', 'starts'], true)) {
                $parts[] = match ($column['kind']) {
                    'binary' => "HEX($name) LIKE $like",
                    'shape' => "ST_AsText($name) LIKE $like",
                    'bits' => "BIN($name + 0) LIKE $like",
                    'text', 'json', 'choice', 'choices' => str_starts_with((string) $column['charset'], 'utf8mb4') ? "$name LIKE $like" : "CONVERT($name USING utf8mb4) LIKE $like",
                    default => "CAST($name AS CHAR) LIKE $like",
                };

                continue;
            }
            $sign = ['is' => '=', 'more' => '>', 'less' => '<'][$how];
            if ($column['kind'] === 'binary') {
                if (preg_match('/^(?:0x)?((?:[0-9a-f]{2})+)$/i', $value, $hex) !== 1) {
                    throw Trouble::say('hex_needed');
                }
                $parts[] = "$name $sign x'$hex[1]'";
            } elseif ($column['kind'] === 'bits') {
                $parts[] = "$name + 0 $sign CONV($exact, 2, 10)";
            } elseif ($column['kind'] === 'shape') {
                $parts[] = "ST_AsText($name) $sign $exact";
            } elseif ($column['kind'] === 'text' && ! str_starts_with((string) ($column['charset'] ?? 'utf8mb4'), 'utf8mb4')) {
                $parts[] = "CONVERT($name USING utf8mb4) $sign $exact";
            } elseif ($column['about'] && $how === 'is') {
                // 0.1 in a FLOAT is not quite 0.1. Who looks for it means what is shown.
                $parts[] = "$name = $exact OR CAST($name AS CHAR) = $exact";
            } else {
                $parts[] = "$name $sign $exact";
            }
        }

        return $parts === [] ? ' WHERE FALSE' : ' WHERE ('.implode(' OR ', $parts).')';
    }

    /** @return string|array{string, int}|array{x: string, n: int}|null */
    private static function cell(?string $value, ?string $size, bool $binary): string|array|null
    {
        return match (true) {
            $value === null => null,
            $binary => ['x' => $value, 'n' => (int) $size],
            $size !== null && (int) $size > self::SHOWN => [mb_scrub($value), (int) $size],
            default => mb_scrub($value),
        };
    }

    /**
     * The one row a key names.
     *
     * @param  array<mixed>  $key
     */
    private function one(array $key): string
    {
        if ($this->table->key === []) {
            throw Trouble::say('no_key');
        }
        if (! array_is_list($key) || count($key) !== count($this->table->key) || ! array_all($key, fn (mixed $part): bool => is_string($part))) {
            throw Trouble::say('wrong_key');
        }
        $parts = [];
        foreach ($this->table->key as $at => $name) {
            $column = $this->table->columns[$name];
            $parts[] = Link::name($name).' = '.($column['about'] ? Table::exact($key[$at]) ?? throw Trouble::say('wrong_key') : $this->literal($column, in_array($column['kind'], ['binary', 'bits'], true) ? ['x' => $key[$at]] : $key[$at]));
        }

        return ' WHERE '.implode(' AND ', $parts);
    }

    /**
     * The whole row for the form, and a mark that changes when anything in it changes. Both come from one look at it.
     *
     * @param  array<mixed>  $key
     * @return array{columns: list<array<string, mixed>>, values: object, mark: string}
     */
    public function read(array $key): array
    {
        $where = $this->one($key);
        $take = [];
        foreach ($this->table->columns as $column) {
            $name = Link::name($column['name']);
            $size = $column['kind'] === 'shape' ? '0' : "LENGTH($name)";
            $take[] = match ($column['kind']) {
                'binary' => "IF($size > ".(self::EDITED >> 4).', LEFT(HEX(LEFT('.$name.', 32)), 64), HEX('.$name.'))',
                'bits' => "BIN($name + 0)",
                'shape' => "LEFT(ST_AsText($name), 100000)",
                default => "IF($size > ".self::EDITED.", LEFT($name, 1000), $name)",
            };
            $take[] = $size;
        }
        $marks = $this->marks();
        $found = $this->link->ask('SELECT '.implode(', ', [...$take, ...$marks]).' FROM '.$this->table->sql().$where.' LIMIT 1')->fetch(\PDO::FETCH_NUM);
        if ($found === false) {
            throw Trouble::say('row_gone', status: 409);
        }
        $row = new stdClass;
        $columns = [];
        foreach (array_values($this->table->columns) as $at => $column) {
            $value = $found[$at * 2];
            $size = (int) $found[$at * 2 + 1];
            $long = $column['kind'] === 'binary' ? $size > (self::EDITED >> 4) : $size > self::EDITED;
            $row->{$column['name']} = $value === null ? null : ($column['kind'] === 'binary' ? ['x' => $value, 'n' => $size] : mb_scrub($value));
            $columns[] = $column + ['long' => $long, 'size' => $size];
        }

        return ['columns' => $columns, 'values' => $row, 'mark' => self::seal(array_slice($found, -count($marks)))];
    }

    /** @return non-empty-list<string> */
    private function marks(): array
    {
        return array_map(function (array $column): string {
            $name = Link::name($column['name']);

            return $column['kind'] === 'shape' ? "SHA2(ST_AsBinary($name), 256)" : "SHA2($name, 256)";
        }, array_values($this->table->columns));
    }

    /** @param array<string|null> $marks */
    private static function seal(array $marks): string
    {
        return hash('sha256', json_encode($marks, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<mixed>  $given
     * @param  string|null  $was  the mark the row had before it was deleted, when it is put back
     */
    public function add(array $given, ?string $was = null): void
    {
        [$names, $literals] = $this->values($given);
        $this->once(function () use ($names, $literals, $was, $given): int {
            $count = $this->link->run('INSERT INTO '.$this->table->sql().' ('.implode(', ', $names).') VALUES ('.implode(', ', $literals).')');
            if ($was !== null) {
                $this->back($this->next(null, $given), $was);
            }

            return $count;
        });
    }

    /**
     * @param  array<mixed>  $key
     * @param  array<mixed>  $given
     * @param  string|null  $was  the mark the row had before it was changed, when that is taken back
     * @return array{key: list<string|null>, values: array<string, mixed>, mark: string, was: string}|null what takes it back, when that can be done exactly
     */
    public function change(array $key, array $given, string $mark, ?string $was = null): ?array
    {
        [$names, $literals] = $this->values($given);
        if ($names === []) {
            throw Trouble::say('nothing_changed');
        }
        $where = $this->one($key);
        $sets = implode(', ', array_map(fn (string $name, string $literal): string => "$name = $literal", $names, $literals));
        $undo = null;
        $this->once(function () use ($where, $mark, $sets, $key, $given, $was, &$undo): int {
            $this->same($where, $mark);
            $before = $was === null ? $this->exactly($where) : null;
            $count = $this->link->run('UPDATE '.$this->table->sql()." SET $sets".$where.' LIMIT 1');
            $there = $this->next($key, $given);
            if ($was !== null) {
                $this->back($there, $was);
            } elseif ($before !== null && $there !== null && $count === 1 && ! $this->reaches('UPDATE', ['SET NULL']) && ($after = $this->exactly($there)) !== null) {
                // Also what changed by itself, such as the time of the last change.
                $values = array_filter($before['values'], fn (mixed $value, string $name): bool => $value !== $after['values'][$name], ARRAY_FILTER_USE_BOTH);
                $undo = $values === [] ? null : ['key' => $after['key'], 'values' => $values, 'mark' => $after['mark'], 'was' => $mark];
            }

            return $count;
        });

        return $undo;
    }

    /**
     * @param  array<mixed>  $key
     * @return array{values: array<string, mixed>, was: string}|null what puts it back, when that can be done exactly
     */
    public function remove(array $key, string $mark): ?array
    {
        $where = $this->one($key);
        $undo = null;
        $this->once(function () use ($where, $mark, &$undo): int {
            $this->same($where, $mark);
            // Rows of other tables that go or change with it would not come back.
            $before = $this->reaches('DELETE', ['CASCADE', 'SET NULL', 'SET DEFAULT']) ? null : $this->exactly($where);
            $undo = $before === null ? null : ['values' => $before['values'], 'was' => $mark];

            return $this->link->run('DELETE FROM '.$this->table->sql().$where.' LIMIT 1');
        });

        return $undo;
    }

    /** Whether more happens than to this one row: in other tables, or by a trigger. @param 'UPDATE'|'DELETE' $what @param list<string> $rules */
    private function reaches(string $what, array $rules): bool
    {
        $asked = [$this->table->name];
        $found = $this->link->value("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE UNIQUE_CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ? AND {$what}_RULE IN ('".implode("', '", $rules)."')", $asked)
            + ($this->link->value("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ? AND EVENT_MANIPULATION IN ('$what'".($what === 'DELETE' ? ", 'INSERT'" : '').')', $asked));

        return $found > 0;
    }

    /** Where the row is after its key was given new values. Null when we cannot name it for sure. @param array<mixed>|null $key @param array<mixed> $given */
    private function next(?array $key, array $given): ?string
    {
        $parts = [];
        foreach ($this->table->key as $at => $name) {
            if (! array_key_exists($name, $given)) {
                if ($key === null) {
                    return null;
                }
                $parts[] = $key[$at];
            } else {
                $parts[] = is_array($given[$name]) ? $given[$name]['x'] ?? null : $given[$name];
            }
        }

        return array_all($parts, fn (mixed $part): bool => is_string($part)) ? rescue(fn (): string => $this->one($parts), null, false) : null;
    }

    /** Fails, and with it everything since the transaction began, unless the row is what it was, to the last letter. */
    private function back(?string $where, string $was): void
    {
        $now = $where === null ? false : $this->link->ask('SELECT '.implode(', ', $this->marks()).' FROM '.$this->table->sql().$where.' LIMIT 1')->fetch(\PDO::FETCH_NUM);
        if ($now === false || ! hash_equals($was, self::seal($now))) {
            throw Trouble::say('undo_not_exact', status: 409);
        }
    }

    /**
     * All values of a row as change() and add() take them, with every digit. Null when one of them cannot travel like that.
     *
     * @return array{key: list<string|null>, values: array<string, mixed>, mark: string}|null
     */
    private function exactly(string $where): ?array
    {
        $columns = array_filter($this->table->columns, fn (array $column): bool => ! $column['made']);
        if (array_any($columns, fn (array $column): bool => $column['kind'] === 'shape')) {
            return null;
        }
        $from = ' FROM '.$this->table->sql().$where.' LIMIT 1';
        if ((int) $this->link->value('SELECT '.implode(' + ', array_map(fn (array $column): string => 'COALESCE(LENGTH('.Link::name($column['name']).'), 0)', $columns)).$from) > self::EDITED) {
            return null;
        }
        $marks = $this->marks();
        $row = $this->link->ask('SELECT '.implode(', ', [...array_map($this->table->keyed(...), array_keys($columns)), ...array_map($this->table->keyed(...), $this->table->key), ...$marks]).$from)->fetch(\PDO::FETCH_NUM);
        if ($row === false || ! array_all($row, fn (?string $value): bool => $value === null || mb_check_encoding($value, 'UTF-8'))) {
            return null;
        }
        $values = [];
        foreach (array_values($columns) as $at => $column) {
            $values[$column['name']] = $row[$at] !== null && in_array($column['kind'], ['binary', 'bits'], true) ? ['x' => $row[$at]] : $row[$at];
        }

        return ['key' => array_slice($row, count($columns), count($this->table->key)), 'values' => $values, 'mark' => self::seal(array_slice($row, -count($marks)))];
    }

    private function same(string $where, string $mark): void
    {
        $now = $this->link->ask('SELECT '.implode(', ', $this->marks()).' FROM '.$this->table->sql().$where.' LIMIT 1 FOR UPDATE')->fetch(\PDO::FETCH_NUM);
        if ($now === false) {
            throw Trouble::say('row_gone', status: 409);
        }
        if (! hash_equals(self::seal($now), $mark)) {
            throw Trouble::say('row_changed', status: 409);
        }
    }

    /** Exactly one row, or none at all. @param callable(): int $work */
    private function once(callable $work): void
    {
        $this->link->pdo->beginTransaction();
        try {
            if ($work() !== 1) {
                throw Trouble::say('not_one_row', status: 409);
            }
            $this->link->commit();
        } catch (Throwable $error) {
            rescue(fn () => $this->link->pdo->rollBack(), report: false);
            throw $error;
        }
    }

    /**
     * @param  array<mixed>  $given  values by column
     * @return array{list<string>, list<string>}
     */
    private function values(array $given): array
    {
        $names = $literals = [];
        foreach ($given as $name => $value) {
            $column = $this->table->column((string) $name);
            if ($column['made'] || $column['kind'] === 'shape') {
                throw Trouble::say('not_editable', ['name' => $column['name']]);
            }
            $names[] = Link::name($column['name']);
            $literals[] = $this->literal($column, $value);
        }

        return [$names, $literals];
    }

    /** @param array{name: string, kind: string, ...} $column */
    private function literal(array $column, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if ($column['kind'] === 'binary' || $column['kind'] === 'bits') {
            $given = is_array($value) ? ($value['x'] ?? null) : null;
            $good = is_string($given) && preg_match($column['kind'] === 'bits' ? '/^[01]{1,64}$/D' : '/^(?:[0-9a-f]{2})*$/Di', $given) === 1;
            if (! $good) {
                throw Trouble::say($column['kind'] === 'bits' ? 'bits_needed' : 'hex_needed');
            }

            return ($column['kind'] === 'bits' ? 'b' : 'x')."'$given'";
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            throw Trouble::say('wrong_input');
        }

        return $this->link->pdo->quote($value);
    }
}
