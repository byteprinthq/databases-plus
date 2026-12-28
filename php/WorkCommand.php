<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Console\Command;

final class WorkCommand extends Command
{
    protected $signature = 'databases-plus:work {task}';

    protected $description = 'Does one longer piece of work on a database. Started by the panel itself.';

    protected $hidden = true;

    public function handle(): int
    {
        Place::settle();
        $task = Task::query()->with(['base.host', 'own.host', 'server', 'user'])->find($this->argument('task'));
        if ($task !== null && $task->byItself() && $task->status === 'running') {
            Desk::work($task);
        }

        return self::SUCCESS;
    }
}
