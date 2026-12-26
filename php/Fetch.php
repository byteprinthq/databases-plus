<?php

declare(strict_types=1);

namespace Databases;

use Closure;
use Databases\Wire\Address;
use Databases\Wire\Fault;
use Databases\Wire\Postgres as Wire;
use Illuminate\Support\Facades\Crypt;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\DatabaseHost;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/** Takes a database over from another host. The other one is only read. */
final class Fetch
{
    /** @param array{host: string, port: int, database: string, username: string, password: string, tls: string} $from @return array{version: string, tables: int, size: int} */
    public static function check(string $kind, array $from): array
    {
        $ip = Outside::address($from['host'], $from['port']);
        if ($kind === 'postgres') {
            try {
                $wire = self::postgres($from, $ip, 15);
                $wire->run('BEGIN READ ONLY');
            } catch (Fault $fault) {
                throw $fault->sign === '3D000' ? Trouble::say('fetch_base') : $fault;
            }
            $about = $wire->run("SELECT count(*), COALESCE(sum(pg_total_relation_size(c.oid)), 0)::bigint FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind IN ('r','m') AND n.nspname NOT LIKE 'pg\\_%' AND n.nspname <> 'information_schema'")['rows'][0];

            return ['version' => 'PostgreSQL '.explode(' ', $wire->settings['server_version'] ?? '?')[0], 'tables' => (int) $about[0], 'size' => (int) $about[1]];
        }
        // PDO knows only a limit for each piece of an answer. A host that sends one letter now and then would hold a process of the panel for
        // ever, so this is done by one that is ended after a while.
        $look = new Process([(string) (new PhpExecutableFinder)->find(false), '-d', 'memory_limit=128M', base_path('artisan'), 'databases-plus:look'], base_path(), null, json_encode(['from' => $from, 'ip' => $ip, 'locale' => app()->getLocale()], JSON_THROW_ON_ERROR), 20);
        try {
            $look->run();
        } catch (ProcessTimedOutException) {
            throw Trouble::say('no_answer');
        }
        $said = json_decode($look->getOutput(), true);
        if (! is_array($said['seen'] ?? null)) {
            throw is_string($said['trouble'] ?? null) ? new Trouble($said['trouble']) : Trouble::say('no_answer');
        }

        return $said['seen'];
    }

    /** @param array<string, mixed> $from @return array{version: string, tables: int, size: int} */
    public static function look(array $from, string $ip): array
    {
        $link = self::enter(self::mysql($from, $ip));
        $about = $link->all('SELECT COUNT(*) AS tables, COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) AS size FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')[0];

        return ['version' => ($link->maria ? 'MariaDB ' : 'MySQL ').sprintf('%d.%d', intdiv($link->version, 10000), intdiv($link->version, 100) % 100), 'tables' => (int) $about['tables'], 'size' => (int) $about['size']];
    }

    /** @param array<string, mixed> $from */
    private static function postgres(array $from, string $ip, float $seconds): Wire
    {
        return new Wire(new Address($from['host'], $from['port'], $from['tls'], ip: $ip), $from['username'], $from['password'], $from['database'], $seconds);
    }

    /** One that stands in no table: the address that was checked, never the name. @param array<string, mixed> $from */
    private static function mysql(array $from, string $ip): Database
    {
        $base = (new Database)->forceFill(['database' => $from['database'], 'username' => $from['username'], 'password' => Crypt::encrypt($from['password']), 'remote' => '%']);
        $base->setRelation('host', (new DatabaseHost)->forceFill(['host' => str_contains($ip, ':') ? "[$ip]" : $ip, 'port' => $from['port'], 'username' => '', 'password' => '']));

        return $base;
    }

    /** What is wrong is said about the other host, not about one the panel knows. */
    private static function enter(Database $there): Link
    {
        try {
            return Link::look($there);
        } catch (Trouble $trouble) {
            throw match ($trouble->getMessage()) {
                Rules::say('no_entry') => Trouble::say('wire_signin'),
                Rules::say('gone') => Trouble::say('fetch_base'),
                default => $trouble,
            };
        }
    }

    public static function go(Task $task, Base $base, Closure $beat): void
    {
        $about = $task->about;
        $from = json_decode(Crypt::decryptString($about['from']), true, flags: JSON_THROW_ON_ERROR);
        // It is needed once.
        $task->note(['from' => null, 'step' => 'fetch']);
        $ip = Outside::address($from['host'], $from['port']);
        $most = Rules::number('import_megabytes') << 20;
        $file = $task->file('fetched');
        if ($base->kind === 'postgres') {
            $left = Files::write($file, true, $most, fn (Closure $put): array => (new Postgres\Move(null, self::postgres($from, $ip, 60)))->write($put, $beat));
        } else {
            $there = self::mysql($from, $ip);
            $names = $left = [];
            foreach (Table::all(self::enter($there)) as $table) {
                $table['type'] === 'SEQUENCE' ? $left[] = "sequence {$table['name']}" : $names[] = $table['name'];
            }
            if ($names === []) {
                throw Trouble::say('nothing_to_write');
            }
            $task->note(['tables' => $names, 'form' => 'sql', 'what' => 'both', 'gz' => true, 'left' => $left, 'i' => 0, 'after' => null, 'size' => 0, 'phase' => 'tables', 'most' => $most]);
            (new Export($task, $there))->go(INF);
            $left = $task->about['left'];
            rename($task->file('out'), $file);
        }
        $task->note(['step' => 'before', 'left' => $left]);
        if ($about['fresh']) {
            try {
                Copies::write($task, $base, $beat, true);
            } catch (Trouble $trouble) {
                if ($trouble->getMessage() !== Rules::say('nothing_to_write')) {
                    throw $trouble;
                }
            }
        }
        $task->note(['step' => 'read']);
        Copies::load($task, $base, $file, (bool) $about['fresh'], $beat);
        $task->note(['left' => $left]);
    }
}
