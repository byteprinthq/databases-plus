<?php

declare(strict_types=1);

namespace Databases\Engines;

use Databases\Link;
use Databases\Reader;
use Databases\Trouble;
use Databases\Wire\Socket;
use PDO;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\DatabaseHost;

/** A host of the panel itself. The panel makes and removes the databases; here is only what it does not do. */
final class Mysql
{
    private ?PDO $admin = null;

    /** $patience: seconds to get in. $most: seconds for one statement and for silence, where nothing may wait long. */
    public function __construct(private readonly DatabaseHost $host, private readonly int $patience = 8, private readonly ?int $most = null) {}

    /** As the account the panel makes databases with. */
    private function admin(): PDO
    {
        if ($this->admin !== null) {
            return $this->admin;
        }
        $before = $this->most === null ? false : ini_set('mysqlnd.net_read_timeout', (string) $this->most);
        try {
            $this->admin = Boss::in(fn (): PDO => new PDO("mysql:host={$this->host->host};port={$this->host->port};charset=utf8mb4", $this->host->username, decrypt($this->host->password), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_STRINGIFY_FETCHES => true, PDO::ATTR_TIMEOUT => $this->patience, PDO::ATTR_EMULATE_PREPARES => false]));
        } finally {
            if ($before !== false) {
                ini_set('mysqlnd.net_read_timeout', $before);
            }
        }
        if ($this->most !== null) {
            // MariaDB counts in seconds, MySQL in thousandths and under another name.
            rescue(fn () => $this->admin->exec(str_contains((string) $this->admin->getAttribute(PDO::ATTR_SERVER_VERSION), 'MariaDB') ? "SET SESSION max_statement_time = $this->most" : 'SET SESSION max_execution_time = '.$this->most * 1000), report: false);
        }

        return $this->admin;
    }

    /** Whether it sees the connections of others. */
    private function sees(): bool
    {
        $rights = implode("\n", $this->admin()->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN));

        return preg_match('/(?:\bPROCESS\b|ALL PRIVILEGES)[^\n]* ON \*\.\* /', "$rights ") === 1;
    }

    /** @param list<Database> $bases @return array<int, array{size: int|null, things: int|null, connections: int|null}> */
    public function measure(array $bases): array
    {
        Socket::due();
        $size = [];
        $names = implode(',', array_map(fn (Database $base): string => $this->admin()->quote($base->database), $bases)) ?: "''";
        Socket::due();
        // One question for all of them, and only about them. The numbers of rows are those the database keeps itself.
        foreach ($this->admin()->query("SELECT TABLE_SCHEMA AS name, SUM(COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0)) AS size, SUM(COALESCE(TABLE_ROWS, 0)) AS things FROM information_schema.TABLES WHERE TABLE_SCHEMA IN ($names) GROUP BY TABLE_SCHEMA") as $row) {
            $size[$row['name']] = [(int) $row['size'], (int) $row['things']];
        }
        Socket::due();
        $sees = $this->sees();
        Socket::due();
        $people = $sees ? $this->admin()->query('SELECT USER AS user, COUNT(*) AS count FROM information_schema.PROCESSLIST GROUP BY USER')->fetchAll(PDO::FETCH_KEY_PAIR) : null;
        $readers = Reader::query()->whereIn('database_id', array_map(fn (Database $base): int => $base->id, $bases))->get()->groupBy('database_id');
        $all = [];
        foreach ($bases as $base) {
            $users = [$base->username, ...$readers->get($base->id)?->pluck('username')->all() ?? []];
            $all[$base->id] = ['size' => $size[$base->database][0] ?? 0, 'things' => $size[$base->database][1] ?? 0, 'connections' => $people === null ? null : array_sum(array_map(fn (string $user): int => (int) ($people[$user] ?? 0), $users))];
        }

        return $all;
    }

    /** @return array<string, Database> by the name of the user: the database itself, and the same with each of its readers */
    private function users(Database $base): array
    {
        $users = [$base->username => $base];
        foreach (Reader::query()->where('database_id', $base->id)->get() as $reader) {
            $as = clone $base;
            $as->forceFill(['username' => $reader->username, 'password' => encrypt($reader->secret(), false)]);
            $users[$reader->username] = $as;
        }

        return $users;
    }

    /** Each user sees its own connections without any special right, so nothing is asked as an administrator. @return list<array<string, mixed>> */
    public function people(Database $base): array
    {
        $all = [];
        foreach ($this->users($base) as $user => $as) {
            $link = Link::open($as);
            foreach ($link->all('SELECT ID AS id, HOST AS host, COMMAND AS command, TIME AS time, LEFT(INFO, 300) AS info FROM information_schema.PROCESSLIST WHERE USER = ? AND ID <> CONNECTION_ID() ORDER BY ID LIMIT 200', [$user]) as $row) {
                $all[] = ['id' => (string) $row['id'], 'from' => (string) preg_replace('/:\d+$/', '', (string) $row['host']), 'program' => '', 'state' => $row['command'] === 'Sleep' ? 'idle' : 'busy', 'since' => (int) $row['time'], 'what' => mb_scrub((string) $row['info']), 'reads' => $user !== $base->username, 'ends' => true];
            }
        }

        return $all;
    }

    public function end(Database $base, string $id): bool
    {
        if (! ctype_digit($id)) {
            return false;
        }
        foreach ($this->users($base) as $user => $as) {
            $link = Link::open($as);
            if ($link->value('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ? AND USER = ?', [$id, $user]) == 1) {
                $link->pdo->exec("KILL $id");

                return true;
            }
        }

        return false;
    }

    public function reader(Database $base, string $user, #[\SensitiveParameter] string $password): void
    {
        $admin = $this->admin();
        $who = $admin->quote($user).'@'.$admin->quote($base->remote);
        // In a grant "_" stands for any letter, so the name of one database could mean another one as well. With partial revokes it does not.
        $literal = rescue(fn (): string => (string) $admin->query('SELECT @@partial_revokes')->fetchColumn(), '0', false) === '1';
        $name = Link::name($literal ? $base->database : strtr($base->database, ['\\' => '\\\\', '_' => '\\_', '%' => '\\%']));
        $admin->exec("CREATE USER $who IDENTIFIED BY ".$admin->quote($password));
        try {
            $admin->exec("GRANT SELECT, SHOW VIEW ON $name.* TO $who");
        } catch (\Throwable $error) {
            rescue(fn () => $admin->exec("DROP USER IF EXISTS $who"), report: false);
            throw $error;
        }
    }

    public function password(Database $base, string $user, #[\SensitiveParameter] string $password): void
    {
        $admin = $this->admin();
        $admin->exec('ALTER USER '.$admin->quote($user).'@'.$admin->quote($base->remote).' IDENTIFIED BY '.$admin->quote($password));
    }

    /** A database the panel made and has forgotten by now. */
    public function drop(string $name): void
    {
        $this->admin()->exec('DROP DATABASE IF EXISTS `'.str_replace('`', '``', $name).'`');
        Socket::due();
    }

    public function unread(string $user, string $remote): void
    {
        $admin = $this->admin();
        $admin->exec('DROP USER IF EXISTS '.$admin->quote($user).'@'.$admin->quote($remote));
        if ($this->sees()) {
            // Who is signed in stays signed in, so the open connections are ended as well.
            $found = $admin->prepare('SELECT ID FROM information_schema.PROCESSLIST WHERE USER = ?');
            $found->execute([$user]);
            foreach ($found->fetchAll(PDO::FETCH_COLUMN) as $id) {
                rescue(fn () => $admin->exec('KILL '.(int) $id), report: false);
            }
        }
    }
}
