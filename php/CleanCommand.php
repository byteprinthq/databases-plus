<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

final class CleanCommand extends Command
{
    protected $signature = 'databases-plus:clean';

    protected $description = 'Remove exported files after their time, uploads that were left lying, and old entries.';

    public function handle(): int
    {
        $old = Task::query()->whereNotIn('status', Task::BUSY)->where('updated_at', '<', now()->subHours(max(1, Rules::number('keep_hours'))))->get();
        $left = Task::query()->where('status', 'upload')->where('updated_at', '<', now()->subHours(3))->get();
        $gone = $old->merge($left)->each(function (Task $task): void {
            $task->clear();
            $task->delete();
        })->count();
        // Folders whose server or database was deleted, and the entry with it.
        foreach (is_dir(Task::root()) ? File::directories(Task::root()) : [] as $folder) {
            if (filemtime($folder) < time() - 3600 && ! Task::query()->whereKey(basename($folder))->exists()) {
                File::deleteDirectory($folder);
            }
        }
        $this->components->info("$gone removed.");

        return self::SUCCESS;
    }
}
