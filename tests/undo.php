<?php

// Taking back a change and a deletion: php /tmp/dbplus-tests/bench.php undo "<host name>"
declare(strict_types=1);

$sql($full, 'CREATE TABLE people (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40) CHARACTER SET utf8mb4, money DECIMAL(12,2), pace FLOAT, wide DOUBLE, raw VARBINARY(20), flags BIT(9), seen TIMESTAMP(3) NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3), born DATETIME(6), extra JSON, note TEXT, twice DECIMAL(12,2) AS (money * 2) STORED)');
$sql($full, "INSERT INTO people (name, money, pace, wide, raw, flags, seen, born, extra, note) VALUES ('Zoë 🎉', 1300.50, 16777217, 0.1, x'00FF27', b'101010101', '2026-01-02 03:04:05.678', '2026-01-02 03:04:05.678901', '{\"a\": 1.10}', ''), ('b', 1, 1, 1, NULL, NULL, NULL, NULL, NULL, NULL)");
// Every digit and every byte, not what is shown.
$whole = fn (string $table = 'people', string $id = '1'): mixed => (is_array($got = $sql($full, "SELECT id, HEX(name), money, pace + 0e0, wide + 0e0, HEX(raw), BIN(flags + 0), seen, born, HEX(extra), note IS NULL, HEX(note), twice FROM $table WHERE id = $id")) ? $got['results'][0]['rows'] ?? $got : $got);
$open = function (string $table = 'people', array $key = ['1']) use ($ask, $json, $full): string {
    $ask($full, 'GET', '/row', ['table' => $table, 'key' => $key]);

    return (string) $json('mark');
};
$was = $whole();

// A change, with what changed by itself.
$is('change', 200, $ask($full, 'PATCH', '/row', ['table' => 'people', 'key' => ['1'], 'values' => ['money' => '5', 'pace' => '2.5', 'raw' => null, 'flags' => ['x' => '1'], 'name' => 'x', 'note' => null], 'mark' => $open()]));
$back = $json('undo');
$is('undo is offered', ['1'], $back['key'] ?? null);
$is('only what changed', ['flags', 'money', 'name', 'note', 'pace', 'raw', 'seen'], (function () use ($back): array {
    $names = array_keys($back['values'] ?? []);
    sort($names);

    return $names;
})());
$is('it did change', true, $was !== $whole());
$is('undo', 200, $ask($full, 'PATCH', '/row', ['table' => 'people'] + $back));
$is('as before', $was, $whole());
$is('undo offers no undo', null, $json('undo'));
$is('undo twice', 409, $ask($full, 'PATCH', '/row', ['table' => 'people'] + $back));

// Somebody else was faster.
$ask($full, 'PATCH', '/row', ['table' => 'people', 'key' => ['1'], 'values' => ['money' => '7'], 'mark' => $open()]);
$back = $json('undo');
$sql($full, 'UPDATE people SET name = \'other\' WHERE id = 1');
$is('not over others', 409, $ask($full, 'PATCH', '/row', ['table' => 'people'] + $back));
$is('theirs stays', '7.00', $sql($full, 'SELECT money FROM people WHERE id = 1')['results'][0]['rows'][0][0] ?? null);
$is('a made up "was"', 409, $ask($full, 'PATCH', '/row', ['table' => 'people', 'key' => ['1'], 'values' => ['money' => '9'], 'mark' => $open(), 'was' => str_repeat('a', 64)]));
$is('left it alone', '7.00', $sql($full, 'SELECT money FROM people WHERE id = 1')['results'][0]['rows'][0][0] ?? null);

// The key itself.
$was = $whole();
$is('change key', 200, $ask($full, 'PATCH', '/row', ['table' => 'people', 'key' => ['1'], 'values' => ['id' => '77'], 'mark' => $open()]));
$back = $json('undo');
$is('undo names the new key', ['77'], $back['key'] ?? null);
$is('undo key', 200, $ask($full, 'PATCH', '/row', ['table' => 'people'] + (array) $back));
$is('key as before', $was, $whole());

// A deleted row.
$is('delete', 200, $ask($full, 'DELETE', '/row', ['table' => 'people', 'key' => ['1'], 'mark' => $open()]));
$back = $json('undo');
$is('delete offers undo', true, is_array($back));
$is('put back', 204, $ask($full, 'POST', '/row', ['table' => 'people'] + (array) $back));
$is('put back exactly', $was, $whole());
$is('put back twice', 422, $ask($full, 'POST', '/row', ['table' => 'people'] + (array) $back));
$ask($full, 'DELETE', '/row', ['table' => 'people', 'key' => ['1'], 'mark' => $open()]);
$is('not without the right', 403, $ask($looker, 'POST', '/row', ['table' => 'people'] + (array) $back));
$ask($full, 'POST', '/row', ['table' => 'people'] + (array) $back);

// Where it could not be exact, it is not offered.
$sql($full, 'CREATE TABLE child (id INT PRIMARY KEY, person INT, FOREIGN KEY (person) REFERENCES people (id) ON DELETE CASCADE ON UPDATE CASCADE); INSERT INTO child VALUES (1, 1)');
$ask($full, 'DELETE', '/row', ['table' => 'people', 'key' => ['1'], 'mark' => $open()]);
$is('children went with it', null, $json('undo'));
$is('gone', '0', $sql($full, 'SELECT COUNT(*) FROM child')['results'][0]['rows'][0][0] ?? null);
$sql($full, 'CREATE TABLE heard (id INT PRIMARY KEY, a INT); CREATE TABLE log (a INT); INSERT INTO heard VALUES (1, 1), (2, 2); CREATE TRIGGER heard_out AFTER DELETE ON heard FOR EACH ROW INSERT INTO log VALUES (OLD.id)');
$ask($full, 'DELETE', '/row', ['table' => 'heard', 'key' => ['1'], 'mark' => $open('heard')]);
$is('a trigger saw it', null, $json('undo'));
$sql($full, 'CREATE TABLE places (id INT PRIMARY KEY, a INT, p POINT); INSERT INTO places VALUES (1, 1, POINT(1, 2))');
$ask($full, 'PATCH', '/row', ['table' => 'places', 'key' => ['1'], 'values' => ['a' => '2'], 'mark' => $open('places')]);
$is('a shape', null, $json('undo'));
$sql($full, 'CREATE TABLE large (id INT PRIMARY KEY, a INT, t LONGTEXT); INSERT INTO large VALUES (1, 1, REPEAT(\'x\', 1100000))');
$ask($full, 'PATCH', '/row', ['table' => 'large', 'key' => ['1'], 'values' => ['a' => '2'], 'mark' => $open('large')]);
$is('very long', null, $json('undo'));
