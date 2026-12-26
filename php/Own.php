<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Pterodactyl\Models\Server;

/**
 * A database of one of our kinds. With Redis it is all keys that begin with its name and a colon.
 *
 * @property string $id
 * @property int $host_id
 * @property int|null $server_id
 * @property 'postgres'|'mongo'|'redis' $kind
 * @property string $name
 * @property string $username
 * @property string $password
 * @property \Carbon\CarbonImmutable|null $leaving_at
 */
final class Own extends Model
{
    use HasUuids;

    protected $table = 'dbplus_bases';

    protected $guarded = [];

    protected $hidden = ['password'];

    protected $casts = ['host_id' => 'integer', 'server_id' => 'integer', 'leaving_at' => 'datetime'];

    /** @return BelongsTo<Host, $this> */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Host::class);
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function secret(): string
    {
        return Crypt::decryptString($this->password);
    }

    /** What every key of it begins with. Only for Redis. */
    public function prefix(): string
    {
        return "$this->name:";
    }
}
