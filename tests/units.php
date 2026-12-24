<?php

// Cutting and reading SQL, without a panel or a database: php tests/units.php
declare(strict_types=1);

namespace Databases;

error_reporting(E_ALL);
set_error_handler(fn (int $no, string $text, string $file, int $line) => throw new \ErrorException($text, 0, $no, $file, $line));

/** The real one speaks through the panel. */
final class Trouble extends \RuntimeException
{
    /** @param array<string, string|int> $values */
    public static function say(string $key, array $values = [], int $status = 422): self
    {
        return new self($key.($values === [] ? '' : ' '.implode(' ', $values)));
    }
}
foreach (['Words', 'Cutter', 'Statement', 'Table', 'Export'] as $class) {
    require __DIR__."/../php/$class.php";
}

$asked = $wrong = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$asked, &$wrong): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what\n  wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), "\n  got    ", json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
    }
};
$try = function (callable $work): mixed {
    try {
        return $work();
    } catch (Trouble $trouble) {
        return '! '.$trouble->getMessage();
    }
};

/** Cuts with pieces of every size: the result must not depend on where a piece ends. */
$cut = function (string $sql, int $size): array {
    $cutter = new Cutter;
    $found = [];
    foreach (str_split($sql, $size) as $piece) {
        $cutter->feed($piece);
        while (($next = $cutter->next(false)) !== null) {
            $found[] = [trim($next[0]), $next[1], $cutter->offset(), $cutter->line()];
        }
    }
    $cutter->feed('');
    while (($next = $cutter->next(true)) !== null) {
        $found[] = [trim($next[0]), $next[1], $cutter->offset(), $cutter->line()];
    }

    return $found;
};
$texts = [
    'plain' => ["SELECT 1;\nSELECT 2", [['SELECT 1', 1], ['SELECT 2', 2]]],
    'quotes' => ["INSERT INTO t VALUES ('a;b', \"c;d\", 'it''s; so', 'back\\'; slash', `x;y`);SELECT 1;", [["INSERT INTO t VALUES ('a;b', \"c;d\", 'it''s; so', 'back\\'; slash', `x;y`)", 1], ['SELECT 1', 1]]],
    'comments' => ["-- a; b\n# c; d\n/* e;\nf */ SELECT 1; -- end; of\nSELECT 2 /* ; */ + 1;", [["-- a; b\n# c; d\n/* e;\nf */ SELECT 1", 4], ["-- end; of\nSELECT 2 /* ; */ + 1", 5]]],
    'minus' => ['SELECT 1--1;SELECT 2;', [['SELECT 1--1', 1], ['SELECT 2', 1]]],
    'delimiter' => ["DELIMITER ;;\nCREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; SET NEW.b = ';;'; END ;;\nDELIMITER ;\n\nSELECT 1;\n", [["CREATE TRIGGER a BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a = 1; SET NEW.b = ';;'; END", 2], ['SELECT 1', 5]]],
    'dollars' => ["DELIMITER $$\nSELECT 1$$\nSELECT ';'$$\nDELIMITER ;\nSELECT 3;", [['SELECT 1', 2], ["SELECT ';'", 3], ['SELECT 3', 5]]],
    'versions' => ["/*!40101 SET NAMES utf8 */;\n/*!50003 CREATE*/ /*!50017 DEFINER=`a`@`%`*/ /*!50003 TRIGGER x */;", [['/*!40101 SET NAMES utf8 */', 1], ['/*!50003 CREATE*/ /*!50017 DEFINER=`a`@`%`*/ /*!50003 TRIGGER x */', 2]]],
    'arabic and emoji' => ["INSERT INTO t VALUES ('مرحبا؛ 🎉;');\nSELECT 'ж;';", [["INSERT INTO t VALUES ('مرحبا؛ 🎉;')", 1], ["SELECT 'ж;'", 2]]],
    'windows' => ["SELECT 1;\r\nSELECT 2;\r\n", [['SELECT 1', 1], ['SELECT 2', 2]]],
    'open quote' => ["SELECT 1;\nSELECT 'a", [['SELECT 1', 1], ["SELECT 'a", 2]]],
    'only comments' => ["-- nothing\n/* here */\n", []],
    'delete is no delimiter' => ["DELETE FROM a;\ndelimiterx;", [['DELETE FROM a', 1], ['delimiterx', 2]]],
    'backslash at the end' => ["SELECT '\\\\';SELECT 2;", [["SELECT '\\\\'", 1], ['SELECT 2', 1]]],
];
foreach ($texts as $name => [$sql, $want]) {
    foreach ([1, 2, 3, 5, 7, 16, 1000] as $size) {
        $got = $cut($sql, $size);
        $is("cut $name in $size", $want, array_map(fn (array $one): array => [$one[0], $one[1]], $got));
        // Going on at any place that was kept gives the same rest.
        foreach ($got as $at => [, , $offset, $line]) {
            if ($size === 3 && ! str_contains($sql, 'DELIMITER')) {
                $cutter = new Cutter($offset, $line);
                $cutter->feed(substr($sql, $offset));
                $rest = [];
                while (($next = $cutter->next(true)) !== null) {
                    $rest[] = [trim($next[0]), $next[1]];
                }
                $is("go on $name after $at", array_slice($want, $at + 1), $rest);
            }
        }
    }
}
$is('too long', '! statement_too_long 1 1', $try(function () {
    $cutter = new Cutter(most: 1024 * 1024);
    $cutter->feed("'".str_repeat('a', 2 * 1024 * 1024));

    return $cutter->next(false);
}));

// Comments for some versions.
$plain = fn (string $sql, int $version, bool $maria): string => trim((string) preg_replace('/\s+/', ' ', Words::plain($sql, $version, $maria)));
$is('open', 'SET NAMES utf8', $plain('/*!40101 SET NAMES utf8 */', 80013, false));
$is('not open', 'SELECT 1', $plain('SELECT /*!90000 2, */ 1', 80013, false));
$is('MariaDB leaves out MySQL 5.7 and later', 'SELECT 1', $plain('SELECT /*!80000 2, */ 1', 110414, true));
$is('MariaDB opens its own', 'SELECT 2, 1', $plain('SELECT /*M!100100 2, */ 1', 110414, true));
$is('MySQL does not', 'SELECT 1', $plain('SELECT /*M!100100 2, */ 1', 80013, false));
$is('without version', 'SELECT 2, 1', $plain('SELECT /*! 2, */ 1', 80013, false));
$is('in a text it stays', "SELECT '/*!40101 x */'", $plain("SELECT '/*!40101 x */'", 80013, false));
$is('comment within', 'SELECT 1', $plain('SELECT /*!90000 2, /* a */ 3, */ 1', 80013, false));
$is('sandbox line', '', $plain('/*M!999999\\- enable the sandbox mode */ ', 110414, true));

// What a statement of a person does.
$read = fn (string $sql): mixed => $try(function () use ($sql): string {
    $one = Statement::of(Words::plain($sql, 80013, false));

    return "$one->kind $one->verb".($one->what === null ? '' : " $one->what").($one->whole ? ' whole' : '');
});
foreach ([
    'SELECT * FROM t' => 'read SELECT', '(SELECT 1) UNION (SELECT 2)' => 'read SELECT', "-- x\nselect 1" => 'read SELECT', 'SELECT REPLACE(a, 1, 2) FROM t' => 'read SELECT',
    'WITH a AS (SELECT 1) SELECT REPLACE(1, 2, 3)' => 'read WITH', 'WITH a AS (SELECT 1) DELETE FROM t WHERE x IN (SELECT * FROM a)' => 'change DELETE t', 'WITH a AS (SELECT 1) UPDATE t SET b = 1' => 'change UPDATE t whole',
    'EXPLAIN SELECT 1' => 'read EXPLAIN', 'EXPLAIN DELETE FROM t' => 'read EXPLAIN', 'EXPLAIN ANALYZE DELETE a FROM a JOIN b' => 'change DELETE a whole', 'ANALYZE UPDATE t SET a = 1 WHERE b' => 'change UPDATE t', 'ANALYZE FORMAT=JSON SELECT 1' => 'read ANALYZE', 'ANALYZE TABLE t' => 'change ANALYZE t',
    'SHOW TABLES' => 'read SHOW', 'SHOW INDEX FROM user' => 'read SHOW', 'SHOW GRANTS' => '! forbidden_statement SHOW GRANTS', 'show create user current_user()' => '! forbidden_statement SHOW CREATE USER',
    'DELETE FROM `my table`' => 'change DELETE my table whole', 'DELETE FROM t WHERE id = 1' => 'change DELETE t', 'DELETE FROM t LIMIT 1' => 'change DELETE t', 'UPDATE t SET a = (SELECT 1 FROM b WHERE c = 1)' => 'change UPDATE t whole', 'TRUNCATE TABLE Players' => 'change TRUNCATE Players whole',
    'INSERT INTO t (a) VALUES (1)' => 'change INSERT t', 'REPLACE INTO t VALUES (1)' => 'change REPLACE t', 'CALL p(1)' => 'change CALL p',
    'DROP TABLE IF EXISTS a' => 'shape DROP a whole', 'DROP VIEW v' => 'shape DROP v whole', 'ALTER TABLE t ADD x INT' => 'shape ALTER t', 'CREATE UNIQUE INDEX i ON t (a)' => 'shape CREATE i', 'CREATE OR REPLACE VIEW v AS SELECT 1' => 'shape CREATE v', 'CREATE TABLE t (`user` INT, execute INT)' => 'shape CREATE t', 'RENAME TABLE a TO b' => 'shape RENAME a',
    'SET @a = 1, @b := 2' => 'read SET', 'SET GLOBAL max_connections = 1' => '! forbidden_statement SET', "SET PASSWORD = 'x'" => '! forbidden_statement SET', 'SET SESSION sql_mode = 1' => '! forbidden_statement SET', "SET @a = 1, PASSWORD = 'x'" => '! forbidden_statement SET', 'SET max_statement_time = 0' => '! forbidden_statement SET', 'SET @@global.a = 1' => '! forbidden_statement SET', 'SET STATEMENT max_statement_time=0 FOR SELECT 1' => '! forbidden_statement SET',
    'DROP DATABASE x' => '! forbidden_statement DROP DATABASE', 'DROP SCHEMA x' => '! forbidden_statement DROP SCHEMA', 'CREATE DATABASE x' => '! forbidden_statement CREATE DATABASE', "ALTER USER a IDENTIFIED BY 'b'" => '! forbidden_statement ALTER USER', 'CREATE OR REPLACE USER a' => '! forbidden_statement CREATE OR', 'RENAME USER a TO b' => '! forbidden_statement RENAME USER', 'DROP ROLE table' => '! forbidden_statement DROP ROLE',
    'GRANT ALL ON *.* TO a' => '! forbidden_statement GRANT', "LOAD DATA LOCAL INFILE 'x' INTO TABLE t" => '! forbidden_statement LOAD', "SELECT 1 INTO OUTFILE '/tmp/a'" => '! forbidden_statement OUTFILE', "SELECT 1 INTO /*x*/ dumpfile '/tmp/a'" => '! forbidden_statement DUMPFILE', "SELECT LOAD_FILE('/etc/passwd')" => '! forbidden_statement LOAD_FILE', 'SELECT outfile FROM t' => 'read SELECT',
    "PREPARE a FROM 'x'" => '! forbidden_statement PREPARE', "EXECUTE IMMEDIATE 'x'" => '! forbidden_statement EXECUTE', 'KILL 1' => '! forbidden_statement KILL', 'USE mysql' => '! forbidden_statement USE', 'BEGIN' => '! no_transactions BEGIN', 'COMMIT' => '! no_transactions COMMIT', 'HANDLER t OPEN' => '! forbidden_statement HANDLER',
    "CREATE PROCEDURE p() BEGIN PREPARE s FROM 'x'; END" => '! forbidden_statement PREPARE', "CREATE EVENT e ON SCHEDULE EVERY 1 DAY DO ALTER USER a IDENTIFIED BY 'b'" => '! forbidden_statement ALTER USER', "CREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW SET PASSWORD = 'x'" => '! forbidden_statement SET PASSWORD', "CREATE FUNCTION f RETURNS STRING SONAME 'x.so'" => '! forbidden_statement SONAME', 'CREATE DEFINER=`root`@`%` PROCEDURE p() SELECT 1' => 'shape CREATE p',
    '/*!80000 DROP */ /*!99999 SELECT */ DATABASE x' => '! forbidden_statement DROP DATABASE', 'SELECT /*!99999 1 */ 2' => 'read SELECT', '`x`' => '! unknown_statement x', '1' => '! unknown_statement 1', '-- only this' => '! nothing_to_run', "SELECT 'DROP DATABASE x'" => 'read SELECT',
] as $sql => $want) {
    $is("read: $sql", $want, $read((string) $sql));
}

// What a file may bring in.
$fits = fn (string $sql): mixed => $try(fn () => Statement::fits(Words::plain($sql, 80013, false)));
foreach ([
    'INSERT INTO t VALUES (1)' => 'run', 'CREATE TABLE a (b INT)' => 'run', '/*!50001 CREATE VIEW `v` AS SELECT 1 */' => 'run', 'DROP TABLE IF EXISTS a' => 'run', 'SET NAMES utf8mb4' => 'run', 'SET CHARACTER SET utf8' => 'run',
    "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */" => 'run', 'SET character_set_client = @saved_cs_client' => 'run', 'SET @@SESSION.time_zone = 1' => 'run', 'SET SESSION foreign_key_checks = 0' => 'run',
    'SET @@SESSION.SQL_LOG_BIN= 0' => 'skip', "SET @@GLOBAL.GTID_PURGED=/*!80000 '+'*/ ''" => 'skip', 'SET autocommit=0' => 'skip', "SET PASSWORD='x'" => 'skip', 'SET GLOBAL sql_mode = 1' => 'skip', 'SET max_statement_time = 0' => 'skip',
    'USE other' => 'skip', 'CREATE DATABASE /*!32312 IF NOT EXISTS*/ `x`' => 'skip', 'DROP DATABASE x' => 'skip', 'LOCK TABLES a WRITE' => 'skip', 'START TRANSACTION' => 'skip', 'GRANT ALL ON a TO b' => 'skip', "CREATE USER a IDENTIFIED BY 'x'" => 'skip', "ALTER USER a IDENTIFIED BY 'x'" => 'skip', '-- text' => 'skip',
    "LOAD DATA INFILE 'x' INTO TABLE t" => '! forbidden_statement LOAD', 'source x' => '! forbidden_statement SOURCE', "CREATE OR REPLACE USER a IDENTIFIED BY 'x'" => '! forbidden_statement CREATE OR', "CREATE PROCEDURE p() EXECUTE IMMEDIATE 'x'" => '! forbidden_statement EXECUTE',
] as $sql => $want) {
    $is("fits: $sql", $want, $fits($sql));
}

$is('owner', 'CREATE PROCEDURE p() SELECT 1', Statement::ownerless('CREATE DEFINER=`root`@`%` PROCEDURE p() SELECT 1'));
$is('owner with spaces', "CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `v` AS SELECT 'DEFINER=a'", Statement::ownerless("CREATE ALGORITHM=UNDEFINED DEFINER = 'a b' @'10.%' SQL SECURITY DEFINER VIEW `v` AS SELECT 'DEFINER=a'"));
$is('owner is me', 'CREATE TRIGGER a', Statement::ownerless('CREATE DEFINER=CURRENT_USER() TRIGGER a'));
$is('no owner', 'CREATE TABLE a (definer INT)', Statement::ownerless('CREATE TABLE a (definer INT)'));

// SET with anything but finished values does what it calls.
foreach ([
    'SET @a = 1' => 'read SET', "SET @a = -1.5, @b := 'x', @c = NULL" => 'read SET', 'SET @a = wipe()' => 'change SET', 'SET @a = 1, @b = wipe()' => 'change SET', 'SET @a = -wipe()' => 'change SET', 'SET @a = (SELECT 1)' => 'change SET', 'SET @a = @b' => 'change SET',
    'SELCT 1' => '! misspelt_statement SELCT SELECT', 'UPDAET a SET b = 1' => '! misspelt_statement UPDAET UPDATE', 'DELTE FROM a' => '! misspelt_statement DELTE DELETE', 'KILL 1' => '! forbidden_statement KILL', 'START TRANSACTION' => '! no_transactions START', 'XYZZY' => '! forbidden_statement XYZZY',
    // The password hides behind other items, in every kind of program, in quotes and after comments.
    "CREATE PROCEDURE p() SET @a=1, PASSWORD = PASSWORD('x')" => '! forbidden_statement SET PASSWORD', "CREATE PROCEDURE p() SET @a = f(1, 2), `password` = 'x'" => '! forbidden_statement SET PASSWORD', "CREATE FUNCTION f() RETURNS INT BEGIN SET @a=1, /* x */ PASSWORD /* y */ FOR CURRENT_USER() = 'x'; RETURN 1; END" => '! forbidden_statement SET PASSWORD',
    "CREATE EVENT e ON SCHEDULE EVERY 1 DAY DO SET @a = 1, PASSWORD = 'x'" => '! forbidden_statement SET PASSWORD', "CREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW BEGIN UPDATE b SET c = 1; SET NEW.x = 1, PASSWORD = 'x'; END" => '! forbidden_statement SET PASSWORD',
    // A column may have that name.
    "CREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW UPDATE users SET name = 'a', password = 'b'" => 'shape CREATE t', "CREATE PROCEDURE p() INSERT INTO users SET id = 1, password = 'b'" => 'shape CREATE p', "CREATE PROCEDURE p() INSERT INTO users (id) VALUES (1) ON DUPLICATE KEY UPDATE id = 1, password = 'b'" => 'shape CREATE p',
] as $sql => $want) {
    $is("asks: $sql", $want, $try(function () use ($sql): string {
        $one = Statement::of($sql);

        return "$one->kind $one->verb".($one->what === null ? '' : " $one->what");
    }));
}
foreach (['1' => '1e0', '-0.5' => '-0.5e0', '1.17549e-38' => '1.17549e-38', '1e20' => '1e20', '' => null, '1; DROP' => null, '1e' => null, "1\n" => null, 'NaN' => null] as $text => $want) {
    $is("exact: $text", $want, Table::exact((string) $text));
}
foreach (['=1+1' => "'=1+1", '+49 1' => "'+49 1", '-5' => '-5', '+5,5' => '+5,5', '@SUM(A1)' => "'@SUM(A1)", "\t=1" => "'\t'=1", 'a=1' => 'a=1', "a\n=1" => "a\n'=1", 'a;=1' => "a;'=1", '-x' => "'-x", '' => '', '＝1' => "'＝1"] as $text => $want) {
    $is("tamed: $text", $want, Export::tamed((string) $text));
}

echo $wrong === 0 ? "$asked right\n" : "$wrong of $asked wrong\n";
exit($wrong === 0 ? 0 : 1);
