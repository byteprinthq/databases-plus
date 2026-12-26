<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\DatabaseHost;

/**
 * What is to be removed on a host of the panel. The panel forgets the databases of a server first and asks their host afterwards, so it is
 * written down in the moment the panel forgets one, in the same transaction: either both happen or neither. Nothing hangs on a server or a
 * database here, and an entry goes only when the host has done it. While the database is still in the panel an entry means nothing.
 *
 * @property int $id
 * @property int $server its number, the server may be gone
 * @property int $database_id its number, the database may be gone
 * @property int $host_id
 * @property string|null $name the database itself, null for a user who only reads
 * @property string $username
 * @property string $remote
 */
final class Left extends Model
{
    protected $table = 'dbplus_left';

    protected $guarded = [];

    protected $casts = ['server' => 'integer', 'database_id' => 'integer', 'host_id' => 'integer'];

    /** Always the state of now, in place of what an earlier try left. Once the panel has forgotten the database, what stands here stays. */
    public static function note(Database $base): void
    {
        DB::transaction(function () use ($base): void {
            // Holds back whoever adds a user or notes the same at this moment.
            $now = Database::query()->whereKey($base->id)->lockForUpdate()->first();
            if ($now === null) {
                return;
            }
            self::query()->where('database_id', $now->id)->delete();
            $one = ['server' => $now->server_id, 'database_id' => $now->id, 'host_id' => $now->database_host_id];
            foreach (Reader::query()->where('database_id', $now->id)->sharedLock()->get() as $reader) {
                self::query()->create($one + ['username' => $reader->username, 'remote' => (string) $reader->remote]);
            }
            self::query()->create($one + ['name' => $now->database, 'username' => $now->username, 'remote' => $now->remote]);
        }, 3);
    }

    /** A user who came to the host while the panel was forgetting the database. */
    public static function late(Database $base, Reader $reader): void
    {
        $known = self::query()->where('database_id', $base->id);
        if ((clone $known)->exists() || ! Database::query()->whereKey($base->id)->exists()) {
            $known->where('username', $reader->username)->exists() || self::query()->create(['server' => $base->server_id, 'database_id' => $base->id, 'host_id' => $base->database_host_id, 'username' => $reader->username, 'remote' => (string) $reader->remote]);
        }
    }

    /** Of tries that broke off: the database is still there. @return Builder<self> */
    public static function stale(): Builder
    {
        return self::query()->where('created_at', '<', now()->subHour())->whereIn('database_id', Database::query()->select('id'));
    }

    /** @return Builder<self> */
    public static function open(): Builder
    {
        return self::query()->whereNotIn('database_id', Database::query()->select('id'));
    }

    /** Asks the host. Its entry goes when that worked, or when somebody else has the name by now, or when the panel no longer knows the host. */
    public function clear(int $patience = 3): void
    {
        $host = DatabaseHost::query()->find($this->host_id);
        $again = Database::query()->where('database_host_id', $this->host_id)->where(fn (Builder $query) => $query->where('database', $this->name)->orWhere('username', $this->username))->exists();
        if ($host !== null && ! $again) {
            $engine = new Engines\Mysql($host, $patience, $patience);
            if ($this->name !== null) {
                $engine->drop($this->name);
            }
            $engine->unread($this->username, $this->remote);
        }
        $this->delete();
    }
}
