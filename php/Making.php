<?php

declare(strict_types=1);

namespace Databases;

use Closure;
use Databases\Wire\Fault;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Pterodactyl\Exceptions\Service\Database\TooManyDatabasesException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Server;
use Throwable;

/** Makes and removes databases of our kinds. They and those of the panel share the limit the panel has for a server. */
final class Making
{
    /** How many a server has, of every kind. */
    public static function count(Server $server): int
    {
        return Database::query()->where('server_id', $server->id)->count() + Own::query()->where('server_id', $server->id)->whereNull('leaving_at')->count();
    }

    /**
     * One at a time for a server, whatever kind it is, so that two at the same moment do not pass the limit together.
     *
     * @template T
     *
     * @param  Closure(): T  $make
     * @return T
     */
    public static function within(Server $server, Closure $make): mixed
    {
        try {
            return Cache::lock("dbplus:make:$server->id", 60)->block(15, function () use ($server, $make): mixed {
                throw_if(self::count($server) >= (int) Server::query()->whereKey($server->id)->value('database_limit'), TooManyDatabasesException::class);

                return $make();
            });
        } catch (LockTimeoutException) {
            throw Trouble::say('one_at_a_time', status: 429);
        }
    }

    public static function make(Server $server, string $kind, string $name): Own
    {
        return self::within($server, function () use ($server, $kind, $name): Own {
            $full = self::name($server, $name);
            if (Own::query()->where(['server_id' => $server->id, 'kind' => $kind, 'name' => $full])->exists()) {
                throw Trouble::say('name_taken');
            }
            $host = Host::pick($kind, $server) ?? throw Trouble::say('no_host');
            $own = new Own(['host_id' => $host->id, 'server_id' => $server->id, 'kind' => $kind, 'name' => $full, 'username' => 'u'.$server->id.'_'.Str::lower(Str::random(10)), 'password' => Crypt::encryptString(self::password())]);
            try {
                throw_if($host->engine()->taken($own->setRelation('host', $host)), Trouble::say('name_there'));
            } catch (Throwable $error) {
                throw Trouble::from($error);
            }
            // Written first: if we are stopped in the middle, the entry is there and can be removed like any other.
            $own->save();
            $own->setRelation('host', $host);
            try {
                $host->engine()->make($own);
            } catch (Throwable $error) {
                // A host that fell silent in the middle may have made it all the same. Then the entry stays and waits to be removed.
                if ($error instanceof Fault && in_array($error->kind, ['silent', 'lost'], true)) {
                    $own->forceFill(['leaving_at' => now(), 'updated_at' => now()->subHour()])->save(['timestamps' => false]);
                } else {
                    $own->delete();
                }
                throw Trouble::from($error);
            }
            Activity::event('server:databases.make')->subject($server)->property(['name' => $full, 'kind' => Rules::KINDS[$kind]])->log();

            return $own;
        });
    }

    /** The way the panel does it: "s12_" and the name. */
    public static function name(Server $server, string $name): string
    {
        return mb_strtolower(sprintf('s%d_%s', $server->id, mb_substr($name, 0, 48 - strlen("s{$server->id}_"))));
    }

    /** Letters and digits only, so that it needs no care in an address or a file of settings. */
    public static function password(): string
    {
        return Str::random(28);
    }

    /** A new password: first at the host, then here. */
    public static function renew(Own $own): void
    {
        $password = self::password();
        Cache::lock("dbplus:renew:$own->id", 30)->block(10, function () use ($own, $password): void {
            $own->host->engine()->password($own, $password);
            $own->forceFill(['password' => Crypt::encryptString($password)])->save();
        });
    }

    /**
     * Takes it away. From this moment nobody can use it; what is large may take a while longer and is finished by the hourly work.
     *
     * @throws Trouble when the host does not answer and nothing was done
     */
    public static function remove(Own $own, int $seconds = 20): void
    {
        $was = $own->leaving_at;
        $own->forceFill(['leaving_at' => $was ?? now()])->save();
        // Whoever adds a user to it at this moment comes first, and afterwards nobody can any more.
        $lock = Cache::lock('dbplus:readers:'.Base::from($own)->id, 30);
        rescue(fn () => $lock->block(10), report: false);
        try {
            if ($own->host->engine()->drop($own, microtime(true) + $seconds)) {
                self::forget($own);
            }
        } catch (Throwable $error) {
            // Of a server that still is there it stays in the list, so that people see it and can try again.
            if ($own->server_id !== null && $was === null) {
                $own->forceFill(['leaving_at' => null])->save();
            }
            throw Trouble::from($error);
        } finally {
            $lock->release();
        }
    }

    private static function forget(Own $own): void
    {
        Task::query()->where('own_id', $own->id)->get()->each(fn (Task $task) => $task->clear());
        Copies::erase(Copies::of(Base::from($own))->pluck('id')->all());
        $own->delete();
    }
}
