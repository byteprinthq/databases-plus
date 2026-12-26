<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

final class CleanCommand extends Command
{
    protected $signature = 'databases-plus:clean';

    protected $description = 'Remove exported files after their time, uploads that were left lying, and old entries.';

    /** Asked once an hour, inside the planner. */
    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => self::old()->exists() || Left::stale()->exists() || self::strays(1) !== [], false, false);
    }

    /** Inside the planner: a bounded piece, and only in the panel itself. What asks a host is work for the queue, see Rounds. */
    public static function piece(): void
    {
        rescue(fn () => self::here(200, 2), report: false);
    }

    public function handle(): int
    {
        $gone = self::here(5000, 60);
        // Databases whose server is gone, or that were too large to go at once.
        Left::open()->orderBy('updated_at')->limit(50)->get()->each(function (Left $left): void {
            $left->touch();
            rescue(fn () => $left->clear(), report: false);
        });
        self::leaving()->with('host')->orderBy('updated_at')->limit(50)->get()->each(function (Own $own): void {
            $own->touch();
            rescue(fn () => Making::remove($own, 40), report: false);
        });
        $this->components->info("$gone removed.");

        return self::SUCCESS;
    }

    /** What lies in the panel itself. */
    private static function here(int $most, float $seconds): int
    {
        $until = microtime(true) + $seconds;
        $count = Left::stale()->limit($most)->delete();
        foreach (self::old()->limit($most)->get() as $task) {
            $task->clear();
            $task->delete();
            $count++;
            if (microtime(true) > $until) {
                return $count;
            }
        }
        foreach (self::strays($most) as $path) {
            is_dir($path) ? File::deleteDirectory($path) : @unlink($path);
            if (microtime(true) > $until) {
                break;
            }
        }

        return $count;
    }

    /** @return Builder<Task> */
    private static function old(): Builder
    {
        return Task::query()->where(fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereNotIn('status', Task::BUSY)->where('updated_at', '<', now()->subHours(max(1, Rules::number('keep_hours')))))
            ->orWhere(fn (Builder $query) => $query->where('status', 'upload')->where('updated_at', '<', now()->subHours(3))));
    }

    /** @return Builder<Own> */
    public static function leaving(): Builder
    {
        return Own::query()->where(fn (Builder $query) => $query->whereNotNull('leaving_at')->orWhereNull('server_id'));
    }

    /** Folders and copies whose server or database was deleted, and the entry with it. @return list<string> */
    private static function strays(int $most): array
    {
        $all = [];
        foreach ([[Task::root().'/*', 'dbplus_tasks', ''], [Copies::root().'/*.gz', 'dbplus_copies', '.gz']] as [$where, $table, $end]) {
            foreach (array_chunk(glob($where, $end === '' ? GLOB_ONLYDIR : 0) ?: [], 500) as $paths) {
                $known = DB::table($table)->whereIn('id', array_map(fn (string $path): string => basename($path, $end), $paths))->pluck('id')->flip();
                foreach ($paths as $path) {
                    if (! isset($known[basename($path, $end)]) && @filemtime($path) < time() - 3600) {
                        $all[] = $path;
                        if (count($all) >= $most) {
                            return $all;
                        }
                    }
                }
            }
        }

        return $all;
    }
}
