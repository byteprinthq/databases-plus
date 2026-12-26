<?php

// Files the well-known tools have written, imported here. outside.sh in the notes of the stand puts them into /tmp first: dbplus-theirs.sql and
// dbplus-theirs-inserts.sql by pg_dump, dbplus-theirs.archive by mongodump, dbplus-theirs.json and dbplus-theirs-array.json by mongoexport.
declare(strict_types=1);

use Databases\Engines;

require __DIR__.'/desk.php';
$read = fn (string $name): string => is_file("/tmp/dbplus-$name") ? (string) file_get_contents("/tmp/dbplus-$name") : exit("$name is not there\n");
[, $two] = $open('postgres');
$base = "x-$two->id";
foreach (['theirs.sql', 'theirs-inserts.sql'] as $name) {
    $done = $bring($full, 'x.sql', $read($name));
    $is($name, ['done', null], [$done['status'], $done['trouble'] ?? null]) || print(json_encode($done)."\n");
    $is("$name: rows", ['120', '54'], [Engines\Postgres::as($two)->value('SELECT count(*) FROM players'), Engines\Postgres::as($two)->value('SELECT count(*) FROM rich')]);
    $ask($full, 'POST', '/empty', ['name' => $two->name]);
    $over();
}
[, $two] = $open('mongo');
$base = "x-$two->id";
$count = fn (string $of): int => count(Engines\Mongo::as($two)->all(['find' => $of]));
$done = $bring($full, 'x.archive', $read('theirs.archive'));
$is('mongodump', ['done', null, 120], [$done['status'], $done['trouble'] ?? null, $count('players')]);
$done = $bring($full, 'x.json', $read('theirs.json'), 'lines');
$is('mongoexport', ['done', null, 120], [$done['status'], $done['trouble'] ?? null, $count('lines')]);
$done = $bring($full, 'x.json', $read('theirs-array.json'), 'list');
$is('mongoexport as a list', ['done', null, 120], [$done['status'], $done['trouble'] ?? null, $count('list')]);
$done = $bring($full, 'x.json.gz', gzencode($read('theirs.json')), 'packed');
$is('packed', ['done', 120], [$done['status'], $count('packed')]);
