<?php

declare(strict_types=1);

namespace Databases;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Copies of a database in the panel's own storage. They go with the database. */
final class Copies
{
    public static function root(): string
    {
        return storage_path('app/databases-plus-copies');
    }

    public static function path(string $id): string
    {
        return self::root().'/'.(Str::isUuid($id) ? $id : throw Trouble::say('unknown')).'.gz';
    }

    public static function of(Base $base): Builder
    {
        return DB::table('dbplus_copies')->where(array_filter($base->key()));
    }

    /** @param list<string> $ids */
    public static function erase(array $ids): void
    {
        foreach ($ids as $id) {
            @unlink(self::path($id));
        }
        DB::table('dbplus_copies')->whereIn('id', $ids)->delete();
    }

    /** What all copies of the databases of one server take. */
    public static function used(int $server): int
    {
        return (int) DB::table('dbplus_copies')->where(fn (Builder $query) => $query->whereIn('database_id', DB::table('databases')->where('server_id', $server)->select('id'))->orWhereIn('own_id', DB::table('dbplus_bases')->where('server_id', $server)->select('id')))->sum('size');
    }

    public static function task(Base $base, Server $server, ?User $user, string $kind, array $about = [], ?string $name = null): Task
    {
        $task = Cache::lock("dbplus:server:$base->home", 30)->block(10, function () use ($base, $server, $user, $kind, $about, $name): Task {
            if (Task::busy($base)) {
                throw Trouble::say('already_working', status: 409);
            }

            return Task::query()->create(['server_id' => $server->id, 'user_id' => $user?->id, 'kind' => $kind, 'status' => 'waiting', 'name' => $name ?? $base->name, 'total' => 0, 'about' => $about] + Task::aside($base));
        });
        Desk::begin();

        return $task;
    }

    /** One more copy, and afterwards only as many as are wanted. */
    public static function write(Task $task, Base $base, Closure $beat, bool $before = false): void
    {
        $planned = (bool) ($task->about['planned'] ?? false);
        $most = Rules::number('copies_each');
        $all = self::of($base)->count();
        if ($planned) {
            $keep = max(1, min($most, (int) ($task->about['keep'] ?? 7)));
            if ($all >= $most && self::oldest($base, 1) === []) {
                throw Trouble::say('copies_locked');
            }
        } elseif (! $before && $all >= $most) {
            throw Trouble::say('copies_full', ['count' => $most]);
        }
        if (! is_dir(self::root()) && ! @mkdir(self::root(), 0700, true) && ! is_dir(self::root())) {
            throw Trouble::say('no_write');
        }
        $id = (string) Str::uuid();
        // What the oldest planned one gives free is counted as room.
        $room = (Rules::number('copies_megabytes') << 20) - self::used($base->home) + ($planned ? (int) DB::table('dbplus_copies')->whereIn('id', self::oldest($base, max(0, $all - $keep + 1)))->sum('size') : 0);
        if ($room <= 0) {
            throw Trouble::say('copies_room', ['size' => Rules::number('copies_megabytes')]);
        }
        $file = self::path($id);
        try {
            if ($base->panel !== null) {
                $names = $left = [];
                foreach (Table::all(Link::look($base->panel)) as $table) {
                    $table['type'] === 'SEQUENCE' ? $left[] = "sequence {$table['name']}" : $names[] = $table['name'];
                }
                if ($names === []) {
                    throw Trouble::say('nothing_to_write');
                }
                $was = $task->about;
                $task->note(['tables' => $names, 'form' => 'sql', 'what' => 'both', 'gz' => true, 'left' => $left, 'i' => 0, 'after' => null, 'size' => 0, 'phase' => 'tables', 'most' => $room]);
                (new Export($task, $base->panel))->go(INF);
                $left = $task->about['left'];
                $task->about = $was;
                rename($task->file('out'), $file);
            } else {
                $left = Files::write($file, true, $room, fn (Closure $put): array => Files::mover($base)->write($put, $beat));
            }
            chmod($file, 0600);
            clearstatcache();
            DB::table('dbplus_copies')->insert($base->key() + ['id' => $id, 'user_id' => $task->user_id, 'planned' => $planned, 'locked' => false, 'file' => "$base->name-".gmdate('Y-m-d-His').'.'.Files::ending($base->kind).'.gz', 'version' => $before ? 'before' : null, 'left' => json_encode($left), 'size' => (int) filesize($file), 'created_at' => now('UTC')]);
        } catch (\Throwable $error) {
            @unlink($file);
            throw $error;
        }
        if ($planned) {
            self::erase(self::oldest($base, max(0, self::of($base)->where('planned', true)->where('locked', false)->count() - $keep), true));
        }
    }

    /** The oldest that may go. @return list<string> */
    private static function oldest(Base $base, int $count, bool $planned = true): array
    {
        return $count <= 0 ? [] : self::of($base)->where('locked', false)->when($planned, fn (Builder $query) => $query->where('planned', true))->orderBy('created_at')->orderBy('id')->limit($count)->pluck('id')->all();
    }

    /** Brings one back. What is there now is kept as a copy first, so that this can be taken back as well. */
    public static function back(Task $task, Base $base, Closure $beat): void
    {
        $copy = self::of($base)->where('id', $task->about['copy'])->first() ?? throw Trouble::say('copy_gone');
        $file = self::path($copy->id);
        if (! is_file($file)) {
            throw Trouble::say('file_gone');
        }
        $task->note(['step' => 'before']);
        try {
            self::write($task, $base, $beat, true);
        } catch (Trouble $trouble) {
            // Of an empty database there is nothing to keep.
            if ($trouble->getMessage() !== Rules::say('nothing_to_write')) {
                throw $trouble;
            }
        }
        // Only the newest of these stays.
        self::erase(self::of($base)->where('version', 'before')->where('locked', false)->where('id', '!=', $copy->id)->orderByDesc('created_at')->orderByDesc('id')->skip(1)->take(100)->pluck('id')->all());
        $task->note(['step' => 'read']);
        self::load($task, $base, $file, true, $beat);
    }

    /** A file of our own into a database. */
    public static function load(Task $task, Base $base, string $file, bool $fresh, Closure $beat): void
    {
        if ($base->panel === null) {
            $task->note(Files::mover($base)->read(Files::read($file, PHP_INT_MAX), $beat, $fresh));

            return;
        }
        copy($file, $task->file('in')) || throw Trouble::say('no_room');
        if ($fresh) {
            (new Emptying($task, $base->panel))->go(INF);
        }
        $task->note(['most' => 1 << 20, 'at' => 0, 'line' => 1, 'ran' => 0, 'skipped' => 0, 'unpacked' => false, 'open' => false, 'session' => null, 'delimiter' => ';']);
        (new Import($task, $base->panel))->go(INF);
    }
}
