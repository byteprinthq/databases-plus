<?php

declare(strict_types=1);

namespace Databases;

use Databases\Wire\Address;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;
use Pterodactyl\Models\Server;

/**
 * A PostgreSQL, MongoDB, Redis or Valkey the administrator added. Only administrators say where one is; what a customer types never leads here.
 *
 * @property int $id
 * @property 'postgres'|'mongo'|'redis' $kind
 * @property string $name
 * @property string $host
 * @property int $port
 * @property string|null $username
 * @property string $password
 * @property string|null $start the database one signs in to first
 * @property 'off'|'on'|'strict' $tls
 * @property string|null $ca
 * @property int|null $node_id
 * @property int|null $most
 * @property int $connections
 * @property bool $scripts
 * @property string|null $shown_host
 * @property int|null $shown_port
 * @property bool $enabled
 * @property array<string, mixed>|null $checked
 */
final class Host extends Model
{
    public const array KINDS = ['postgres', 'mongo', 'redis'];

    public const array PORTS = ['postgres' => 5432, 'mongo' => 27017, 'redis' => 6379];

    protected $table = 'dbplus_hosts';

    protected $guarded = [];

    protected $hidden = ['password'];

    protected $casts = ['port' => 'integer', 'node_id' => 'integer', 'most' => 'integer', 'connections' => 'integer', 'scripts' => 'boolean', 'shown_port' => 'integer', 'enabled' => 'boolean', 'checked' => 'array'];

    /** @return HasMany<Own, $this> */
    public function bases(): HasMany
    {
        return $this->hasMany(Own::class);
    }

    /** The same under the name the address of a request has for it. @return HasMany<Own, $this> */
    public function owns(): HasMany
    {
        return $this->bases();
    }

    public function address(): Address
    {
        return new Address($this->host, $this->port, $this->tls, $this->ca);
    }

    public function secret(): string
    {
        return Crypt::decryptString($this->password);
    }

    public function engine(): Engine
    {
        return match ($this->kind) {
            'postgres' => new Engines\Postgres($this),
            'mongo' => new Engines\Mongo($this),
            'redis' => new Engines\Redis($this),
        };
    }

    /** The host a new database of this kind goes to: one of the server's own node first, then the emptiest. */
    public static function pick(string $kind, Server $server): ?self
    {
        return self::fitting($kind, $server)->sortBy([fn (self $a, self $b): int => ($b->node_id !== null) <=> ($a->node_id !== null), fn (self $a, self $b): int => $a->bases_count <=> $b->bases_count])->first();
    }

    /** @return \Illuminate\Support\Collection<int, self> */
    private static function fitting(string $kind, Server $server): \Illuminate\Support\Collection
    {
        return self::query()->where(['kind' => $kind, 'enabled' => true])->where(fn ($query) => $query->whereNull('node_id')->orWhere('node_id', $server->node_id))
            ->withCount('bases')->get()->filter(fn (self $host): bool => $host->most === null || $host->bases_count < $host->most)->values()->toBase();
    }

    /** What a new database can be here, besides the kind of the panel itself. @return list<string> */
    public static function kinds(Server $server): array
    {
        return array_values(array_filter(self::KINDS, fn (string $kind): bool => Rules::kind($kind, $server) && self::fitting($kind, $server)->isNotEmpty()));
    }

    /** Whether the panel itself would find a host for a database of its own kind, by its own rules. */
    public static function panelHas(Server $server): bool
    {
        return (bool) config('pterodactyl.client_features.databases.enabled')
            && \Pterodactyl\Models\DatabaseHost::query()->when(! config('pterodactyl.client_features.databases.allow_random'), fn ($query) => $query->where('node_id', $server->node_id))->exists();
    }
}
