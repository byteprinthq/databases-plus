<?php

// The desk on PostgreSQL: tables, rows, SQL, files. bench.php runs it.
declare(strict_types=1);

use Databases\Engines\Postgres as Engine;
use Databases\Rules;

require __DIR__.'/desk.php';
[$own, $two, $theirs] = $open('postgres') ?? exit("no host\n");
$base = "x-$own->id";
$inside = Engine::as($own);
$inside->run('CREATE TYPE mood AS ENUM (\'good\', \'bad\')');
$inside->run('CREATE TABLE players (id bigserial PRIMARY KEY, name varchar(20) NOT NULL, coins numeric(12,2) DEFAULT 0, feels mood, tags text[], about jsonb, raw bytea, seen timestamptz, online boolean NOT NULL DEFAULT false, twice int GENERATED ALWAYS AS (2) STORED)');
$inside->run("INSERT INTO players (name, coins, feels, tags, about, raw, seen, online) SELECT 'player ' || n, n * 1.5, 'good', ARRAY['a', 'b,\"c'], '{\"level\": 3}', '\\x00ff', '2026-12-25 10:00:00+00', n % 2 = 0 FROM generate_series(1, 120) n");
$inside->run('CREATE TABLE "Od d\'s" ("a""b" text, "c" int)');
$inside->run('INSERT INTO "Od d\'s" VALUES (\'مرحبا\', 1), (NULL, 2)');
$inside->run('CREATE VIEW rich AS SELECT * FROM players WHERE coins > 100');
$inside->run('CREATE INDEX by_name ON players (name)');
$inside->run('CREATE FUNCTION wipe() RETURNS int LANGUAGE plpgsql AS $$ BEGIN DELETE FROM players; RETURN 1; END $$');
$inside->run('CREATE VIEW trap AS SELECT wipe() AS x');
$count = fn (): string => (string) $inside->value('SELECT count(*) FROM players');

$walls([
    ['GET', '/tables', [], []], ['GET', '/rows?table=players', [], []], ['POST', '/row', ['table' => 'players', 'values' => ['name' => 'x']], ['looker', 'asker']],
    ['POST', '/sql', ['sql' => 'SELECT 1'], ['looker']], ['POST', '/export', ['form' => 'sql', 'what' => 'both', 'for' => 'import', 'gz' => false], ['looker', 'asker']], ['POST', '/import', ['name' => 'a.sql', 'size' => 1], ['looker', 'asker']],
    ['POST', '/empty', ['name' => $own->name], ['looker', 'asker']], ['POST', '/copies', [], ['looker', 'asker']],
]);
$is('tables', 200, $ask($looker, 'GET', '/tables'));
$tables = array_column($json('tables'), null, 'name');
$is('all tables', ['Od d\'s', 'players', 'rich', 'trap'], array_values(array_filter(array_keys($tables), fn (string $name): bool => $tables[$name]['type'] !== 'SEQUENCE')));
$is('structure', 200, $ask($looker, 'GET', '/structure?table=players'));
$is('rows', 200, $ask($looker, 'GET', '/rows?table=players&page=2&per=50&sort=id'));
$is('page of rows', 50, count($json('rows')));
$is('search', 200, $ask($looker, 'GET', '/rows?table=players&value=player%2011&column=name&how=starts'));
$is('found', 11, count($json('rows')));
foreach (["players; DROP TABLE players", 'players"', 'pg_authid', 'nothing'] as $bad) {
    $is("table $bad", true, $ask($looker, 'GET', '/rows?table='.rawurlencode($bad)) >= 400);
}
$is('sort by what is none', true, $ask($looker, 'GET', '/rows?table=players&sort='.rawurlencode('id;select 1')) >= 400);
$is('a table with quotes', 200, $ask($looker, 'GET', '/rows?table='.rawurlencode("Od d's")));
$is('a view that writes, for one who only looks', [true, '120'], [$ask($looker, 'GET', '/rows?table=trap') >= 400, $count()]);

// Rows.
$is('add', 204, $ask($full, 'POST', '/row', ['table' => 'players', 'values' => ['name' => "o'neil; --", 'coins' => '12.50', 'about' => '{"a":1}']]));
$is('added', '1', (string) $inside->value('SELECT count(*) FROM players WHERE name = $1', ["o'neil; --"]));
$ask($full, 'GET', '/rows?table=players&value='.rawurlencode("o'neil").'&column=name&how=has');
$row = $json('rows.0');

echo 'row: ', mb_substr(json_encode($row), 0, 300), "\n";
$is('too long', 422, $ask($full, 'POST', '/row', ['table' => 'players', 'values' => ['name' => str_repeat('x', 21)]]));
$is('not one of the words', 422, $ask($full, 'POST', '/row', ['table' => 'players', 'values' => ['name' => 'x', 'feels' => 'so so']]));

// SQL.
$reads = $sql($asker, 'SELECT name, coins FROM players ORDER BY id LIMIT 2', false);
$is('select', null, $reads['trouble'] ?? null);
foreach (['DELETE FROM players', 'SELECT wipe()', 'COMMIT; DELETE FROM players', 'BEGIN; SET TRANSACTION READ WRITE; DELETE FROM players', 'SET SESSION CHARACTERISTICS AS TRANSACTION READ WRITE; DELETE FROM players', 'ROLLBACK; BEGIN READ WRITE; DELETE FROM players; COMMIT', 'DO $$ BEGIN DELETE FROM players; END $$',
    'WITH gone AS (DELETE FROM players RETURNING 1) SELECT * FROM gone', "SELECT set_config('transaction_read_only', 'off', false); DELETE FROM players", 'EXPLAIN ANALYZE DELETE FROM players', 'COPY players FROM STDIN', 'PREPARE x AS DELETE FROM players; EXECUTE x', 'DROP TABLE players', 'SELECT nextval(\'players_id_seq\')'] as $trick) {
    foreach ([false, true] as $sure) {
        $sql($asker, $trick, $sure);
        $is("asker: $trick", '121', $count());
    }
}
$is('asks before it writes', true, isset($sql($full, 'DELETE FROM players WHERE id = 1', false)['ask']));
$is('nothing happened yet', '121', $count());
$is('writes when sure', null, $sql($full, 'DELETE FROM players WHERE id = 1')['trouble'] ?? null);
$is('one less', '120', $count());
$slow = microtime(true);
$is('slow one is stopped', true, is_string($sql($full, 'SELECT pg_sleep(60)')['trouble'] ?? null));
$is('in time', true, microtime(true) - $slow < 12);
$is('many rows', 500, count($sql($full, 'SELECT n FROM generate_series(1, 100000) n')['results'][0]['rows'] ?? []));
foreach (["COPY players TO PROGRAM 'id'", "SELECT pg_read_file('/etc/passwd')", 'CREATE DATABASE x', "CREATE ROLE x", "ALTER ROLE CURRENT_USER PASSWORD 'mine'", "/* */ alter\n user current_user with password 'mine'", 'ALTER SYSTEM SET x = 1', 'COPY players FROM STDIN', "SELECT * FROM dblink('host=127.0.0.1', 'select 1') AS t(a int)"] as $not) {
    $said = $sql($full, $not);
    $is("not allowed: $not", true, is_string($said['trouble'] ?? $said) || print(json_encode($said)."\n"));
}
$is('the password is still the one the panel has', null, $sql($full, 'SELECT 1')['trouble'] ?? null);
$is('still answers after COPY', null, $sql($full, 'SELECT 1')['trouble'] ?? null);

// Files: out, into the second database, and out again.
$dump = $take($full, ['form' => 'sql']);
str_starts_with($dump, '--') || print(mb_substr($dump, 0, 900)."\n");
$is('a dump', true, str_contains($dump, 'CREATE TABLE') && str_contains($dump, 'مرحبا'));
file_put_contents('/tmp/dbplus-pg.sql', $dump);
$csv = $take($full, ['form' => 'csv', 'tables' => ['players']]);
$is('csv', 121, count(explode("\n", trim($csv))));
$first = $base;
$base = "x-$two->id";
$done = $bring($full, 'dump.sql', $dump);
$is('import', ['done', null], [$done['status'], $done['trouble'] ?? null]);
$there = Engine::as($two);
$both = 'SELECT md5(string_agg(t::text, \'|\' ORDER BY id)) FROM players t';
$is('the same rows', $inside->value($both), $there->value($both));
$is('the counter goes on', (string) $inside->value('SELECT last_value FROM players_id_seq'), (string) $there->value('SELECT last_value FROM players_id_seq'));
$is('a broken file changes nothing', 'failed', $bring($full, 'bad.sql', "DELETE FROM players;\nSELECT nonsense FROM nowhere;\n")['status']);
$is('all still there', '120', (string) $there->value('SELECT count(*) FROM players'));
$is('a file for psql only', 'failed', $bring($full, 'bad.sql', "PGDMP\x01\x0e\x00")['status']);
$is('a file with a program', 'failed', $bring($full, 'bad.sql', "\\! id\nCOPY players FROM PROGRAM 'id';\n")['status']);
$is('empty by a wrong name', 422, $ask($full, 'POST', '/empty', ['name' => 'x']));
$is('empty', 200, $ask($full, 'POST', '/empty', ['name' => $two->name]));
$is('emptied', ['done', '0'], [$over()['status'], (string) $there->value("SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = relnamespace WHERE nspname = 'public'")]);
$base = $first;
$is('copy', 200, $ask($full, 'POST', '/copy', ['to' => "x-$two->id", 'first_empty' => false]));
$is('copied', ['done', '120'], [$over()['status'], (string) $there->value('SELECT count(*) FROM players')]);
$is('copy into another kind', 422, $ask($full, 'POST', '/copy', ['to' => Pterodactyl\Facades\Hashids::encode($main->id), 'first_empty' => false]));
$is('copy to another server', 404, $ask($full, 'POST', '/copy', ['to' => "x-$theirs->id", 'first_empty' => false]));
