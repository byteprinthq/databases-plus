<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Activity;
use Throwable;

/** Does a part of a task and hands the rest to the next one, because the panel's worker stops a job after a minute. */
final class Work implements ShouldQueue
{
    use Queueable;

    /** Seconds until the next one takes over. Short, so that other work of the panel gets its turn. */
    private const int SPAN = 20;

    /** From this many seconds a task counts as long. */
    private const int LONG = 60;

    public int $tries = 1;

    public int $timeout = 58;

    public function __construct(public readonly string $task)
    {
        $this->onQueue('low');
    }

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        $lock = Cache::lock("dbplus:task:$this->task", 75);
        if (! $lock->get()) {
            return;
        }
        $again = false;
        $limit = (string) ini_get('memory_limit');
        if (($bytes = ini_parse_quantity($limit)) > 0 && $bytes < 256 << 20) {
            ini_set('memory_limit', '256M');
        }
        try {
            $task = Task::query()->with(['base.host', 'own.host', 'server', 'user'])->find($this->task);
            if ($task !== null && in_array($task->status, Task::BUSY, true)) {
                $again = Language::of($task->user, fn (): bool => $this->part($task));
            }
        } finally {
            $lock->release();
            ini_set('memory_limit', $limit);
        }
        if ($again) {
            self::dispatch($this->task);
        }
    }

    private function part(Task $task): bool
    {
        // Set by the person while no part was running.
        if ($task->status === 'stopping' || $task->held() === null) {
            self::end($task, 'stopped');

            return false;
        }
        Task::query()->whereKey($task->id)->where('status', 'waiting')->update(['status' => 'running']);
        $task->status = 'running';
        $task->syncOriginalAttribute('status');
        try {
            $task->still();
            $until = microtime(true) + self::SPAN;
            $finished = match ($task->kind) {
                'import' => (new Import($task, $task->base))->go($until),
                'export' => (new Export($task, $task->base))->go($until),
                'copy' => (new Copy($task))->go($until),
                'empty' => (new Emptying($task, $task->base))->go($until),
            };
        } catch (Throwable $error) {
            if ($task->stopped()) {
                self::end($task, 'stopped');

                return false;
            }
            $why = Trouble::from($error);
            self::end($task, ($why->about['halts'] ?? false) ? 'stopped' : 'failed', $why->getMessage(), $why->about['details'] ?? null);

            return false;
        }
        if ($finished) {
            self::end($task, 'done');

            return false;
        }
        if ($task->stopped()) {
            self::end($task, 'stopped');

            return false;
        }

        return true;
    }

    /** @param 'done'|'failed'|'stopped' $how */
    public static function end(Task $task, string $how, ?string $trouble = null, ?string $details = null): void
    {
        $task->forceFill(['status' => $how, 'trouble' => $trouble, 'about' => ['details' => $details] + $task->about] + ($how === 'done' ? ['done' => $task->total] : []))->save();
        if ($how !== 'done' || $task->kind !== 'export') {
            $task->clear();
        }
        $event = Activity::event("server:databases.$task->kind.$how")->subject(...array_filter([$task->server, $task->held()?->panel]))->property(['name' => $task->held()->name ?? '', 'file' => $task->name] + (($task->about['planned'] ?? false) ? ['planned' => true] : []));
        ($task->user === null ? $event : $event->actor($task->user))->log();
        // A plan that does not work any more must not go unnoticed.
        if ($how === 'failed' && $task->user === null && ($owner = $task->server?->user) !== null) {
            Language::of($owner, fn () => Zrzur::person($owner, 'task_failed', ['what' => (string) trans('ext-databases-plus::zrzur.what_save'), 'database' => $task->held()->name ?? '', 'server' => $task->server->name], url("/server/{$task->server->uuidShort}/database-tools")));
        }
        // Whoever started something long hears how it ended. Something short is still in front of their eyes.
        if ($how !== 'stopped' && $task->kind !== 'empty' && $task->user !== null && $task->server !== null && $task->created_at?->lte(now()->subSeconds(self::LONG))) {
            Zrzur::person($task->user, "task_$how", ['what' => (string) trans("ext-databases-plus::zrzur.what_$task->kind"), 'database' => $task->held()->name ?? '', 'server' => $task->server->name],
                url("/server/{$task->server->uuidShort}/database-tools"));
        }
    }

    /** The worker was stopped in the middle. What it did last is not known, so nothing goes on by itself. */
    public function failed(?Throwable $error): void
    {
        $task = Task::query()->with(['base', 'own', 'server', 'user'])->find($this->task);
        if ($task !== null && in_array($task->status, Task::BUSY, true)) {
            Language::of($task->user, fn () => self::end($task, 'failed', Rules::say('interrupted')));
        }
    }
}
