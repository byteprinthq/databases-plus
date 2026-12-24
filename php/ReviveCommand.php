<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

final class ReviveCommand extends Command
{
    protected $signature = 'databases-plus:revive';

    protected $description = 'Goes on with imports and exports whose turn got lost, for example when the panel was restarted.';

    /** Asked every minute, inside the schedule: the command is only started when something got lost. */
    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => self::lost()->exists(), false, false);
    }

    /** @return Builder<Task> */
    private static function lost(): Builder
    {
        return Task::query()->whereIn('status', Task::BUSY)->where('updated_at', '<', now()->subMinutes(5));
    }

    public function handle(): int
    {
        self::lost()->get()->each(function (Task $task): void {
            $task->touch();
            Work::dispatch($task->id);
        });

        return self::SUCCESS;
    }
}
