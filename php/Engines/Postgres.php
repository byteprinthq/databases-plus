<?php

declare(strict_types=1);

namespace Databases\Engines;

use Databases\Engine;
use Databases\Host;
use Databases\Own;
use Databases\Trouble;
use Databases\Wire\Fault;
use Databases\Wire\Postgres as Wire;
use Databases\Wire\Scram;
use Databases\Wire\Socket;
use Illuminate\Support\Str;

final class Postgres implements Engine
{
    private ?Wire $admin = null;

    public function __construct(private readonly Host $host) {}

    private function admin(): Wire
    {
        return $this->admin ??= $this->to($this->host->start ?: 'postgres');
    }

    private function to(string $database): Wire
    {
        return Boss::in(fn (): Wire => new Wire($this->host->address(), (string) $this->host->username, $this->host->secret(), $database, 20));
    }

    /** The one of the user of a database. */
    public static function as(Own $base, float $seconds = 15): Wire
    {
        return new Wire($base->host->address(), $base->username, $base->secret(), $base->name, $seconds);
    }

    private function super(): bool
    {
        return ($this->admin()->settings['is_superuser'] ?? '') === 'on';
    }

    public function check(): array
    {
        $check = new Check;
        $check->step('reach', fn () => $this->admin());
        $check->step('version', function () use ($check): void {
            $check->version = 'PostgreSQL '.explode(' ', $this->admin()->settings['server_version'] ?? '?')[0];
            if ($this->admin()->version() < 12) {
                throw Trouble::say('host_too_old', ['version' => 'PostgreSQL 12']);
            }
        });
        $check->step('rights', function (): void {
            $may = $this->admin()->run('SELECT rolsuper OR (rolcreatedb AND rolcreaterole) FROM pg_roles WHERE rolname = current_user')['rows'][0][0] ?? 'f';
            if ($may !== 't') {
                throw Trouble::say('host_rights_postgres');
            }
        });
        $trial = (new Own)->forceFill(['id' => (string) Str::uuid(), 'kind' => 'postgres', 'name' => 'byteprint_check_'.Str::lower(Str::random(8)), 'username' => 'byteprint_check_'.Str::lower(Str::random(8)), 'password' => encrypt($password = Str::random(28), false)]);
        $trial->setRelation('host', $this->host);
        $made = false;
        $check->step('make', function () use ($trial, &$made): void {
            $this->make($trial);
            $made = true;
        });
        $check->step('use', function () use ($trial): void {
            $wire = self::as($trial);
            $wire->run('CREATE TABLE public.trial (a int)');
            $wire->run('INSERT INTO public.trial VALUES (1)');
        });
        if ($made) {
            $closed = $check->good();
            if ($closed) {
                // A new user must not get into anything else. What stands open there is not ours to close, so it is said.
                foreach (array_column($this->admin()->run("SELECT datname FROM pg_database WHERE datallowconn AND datname <> $1 AND has_database_privilege($2, datname, 'CONNECT') LIMIT 20", [$trial->name, $trial->username])['rows'], 0) as $open) {
                    $check->note("postgres_open:$open");
                }
            }
            $good = $check->good();
            try {
                $this->drop($trial, microtime(true) + 15);
                if ($good) {
                    $check->step('drop', fn () => null);
                }
            } catch (\Throwable $error) {
                $check->step('drop', fn () => throw $error);
            }
        }

        return $check->answer();
    }

    private function role(string $user, #[\SensitiveParameter] string $password): void
    {
        // The password goes over in the form in which it is stored, so it stands in no log of the host.
        $this->admin()->run('CREATE ROLE '.Wire::name($user).' WITH LOGIN CONNECTION LIMIT '.max(1, $this->host->connections).' PASSWORD '.Wire::text(Scram::stored($password)));
        if (! $this->super()) {
            $this->admin()->run('GRANT '.Wire::name($user).' TO CURRENT_USER');
        }
    }

    public function make(Own $base): void
    {
        $admin = $this->admin();
        [$name, $user] = [Wire::name($base->name), Wire::name($base->username)];
        $made = [];
        try {
            $this->role($base->username, $base->secret());
            $made[] = "DROP ROLE IF EXISTS $user";
            $admin->run("CREATE DATABASE $name OWNER $user TEMPLATE template0 ENCODING 'UTF8'");
            $made[] = "DROP DATABASE IF EXISTS $name";
            // Without this every user of the host could sign in here.
            $admin->run("REVOKE ALL ON DATABASE $name FROM PUBLIC");
            if ($admin->version() < 15 && $this->super()) {
                // Before version 15 everybody who gets in may make tables here, a user who should only read as well.
                $inside = $this->to($base->name);
                $inside->run('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
                $inside->run("GRANT ALL ON SCHEMA public TO $user");
            }
        } catch (\Throwable $error) {
            foreach (array_reverse($made) as $undo) {
                rescue(fn () => $admin->run($undo), report: false);
            }
            throw $error;
        }
    }

    public function taken(Own $base): bool
    {
        return $this->admin()->value('SELECT 1 FROM pg_database WHERE datname = '.Wire::text($base->name)) !== null;
    }

    public function password(Own $base, #[\SensitiveParameter] string $password): void
    {
        $this->admin()->run('ALTER ROLE '.Wire::name($base->username).' WITH PASSWORD '.Wire::text(Scram::stored($password)));
    }

    public function drop(Own $base, float $until): bool
    {
        $admin = $this->admin();
        $name = Wire::name($base->name);
        // Everybody who was given rights in this database only, so the readers as well.
        $users = [$base->username, ...$base->exists ? \Databases\Reader::query()->where('own_id', $base->id)->pluck('username')->all() : []];
        if ($admin->version() >= 13) {
            $admin->run("DROP DATABASE IF EXISTS $name WITH (FORCE)");
        } else {
            $admin->run('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = $1', [$base->name]);
            $admin->run("DROP DATABASE IF EXISTS $name");
        }
        foreach ($users as $user) {
            $this->unrole($user);
        }

        return true;
    }

    private function unrole(string $user): void
    {
        $role = Wire::name($user);
        try {
            $this->admin()->run("DROP ROLE IF EXISTS $role");
        } catch (Fault $fault) {
            if ($fault->sign !== '2BP01') {
                throw $fault;
            }
            // It left something in the database one signs in to first.
            $this->admin()->run("DROP OWNED BY $role");
            $this->admin()->run("DROP ROLE IF EXISTS $role");
        }
    }

    public function measure(array $bases, array $before = []): array
    {
        $rows = [];
        foreach ($this->admin()->run('SELECT d.datname, pg_database_size(d.oid), (SELECT count(*) FROM pg_stat_activity a WHERE a.datid = d.oid), s.tup_inserted + s.tup_deleted FROM pg_database d LEFT JOIN pg_stat_database s ON s.datid = d.oid WHERE d.datname = ANY(string_to_array($1, chr(10)))', [implode("\n", array_map(fn (Own $base): string => $base->name, $bases))])['rows'] as [$name, $size, $connections, $mark]) {
            $rows[$name] = [$size, $connections, $mark];
        }
        $all = [];
        foreach ($bases as $base) {
            if (! isset($rows[$base->name])) {
                continue;
            }
            if ($all !== [] && Socket::near()) {
                break;
            }
            [$size, $connections, $mark] = $rows[$base->name];
            $last = $before[$base->id] ?? null;
            // Only where something was written since: counting rows needs a connection of its own.
            $things = $last !== null && $last['mark'] === $mark && $last['things'] !== null ? $last['things'] : rescue(fn (): int => (int) self::as($base, 5)->value('SELECT COALESCE(SUM(n_live_tup), 0)::bigint FROM pg_stat_user_tables'), null, false);
            $all[$base->id] = ['size' => (int) $size, 'things' => $things, 'connections' => (int) $connections, 'mark' => $mark];
        }

        return $all;
    }

    public function people(Own $base): array
    {
        return array_map(fn (array $row): array => [
            'id' => (string) $row['pid'], 'from' => (string) ($row['client'] ?? ''), 'program' => mb_strimwidth((string) $row['application_name'], 0, 80, '…'), 'state' => str_starts_with((string) $row['state'], 'idle in') ? 'open' : ($row['state'] === 'active' ? 'busy' : 'idle'),
            'since' => (int) $row['since'], 'what' => $row['state'] === 'active' ? (string) $row['query'] : '', 'reads' => $row['usename'] !== $base->username, 'ends' => true,
        ], $this->admin()->all('SELECT pid, usename, application_name, host(client_addr) AS client, state, extract(epoch FROM now() - backend_start)::bigint AS since, left(query, 300) AS query FROM pg_stat_activity WHERE datname = $1 ORDER BY backend_start LIMIT 200', [$base->name]));
    }

    public function end(Own $base, string $id): bool
    {
        return ctype_digit($id) && $this->admin()->value('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE pid = $1::int AND datname = $2', [$id, $base->name]) === 't';
    }

    public function reader(Own $base, string $user, #[\SensitiveParameter] string $password): void
    {
        $role = Wire::name($user);
        $this->role($user, $password);
        try {
            $inside = self::as($base, 30);
            if ($inside->version() < 15 && $inside->value("SELECT has_schema_privilege('public', oid, 'CREATE') FROM pg_namespace WHERE nspname = 'public'") === 't') {
                $this->to($base->name)->run('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
                if ($inside->value("SELECT has_schema_privilege('public', oid, 'CREATE') FROM pg_namespace WHERE nspname = 'public'") === 't') {
                    throw Trouble::say('reader_public');
                }
            }
            $inside->run('GRANT CONNECT ON DATABASE '.Wire::name($base->name)." TO $role");
            // What is there, and what its owner will make later.
            foreach (array_column($inside->run("SELECT nspname FROM pg_namespace WHERE nspname NOT LIKE 'pg\\_%' AND nspname <> 'information_schema' AND has_schema_privilege(oid, 'USAGE')")['rows'], 0) as $schema) {
                $inside->run('GRANT USAGE ON SCHEMA '.Wire::name((string) $schema)." TO $role");
                $inside->run('GRANT SELECT ON ALL TABLES IN SCHEMA '.Wire::name((string) $schema)." TO $role");
                $inside->run('GRANT SELECT ON ALL SEQUENCES IN SCHEMA '.Wire::name((string) $schema)." TO $role");
            }
            foreach (['USAGE ON SCHEMAS', 'SELECT ON TABLES', 'SELECT ON SEQUENCES'] as $what) {
                $inside->run("ALTER DEFAULT PRIVILEGES GRANT $what TO $role");
            }
            $this->admin()->run("ALTER ROLE $role SET default_transaction_read_only = on");
        } catch (\Throwable $error) {
            rescue(fn () => $this->unread($base, $user), report: false);
            throw $error;
        }
    }

    public function unread(Own $base, string $user): void
    {
        $role = Wire::name($user);
        if ($this->admin()->value('SELECT 1 FROM pg_roles WHERE rolname = $1', [$user]) === null) {
            return;
        }
        $this->admin()->run('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE usename = $1', [$user]);
        // The rights were given by the owner of the database, so they go away as that one or as an administrator who belongs to both.
        $this->to($base->name)->run("DROP OWNED BY $role");
        $this->unrole($user);
    }
}
