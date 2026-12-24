<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Support\Facades\Crypt;
use Pdo\Mysql;
use PDO;
use PDOException;
use PDOStatement;
use Pterodactyl\Models\Database;
use Throwable;

/**
 * One connection to one database, always as the user of that database. The administrator account of the host, which the panel
 * knows as well, is never used here: what this user may not see, nobody can reach through this extension.
 *
 * Until write() is called, the database itself refuses to change anything here. Looking is not harmless by itself: a view or a
 * SELECT can call a function that deletes.
 */
final class Link
{
    /** Modes that change how a text is cut into words would make us read a statement differently than the database does. */
    public const array MODES = ['ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'NO_ZERO_IN_DATE', 'NO_ZERO_DATE', 'ERROR_FOR_DIVISION_BY_ZERO', 'NO_ENGINE_SUBSTITUTION', 'NO_AUTO_VALUE_ON_ZERO', 'NO_AUTO_CREATE_USER', 'ALLOW_INVALID_DATES', 'NO_UNSIGNED_SUBTRACTION', 'TIME_ROUND_FRACTIONAL', 'TIME_TRUNCATE_FRACTIONAL', 'HIGH_NOT_PRECEDENCE', 'NO_DIR_IN_CREATE', 'NO_FIELD_OPTIONS', 'NO_KEY_OPTIONS', 'NO_TABLE_OPTIONS'];

    private const string STRICT = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    private int $id;

    /** Whether something may have been changed when an answer does not come. */
    private bool $writes = false;

    private function __construct(public readonly PDO $pdo, public readonly Database $base, public readonly int $seconds, public readonly bool $maria, public readonly int $version)
    {
        $this->id = (int) $this->value('SELECT CONNECTION_ID()');
    }

    /** @param int $seconds how long one statement may take */
    public static function open(Database $base, ?int $seconds = null): self
    {
        $seconds ??= max(3, Rules::number('seconds'));
        $pdo = self::connect($base, $seconds + 2);
        $text = (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        $maria = stripos($text, 'mariadb') !== false;
        // MariaDB puts "5.5.5-" before its version for old programs.
        preg_match('/(\d+)\.(\d+)\.(\d+)/', $maria ? (string) preg_replace('/^5\.5\.5-/', '', $text) : $text, $n);
        $version = (int) ($n[1] ?? 5) * 10000 + (int) ($n[2] ?? 0) * 100 + (int) ($n[3] ?? 0);
        try {
            // Whoever waits for a lock gives up before we give up on the answer, so that we know how it ended.
            $wait = min(15, max(1, $seconds - 1));
            $pdo->exec("SET SESSION sql_mode='".self::STRICT."', wait_timeout=120, lock_wait_timeout=$wait");
            rescue(fn () => $pdo->exec("SET SESSION innodb_lock_wait_timeout=$wait"), report: false);
            $pdo->exec('SET SESSION TRANSACTION READ ONLY');
            // The page looks for the name of a column in what the database says.
            rescue(fn () => $pdo->exec("SET SESSION lc_messages='en_US'"), report: false);
            foreach ($maria ? ["max_statement_time=$seconds"] : ['max_execution_time='.($seconds * 1000), 'information_schema_stats_expiry=0'] as $set) {
                rescue(fn () => $pdo->exec("SET SESSION $set"), report: false);
            }

            return new self($pdo, $base, $seconds, $maria, $version);
        } catch (Throwable $error) {
            throw Trouble::from($error);
        }
    }

    /** For showing something: everything asked from now on comes from one moment, in a transaction that cannot write. */
    public static function look(Database $base): self
    {
        $link = self::open($base);
        $link->run('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $link->run('START TRANSACTION READ ONLY');

        return $link;
    }

    /** For those who may change something, once that was checked. */
    public function write(): self
    {
        $this->run('SET SESSION TRANSACTION READ WRITE');
        $this->writes = true;

        return $this;
    }

    private static function connect(Database $base, int $wait): PDO
    {
        $host = $base->host;
        if (preg_match('/[;\0]/', $host->host.$base->database) === 1) {
            throw Trouble::say('gone');
        }
        // The driver has no other way to give up on an answer that does not come. It is read when a connection opens.
        $before = ini_set('mysqlnd.net_read_timeout', (string) $wait);
        try {
            return new PDO("mysql:host=$host->host;port=$host->port;dbname=$base->database;charset=utf8mb4", $base->username, Crypt::decrypt($base->password), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_STRINGIFY_FETCHES => true,
                // Values come as the database writes them, so no number loses digits on the way.
                PDO::ATTR_EMULATE_PREPARES => true,
                Mysql::ATTR_MULTI_STATEMENTS => false,
                Mysql::ATTR_LOCAL_INFILE => false,
                Mysql::ATTR_FOUND_ROWS => true,
            ]);
        } catch (Throwable $error) {
            throw match (Trouble::code($error)) {
                1045, 1130, 1698 => $base->remote === '%' ? Trouble::say('no_entry', about: ['locked_out' => true]) : Trouble::say('no_entry_from', ['from' => $base->remote]),
                1044, 1049 => Trouble::say('gone'),
                1040, 1203, 1226 => Trouble::say('busy'),
                default => Trouble::say('no_answer'),
            };
        } finally {
            if ($before !== false) {
                ini_set('mysqlnd.net_read_timeout', $before);
            }
        }
    }

    /** A name of a table or column, whatever is in it. */
    public static function name(string $name): string
    {
        if ($name === '' || str_contains($name, "\0") || ! mb_check_encoding($name, 'UTF-8')) {
            throw Trouble::say('bad_name');
        }

        return '`'.str_replace('`', '``', $name).'`';
    }

    /** @param list<string|int|null> $values */
    public function ask(string $sql, array $values = []): PDOStatement
    {
        return $this->guard(function () use ($sql, $values): PDOStatement {
            if ($values === []) {
                return $this->pdo->query($sql);
            }
            $statement = $this->pdo->prepare($sql);
            $statement->execute($values);

            return $statement;
        });
    }

    /**
     * @param  list<string|int|null>  $values
     * @return list<array<string, string|null>>
     */
    public function all(string $sql, array $values = []): array
    {
        return $this->ask($sql, $values)->fetchAll();
    }

    /** @param list<string|int|null> $values */
    public function value(string $sql, array $values = []): ?string
    {
        $value = $this->ask($sql, $values)->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    /** Without looking for placeholders in it, for texts of people. */
    public function run(string $sql): int
    {
        return (int) $this->guard(fn (): int|false => $this->pdo->exec($sql));
    }

    /** Reads row by row instead of holding the whole answer. Nothing else can be asked until it is read or dropped. */
    public function stream(string $sql): PDOStatement
    {
        $this->pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);
        try {
            return $this->guard(fn (): PDOStatement => $this->pdo->query($sql, PDO::FETCH_NUM));
        } finally {
            $this->pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, true);
        }
    }

    public function commit(): void
    {
        $this->guard(fn (): bool => $this->pdo->commit());
    }

    /**
     * When no answer comes, the database may still be at it, or do it later when a lock is free. So it is ended there, and we do not
     * claim to know what came of it.
     *
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    public function guard(\Closure $work): mixed
    {
        $began = microtime(true);
        try {
            return $work();
        } catch (PDOException $error) {
            if (! in_array(Trouble::code($error), Trouble::LOST, true)) {
                throw $error;
            }
            $this->kill();
            throw Trouble::say($this->writes ? 'outcome_unknown' : (microtime(true) - $began >= $this->seconds ? 'too_slow' : 'lost'), about: ['lost' => true]);
        }
    }

    /** Ends what runs on this connection, from a second one, and waits until it is gone. The same user may do that. Afterwards this one is of no use. */
    public function kill(): void
    {
        for ($try = 0; $try < 3; $try++) {
            $gone = rescue(function (): bool {
                $other = self::connect($this->base, 5);
                rescue(fn () => $other->exec("KILL $this->id"), report: false);
                for ($look = 0; $look < 25; $look++) {
                    if ($other->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = $this->id")->fetchColumn() === '0') {
                        return true;
                    }
                    usleep(200_000);
                }

                return false;
            }, false, false);
            if ($gone) {
                return;
            }
            usleep(300_000);
        }
    }

    /** Keeps only modes that do not change how a statement is read. */
    public function tame(): void
    {
        $now = array_filter(explode(',', strtoupper((string) $this->value('SELECT @@SESSION.sql_mode'))));
        $good = array_values(array_intersect($now, self::MODES));
        if (count($good) !== count($now)) {
            $this->run("SET SESSION sql_mode='".implode(',', $good)."'");
        }
    }
}
