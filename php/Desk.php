<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Longer work on our own kinds. It needs one connection from the beginning to the end, so that everything comes from one moment and
 * can be taken back as a whole. The panel's worker stops a job after a minute, so this runs as a process of its own.
 */
final class Desk
{
    /** At the same time, for the whole panel. The others wait. */
    private const int MOST = 2;

    /** A statement may take ten minutes without a word. After that nobody is there any more. */
    public const int SILENT = 15;

    /** Seconds for everything that comes from a host elsewhere. */
    private const int AWAY = 3600;

    public static function begin(): void
    {
        $free = Cache::lock('dbplus:begin', 10)->block(5, function (): array {
            $busy = Task::alone(Task::query())->whereIn('status', ['running', 'stopping'])->count();

            // Only one at a time comes from a host elsewhere: nobody knows how slow that is, and the others shall not wait for it.
            $away = Task::query()->where('kind', 'fetch')->whereIn('status', ['running', 'stopping'])->exists();
            $first = Task::query()->where('kind', 'fetch')->where('status', 'waiting')->orderBy('created_at')->value('id');

            return Task::alone(Task::query())->where('status', 'waiting')->where(fn ($query) => $query->where('kind', '!=', 'fetch')->when(! $away && $first !== null, fn ($query) => $query->orWhere('id', $first)))->orderBy('created_at')->limit(max(0, self::MOST - $busy))->get()->each(fn (Task $task) => $task->update(['status' => 'running']))->all();
        });
        foreach ($free as $task) {
            self::start(['databases-plus:work', $task->id], $task->kind === 'fetch' ? self::AWAY : null);
        }
    }

    /**
     * A command as a process of its own that nobody waits for.
     *
     * @param  list<string>  $command
     */
    private static function start(array $command, ?int $seconds = null): void
    {
        $away = is_executable('/usr/bin/setsid') || is_executable('/bin/setsid') ? 'setsid ' : 'nohup ';
        if ($seconds !== null && (is_executable('/usr/bin/timeout') || is_executable('/bin/timeout'))) {
            $away .= "timeout $seconds ";
        }
        $line = $away.implode(' ', array_map(escapeshellarg(...), [(string) (new PhpExecutableFinder)->find(false), '-d', 'memory_limit=384M', base_path('artisan'), ...$command]));
        Process::fromShellCommandline("$line >/dev/null 2>&1 </dev/null &", base_path())->setTimeout(10)->run();
    }

    /** The process itself. */
    public static function work(Task $task): void
    {
        $lock = Cache::lock("dbplus:task:$task->id", 6 * 3600);
        if (! $lock->get()) {
            return;
        }
        try {
            Language::of($task->user, fn () => self::one($task));
        } finally {
            $lock->release();
            self::begin();
        }
    }

    private static function one(Task $task): void
    {
        $base = $task->held();
        if ($base === null || $task->status !== 'running') {
            $base === null ? $task->delete() : Work::end($task, 'stopped');

            return;
        }
        $beaten = 0.0;
        $beat = function (?int $done = null, ?int $total = null) use ($task, &$beaten): void {
            if (microtime(true) - $beaten < 1) {
                return;
            }
            $task->still();
            $beaten = microtime(true);
            $task->total = $total ?? $task->total;
            $task->note([], $done);
        };
        try {
            $beat();
            self::do($task, $base, $beat);
            Work::end($task, 'done');
        } catch (Throwable $error) {
            if ($task->stopped()) {
                Work::end($task, 'stopped');

                return;
            }
            $why = Trouble::from($error);
            Work::end($task, ($why->about['halts'] ?? false) ? 'stopped' : 'failed', $why->getMessage(), $why->about['details'] ?? null);
        }
    }

    private static function do(Task $task, Base $base, \Closure $beat): void
    {
        $about = $task->about;
        $most = Rules::number('export_megabytes') << 20;
        switch ($task->kind) {
            case 'export':
                $left = match ($about['form']) {
                    'whole' => Files::write($task->file('out'), $about['gz'], $most, fn (\Closure $put): array => Files::mover($base)->write($put, $beat, ['only' => $about['only'] ?? null, 'what' => $about['what']])),
                    default => self::parts($task, $base, $beat, $most),
                };
                $task->note(['left' => $left]);

                return;
            case 'import':
                $take = Files::read($task->file('in'), ($about['most'] ?? Rules::number('import_megabytes')) * 8 << 20);
                $into = $about['into'] ?? null;
                $done = $into !== null ? (new Mongo\Move($base))->lines($take, $beat, $into) : Files::mover($base)->read($take, $beat);
                $task->note($done);

                return;
            case 'copy':
                $target = Own::query()->with('host')->find($about['target']) ?? throw Trouble::say('target_gone');
                Files::write($task->file('out'), true, $most, fn (\Closure $put): array => Files::mover($base)->write($put, $beat));
                $task->note(['step' => 'read']);
                $task->note(Files::mover(Base::from($target))->read(Files::read($task->file('out'), PHP_INT_MAX), $beat, (bool) ($about['first_empty'] ?? false)));

                return;
            case 'empty':
                Files::mover($base)->clear($beat);

                return;
            case 'save':
                Copies::write($task, $base, $beat);

                return;
            case 'back':
                Copies::back($task, $base, $beat);

                return;
            case 'fetch':
                Fetch::go($task, $base, $beat);

                return;
        }
    }

    /** One file for each table or collection, packed together when there are several. @return list<string> */
    private static function parts(Task $task, Base $base, \Closure $beat, int $most): array
    {
        $about = $task->about;
        $files = [];
        $now = null;
        $size = 0;
        $end = $about['form'] === 'json' ? 'jsonl' : 'csv';
        $put = function (string $name, string $piece) use ($task, $most, &$files, &$now, &$size): void {
            if (! isset($files[$name])) {
                if ($now !== null) {
                    fclose($now);
                }
                $files[$name] = $task->file('t'.count($files));
                $now = fopen($files[$name], 'wb') ?: throw Trouble::say('no_room');
            }
            $size += strlen($piece);
            if ($size > $most) {
                throw Trouble::say('export_too_big', ['size' => intdiv($most, 1024 * 1024)]);
            }
            if (fwrite($now, $piece) !== strlen($piece)) {
                throw Trouble::say('no_room');
            }
        };
        if ($base->kind === 'postgres') {
            (new Postgres\Move($base))->csv($put, $beat, $about['only'] ?? null, ($about['for'] ?? 'excel') === 'excel');
        } else {
            (new Mongo\Move($base))->json($put, $beat, $about['only'] ?? null);
        }
        if (is_resource($now)) {
            fclose($now);
        }
        if (count($files) === 1) {
            $only = reset($files);
            if ($about['gz']) {
                Files::write($task->file('out'), true, PHP_INT_MAX, function (\Closure $to) use ($only): void {
                    $from = fopen($only, 'rb');
                    while (($piece = (string) fread($from, 1 << 18)) !== '') {
                        $to($piece);
                    }
                    fclose($from);
                });
                unlink($only);
            } else {
                rename($only, $task->file('out'));
            }

            return [];
        }
        $zip = new \ZipArchive;
        $zip->open($task->file('out'), \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true || throw Trouble::say('no_room');
        $used = [];
        foreach ($files as $name => $path) {
            $plain = trim((string) preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', (string) $name), '. ') ?: 'table';
            for ($as = $plain, $n = 2; isset($used[mb_strtolower($as)]); $n++) {
                $as = "$plain-$n";
            }
            $used[mb_strtolower($as)] = true;
            $zip->addFile($path, "$as.$end");
        }
        $zip->close() || throw Trouble::say('no_room');
        array_map(unlink(...), $files);

        return [];
    }
}
