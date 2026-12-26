<?php

declare(strict_types=1);

namespace Databases\Engines;

use Databases\Engine;
use Databases\Host;
use Databases\Own;
use Databases\Reader;
use Databases\Trouble;
use Databases\Wire\Fault;
use Databases\Wire\Redis as Wire;
use Databases\Wire\Socket;
use Illuminate\Support\Str;

/**
 * Redis and Valkey have no databases with rights of their own. What a server gets is a user who sees only keys and channels that begin
 * with its name: the host itself holds that line, with its access lists. Commands that look past keys, such as SCAN, KEYS, DBSIZE and
 * everything for administrators, are not given, because they would show or hit what belongs to others.
 */
final class Redis implements Engine
{
    /** What such a user may do. Named one by one, so that a new kind of command is not allowed by accident. */
    private const array MAY = ['-@all', '+@string', '+@hash', '+@list', '+@set', '+@sortedset', '+@stream', '+@bitmap', '+@hyperloglog', '+@geo', '+@keyspace', '+@transaction', '+@pubsub', '+@connection'];

    private const array NOT = ['-@admin', '-@dangerous', '-scan', '-randomkey', '-dbsize', '-swapdb', '-move', '-pubsub', '-client', '-select'];

    /** Harmless words programs say when they connect, and the only number there is. */
    private const array PLUS = ['+select|0', '+client|setname', '+client|getname', '+client|id', '+ping'];

    private ?Wire $admin = null;

    public function __construct(private readonly Host $host) {}

    public function admin(): Wire
    {
        return $this->admin ??= Boss::in(fn (): Wire => new Wire($this->host->address(), $this->host->username ?: null, $this->host->secret(), 20));
    }

    /** The one of the user of a database. */
    public static function as(Own $base, float $seconds = 15): Wire
    {
        return new Wire($base->host->address(), $base->username, $base->secret(), $seconds);
    }

    /** @return array<string, string> */
    private function info(string $part): array
    {
        $about = [];
        foreach (preg_split('/\r?\n/', (string) $this->admin()->run('INFO', $part)) ?: [] as $line) {
            [$name, $value] = explode(':', $line, 2) + ['', ''];
            $about[$name] = trim($value);
        }

        return $about;
    }

    private function version(): int
    {
        return (int) ($this->info('server')['redis_version'] ?? 0);
    }

    public function check(): array
    {
        $check = new Check;
        $check->step('reach', fn () => $this->admin()->run('PING'));
        $check->step('version', function () use ($check): void {
            $about = $this->info('server');
            $check->version = Fault::clean(isset($about['valkey_version']) ? "Valkey {$about['valkey_version']}" : 'Redis '.($about['redis_version'] ?? '?'));
            // Before 6 there are no users, and before 6.2 everybody hears every channel: servers could not be kept apart.
            if (version_compare($about['redis_version'] ?? '0', '6.2', '<')) {
                throw Trouble::say('host_no_acl');
            }
            if (($about['redis_mode'] ?? 'standalone') === 'cluster') {
                throw Trouble::say('host_cluster');
            }
            if (($this->info('replication')['role'] ?? 'master') !== 'master') {
                throw Trouble::say('host_not_primary');
            }
        });
        $check->step('rights', function (): void {
            $this->admin()->run('ACL', 'WHOAMI');
            $open = rescue(fn (): bool => (new Wire($this->host->address(), null, null, 5))->run('PING') === 'PONG', false, false);
            if ($open) {
                throw Trouble::say('host_open');
            }
        });
        $trial = (new Own)->forceFill(['id' => (string) Str::uuid(), 'kind' => 'redis', 'name' => 'byteprint_check_'.Str::lower(Str::random(8)), 'username' => 'byteprint_check_'.Str::lower(Str::random(8)), 'password' => encrypt(Str::random(28), false)]);
        $trial->setRelation('host', $this->host);
        $made = false;
        $check->step('make', function () use ($trial, &$made): void {
            $this->make($trial);
            $made = true;
        });
        $check->step('use', function () use ($trial): void {
            $wire = self::as($trial);
            $wire->run('SET', $trial->prefix().'trial', '1');
            foreach ([['SET', 'byteprint_check_other', '1'], ['SCAN', '0'], ['ACL', 'LIST']] as $not) {
                if (! $wire->many([$not])[0] instanceof Fault) {
                    throw Trouble::say('host_acl_weak');
                }
            }
        });
        if ($made) {
            try {
                $this->drop($trial, microtime(true) + 15);
                $check->step('drop', fn () => null);
            } catch (\Throwable $error) {
                $check->step('drop', fn () => throw $error);
            }
        }
        if ($check->good() && ! $this->keep()) {
            $check->note('redis_forgets');
        }

        return $check->answer();
    }

    /** Writes the users down, so that they are there after a restart. False when the host has no place for them; then we make them again. */
    private function keep(): bool
    {
        foreach ([['ACL', 'SAVE'], ['CONFIG', 'REWRITE']] as $command) {
            if ($this->admin()->many([$command])[0] === 'OK') {
                return true;
            }
        }

        return false;
    }

    private static function pattern(Own $base): string
    {
        // Our own names hold only letters, digits, "_" and "-", so nothing in them has a second meaning here.
        return $base->prefix().'*';
    }

    private function user(Own $base, string $user, #[\SensitiveParameter] string $password): void
    {
        $scripts = $this->host->scripts ? ['+eval', '+evalsha', ...($this->version() >= 7 ? ['+eval_ro', '+evalsha_ro', '+script|load', '+script|exists'] : [])] : [];
        $rules = ['reset', 'on', '#'.hash('sha256', $password), '~'.self::pattern($base)];
        // Redis 6.2 gives a new user all channels, later ones give none: so first none, then its own.
        $channels = ['resetchannels', '&'.self::pattern($base)];
        $this->set($user, [...$rules, ...$channels, ...self::MAY, ...self::NOT, ...self::PLUS, ...$scripts]);
    }

    /** @param list<string> $rules */
    private function set(string $user, array $rules): void
    {
        $answer = $this->admin()->many([['ACL', 'SETUSER', $user, ...$rules]])[0];
        if ($answer instanceof Fault) {
            // A user half made is worse than none.
            $this->admin()->many([['ACL', 'DELUSER', $user]]);
            throw $answer->sign === 'ERR' && str_contains(strtolower($answer->theirs), 'unknown command') ? Trouble::say('host_no_acl') : $answer;
        }
        $this->keep();
    }

    public function make(Own $base): void
    {
        $this->user($base, $base->username, $base->secret());
    }

    /**
     * Whether something of this name is there that we do not know: of another panel on the same host, or from before this one was set up again.
     * First by the users, which is quick. Keys without a user are looked for as well, but not for ever.
     */
    public function taken(Own $base): bool
    {
        if (array_any((array) $this->admin()->run('ACL', 'LIST'), fn (mixed $line): bool => str_contains((string) $line, '~'.self::pattern($base)))) {
            return true;
        }
        $until = microtime(true) + 3;
        $at = '0';
        do {
            [$at, $keys] = $this->admin()->run('SCAN', $at, 'MATCH', self::pattern($base), 'COUNT', 5000);
        } while ($keys === [] && (string) $at !== '0' && microtime(true) < $until);

        return $keys !== [];
    }

    public function password(Own $base, #[\SensitiveParameter] string $password): void
    {
        $this->user($base, $base->username, $password);
    }

    /** After a restart a host without a place for users knows none of them. @param list<Own> $bases */
    public function heal(array $bases): void
    {
        $there = array_flip((array) $this->admin()->run('ACL', 'USERS'));
        $readers = Reader::query()->whereIn('own_id', array_map(fn (Own $base): string => $base->id, $bases))->get()->groupBy('own_id');
        foreach ($bases as $base) {
            if (! isset($there[$base->username])) {
                $this->make($base);
            }
            foreach ($readers->get($base->id) ?? [] as $reader) {
                if (! isset($there[$reader->username])) {
                    $this->reader($base, $reader->username, $reader->secret());
                }
            }
        }
    }

    public function drop(Own $base, float $until): bool
    {
        $users = [$base->username, ...$base->exists ? Reader::query()->where('own_id', $base->id)->pluck('username')->all() : []];
        $this->admin()->run('ACL', 'DELUSER', ...$users);
        $this->keep();
        $at = '0';
        do {
            [$at, $keys] = $this->admin()->run('SCAN', $at, 'MATCH', self::pattern($base), 'COUNT', 2000);
            if ($keys !== []) {
                $this->admin()->run('UNLINK', ...$keys);
            }
            if ($at !== '0' && microtime(true) > $until) {
                return false;
            }
        } while ($at !== '0');

        return true;
    }

    public function measure(array $bases, array $before = []): array
    {
        $names = [];
        foreach ($bases as $base) {
            $names[$base->name] = $base->id;
        }
        $count = $size = $looked = array_fill_keys(array_values($names), 0);
        $until = microtime(true) + 15;
        $at = '0';
        // One walk over the whole host for all of them. On a very large one it ends early, and then nothing is claimed.
        do {
            [$at, $keys] = $this->admin()->run('SCAN', $at, 'COUNT', 2000);
            $ask = $whose = [];
            foreach ($keys as $key) {
                $id = $names[strstr($key, ':', true) ?: ''] ?? null;
                if ($id === null) {
                    continue;
                }
                $count[$id]++;
                // The room of the first thousand is measured, that of the others taken from them.
                if ($looked[$id] < 1000) {
                    $looked[$id]++;
                    $ask[] = ['MEMORY', 'USAGE', $key];
                    $whose[] = $id;
                }
            }
            foreach ($ask === [] ? [] : $this->admin()->many($ask) as $n => $bytes) {
                $size[$whose[$n]] += is_int($bytes) ? $bytes : 0;
            }
        } while ($at !== '0' && microtime(true) < $until && ! Socket::near(2));
        $people = [];
        foreach ($this->clients() as $client) {
            $people[$client['user'] ?? ''] = ($people[$client['user'] ?? ''] ?? 0) + 1;
        }
        $readers = Reader::query()->whereIn('own_id', array_values($names))->get()->groupBy('own_id');
        $all = [];
        foreach ($bases as $base) {
            $id = $base->id;
            $all[$id] = [
                'size' => $at === '0' ? ($looked[$id] === 0 ? 0 : (int) round($size[$id] / $looked[$id] * $count[$id])) : null, 'things' => $at === '0' ? $count[$id] : null,
                'connections' => array_sum(array_map(fn (string $user): int => $people[$user] ?? 0, [$base->username, ...($readers->get($id)?->pluck('username')->all() ?? [])])),
            ];
        }

        return $all;
    }

    /** @return list<array<string, string>> */
    private function clients(): array
    {
        $clients = [];
        foreach (explode("\n", (string) $this->admin()->run('CLIENT', 'LIST')) as $line) {
            $one = [];
            foreach (explode(' ', trim($line)) as $part) {
                [$name, $value] = explode('=', $part, 2) + ['', ''];
                $one[$name] = $value;
            }
            if (isset($one['id'])) {
                $clients[] = $one;
            }
        }

        return $clients;
    }

    /** @return list<array<string, string>> */
    private function mine(Own $base): array
    {
        $users = [$base->username, ...Reader::query()->where('own_id', $base->id)->pluck('username')->all()];

        return array_values(array_filter($this->clients(), fn (array $one): bool => in_array($one['user'] ?? '', $users, true)));
    }

    public function people(Own $base): array
    {
        return array_map(fn (array $one): array => [
            'id' => $one['id'], 'from' => (string) preg_replace('/:\d+$/', '', $one['addr'] ?? ''), 'program' => mb_strimwidth(($one['name'] ?? '') ?: ($one['lib-name'] ?? ''), 0, 80, '…'), 'state' => (int) ($one['idle'] ?? 0) < 2 ? 'busy' : 'idle',
            'since' => (int) ($one['age'] ?? 0), 'what' => ($one['cmd'] ?? 'NULL') === 'NULL' ? '' : $one['cmd'], 'reads' => $one['user'] !== $base->username, 'ends' => true,
        ], array_slice($this->mine($base), 0, 200));
    }

    public function end(Own $base, string $id): bool
    {
        foreach ($this->mine($base) as $one) {
            if ($one['id'] === $id) {
                return $this->admin()->run('CLIENT', 'KILL', 'ID', $id) === 1;
            }
        }

        return false;
    }

    public function reader(Own $base, string $user, #[\SensitiveParameter] string $password): void
    {
        $this->set($user, ['reset', 'on', '#'.hash('sha256', $password), '~'.self::pattern($base), 'resetchannels', '&'.self::pattern($base), '-@all', '+@read', '+@connection', '+@pubsub', ...self::NOT, '-publish', '-@write', '-@scripting', ...self::PLUS]);
    }

    public function unread(Own $base, string $user): void
    {
        $this->admin()->run('ACL', 'DELUSER', $user);
        $this->keep();
    }
}
