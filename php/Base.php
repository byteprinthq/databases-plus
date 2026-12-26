<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Hashids;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\DatabaseHost;
use Pterodactyl\Models\Server;

/** One database a server has: of the panel itself (MySQL, MariaDB), or one of our kinds. Everything that works for all of them starts here. */
final readonly class Base
{
    public string $id;

    public string $kind;

    public string $name;

    public string $username;

    /** The server it was made for. Others may use it as well. */
    public int $home;

    private function __construct(public ?Database $panel, public ?Own $own)
    {
        $this->id = $panel !== null ? Hashids::encode($panel->id) : "x-$own->id";
        $this->kind = $own->kind ?? 'mysql';
        $this->name = $panel->database ?? $own->name;
        $this->username = $panel->username ?? $own->username;
        $this->home = (int) ($panel->server_id ?? $own->server_id);
    }

    public static function from(Database|Own $one): self
    {
        return $one instanceof Database ? new self($one, null) : new self(null, $one);
    }

    /** One this server may use. @param bool $shared also one of another server of the same owner */
    public static function find(Server $server, string $id, bool $shared = true): ?self
    {
        if (preg_match('/^x-([0-9a-f-]{36})$/D', $id, $found) === 1) {
            $one = Own::query()->with('host')->whereNull('leaving_at')->find($found[1]);
        } else {
            $key = Hashids::decodeFirst($id);
            $one = $key === null ? null : Database::query()->with('host')->find($key);
        }
        if ($one === null) {
            return null;
        }
        $base = self::from($one);

        return $base->home === $server->id || ($shared && self::sharedWith($server)->contains(fn (object $row): bool => $base->is($row))) ? $base : null;
    }

    /** All a server may use, its own first. @return list<self> */
    public static function all(Server $server): array
    {
        $shares = self::sharedWith($server);
        $order = fn (string $table, string $name) => fn (Builder $query) => $query->orderByRaw("$table.server_id = ? DESC", [$server->id])->orderBy($name);
        $panel = Database::query()->with('host')->where(fn (Builder $query) => $query->where('server_id', $server->id)->orWhereIn('id', $shares->pluck('database_id')->filter()))->tap($order('databases', 'database'))->get();
        $own = Own::query()->with('host')->whereNull('leaving_at')->where(fn (Builder $query) => $query->where('server_id', $server->id)->orWhereIn('id', $shares->pluck('own_id')->filter()))->tap($order('dbplus_bases', 'name'))->get();

        return [...$panel->map(self::from(...))->all(), ...$own->map(self::from(...))->all()];
    }

    /** Ends by itself when a server gets another owner: it is asked anew each time. @return Collection<int, object> */
    private static function sharedWith(Server $server): Collection
    {
        return DB::table('dbplus_shares')->where('dbplus_shares.server_id', $server->id)
            ->leftJoin('databases', 'databases.id', '=', 'dbplus_shares.database_id')->leftJoin('dbplus_bases', 'dbplus_bases.id', '=', 'dbplus_shares.own_id')
            ->join('servers', fn ($join) => $join->whereRaw('servers.id = COALESCE(databases.server_id, dbplus_bases.server_id)'))
            ->where('servers.owner_id', $server->owner_id)->get(['dbplus_shares.database_id', 'dbplus_shares.own_id']);
    }

    /** How it is written in our own tables. @return array{database_id: int|null, own_id: string|null} */
    public function key(): array
    {
        return ['database_id' => $this->panel?->id, 'own_id' => $this->own?->id];
    }

    public function is(object $row): bool
    {
        return $this->panel !== null ? (int) ($row->database_id ?? 0) === $this->panel->id : ($row->own_id ?? null) === $this->own->id;
    }

    /** For what only works with the databases of the panel. */
    public function mysql(): Database
    {
        return $this->panel ?? throw Trouble::say('other_kind');
    }

    public function secret(): string
    {
        return $this->panel !== null ? Crypt::decrypt($this->panel->password) : $this->own->secret();
    }

    /** What people type into their programs. @return array{host: string, port: int, tls: bool} */
    public function place(): array
    {
        if ($this->panel !== null) {
            return ['host' => $this->panel->host->host, 'port' => $this->panel->host->port, 'tls' => false];
        }
        $host = $this->own->host;

        return ['host' => $host->shown_host ?: $host->host, 'port' => $host->shown_port ?: $host->port, 'tls' => $host->tls !== 'off'];
    }

    public function covered(): bool
    {
        return $this->panel === null || Rules::covers($this->panel->host);
    }

    public function engine(): Engine
    {
        return $this->own?->host->engine() ?? throw Trouble::say('other_kind');
    }

    /** An entry for the activity log of the server. */
    public function told(string $event, Server $server): \Pterodactyl\Services\Activity\ActivityLogService
    {
        return Activity::event("server:databases.$event")->subject(...array_filter([$server, $this->panel]))->property('name', $this->name);
    }

    public function host(): DatabaseHost|Host
    {
        return $this->panel->host ?? $this->own->host;
    }
}
