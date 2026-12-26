<?php

declare(strict_types=1);

namespace Databases\Engines;

use Databases\Engine;
use Databases\Host;
use Databases\Own;
use Databases\Trouble;
use Databases\Wire\Fault;
use Databases\Wire\Mongo as Wire;
use Databases\Wire\Raw;
use Databases\Wire\Socket;
use Illuminate\Support\Str;

final class Mongo implements Engine
{
    private ?Wire $admin = null;

    public function __construct(private readonly Host $host) {}

    private function admin(): Wire
    {
        return $this->admin ??= Boss::in(fn (): Wire => new Wire($this->host->address(), (string) $this->host->username, $this->host->secret(), 'admin', $this->host->start ?: 'admin', 20));
    }

    /** The one of the user of a database. The user lives in that database, so an address needs nothing more. */
    public static function as(Own $base, float $seconds = 15): Wire
    {
        return new Wire($base->host->address(), $base->username, $base->secret(), $base->name, $base->name, $seconds);
    }

    public function check(): array
    {
        $check = new Check;
        $check->step('reach', fn () => $this->admin());
        $check->step('version', function () use ($check): void {
            $version = (string) ($this->admin()->run(['buildInfo' => 1])->version ?? '?');
            $check->version = 'MongoDB '.Fault::clean($version);
            if ((int) $version < 5) {
                throw Trouble::say('host_too_old', ['version' => 'MongoDB 5']);
            }
        });
        $check->step('rights', function (): void {
            if (! ($this->admin()->hello->isWritablePrimary ?? false)) {
                throw Trouble::say('host_not_primary');
            }
            // A host without passwords lets everybody in, whatever user we make.
            $open = rescue(function (): bool {
                (new Wire($this->host->address(), null, '', 'admin'))->run(['listDatabases' => 1, 'nameOnly' => true]);

                return true;
            }, false, false);
            if ($open) {
                throw Trouble::say('host_open');
            }
        });
        $trial = (new Own)->forceFill(['id' => (string) Str::uuid(), 'kind' => 'mongo', 'name' => 'byteprint_check_'.Str::lower(Str::random(8)), 'username' => 'byteprint_check', 'password' => encrypt(Str::random(28), false)]);
        $trial->setRelation('host', $this->host);
        $made = false;
        $check->step('make', function () use ($trial, &$made): void {
            $this->make($trial);
            $made = true;
        });
        $check->step('use', fn () => self::as($trial)->run(['insert' => 'trial', 'documents' => [['a' => 1]]]));
        if ($made) {
            try {
                $this->drop($trial, microtime(true) + 15);
                $check->step('drop', fn () => null);
            } catch (\Throwable $error) {
                $check->step('drop', fn () => throw $error);
            }
        }
        if ($check->good()) {
            $check->step('watch', fn () => $this->admin()->all(['aggregate' => 1, 'pipeline' => [['$currentOp' => ['allUsers' => true, 'idleConnections' => true]], ['$limit' => 1]], 'cursor' => new \stdClass]));
        }

        return $check->answer();
    }

    public function make(Own $base): void
    {
        // MongoDB makes the database with the first document. Until then only its user is there.
        $this->user($base, $base->username, $base->secret(), 'readWrite');
    }

    /**
     * Whether something of this name is there that we do not know: of another panel on the same host, or from before this one was set up again.
     * MongoDB itself would let the new user in without a word.
     */
    public function taken(Own $base): bool
    {
        return ($this->admin()->run(['usersInfo' => 1, '$db' => $base->name])->users ?? []) !== []
            || ($this->admin()->run(['listCollections' => 1, 'nameOnly' => true, '$db' => $base->name])->cursor->firstBatch ?? []) !== [];
    }

    private function user(Own $base, string $user, #[\SensitiveParameter] string $password, string $role): void
    {
        $this->admin()->run(['createUser' => $user, 'pwd' => $password, 'roles' => [['role' => $role, 'db' => $base->name]], 'mechanisms' => ['SCRAM-SHA-256'], '$db' => $base->name]);
    }

    public function password(Own $base, #[\SensitiveParameter] string $password): void
    {
        try {
            $this->admin()->run(['updateUser' => $base->username, 'pwd' => $password, 'mechanisms' => ['SCRAM-SHA-256'], '$db' => $base->name]);
        } catch (Fault $fault) {
            if ($fault->sign !== '11') {
                throw $fault;
            }
            $this->user($base, $base->username, $password, 'readWrite');
        }
    }

    public function drop(Own $base, float $until): bool
    {
        // The users first: nobody writes the database back while it goes.
        $this->admin()->run(['dropAllUsersFromDatabase' => 1, '$db' => $base->name]);
        $this->admin()->run(['dropDatabase' => 1, '$db' => $base->name]);

        return true;
    }

    /** @return array<string, int> how many connections each user of a database has */
    private function count(): array
    {
        $count = [];
        $this->admin()->each(['aggregate' => 1, 'pipeline' => [['$currentOp' => ['allUsers' => true, 'idleConnections' => true]], ['$match' => ['effectiveUsers.0' => ['$exists' => true], 'client' => ['$exists' => true]]], ['$project' => ['connectionId' => 1, 'effectiveUsers' => 1]]], 'cursor' => new \stdClass], function (Raw $one) use (&$count): void {
            $op = $one->read();
            foreach ($op->effectiveUsers ?? [] as $user) {
                $count[(string) ($user->db ?? '')][(string) Wire::number($op->connectionId ?? 0)] = true;
            }
        });

        return array_map(count(...), $count);
    }

    public function measure(array $bases, array $before = []): array
    {
        $count = rescue($this->count(...), null, false);
        $all = [];
        foreach ($bases as $base) {
            if ($all !== [] && Socket::near()) {
                break;
            }
            $is = $this->admin()->run(['dbStats' => 1, '$db' => $base->name]);
            $all[$base->id] = ['size' => (int) Wire::number($is->totalSize ?? 0) ?: (int) (Wire::number($is->storageSize ?? 0) + Wire::number($is->indexSize ?? 0)), 'things' => (int) Wire::number($is->objects ?? 0), 'connections' => $count === null ? null : $count[$base->name] ?? 0];
        }

        return $all;
    }

    /** @return list<\stdClass> */
    private function ops(Own $base): array
    {
        return array_map(fn (Raw $one): \stdClass => $one->read(), $this->admin()->all(['aggregate' => 1, 'pipeline' => [['$currentOp' => ['allUsers' => true, 'idleConnections' => true]], ['$match' => ['effectiveUsers.db' => $base->name, 'client' => ['$exists' => true]]], ['$limit' => 200]], 'cursor' => new \stdClass]));
    }

    public function people(Own $base): array
    {
        return array_map(function (\stdClass $op) use ($base): array {
            $command = $op->command ?? new \stdClass;
            $verb = (string) (array_key_first(get_object_vars($command)) ?? '');
            $about = ($op->clientMetadata->application->name ?? '') ?: ($op->clientMetadata->driver->name ?? '');
            $busy = (bool) ($op->active ?? false);

            // MongoDB can stop what a connection is doing, but not close it.
            return ['id' => $busy ? (string) Wire::number($op->opid ?? 0) : 'c'.Wire::number($op->connectionId ?? 0), 'from' => (string) preg_replace('/:\d+$/', '', (string) $op->client), 'program' => mb_strimwidth(is_string($about) ? $about : '', 0, 80, '…'), 'state' => $busy ? 'busy' : 'idle',
                'since' => $busy ? (int) Wire::number($op->secs_running ?? 0) : null, 'what' => $busy && $verb !== '' ? mb_strimwidth($verb.' '.(is_string($command->{$verb}) ? $command->{$verb} : ''), 0, 300, '…') : '', 'reads' => ($op->effectiveUsers[0]->user ?? '') !== $base->username, 'ends' => $busy];
        }, $this->ops($base));
    }

    public function end(Own $base, string $id): bool
    {
        foreach ($this->ops($base) as $op) {
            if (($op->active ?? false) && (string) Wire::number($op->opid ?? -1) === $id) {
                $this->admin()->run(['killOp' => 1, 'op' => $op->opid]);

                return true;
            }
        }

        return false;
    }

    public function reader(Own $base, string $user, #[\SensitiveParameter] string $password): void
    {
        $this->user($base, $user, $password, 'read');
    }

    public function unread(Own $base, string $user): void
    {
        try {
            $this->admin()->run(['dropUser' => $user, '$db' => $base->name]);
        } catch (Fault $fault) {
            if ($fault->sign !== '11') {
                throw $fault;
            }
        }
    }
}
