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
        // A process of its own that says nothing any more is gone. What it did last may be half done, so nobody goes on by himself.
        Task::alone(Task::query())->whereIn('status', ['running', 'stopping'])->where('updated_at', '<', now()->subMinutes(Desk::SILENT))->get()->each(fn (Task $task) => Language::of($task->user, fn () => Work::end($task, 'failed', Rules::say('interrupted'))));
        Desk::begin();
        self::lost()->get()->reject(fn (Task $task): bool => $task->byItself())->each(function (Task $task): void {
            $task->touch();
            Work::dispatch($task->id);
        });

        return self::SUCCESS;
    }
}
