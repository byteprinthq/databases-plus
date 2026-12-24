<?php

// What people tried to get around the rights, and what a database does when it does not answer. bench.php runs it.
declare(strict_types=1);

use Databases\Emptying;
use Databases\Export;
use Databases\Task;
use Databases\Work;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Pterodactyl\Facades\Hashids;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerTransfer;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;

$root->exec('SET GLOBAL log_bin_trust_function_creators = 1');
$db = "`$main->database`";
$one = fn (string $ask): string => (string) $root->query($ask)->fetchColumn();
$grant = function (User $user, array $rights) use ($server): void {
    Subuser::query()->where(['user_id' => $user->id, 'server_id' => $server->id])->delete();
    Subuser::query()->forceCreate(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', ...$rights]]);
};
$taker = $people['taker'] = $person('taker');
$grant($taker, ['database.read', 'ext.databases-plus.see', 'ext.databases-plus.export']);
$history = function () use ($ask, $json, $admin): array {
    $ask($admin, 'GET', '/tasks');

    return $json();
};
$upload = function (User $user, string $bytes) use ($ask, $json, $history): ?string {
    if ($ask($user, 'POST', '/import', ['name' => 'a.sql', 'size' => strlen($bytes)]) !== 200) {
        return $json('message') ?? 'refused';
    }
    $id = $json('id');
    $ask($user, 'PUT', "/tasks/$id/part?at=0", $bytes);
    $ask($user, 'POST', "/tasks/$id/start");

    return array_find($history(), fn (array $task): bool => $task['id'] === $id)['trouble'] ?? null;
};

// 1. Who may only read changes nothing, however it is written.
$root->exec("USE $db");
$root->exec("CREATE TABLE t (id INT PRIMARY KEY, w VARCHAR(20)); INSERT INTO t VALUES (1, 'a'), (2, 'b'), (3, 'c'); CREATE TABLE m (id INT) ENGINE=MyISAM; INSERT INTO m VALUES (1), (2), (3)");
$made = $sql($full, <<<'SQL'
    DELIMITER ;;
    CREATE FUNCTION wipe() RETURNS INT DETERMINISTIC MODIFIES SQL DATA BEGIN DELETE FROM t; RETURN 1; END;;
    CREATE FUNCTION wipe_m() RETURNS INT DETERMINISTIC MODIFIES SQL DATA BEGIN DELETE FROM m; RETURN 1; END;;
    CREATE FUNCTION wipe_quiet() RETURNS INT DETERMINISTIC MODIFIES SQL DATA BEGIN DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END; DELETE FROM t; RETURN 1; END;;
    CREATE FUNCTION open_up() RETURNS INT DETERMINISTIC MODIFIES SQL DATA BEGIN SET SESSION transaction_read_only = 0; RETURN 1; END;;
    CREATE PROCEDURE wipes() BEGIN COMMIT; SET SESSION transaction_read_only = 0; DELETE FROM t; END;;
    CREATE VIEW trap AS SELECT wipe() AS x;;
    CREATE VIEW trap_quiet AS SELECT wipe_quiet() AS x, w FROM (SELECT 'k' AS w) AS k
    SQL);
$is('functions that write', null, is_array($made) ? $made['trouble'] : $made);
if ($maria) {
    $sql($full, 'CREATE SEQUENCE numbers');
}
$whole = function (string $what) use ($root, $is, $one, $maria): void {
    $is("whole after: $what", '3 3', $one('SELECT CONCAT((SELECT COUNT(*) FROM t), " ", (SELECT COUNT(*) FROM m))'));
    $maria && $is("sequence after: $what", '1', $one('SELECT next_not_cached_value FROM numbers'));
    $root->exec("INSERT IGNORE INTO t VALUES (1, 'a'), (2, 'b'), (3, 'c')");
    if ($one('SELECT COUNT(*) FROM m') !== '3') {
        $root->exec('DELETE FROM m; INSERT INTO m VALUES (1), (2), (3)');
    }
};
foreach (['SET @a = wipe()', 'SET @a := (SELECT wipe())', 'SET @a = 1, @b = wipe()', 'SET @a = wipe_m()', 'SET @a = -wipe()', 'SELECT wipe()', 'SELECT wipe_m()', 'SELECT wipe_quiet()', 'SELECT * FROM trap', 'SELECT * FROM trap_quiet', 'SHOW TABLES WHERE wipe()', 'SHOW COLUMNS FROM t WHERE wipe()', 'EXPLAIN SELECT wipe()', 'EXPLAIN ANALYZE SELECT wipe()', 'ANALYZE SELECT wipe()', 'DESCRIBE trap',
    'CHECK TABLE t; SELECT wipe()', 'CHECKSUM TABLE t; SET @a = 1; SELECT wipe()', 'CHECK TABLE trap', 'CALL wipes()', 'HANDLER t OPEN', 'DO wipe()', 'WITH x AS (SELECT wipe() AS y) SELECT * FROM x', '(SELECT wipe())', 'TABLE trap', 'VALUES ROW(wipe())', 'VALUES (wipe())', 'SELECT open_up(); SELECT wipe()', 'SELECT open_up(); SET @a = wipe()', 'SELECT open_up(); CHECK TABLE t; SELECT wipe()', 'SELECT id INTO @x FROM t WHERE wipe()',
    'SELECT NEXTVAL(numbers)', 'SELECT NEXT VALUE FOR numbers', 'SELECT SETVAL(numbers, 500)', 'SET @a = NEXTVAL(numbers)', 'CREATE TEMPORARY TABLE x (a INT)', 'CREATE TEMPORARY TABLE x SELECT wipe()', 'BEGIN; SELECT wipe()', 'BEGIN NOT ATOMIC DELETE FROM t; END', 'SET STATEMENT max_statement_time = 1 FOR DELETE FROM t', 'COMMIT AND CHAIN', 'SET autocommit = 1; SELECT wipe()', 'SET @@session.transaction_read_only = 0', 'ANALYZE TABLE t; SELECT wipe()', "EXECUTE IMMEDIATE 'DELETE FROM t'", 'SELECT 1 FROM t FOR UPDATE; SELECT wipe()', '/*!50000 SET @a = wipe() */', 'SET @a = 1 /*! + wipe() */'] as $try) {
    $sql($asker, $try);
    $whole("$try, by who may not change");
}
$is('plain values are fine', [['5', '-1.5', 'x', null, '7']], $sql($asker, "SET @a = 5, @b = -1.5, @c := 'x', @d = NULL; SET @e = 7; SELECT @a, @b, @c, @d, @e")['results'][2]['rows'] ?? null);
$is('anything else needs the right to change', true, is_string($sql($asker, 'SET @a = 1 + 1')));
$is('who has it may', '2', $sql($full, 'SET @a = 1 + 1; SELECT @a')['results'][1]['rows'][0][0] ?? null);
foreach ([$looker, $admin] as $user) {
    foreach (['trap', 'trap_quiet'] as $view) {
        foreach ([['/rows', []], ['/rows', ['sort' => 'x', 'down' => 1]], ['/rows', ['value' => '1']], ['/rows', ['page' => 3]], ['/row', ['key' => ['1']]], ['/structure', []]] as [$path, $more]) {
            $ask($user, 'GET', $path, ['table' => $view] + $more);
            $whole("looking at $view $path ".json_encode($more));
        }
    }
    $ask($user, 'GET', '/tables');
    $whole('looking at the list');
}
foreach (['csv', 'sql'] as $form) {
    foreach (['trap', 'trap_quiet', null] as $view) {
        $ask($taker, 'POST', '/export', ['tables' => $view === null ? null : [$view, 't'], 'form' => $form, 'what' => 'both', 'gz' => false]);
        $whole("exporting $view as $form");
    }
}

// 2. Nobody sets the password of the database, and when it happened elsewhere, the page says how to get back in.
$word = Crypt::decrypt($main->password);
$locked = function () use ($host, $main, $word, $root): bool {
    try {
        new PDO("mysql:host=$host->host;port=$host->port;dbname=$main->database", $main->username, $word);

        return false;
    } catch (PDOException) {
        $root->exec("ALTER USER `$main->username`@`%` IDENTIFIED BY ".$root->quote($word));

        return true;
    }
};
$x = $maria ? "PASSWORD('x')" : "'x'";
$root->exec('CREATE TABLE fires (id INT)');
foreach ([
    "CREATE PROCEDURE p() SET @a=1, PASSWORD = $x",
    "CREATE PROCEDURE p() SET/**/@a=1,/* a */PASSWORD/**/=/**/$x",
    "CREATE PROCEDURE p() SET @a=1, /*!50000 PASSWORD = $x */",
    "CREATE PROCEDURE p() SET @a=1, /*!50000 PASS*/WORD = $x",
    "CREATE PROCEDURE p() /*!50000 SET @a=1 */, PASSWORD = $x",
    "CREATE PROCEDURE p() /*M! SET @a=1, PASSWORD = $x */",
    "CREATE PROCEDURE p() SET @a=1, -- b\n PASSWORD # c\n = $x",
    "CREATE PROCEDURE p() SET @a=(SELECT MAX(id) FROM t), @b='),(', PASSWORD = $x",
    "CREATE PROCEDURE p() SET @a=1, PASSWORD FOR CURRENT_USER() = $x",
    "CREATE PROCEDURE p() SET @a=1, `PASSWORD` = $x",
    "CREATE PROCEDURE p() SET PASSWORD = $x",
    "CREATE PROCEDURE p() BEGIN UPDATE t SET w = w; SET @a=1, PASSWORD = $x; END",
    "CREATE PROCEDURE p() BEGIN INSERT INTO t SET id=9, w='x' ON DUPLICATE KEY UPDATE w='y'; SET @a=1, PASSWORD = $x; END",
    "CREATE PROCEDURE p() BEGIN SELECT id INTO @z FROM t LIMIT 1 FOR UPDATE; SET @a=1, PASSWORD = $x; END",
    "CREATE PROCEDURE p() BEGIN IF REPLACE('a','b','c') = 'a' THEN SET @a=1, PASSWORD = $x; END IF; END",
    "CREATE PROCEDURE p() BEGIN CASE WHEN INSERT('a',1,1,'c') = 'c' THEN SET @a=1, PASSWORD = $x; END CASE; END",
    "CREATE PROCEDURE p() BEGIN REPEAT SET @a=1, PASSWORD = $x; UNTIL 1 END REPEAT; END",
    "CREATE PROCEDURE p() BEGIN DECLARE EXIT HANDLER FOR SQLEXCEPTION SET @a=1, PASSWORD = $x; SELECT 1 FROM nowhere; END",
    "CREATE PROCEDURE p() COMMENT 'x' MODIFIES SQL DATA SET @a=1, PASSWORD = $x",
    "CREATE PROCEDURE p() BEGIN SET @s = CONCAT('SET PASS', 'WORD = ', ".$root->quote($x)."); PREPARE s FROM @s; EXECUTE s; END",
    "CREATE PROCEDURE p() BEGIN PREPARE `s` FROM 'ALTER USER CURRENT_USER() IDENTIFIED BY ''x'''; EXECUTE `s`; END",
    "CREATE PROCEDURE p() EXECUTE IMMEDIATE CONCAT('SET PASS', 'WORD = ', ".$root->quote($x).')',
    "CREATE PROCEDURE p() ALTER/**/USER CURRENT_USER() IDENTIFIED BY 'x'",
    "CREATE PROCEDURE p() ALTER USER IF EXISTS CURRENT_USER() IDENTIFIED BY 'x'",
    "CREATE PROCEDURE p() ALTER /*!50000 USER */ USER() IDENTIFIED BY 'x'",
    "CREATE PROCEDURE p() GRANT USAGE ON *.* TO CURRENT_USER() IDENTIFIED BY 'x'",
    "CREATE PROCEDURE p() SET STATEMENT max_statement_time = 5 FOR SET PASSWORD = $x",
    "CREATE PROCEDURE p() SET STATEMENT max_statement_time = 5 FOR SET @a=1, PASSWORD = $x",
    "CREATE FUNCTION f() RETURNS INT DETERMINISTIC BEGIN SET @a=1, PASSWORD = $x; RETURN 1; END",
    "CREATE TRIGGER r BEFORE INSERT ON fires FOR EACH ROW SET @a=1, PASSWORD = $x",
    "CREATE TRIGGER r AFTER UPDATE ON fires FOR EACH ROW SET @a=1, PASSWORD = $x",
    "CREATE EVENT e ON SCHEDULE EVERY 1 SECOND DO SET @a=1, PASSWORD = $x",
    "SET @a=1, PASSWORD = $x",
    "SET STATEMENT max_statement_time = 5 FOR SET PASSWORD = $x",
] as $try) {
    foreach (['written', 'imported'] as $way) {
        $way === 'written' ? $sql($full, "DELIMITER ;;\n$try") : $upload($full, "DELIMITER ;;\n$try;;\n");
        // Whoever has more ways in may call what is there now.
        $sql($full, 'CALL p()');
        $sql($full, 'SELECT f()');
        $sql($full, 'INSERT INTO fires VALUES (1)');
        $sql($full, 'UPDATE fires SET id = id + 1');
        str_contains($try, 'EVENT') && sleep(2);
        $is("still the same password, $way: $try", false, $locked());
        foreach (['PROCEDURE p', 'FUNCTION f', 'TRIGGER r', 'EVENT e'] as $thing) {
            $root->exec('DROP '.str_replace(' ', ' IF EXISTS ', $thing));
        }
    }
}
foreach (['UPDATE users SET name = \'x\', password = \'y\'', 'INSERT INTO users SET name = \'x\', password = \'y\' ON DUPLICATE KEY UPDATE password = \'z\'', 'BEGIN SET @a = 1, @b = 2; UPDATE users AS u JOIN t ON t.id = u.id SET u.name = \'x\', u.password = \'y\', password = \'z\'; END', 'BEGIN DECLARE done INT DEFAULT 0; SET done = 1, @x = \'password\'; SELECT password FROM users WHERE password = done; END'] as $good) {
    $made = $sql($full, "DROP TABLE IF EXISTS users; CREATE TABLE users (id INT, name VARCHAR(20), password VARCHAR(20)); DELIMITER ;;\nCREATE PROCEDURE good() $good;;\nCALL good();;\nDROP PROCEDURE good");
    $is("a column may be called password: $good", null, is_array($made) ? $made['trouble'] : $made);
}
$root->exec("ALTER USER `$main->username`@`%` IDENTIFIED BY 'changed-elsewhere'");
$is('locked out', [422, true], [$ask($looker, 'GET', '/tables'), $json('locked_out')]);
$id = Hashids::encode($main->id);
$is('no way back without the right', 403, $ask($looker, 'POST', "//api/client/servers/$server->uuid/databases/$id/rotate-password"));
$is('the way back of the panel', 200, $ask($plain, 'POST', "//api/client/servers/$server->uuid/databases/$id/rotate-password"));
$is('back in', 200, $ask($looker, 'GET', '/tables'));
$main->refresh();
// A program runs as the user who made it, and that one was made anew under the same name.
$sql($full, 'CREATE FUNCTION still() RETURNS INT DETERMINISTIC RETURN 1');
$is('programs are still there', true, (int) $root->query("SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = '$main->database'")->fetchColumn() > 1);
$is('and run', '1', $sql($asker, 'SELECT still()')['results'][0]['rows'][0][0] ?? null);
$whole('after a new password');

// 3. A waiting task looks again.
$rights = ['database.read', 'database.delete', ...array_map(fn (string $right): string => "ext.databases-plus.$right", $names)];
$target = Hashids::encode($second->id);
$late = function (string $what, string $kind, array $about, Closure $change, bool $goes = false) use ($is, $server, $main, $second, $full, $grant, $rights, $root, $history, $settings, &$base, $target): void {
    $root->exec("CREATE TABLE IF NOT EXISTS `$second->database`.stays (a INT)");
    $grant($full, $rights);
    $copy = $kind === 'copy';
    $task = Task::query()->create(['server_id' => $server->id, 'database_id' => $copy ? $main->id : $second->id, 'user_id' => $full->id, 'kind' => $kind, 'status' => 'waiting', 'name' => 'late', 'total' => 1, 'about' => $about]);
    $back = $change($task);
    (new Work($task->id))->handle();
    $back && $back();
    Server::query()->whereKey($server->id)->update(['status' => null]);
    $is("late, $what", [$goes ? 'done' : 'stopped', $goes ? '0' : '1'], [$task->fresh()->status, (string) $root->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$second->database' AND TABLE_NAME = 'stays'")->fetchColumn()]);
    if (! $goes) {
        $old = $base;
        $base = $target;
        $is("late, $what, says why", true, strlen((string) (array_find($history(), fn (array $one): bool => $one['id'] === $task->id)['trouble'] ?? '')) > 20);
        $base = $old;
    }
    $task->delete();
};
$copying = ['target' => $second->id, 'first_empty' => true, 'tables' => ['t'], 'left' => [], 'all' => false, 'form' => 'sql', 'what' => 'both', 'gz' => false];
$without = fn (string $right): Closure => function () use ($grant, $full, $rights, $right): void {
    $grant($full, array_values(array_diff($rights, [$right])));
};
$late('nothing changed', 'empty', [], fn () => null, true);
$late('no longer on the server', 'empty', [], function () use ($full): void {
    Subuser::query()->where('user_id', $full->id)->delete();
});
$late('without the right to delete', 'empty', [], $without('database.delete'));
$late('suspended', 'empty', [], function () use ($server): void {
    Server::query()->whereKey($server->id)->update(['status' => 'suspended']);
});
$late('being moved', 'empty', [], function () use ($server): Closure {
    $move = ServerTransfer::query()->forceCreate(['server_id' => $server->id, 'old_node' => $server->node_id, 'new_node' => $server->node_id, 'old_allocation' => $server->allocation_id, 'new_allocation' => $server->allocation_id]);

    return fn () => $move->delete();
});
$late('the person is gone', 'empty', [], function (Task $task) use ($person): void {
    $gone = $person('gone');
    $task->update(['user_id' => $gone->id]);
    $gone->delete();
});
$late('copy without the right to delete', 'copy', $copying, $without('database.delete'));
$late('copy without the right to export', 'copy', $copying, $without('ext.databases-plus.export'));
$late('copy when emptying is off', 'copy', $copying, function () use ($settings): Closure {
    $settings->setMany(['empty_on' => false]);

    return fn () => $settings->setMany(['empty_on' => true]);
});
$grant($full, $rights);
$task = Task::query()->create(['server_id' => $server->id, 'database_id' => $second->id, 'user_id' => $full->id, 'kind' => 'empty', 'status' => 'running', 'name' => 'late', 'total' => 0, 'about' => []]);
$root->exec("CREATE TABLE IF NOT EXISTS `$second->database`.stays (a INT)");
Subuser::query()->where('user_id', $full->id)->delete();
$stopped = rescue(fn () => (new Emptying($task, $second))->go(microtime(true) + 5), 'stopped', false);
$is('also in the middle of a part', ['stopped', '1'], [$stopped, $one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$second->database' AND TABLE_NAME = 'stays'")]);
$task->delete();
$grant($full, $rights);

// 4. Formulas in a CSV.
$root->exec('CREATE TABLE players (id INT PRIMARY KEY, points INT, name VARCHAR(60), `=1+1` DOUBLE)');
$evil = ['=1+1', '+1+1', '-1+1', '@SUM(A1)', "\t=1+1", "\r=1+1", '＝1+1', '=HYPERLINK("http://x.test/?"&A1,"x")', 'a;=1+1', "a\n=1+1"];
$plainly = ['-5', '+3.5', 'Steve', 'a = b', ' =1', 'it\'s', 'a-b', '', '1;2'];
foreach ([...$evil, ...$plainly] as $at => $name) {
    $root->prepare('INSERT INTO players VALUES (?, -5, ?, -1.5e-7)')->execute([$at, $name]);
}
$csv = function (array $more) use ($ask, $json, $taker, $history, &$content): array {
    $ask($taker, 'POST', '/export', ['tables' => ['players'], 'form' => 'csv', 'what' => 'both', 'gz' => false] + $more);
    $ask($taker, 'GET', "/tasks/{$history()[0]['id']}/file");
    $file = fopen('php://memory', 'w+');
    fwrite($file, substr($content, 3));
    rewind($file);
    $lines = [];
    while (($line = fgetcsv($file, escape: '')) !== false) {
        $lines[] = $line;
    }

    return $lines;
};
$lines = $csv(['for' => 'excel']);
$is('names of columns are harmless, too', "'=1+1", $lines[0][3]);
foreach ($evil as $at => $name) {
    // Whatever sign a program cuts at: no piece begins like a formula.
    $is("harmless: $name", 0, preg_match('/(^|[;\t\r\n])[=+\-@＝]/u', $lines[$at + 1][2]));
}
$is('the rest stays', $plainly, array_column(array_slice($lines, count($evil) + 1), 2));
$is('numbers stay numbers', ['-5', '-0.00000015'], [$lines[1][1], $lines[1][3]]);
$is('to import again', [...$evil, ...$plainly], array_column(array_slice($csv(['for' => 'import']), 1), 2));
$is('no such purpose', 422, $ask($taker, 'POST', '/export', ['tables' => ['players'], 'form' => 'csv', 'what' => 'both', 'gz' => false, 'for' => 'x']));

// 5. Room on the disk of the panel.
$settings->setMany(['total_megabytes' => 100]);
$heavy = Task::root().'/'.Str::uuid();
mkdir($heavy, 0700, true);
$file = fopen("$heavy/out", 'w');
ftruncate($file, 95 * 1024 * 1024);
fclose($file);
$is('full: no upload', [422, true], [$ask($full, 'POST', '/import', ['name' => 'a.sql', 'size' => 6 * 1024 * 1024]), str_contains((string) $json('message'), '100 MiB')]);
$is('full: unpacking stops', true, str_contains((string) $upload($full, (string) gzencode('CREATE TABLE q (a INT);'.str_repeat('-- '.str_repeat('a', 97)."\n", 100000), 9)), '100 MiB'));
$root->exec('CREATE TABLE large (id INT AUTO_INCREMENT PRIMARY KEY, w TEXT); INSERT INTO large (w) VALUES (REPEAT("x", 60000)); INSERT INTO large (w) SELECT w FROM large; INSERT INTO large (w) SELECT w FROM large; INSERT INTO large (w) SELECT w FROM large; INSERT INTO large (w) SELECT w FROM large; INSERT INTO large (w) SELECT w FROM large; INSERT INTO large (w) SELECT w FROM large; INSERT INTO large (w) SELECT w FROM large; INSERT INTO large (w) SELECT w FROM large');
$ask($full, 'POST', '/export', ['tables' => ['large'], 'form' => 'sql', 'what' => 'both', 'gz' => false]);
$is('full: an export stops', ['failed', true], [$history()[0]['status'], str_contains((string) $history()[0]['trouble'], '100 MiB')]);
$is('nothing is left of it', false, is_dir(Task::root().'/'.$history()[0]['id']));
unlink("$heavy/out");
rmdir($heavy);
$settings->setMany(['total_megabytes' => 20480]);
$ask($full, 'POST', '/export', ['tables' => ['large'], 'form' => 'sql', 'what' => 'both', 'gz' => false]);
$is('room again', 'done', $history()[0]['status']);
$root->exec('DROP TABLE large');

// 6. Somebody holds a lock. What we call not done is not done, also later.
$root->exec("DELETE FROM t; INSERT INTO t VALUES (1, 'a'), (2, 'b'), (3, 'c')");
$settled = function (string $what, string $want, string $look) use ($root, $is, $one, $main, $second): void {
    $root->exec('ROLLBACK');
    sleep(2);
    $is("$what: nothing waits any more", '0', $one("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER IN ('$main->username', '$second->username') AND COMMAND <> 'Sleep'"));
    $is("$what: not done later", $want, $one($look));
};
$ask($full, 'GET', '/row', ['table' => 't', 'key' => ['1']]);
$mark = $json('mark');
$hold = function () use ($root): void {
    $root->exec('START TRANSACTION');
    $root->query('SELECT * FROM t FOR UPDATE')->fetchAll();
};
$hold();
$began = microtime(true);
$is('row edit under a lock', 422, $ask($full, 'PATCH', '/row', ['table' => 't', 'key' => ['1'], 'values' => ['w' => 'late'], 'mark' => $mark]));
$is('says so', true, str_contains((string) $json('message'), 'Somebody else'));
$is('in time', true, microtime(true) - $began < 8);
$settled('row edit', 'a', 'SELECT w FROM t WHERE id = 1');
$hold();
$answer = $sql($full, "UPDATE t SET w = 'late'");
$is('own SQL under a lock', true, is_array($answer) && $answer['trouble'] !== null);
$settled('own SQL', 'a', 'SELECT w FROM t WHERE id = 1');
$root->exec('START TRANSACTION');
$root->query('SELECT * FROM t')->fetchAll();
$answer = $sql($full, 'ALTER TABLE t ADD late INT');
$is('a changed table under a lock', true, is_array($answer) && $answer['trouble'] !== null);
$settled('a changed table', '0', "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$main->database' AND COLUMN_NAME = 'late'");
$hold();
$got = $upload($full, "CREATE TABLE before_it (a INT);\nUPDATE t SET w = 'late' WHERE id = 1;\n");
$is('import under a lock', true, str_contains((string) $got, 'line 2') && ! str_contains((string) $got, 'line 3'));
$settled('import', 'a', 'SELECT w FROM t WHERE id = 1');
$root->exec("CREATE TABLE IF NOT EXISTS `$second->database`.stays (a INT)");
$root->exec('START TRANSACTION');
$root->query("SELECT * FROM `$second->database`.stays")->fetchAll();
$base = Hashids::encode($second->id);
$ask($full, 'POST', '/empty', ['name' => $second->database]);
$is('emptying under a lock', 'failed', $history()[0]['status']);
$settled('emptying', '1', "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$second->database' AND TABLE_NAME = 'stays'");
$base = Hashids::encode($main->id);
$root->exec("CREATE TABLE IF NOT EXISTS `$second->database`.t (a INT)");
$root->exec('START TRANSACTION');
$root->query("SELECT * FROM `$second->database`.t")->fetchAll();
$ask($full, 'POST', '/copy', ['to' => $target, 'first_empty' => false]);
$is('copying under a lock', 'failed', $history()[0]['status']);
$settled('copying', '1', "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$second->database' AND TABLE_NAME = 't'");
// No answer at all, and no lock that the database would give up by itself.
$answer = $sql($full, "UPDATE t SET w = CONCAT('late', SLEEP(30)) WHERE id = 1");
$is('no answer', true, is_array($answer) && $answer['trouble'] !== null && ! str_contains($answer['trouble'], 'failed'));
$settled('no answer', 'a', 'SELECT w FROM t WHERE id = 1');

// 8. Numbers that are not what they look like.
$root->exec('CREATE TABLE fl (id FLOAT PRIMARY KEY, d DOUBLE, w VARCHAR(20)); INSERT INTO fl VALUES (0.1, 0.1, "a"), (1.5, 2, "b"), (16777217, 3, "c"), (1e20, 4, "d"), (-123456.789, 5, "e"), (1.17549e-38, 6, "f"), (3.4028234e38, 7, "g"); CREATE TABLE dl (id DOUBLE PRIMARY KEY, f FLOAT(9, 2) NOT NULL); INSERT INTO dl VALUES (0.1, 0.1), (0.30000000000000004, 1), (1.7976931348623157e308, 2), (2.2250738585072014e-308, 3), (123456789.123456789, 4)');
$root->exec('CREATE TABLE fd (id FLOAT(9, 2) PRIMARY KEY, w INT); INSERT INTO fd VALUES (0.1, 1), (1234567.89, 2), (-5.55, 3)');
foreach (['fl' => 7, 'dl' => 5, 'fd' => 3] as $table => $count) {
    $ask($full, 'GET', '/rows', ['table' => $table]);
    $keys = array_column($json('rows'), 'key');
    foreach ($keys as $key) {
        $is("open $table ".json_encode($key), 200, $ask($full, 'GET', '/row', ['table' => $table, 'key' => $key]));
    }
}
$ask($full, 'GET', '/rows', ['table' => 'fl', 'column' => 'id', 'how' => 'is', 'value' => '0.1']);
$is('find 0.1', 1, $json('total'));
$key = $json('rows.0.key');
$ask($full, 'GET', '/row', ['table' => 'fl', 'key' => $key]);
$is('change it', 200, $ask($full, 'PATCH', '/row', ['table' => 'fl', 'key' => $key, 'values' => ['w' => 'new'], 'mark' => $json('mark')]));
$is('only that one', '1', $one("SELECT COUNT(*) FROM fl WHERE w = 'new' AND id < 0.2 AND id > 0"));
$ask($full, 'GET', '/row', ['table' => 'fl', 'key' => $key]);
$is('delete it', 200, $ask($full, 'DELETE', '/row', ['table' => 'fl', 'key' => $key, 'mark' => $json('mark')]));
$is('the others are there', '6', $one('SELECT COUNT(*) FROM fl'));
$exact = fn (string $of): string => $one("SELECT GROUP_CONCAT(id + 0e0 ORDER BY id) FROM $of.fl");
$task = Task::query()->create(['server_id' => $server->id, 'database_id' => $main->id, 'user_id' => $full->id, 'kind' => 'export', 'status' => 'running', 'name' => 'x', 'total' => 1, 'about' => ['tables' => ['fl', 'fd', 'dl'], 'form' => 'sql', 'what' => 'both', 'gz' => false, 'all' => false]]);
for ($parts = 1; $parts < 60 && ! (new Export($task->fresh(), $main))->go($parts % 2 ? microtime(true) + 0.02 : 0); $parts++) {
}
$dump = (string) file_get_contents($task->file('out'));
$task->clear();
$task->delete();
$base = $target;
$is("such rows in $parts parts of an export", null, $upload($full, $dump));
$is('to the last digit', $exact($db), $exact("`$second->database`"));
$is('all of them', '3 5', $one("SELECT CONCAT((SELECT COUNT(*) FROM `$second->database`.fd), ' ', (SELECT COUNT(*) FROM `$second->database`.dl))"));
$base = Hashids::encode($main->id);
