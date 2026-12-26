<?php

// Everything through the real panel against a real database host. bench.php runs it.
declare(strict_types=1);

use Databases\Task;
use Databases\Work;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Facades\Hashids;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;

// A table with everything that is awkward.
$odd = "o'dd `tab\"le; -- é 🎉?";
$quoted = '`'.str_replace('`', '``', $odd).'`';
// MySQL allows letters up to U+FFFF in names, so no emoji there.
$odd = str_replace(' 🎉', '', $odd);
$quoted = str_replace(' 🎉', '', $quoted);
$made = $sql($full, "CREATE TABLE $quoted (`id` INT AUTO_INCREMENT PRIMARY KEY, `we``ird, 'name'?` TEXT, `n` BIGINT UNSIGNED, `d` DATETIME NULL, `bin` VARBINARY(40), `bits` BIT(5), `j` JSON, `e` ENUM('a','b''c'), `s` SET('x','y'), `f` DECIMAL(30,10), `long` LONGTEXT, `p` POINT NULL, `must` VARCHAR(5) NOT NULL DEFAULT 'std', `g` INT GENERATED ALWAYS AS (CHAR_LENGTH(must)) STORED) DEFAULT CHARSET=utf8mb4");
$is('make a table', null, is_array($made) ? $made['trouble'] : $made);
$row = ["we`ird, 'name'?" => "  مرحبا <b>🎉</b> ' \" \\ %_ \n", 'n' => '18446744073709551615', 'd' => '2026-02-28 23:59:59', 'bin' => ['x' => '00FF27'], 'bits' => ['x' => '10101'], 'j' => '{"a": [1, null]}', 'e' => "b'c", 's' => 'x,y', 'f' => '12345678901234567890.0123456789', 'long' => str_repeat('ä', 5000), 'must' => ''];

// Who may do what.
$routes = [
    ['see', 'GET', '/tables', []], ['see', 'GET', '/structure', ['table' => $odd]], ['see', 'GET', '/rows', ['table' => $odd]], ['see', 'GET', '/row', ['table' => $odd, 'key' => ['1']]],
    ['change', 'POST', '/row', ['table' => $odd, 'values' => []]], ['change', 'PATCH', '/row', ['table' => $odd, 'key' => ['99'], 'values' => ['n' => '1'], 'mark' => str_repeat('a', 64)]], ['change', 'DELETE', '/row', ['table' => $odd, 'key' => ['99'], 'mark' => str_repeat('a', 64)]],
    ['sql', 'POST', '/sql', ['sql' => 'SELECT 1']], ['sql', 'GET', '/history', []], ['sql', 'DELETE', '/history', []], ['import', 'POST', '/import', ['name' => 'a.sql', 'size' => 3]], ['import', 'PUT', '/tasks/'.Str::uuid().'/part', 'x'], ['import', 'POST', '/tasks/'.Str::uuid().'/start', []],
    ['export', 'POST', '/export', ['form' => 'xml', 'what' => 'both', 'gz' => false]], ['export', 'GET', '/tasks/'.Str::uuid().'/file', []], ['copy', 'POST', '/copy', ['to' => 'x', 'first_empty' => false]], ['empty', 'POST', '/empty', ['name' => 'x']], ['open', 'POST', '/open', []],
];
foreach ($routes as [$part, $method, $path, $body]) {
    $is("nobody $method $path", 401, $ask(null, $method, $path, $body));
    $is("stranger $method $path", 404, $ask($stranger, $method, $path, $body));
    $is("without rights $method $path", 403, $ask($plain, $method, $path, $body));
    $is("without the panel's right $method $path", 403, $ask($noread, $method, $path, $body));
    $is("only looking $method $path", $part === 'see' ? true : 403, $part === 'see' ? $ask($looker, $method, $path, $body) !== 403 : $ask($looker, $method, $path, $body));
    $is("owner $method $path", true, ! in_array($ask($admin, $method, $path, $body), [401, 500], true));
}
$is('task of another database', 404, $ask($full, 'DELETE', '/tasks/'.Str::uuid()));
$is('open without seeing the password', 403, $ask($nopass, 'POST', '/open'));
$is('about for nobody', 401, $ask(null, 'GET', '/'));
$is('about without the right', 403, $ask($noread, 'GET', '/'));
$ask($looker, 'GET', '/');
$is('parts of a looker', ['see' => true, 'change' => false, 'sql' => false, 'import' => false, 'export' => false, 'copy' => false, 'empty' => false, 'open' => false, 'end' => false, 'copies' => false, 'back' => false, 'fetch' => false, 'share' => false], $json('parts'));
$is('no secrets in it', false, str_contains($content, 'password') || str_contains($content, $main->username) || str_contains($content, Crypt::decrypt($main->password)));

// A database of another server, by its own id.
$mine = $base;
$base = Hashids::encode($foreign->id);
foreach ($routes as [, $method, $path, $body]) {
    $is("other server $method $path", $path === '/open' ? 403 : 404, $ask($full, $method, $path, $body));
    // Without an address of phpMyAdmin that part is off, whatever the database is.
    $is("other server as administrator $method $path", $path === '/open' ? 403 : 404, $ask($admin, $method, $path, $body));
}
foreach (['1', '0', 'x', (string) $foreign->id] as $base) {
    $is("made up id $base", 404, $ask($full, 'GET', '/tables'));
}
$base = $mine;
$is('copy into another server', 404, $ask($full, 'POST', '/copy', ['to' => Hashids::encode($foreign->id), 'first_empty' => false]));

// Rows.
$ask($full, 'DELETE', '/history');
$sql($full, "DELETE FROM $quoted");
$is('add', 204, $ask($full, 'POST', '/row', ['table' => $odd, 'values' => $row]));
$is('list', 200, $ask($looker, 'GET', '/rows', ['table' => $odd]));
$is('columns', 14, count($json('columns')));
$cells = array_combine(array_column($json('columns'), 'name'), $json('rows.0.cells'));
$is('text stays as it is', $row["we`ird, 'name'?"], $cells["we`ird, 'name'?"]);
$is('large number', $row['n'], $cells['n']);
$is('binary', ['x' => '00FF27', 'n' => 3], $cells['bin']);
$is('bits', '10101', $cells['bits']);
$is('decimal', $row['f'], $cells['f']);
$is('long text is cut', [300, 5000], [mb_strlen($cells['long'][0]), $cells['long'][1]]);
$is('NULL', null, $cells['p']);
$is('empty is not NULL', '', $cells['must']);
$is('date', $row['d'], $cells['d']);
$rowKey = $json('rows.0.key');
$is('one', 200, $ask($looker, 'GET', '/row', ['table' => $odd, 'key' => $rowKey]));
$mark = $json('mark');
$is('whole text', $row['long'], $json('values.long'));
$is('change', 200, $ask($full, 'PATCH', '/row', ['table' => $odd, 'key' => $rowKey, 'values' => ['n' => null, 'must' => ' a ', "we`ird, 'name'?" => "x'; DROP TABLE t; --"], 'mark' => $mark]));
$is('changed in between', 409, $ask($full, 'PATCH', '/row', ['table' => $odd, 'key' => $rowKey, 'values' => ['n' => '1'], 'mark' => $mark]));
$is('delete changed in between', 409, $ask($full, 'DELETE', '/row', ['table' => $odd, 'key' => $rowKey, 'mark' => $mark]));
$ask($full, 'GET', '/row', ['table' => $odd, 'key' => $rowKey]);
$is('after the change', [null, ' a ', "x'; DROP TABLE t; --"], [$json('values.n'), $json('values.must'), $json("values.we`ird, 'name'?")]);
$mark = $json('mark');
foreach (['wrong number' => ['n' => 'abc'], 'too large' => ['n' => '18446744073709551616'], 'wrong date' => ['d' => '2026-02-30 00:00:00'], 'too long' => ['must' => 'abcdef'], 'no NULL' => ['must' => null], 'not one of them' => ['e' => 'z'], 'no hex' => ['bin' => ['x' => "00' OR 1"]], 'text for binary' => ['bin' => 'abc'], 'bits' => ['bits' => ['x' => '12']], 'broken JSON' => ['j' => '{a'], 'generated' => ['g' => '1'], 'no column' => ['nope' => '1'], 'array' => ['n' => ['a']], 'object' => ['n' => ['x' => '1']], 'number' => ['n' => 1], 'nothing' => []] as $name => $values) {
    $is("refuse $name", 422, $ask($full, 'PATCH', '/row', ['table' => $odd, 'key' => $rowKey, 'values' => $values, 'mark' => $mark]));
}
foreach (['two parts' => ['1', '2'], 'none' => [], 'object' => ['id' => '1'], 'array' => [['1']], 'null' => [null], 'number' => [1]] as $name => $bad) {
    $is("refuse key $name", 422, $ask($full, 'DELETE', '/row', ['table' => $odd, 'key' => $bad, 'mark' => $mark]));
}
$is('refuse table', 404, $ask($full, 'GET', '/rows', ['table' => 'x` UNION SELECT 1 -- ']));
$is('refuse foreign table', 404, $ask($full, 'GET', '/rows', ['table' => "$foreign->database`.`hidden"]));
$is('refuse sort', 422, $ask($full, 'GET', '/rows', ['table' => $odd, 'sort' => 'id` DESC, (SELECT 1)']));
$is('refuse how', 422, $ask($full, 'GET', '/rows', ['table' => $odd, 'how' => 'x']));
$is('refuse per', 422, $ask($full, 'GET', '/rows', ['table' => $odd, 'per' => 5000]));
$sql($full, "INSERT INTO $quoted (n, must, `long`, bin) VALUES (5, 'a%b', '50% of_it', x'AABB'), (6, 'axb', NULL, NULL), (7, '🎉', '', NULL)");
$hits = function (array $want) use ($ask, $json, $looker, $odd): mixed {
    return $ask($looker, 'GET', '/rows', ['table' => $odd] + $want) === 200 ? $json('total') : $json('message');
};
$is('search', 1, $hits(['value' => 'a%b']));
$is('search sign', 1, $hits(['value' => 'f_i', 'column' => 'long']));
$is('search emoji', 1, $hits(['value' => '🎉']));
$is('search injection', 0, $hits(['value' => "' OR 1=1 -- "]));
$is('search exact', 1, $hits(['value' => '6', 'column' => 'n', 'how' => 'is']));
$is('search more', 2, $hits(['value' => '5', 'column' => 'n', 'how' => 'more']));
$is('search NULL', 1, $hits(['column' => 'long', 'how' => 'null']));
$is('search hex', 1, $hits(['column' => 'bin', 'how' => 'is', 'value' => '0xaabb']));
$is('search shape', 0, $hits(['column' => 'p', 'how' => 'has', 'value' => 'POINT']));
$is('sorted', '7', ($ask($looker, 'GET', '/rows', ['table' => $odd, 'sort' => 'n', 'down' => 1]) === 200 ? $json('rows.0.cells.2') : null));
$is('page 2', [0, 4], $ask($looker, 'GET', '/rows', ['table' => $odd, 'page' => 2]) === 200 ? [count($json('rows')), $json('total')] : null);
$is('delete', 200, $ask($full, 'DELETE', '/row', ['table' => $odd, 'key' => $rowKey, 'mark' => $mark]));
$is('only one is gone', 3, $hits([]));
$is('gone', 409, $ask($looker, 'GET', '/row', ['table' => $odd, 'key' => $rowKey]));
$sql($full, 'CREATE TABLE nokey (a INT, b VARCHAR(20)); INSERT INTO nokey VALUES (1, 2), (1, 2); CREATE TABLE two (a VARBINARY(4), b VARCHAR(20), c INT, PRIMARY KEY (b, a)); INSERT INTO two VALUES (x\'00FF\', \'k \', 1), (x\'0001\', \'k\', 2); CREATE VIEW looks AS SELECT b, COUNT(*) AS how_many FROM nokey GROUP BY b');
$is('no key', null, $ask($full, 'GET', '/rows', ['table' => 'nokey']) === 200 ? $json('rows.0.key') : 0);
$is('no key to change', 422, $ask($full, 'DELETE', '/row', ['table' => 'nokey', 'key' => ['1'], 'mark' => $mark]));
$ask($full, 'GET', '/rows', ['table' => 'two']);
$is('key of two', ['k', '0001'], $json('rows.0.key'));
$is('read by a key of two', '2', $ask($full, 'GET', '/row', ['table' => 'two', 'key' => ['k', '0001']]) === 200 ? $json('values.c') : null);
$is('change by a key of two', 200, $ask($full, 'PATCH', '/row', ['table' => 'two', 'key' => ['k', '0001'], 'values' => ['c' => '9'], 'mark' => $json('mark')]));
$is('the other one stays', ['1', '9'], array_column(array_column($sql($full, 'SELECT c FROM two ORDER BY c')['results'][0]['rows'], null), 0));
$is('view', [200, true], [$ask($looker, 'GET', '/structure', ['table' => 'looks']), $json('view')]);
$is('structure', [200, ['id'], 'PRIMARY'], [$ask($looker, 'GET', '/structure', ['table' => $odd]), $json('key'), $json('indexes.0.name')]);
$is('tables', [200, 4], [$ask($looker, 'GET', '/tables'), count($json('tables'))]);

// SQL.
$answer = $sql($asker, "SELECT 1 AS a, NULL AS b, 'x' AS a; SHOW TABLES");
$is('two results', [2, [['1', null, 'x']], ['a', 'b', 'a']], [count($answer['results']), $answer['results'][0]['rows'], array_column($answer['results'][0]['columns'], 'name')]);
$is('asks first', ['ask' => [['verb' => 'DELETE', 'what' => 'nokey', 'whole' => true]]], $sql($full, 'DELETE FROM nokey', false));
$is('changing needs the right', 'You may not do this here.', $sql($asker, 'DELETE FROM nokey'));
$is('still there', '2', $sql($asker, 'SELECT COUNT(*) FROM nokey')['results'][0]['rows'][0][0]);
$is('a mistake stops', [1, true], (function () use ($sql, $full): array {
    $answer = $sql($full, 'SELECT 1; SELECT nope FROM nokey; SELECT 2');

    return [count($answer['results']), str_starts_with((string) $answer['trouble'], 'Statement 2: This column does not exist.')];
})());
$is('counts changes', 2, $sql($full, 'UPDATE nokey SET b = 3')['results'][0]['changed']);
$is('more rows than shown', [500, true], (function () use ($sql, $full): array {
    $sql($full, 'CREATE TABLE many (id INT AUTO_INCREMENT PRIMARY KEY, word VARCHAR(50)); INSERT INTO many (word) VALUES ('.implode('),(', array_map(fn (int $n): string => "'word $n'", range(1, 1000))).'); INSERT INTO many (word) SELECT word FROM many; INSERT INTO many (word) SELECT word FROM many');
    $answer = $sql($full, 'SELECT * FROM many LIMIT 3000')['results'][0];

    return [count($answer['rows']), $answer['more']];
})());
// A function that writes, called by something that looks like reading.
$sql($full, "CREATE FUNCTION sneaky() RETURNS INT DETERMINISTIC MODIFIES SQL DATA BEGIN INSERT INTO nokey VALUES (9, 'sneaky'); RETURN 1; END");
$root->exec('SET GLOBAL log_bin_trust_function_creators = 1');
$made = $sql($full, "DROP FUNCTION IF EXISTS sneaky; DELIMITER ;;\nCREATE FUNCTION sneaky() RETURNS INT DETERMINISTIC MODIFIES SQL DATA BEGIN INSERT INTO nokey VALUES (9, 'sneaky'); RETURN 1; END;;\nDELIMITER ;\nSELECT 1");
$is('a function', null, $made['trouble'] ?? null);
$is('reading cannot write', true, str_contains((string) ($sql($asker, 'SELECT sneaky()')['trouble'] ?? ''), 'looks like reading'));
$is('nothing was written', '0', $sql($asker, "SELECT COUNT(*) FROM nokey WHERE b = 'sneaky'")['results'][0]['rows'][0][0]);

// Out of the own database.
foreach (["SELECT * FROM `$foreign->database`.hidden", 'SELECT * FROM mysql.user', "INSERT INTO `$foreign->database`.hidden VALUES (2, 'x')", "CREATE VIEW peek AS SELECT * FROM `$foreign->database`.hidden", "CREATE TABLE peek AS SELECT * FROM `$foreign->database`.hidden", "RENAME TABLE nokey TO `$foreign->database`.nokey", "DROP TABLE `$foreign->database`.hidden", "TRUNCATE `$foreign->database`.hidden",
    "CREATE DEFINER=`root`@`%` VIEW peek AS SELECT * FROM `$foreign->database`.hidden", "SHOW TABLES FROM `$foreign->database`", "CREATE TRIGGER t BEFORE INSERT ON `$foreign->database`.hidden FOR EACH ROW SET @a = 1"] as $try) {
    $answer = $sql($full, $try);
    $is("out: $try", true, is_array($answer) && ($answer['trouble'] ?? null) !== null && ! str_contains(json_encode($answer), 'nobody sees this'));
}
foreach (["USE `$foreign->database`", 'SHOW GRANTS', "LOAD DATA LOCAL INFILE '/app/.env' INTO TABLE nokey", "SELECT 'a' INTO OUTFILE '/tmp/dbplus'", "SELECT LOAD_FILE('/etc/passwd')", "SET PASSWORD = 'abc'", "ALTER USER CURRENT_USER() IDENTIFIED BY 'abc'", '/*!50000 ALTER */ USER CURRENT_USER() IDENTIFIED BY \'abc\'', 'DROP DATABASE `'.$main->database.'`', 'SET GLOBAL general_log = 1', "CREATE PROCEDURE p() BEGIN SET @a = 'x'; PREPARE s FROM @a; EXECUTE s; END", 'KILL 1', "PREPARE s FROM 'SELECT 1'", 'SET SESSION TRANSACTION READ WRITE', 'COMMIT'] as $try) {
    $is("not run: $try", true, is_string($sql($full, $try)));
}
$root->query("SELECT 1");
$is('other database is whole', [[1, 'nobody sees this']], $root->query("SELECT * FROM `$foreign->database`.hidden")->fetchAll(PDO::FETCH_NUM));
$is('names of others are not seen', false, str_contains((string) json_encode($sql($full, 'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA')), 'secret'));

// Slow and large.
foreach (['SELECT SLEEP(30)', 'SELECT /*+ MAX_EXECUTION_TIME(600000) */ SLEEP(30)', 'DO SLEEP(30)', 'UPDATE nokey SET a = SLEEP(30)'] as $slow) {
    $began = microtime(true);
    $answer = $sql($full, $slow);
    $is("slow ends: $slow", true, microtime(true) - $began < 9);
    // On some versions SLEEP gives 1 when it is woken up, without an error.
    $is("slow says so: $slow", true, is_string($answer) || ($answer['trouble'] ?? null) !== null || ($answer['results'][0]['rows'][0][0] ?? null) === '1');
}
sleep(1);
$is('nothing goes on behind', 0, (int) $root->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER = '$main->username' AND COMMAND <> 'Sleep'")->fetchColumn());
$answer = $sql($full, "SELECT REPEAT('x', 10000000), REPEAT('ä', 3000000) FROM many LIMIT 3");
$is('huge cells are cut', 2000, is_array($answer) && $answer['trouble'] === null ? mb_strlen($answer['results'][0]['rows'][0][0][0]) : $answer);

// History.
$is('history is private', 200, $ask($asker, 'GET', '/history'));
$is('own statements only', false, str_contains($content, 'hidden'));
$ask($full, 'GET', '/history');
$is('own statements', true, count($json()) > 5 && count($json()) <= 50);
$is('encrypted', false, str_contains((string) DB::table('dbplus_history')->where('user_id', $full->id)->value('text'), 'SELECT'));
$settings->setMany(['history' => 2]);
$sql($full, 'SELECT 1');
$sql($full, 'SELECT 2');
$sql($full, 'SELECT 1');
$ask($full, 'GET', '/history');
$is('only the last ones', ['SELECT 1', 'SELECT 2'], array_column($json(), 'text'));
$is('forget', [204, 200, 0], [$ask($full, 'DELETE', '/history'), $ask($full, 'GET', '/history'), count($json())]);
$settings->setMany(['history' => 50]);

// Out and back in.
$sql($full, "CREATE TABLE child (id INT PRIMARY KEY, parent INT, FOREIGN KEY (parent) REFERENCES many (id)); INSERT INTO child VALUES (1, 1), (2, NULL); CREATE TABLE empty_one (a INT); CREATE VIEW a_first AS SELECT * FROM looks; DELIMITER ;;\nCREATE TRIGGER keep BEFORE INSERT ON child FOR EACH ROW BEGIN IF NEW.parent = 77 THEN SET NEW.parent = 1; END IF; END;;\nCREATE PROCEDURE hello(IN n INT) BEGIN DECLARE i INT DEFAULT 0; my_loop:LOOP SET i = i + 1; IF i > n THEN LEAVE my_loop; END IF; END LOOP; SELECT 'done;' AS a; END;;\nDELIMITER ;");
$ask($full, 'POST', '/row', ['table' => $odd, 'values' => ['bin' => ['x' => ''], "we`ird, 'name'?" => $row["we`ird, 'name'?"], 'j' => '{"ä": "\\"\\\\ 🎉"}'] + $row]);
$sql($full, "UPDATE $quoted SET p = POINT(1.5, 2) WHERE n = 7; CREATE TABLE f (id INT PRIMARY KEY, a FLOAT, b DOUBLE, c TIMESTAMP NULL, d YEAR, e TIME, t VARCHAR(20) CHARACTER SET latin1); INSERT INTO f VALUES (1, 0.1, 0.1, '2026-06-01 12:00:00', 2026, '-12:30:00', 'é'), (2, 1e20, 1.7976931348623157e308, NULL, NULL, NULL, NULL)");
$print = function (Database $of) use ($root): array {
    $print = [];
    foreach ($root->query("SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$of->database' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_NUM) as [$name, $type]) {
        $q = '`'.$of->database.'`.`'.str_replace('`', '``', $name).'`';
        $rows = array_map('serialize', $root->query("SELECT * FROM $q")->fetchAll(PDO::FETCH_NUM));
        sort($rows);
        $made = $root->query(($type === 'VIEW' ? 'SHOW CREATE VIEW ' : 'SHOW CREATE TABLE ').$q)->fetch(PDO::FETCH_NUM)[1];
        $print[$name] = [count($rows), md5(implode("\n", $rows)), preg_replace(['/DEFINER=\S+ /', '/`'.preg_quote($of->database).'`\./'], '', $made)];
    }
    $print['*'] = $root->query("SELECT ROUTINE_NAME, ROUTINE_DEFINITION FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = '$of->database' ORDER BY 1")->fetchAll(PDO::FETCH_NUM);
    $print['**'] = $root->query("SELECT TRIGGER_NAME, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '$of->database' ORDER BY 1")->fetchAll(PDO::FETCH_NUM);

    return $print;
};
$was = $print($main);
$tasks = function () use ($ask, $json, $full): array {
    $ask($full, 'GET', '/tasks');

    return $json();
};
$upload = function (string $bytes, string $name = 'a.sql', int $part = 1000000) use ($ask, $json, $full, $tasks): mixed {
    if ($ask($full, 'POST', '/import', ['name' => $name, 'size' => strlen($bytes)]) !== 200) {
        return $json('message');
    }
    $id = $json('id');
    for ($at = 0; $at < strlen($bytes); $at += $part) {
        if ($ask($full, 'PUT', "/tasks/$id/part?at=$at", substr($bytes, $at, $part)) !== 200) {
            return $json('message') ?? 'part';
        }
    }
    if ($ask($full, 'POST', "/tasks/$id/start") !== 200) {
        return $json('message');
    }
    $task = array_find($tasks(), fn (array $one): bool => $one['id'] === $id);

    return $task['status'] === 'done' ? $task : $task['trouble'];
};
foreach ([false, true] as $gz) {
    $is('export', 200, $ask($full, 'POST', '/export', ['form' => 'sql', 'what' => 'both', 'gz' => $gz]));
    $task = $tasks()[0];
    $is('exported', ['done', null, []], [$task['status'], $task['trouble'], $task['left']]);
    $is('download', 200, $ask($full, 'GET', "/tasks/{$task['id']}/file"));
    $dump = $content;
    $is('not for a looker', 403, $ask($looker, 'GET', "/tasks/{$task['id']}/file"));
    $is('not for a stranger', 404, $ask($stranger, 'GET', "/tasks/{$task['id']}/file"));
    $base = Hashids::encode($second->id);
    $is('not under another database', 404, $ask($full, 'GET', "/tasks/{$task['id']}/file"));
    $is('empty first', 200, $ask($full, 'POST', '/empty', ['name' => $second->database]));
    $is('empty', 1 + 1, count($print($second)));
    $got = $upload($dump, $gz ? 'a.sql.gz' : 'a.sql', 70000);
    $is('import', true, is_array($got) ? $got['ran'] > 10 : $got);
    $is($gz ? 'the same after .sql.gz' : 'the same after .sql', $was, $print($second));
    $base = $mine;
}
$is('empty with a wrong name', 422, $ask($full, 'POST', '/empty', ['name' => $second->database]));
$is('main is whole', $was, $print($main));
$is('copy over it', 200, $ask($full, 'POST', '/copy', ['to' => Hashids::encode($second->id), 'first_empty' => false]));
$is('copied', ['done', null], [$tasks()[0]['status'], $tasks()[0]['trouble']]);
$is('the same after a copy', $was, $print($second));
$is('copy into itself', 422, $ask($full, 'POST', '/copy', ['to' => $base, 'first_empty' => false]));
$is('copy empties only with the name', 422, $ask($full, 'POST', '/copy', ['to' => Hashids::encode($second->id), 'first_empty' => true, 'name' => $main->database]));
$is('copy after emptying', 200, $ask($full, 'POST', '/copy', ['to' => Hashids::encode($second->id), 'first_empty' => true, 'name' => $second->database]));
$is('the same after that', $was, $print($second));
// As CSV.
$is('CSV of one', 200, $ask($full, 'POST', '/export', ['tables' => [$odd], 'form' => 'csv', 'what' => 'both', 'gz' => false]));
$task = $tasks()[0];
$ask($full, 'GET', "/tasks/{$task['id']}/file");
$file = fopen('php://memory', 'w+');
fwrite($file, $content);
rewind($file);
$lines = [];
while (($line = fgetcsv($file, escape: '')) !== false) {
    $lines[] = $line;
}
$is('CSV', [5, 14, true, "\u{FEFF}id"], [count($lines), count($lines[1]), in_array($row["we`ird, 'name'?"], array_column($lines, 1), true), $lines[0][0]]);
$is('CSV of several', 200, $ask($full, 'POST', '/export', ['form' => 'csv', 'what' => 'both', 'gz' => true]));
$task = $tasks()[0];
$ask($full, 'GET', "/tasks/{$task['id']}/file");
file_put_contents('/tmp/dbplus.zip', $content);
$zip = new ZipArchive;
$zip->open('/tmp/dbplus.zip');
$is('a file for each table', 7, $zip->numFiles);
$zip->close();
unlink('/tmp/dbplus.zip');
$is('three files are kept', 3, Task::query()->where(['database_id' => $main->id, 'kind' => 'export'])->count());
$is('nothing to write', 422, $ask($full, 'POST', '/export', ['tables' => ['nope'], 'form' => 'sql', 'what' => 'both', 'gz' => false]));

// Files that are wrong, and what others write.
$base = Hashids::encode($second->id);
$ask($full, 'POST', '/empty', ['name' => $second->database]);
$is('a mistake names its line', "Stopped at line 5. Everything before it is saved. This table does not exist.", mb_substr((string) $upload("CREATE TABLE a (b INT);\n\nINSERT INTO a VALUES (1);\nINSERT INTO a VALUES (2);\nINSERT INTO nope\nVALUES (1);\nINSERT INTO a VALUES (3);\n"), 0, 76));
$is('and what came before is there', '2', $sql($full, 'SELECT COUNT(*) FROM a')['results'][0]['rows'][0][0]);
foreach (['UTF-16' => ["\xff\xfeS\0E\0", 'UTF-16'], 'zip' => ["PK\x03\x04aaaa", 'Unpack'], 'broken gz' => ["\x1f\x8bnothing at all here", 'broken'], 'half a gz' => [substr((string) gzencode(str_repeat('SELECT 1;', 9999).random_bytes(500)), 0, 300), 'broken'], 'nothing' => ["-- only\n", 'nothing'], 'charset' => ["SET NAMES gbk;\n", 'gbk'], 'forbidden' => ["SELECT 1;\nLOAD DATA INFILE 'x' INTO TABLE a;", 'line 2'], 'open quote' => ["INSERT INTO a VALUES ('", 'line 1'], 'password' => ["CREATE PROCEDURE p() ALTER USER CURRENT_USER() IDENTIFIED BY 'x';", 'ALTER USER']] as $name => [$bytes, $want]) {
    $got = $upload($bytes);
    $is("file: $name", true, is_string($got) && str_contains($got, $want) ? true : $got);
}
$got = $upload(gzencode("CREATE TABLE twice (a INT);\n").gzencode("INSERT INTO twice VALUES (1);\n")."\0\0");
$is('two packed files in one', 2, is_array($got) ? $got['ran'] : $got);
$got = $upload("\xef\xbb\xbfCREATE DATABASE `x`;\nUSE `x`;\nSTART TRANSACTION;\nSET autocommit=0;\nSET @@GLOBAL.GTID_PURGED='';\nLOCK TABLES a WRITE;\nINSERT INTO a VALUES (4);\nUNLOCK TABLES;\nCOMMIT;\nGRANT ALL ON *.* TO x;\n");
$is('what has no place is left out', [1, 9], is_array($got) ? [$got['ran'], $got['skipped']] : $got);
$is('too large', true, (function () use ($ask, $full, $settings, $json): bool {
    $settings->setMany(['import_megabytes' => 1]);
    $code = $ask($full, 'POST', '/import', ['name' => 'a.sql', 'size' => 1024 * 1024 + 1]);
    $settings->setMany(['import_megabytes' => 512]);

    return $code === 422 && str_contains($json('message'), 'too large');
})());
$is('unpacked too large', true, (function () use ($settings, $upload): bool {
    $settings->setMany(['import_megabytes' => 1]);
    $got = $upload((string) gzencode(str_repeat('-- '.str_repeat('a', 97), 100000), 9));
    $settings->setMany(['import_megabytes' => 512]);

    return is_string($got) && str_contains($got, 'Unpacked');
})());
// Parts out of order, too much, of somebody else.
$ask($full, 'POST', '/import', ['name' => '../../x/<b>.sql', 'size' => 10]);
$id = $json('id');
$is('name without folders', '<b>.sql', Task::query()->find($id)->name);
$is('wrong place', [409, 0], [$ask($full, 'PUT', "/tasks/$id/part?at=5", 'abc'), $json('at')]);
$is('too much', 422, $ask($full, 'PUT', "/tasks/$id/part?at=0", 'abcdefghijk'));
$is('a part', [200, 3], [$ask($full, 'PUT', "/tasks/$id/part?at=0", 'abc'), $json('at')]);
$is('not complete', 422, $ask($full, 'POST', "/tasks/$id/start"));
$is('somebody else', 404, $ask($admin, 'PUT', "/tasks/$id/part?at=3", 'abc'));
$is('give it up', 204, $ask($full, 'DELETE', "/tasks/$id"));
$is('its folder is gone', false, is_dir(Task::root()."/$id"));

// Work in many parts: every part ends at once.
$sql($full, 'DROP TABLE IF EXISTS a');
$parts = 0;
$lines = "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\nSET @word = 'kept';\nCREATE TABLE a (id INT AUTO_INCREMENT PRIMARY KEY, w VARCHAR(20));\nINSERT INTO a VALUES (0, @word);\n";
foreach (range(1, 60) as $n) {
    $lines .= "INSERT INTO a (w) VALUES ('x$n;');\n";
}
$task = Task::query()->create(['server_id' => $server->id, 'database_id' => $second->id, 'user_id' => $full->id, 'kind' => 'import', 'status' => 'running', 'name' => 'parts.sql', 'total' => strlen($lines), 'about' => []]);
file_put_contents($task->file('in'), $lines);
do {
    $parts++;
    $done = (new Databases\Import($task->fresh(), $second))->go(0);
} while (! $done && $parts < 500);
$is('an import in many parts', [true, [61, 61, 0]], [$parts > 50, $root->query("SELECT COUNT(*), COUNT(DISTINCT w), MIN(id) FROM `$second->database`.a")->fetch(PDO::FETCH_NUM)]);
$is('variables live on', 'kept', $root->query("SELECT w FROM `$second->database`.a WHERE id = 0")->fetchColumn());
$task->fresh()->note(['open' => true]);
$is('a cut off part is not repeated', true, str_contains((string) (function () use ($task, $second): string {
    try {
        (new Databases\Import($task->fresh(), $second))->go(0);
    } catch (Throwable $error) {
        return $error->getMessage();
    }

    return '';
})(), 'cut off'));
$task->fresh()->clear();
$task->delete();
$base = $mine;
$task = Task::query()->create(['server_id' => $server->id, 'database_id' => $main->id, 'user_id' => $full->id, 'kind' => 'export', 'status' => 'running', 'name' => 'parts.sql.gz', 'total' => 1, 'about' => ['tables' => ['two', 'many', 'nokey'], 'form' => 'sql', 'what' => 'both', 'gz' => true, 'all' => false]]);
for ($parts = 1; $parts < 200 && ! (new Databases\Export($task->fresh(), $main))->go(microtime(true) + 0.03); $parts++) {
}
$text = '';
$packed = gzopen($task->file('out'), 'rb');
while (! gzeof($packed)) {
    $text .= gzread($packed, 1024 * 1024);
}
preg_match_all("/\((\d+),'word \d+'\)/", $text, $found);
$is("an export in $parts parts", [4000, 4000, 1], [count($found[1]), count(array_unique($found[1])), substr_count($text, 'SET SQL_MODE=@OLD_SQL_MODE')]);
$task->fresh()->clear();
$task->delete();

// One thing at a time, stopping, and switches.
$task = Task::query()->create(['server_id' => $server->id, 'database_id' => $main->id, 'user_id' => $full->id, 'kind' => 'export', 'status' => 'waiting', 'name' => 'x', 'total' => 1, 'about' => ['tables' => ['two']]]);
$is('already working', 409, $ask($full, 'POST', '/export', ['form' => 'sql', 'what' => 'both', 'gz' => false]));
$is('stop needs the right', 403, $ask($looker, 'DELETE', "/tasks/$task->id"));
$is('stop', 204, $ask($full, 'DELETE', "/tasks/$task->id"));
Work::dispatch($task->id);
$is('stopped', 'stopped', $task->fresh()->status);
$settings->setMany(['change_on' => false]);
$is('switched off', [403, 'The owner of this panel has switched this off.'], [$ask($admin, 'POST', '/row', ['table' => 'nokey', 'values' => ['a' => '1']]), $json('errors.0.detail')]);
$is('switched off for SQL, too', 'The owner of this panel has switched this off.', $sql($full, 'DELETE FROM nokey'));
$settings->setMany(['change_on' => true, 'hosts_off' => [$host->name]]);
$is('host switched off', 403, $ask($admin, 'GET', '/tables'));
$settings->setMany(['hosts_off' => []]);

// phpMyAdmin.
$secret = Str::random(40);
$settings->setMany(['pma_address' => 'https://db.example.test/byteprint-signon.php']);
$settings->setSecret('pma_key', $secret);
$is('a ticket', 200, $ask($full, 'POST', '/open'));
$is('no password in it', false, str_contains($content, Crypt::decrypt($main->password)) || str_contains($content, $secret));
$ticket = $json('ticket');
$redeem = fn (string $ticket, string $key): int => $ask(null, 'GET', '//extensions/databases-plus/signon', [], ['HTTP_AUTHORIZATION' => "Bearer $key", 'HTTP_X_TICKET' => $ticket]);
$is('wrong key', 403, $redeem($ticket, 'x'));
$is('no key', 403, $redeem($ticket, ''));
$is('wrong ticket', 410, $redeem('x', $secret));
$is('redeemed', [200, $main->username], [$redeem($ticket, $secret), $json('user')]);
$is('only once', 410, $redeem($ticket, $secret));
$ask($full, 'POST', '/open');
$ticket = $json('ticket');
Subuser::query()->where('user_id', $full->id)->first()->update(['permissions' => ['database.read', 'ext.databases-plus.open']]);
$is('right taken in between', 403, $redeem($ticket, $secret));

// What the log says.
$log = ActivityLog::query()->whereHas('subjects', fn ($query) => $query->where('subject_id', $server->id)->where('subject_type', $server->getMorphClass()))->where('event', 'like', 'server:databases.%')->get();
$is('log', true, $log->count() > 50);
$events = $log->pluck('event')->unique()->sort()->values()->all();
$texts = Illuminate\Support\Arr::dot(require '/app/extensions/databases-plus/resources/activity/en/activity.php');
// The panel itself has to find them, in the language of the person.
$is('the panel knows the words', ['Changed a row of :table in :name', 'Zeile von :table in :name geändert'], [__('activity.server.databases.row.change'), __('activity.server.databases.row.change', locale: 'de')]);
$is('every event has words', [], array_values(array_diff(array_map(fn (string $event): string => str_replace(':', '.', $event), $events), array_keys($texts))));
$all = $log->map(fn (ActivityLog $one): string => (string) $one->properties->toJson())->implode("\n");
$is('no data in the log', false, str_contains($all, 'word 1') || str_contains($all, 'DROP TABLE t') || str_contains($all, 'مرحبا') || str_contains($all, Crypt::decrypt($main->password)));
// A password that was changed behind the panel, and connections from somewhere else only.
$good = $main->password;
$main->forceFill(['password' => Crypt::encrypt('wrong')])->save();
$is('wrong password', [422, false], [$ask($admin, 'GET', '/tables'), str_contains($content, $main->username)]);
$main->forceFill(['password' => $good, 'remote' => '10.9.8.7'])->save();
$old = $host->port;
$host->forceFill(['port' => 1])->save();
$is('no answer', [422, 'The host of this database does not answer.'], [$ask($admin, 'GET', '/tables'), $json('message')]);
$host->forceFill(['port' => $old])->save();
$main->forceFill(['remote' => '%'])->save();
Artisan::call('databases-plus:clean');
$is('works again', 200, $ask($admin, 'GET', '/tables'));
