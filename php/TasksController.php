<?php

declare(strict_types=1);

namespace Databases;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Hashids;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Server;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

final class TasksController extends Controller
{
    /** Bytes of one part of an upload. Small enough for the usual limits of web servers. */
    public const int PART = 4 * 1024 * 1024;

    /** Finished files of one database that are kept. */
    private const int KEPT = 3;

    public function index(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base);
        $parts = Rules::parts($request->user(), $server);
        abort_unless($parts['see'] || $parts['import'], 403, Rules::say('not_allowed'));
        $tasks = Task::query()->with('user')->where('status', '!=', 'upload')
            ->where(fn (Builder $query) => $query->where('database_id', $found->id)->orWhere('about->target', $found->id))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(12)->get();

        return new JsonResponse($tasks->map(fn (Task $task): array => [
            'id' => $task->id, 'kind' => $task->kind, 'status' => $task->status, 'name' => $task->name, 'done' => $task->done, 'total' => $task->total, 'by' => $task->user?->username, 'at' => $task->updated_at?->toIso8601String(),
            // What the database said may hold a value of a row.
            'trouble' => $parts[$task->kind] ? $task->trouble : null, 'details' => $parts[$task->kind] ? $task->about['details'] ?? null : null, 'may' => $parts[$task->kind],
            'step' => $task->about['step'] ?? null, 'ran' => $task->about['ran'] ?? 0, 'skipped' => $task->about['skipped'] ?? 0, 'left' => $task->about['left'] ?? [],
            'size' => $task->kind === 'export' && $task->status === 'done' && is_file($task->file('out')) ? filesize($task->file('out')) : null,
        ])->values());
    }

    public function import(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'import');
        $most = Rules::importMegabytes($server);
        $want = Input::read($request, ['name' => ['required', 'string', 'max:200'], 'size' => ['required', 'integer', 'min:1']]);
        if ($want['size'] > $most * 1024 * 1024) {
            throw Trouble::say('file_too_big', ['size' => $most]);
        }
        // An upload that was left lying is given up when the same person begins another one.
        Task::query()->where(['user_id' => $request->user()->id, 'status' => 'upload'])->get()->each(function (Task $task): void {
            $task->clear();
            $task->delete();
        });
        Room::need($want['size']);
        $task = Task::query()->create(['server_id' => $server->id, 'database_id' => $found->id, 'user_id' => $request->user()->id, 'kind' => 'import', 'status' => 'upload', 'name' => mb_scrub(basename(str_replace('\\', '/', $want['name']))) ?: 'import.sql', 'total' => $want['size'], 'about' => ['most' => $most]]);

        return new JsonResponse(['id' => $task->id]);
    }

    /** One part of the file. `at` has to be where it ends so far; if not, the answer says where that is. */
    public function part(Request $request, Server $server, string $base, string $task): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'import');
        $one = $this->task($found, $task, 'upload', $request->user()->id);
        $lock = Cache::lock("dbplus:part:$one->id", 60);
        if (! $lock->get()) {
            throw Trouble::say('one_at_a_time', status: 429);
        }
        try {
            $path = $one->file('in');
            clearstatcache(true, $path);
            $size = is_file($path) ? (int) filesize($path) : 0;
            if ((int) $request->query('at') !== $size) {
                return new JsonResponse(['at' => $size], 409);
            }
            Room::disk(self::PART);
            $file = @fopen($path, 'ab') ?: throw Trouble::say('no_room');
            $sent = $request->getContent(true);
            $room = min(self::PART, $one->total - $size);
            $got = (int) stream_copy_to_stream($sent, $file, $room + 1);
            fclose($file);
            if ($got > $room) {
                $file = @fopen($path, 'r+b') ?: throw Trouble::say('no_room');
                ftruncate($file, $size);
                fclose($file);
                throw Trouble::say('wrong_input');
            }
            $one->touch();

            return new JsonResponse(['at' => $size + $got]);
        } finally {
            $lock->release();
        }
    }

    public function start(Request $request, Server $server, string $base, string $task): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'import');
        $one = $this->task($found, $task, 'upload', $request->user()->id);
        clearstatcache();
        if (! is_file($one->file('in')) || filesize($one->file('in')) !== $one->total) {
            throw Trouble::say('upload_broken');
        }

        return $this->alone($found, function () use ($one): Task {
            $one->update(['status' => 'waiting', 'done' => 0]);

            return $one;
        });
    }

    public function export(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'export');
        $want = Input::read($request, ['tables' => ['nullable', 'array', 'max:10000'], 'tables.*' => ['string', 'max:64'], 'form' => ['required', 'in:sql,csv'], 'what' => ['required', 'in:both,structure,data'], 'gz' => ['required', 'boolean'], 'for' => ['in:excel,import']]);

        return $this->alone($found, function () use ($want, $found, $server, $request): Task {
            [$tables, $left] = $this->tables($found, $want['tables'] ?? null, $want['form'] === 'csv');
            $csv = $want['form'] === 'csv';
            $end = $csv ? (count($tables) > 1 ? 'zip' : ($want['gz'] ? 'csv.gz' : 'csv')) : ($want['gz'] ? 'sql.gz' : 'sql');
            $old = Task::query()->where(['database_id' => $found->id, 'kind' => 'export'])->whereNotIn('status', Task::BUSY)->orderByDesc('created_at')->orderByDesc('id')->skip(self::KEPT - 1)->take(100)->get();
            $old->each(function (Task $task): void {
                $task->clear();
                $task->delete();
            });

            return Task::query()->create(['server_id' => $server->id, 'database_id' => $found->id, 'user_id' => $request->user()->id, 'kind' => 'export', 'status' => 'waiting', 'name' => $found->database.'-'.gmdate('Y-m-d-His').".$end", 'total' => count($tables),
                'about' => ['tables' => $tables, 'left' => $left, 'all' => ($want['tables'] ?? null) === null, 'form' => $want['form'], 'what' => $csv ? 'data' : $want['what'], 'gz' => $want['gz'], 'for' => $want['for'] ?? 'excel']]);
        });
    }

    public function copy(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'copy');
        $want = Input::read($request, ['to' => ['required', 'string', 'max:64'], 'first_empty' => ['required', 'boolean'], 'name' => ['required_if:first_empty,true', 'nullable', 'string']]);
        $target = Rules::need($request, $server, $want['to'], 'copy');
        if ($target->id === $found->id) {
            throw Trouble::say('same_database');
        }
        if ($want['first_empty']) {
            Rules::need($request, $server, $want['to'], 'empty');
            $this->named($target, $want['name'] ?? '');
        }

        return $this->alone($found, function () use ($want, $found, $target, $server, $request): Task {
            [$tables, $left] = $this->tables($found, null, false);

            return Task::query()->create(['server_id' => $server->id, 'database_id' => $found->id, 'user_id' => $request->user()->id, 'kind' => 'copy', 'status' => 'waiting', 'name' => $target->database, 'total' => 0,
                'about' => ['target' => $target->id, 'first_empty' => $want['first_empty'], 'tables' => $tables, 'left' => $left, 'all' => true, 'form' => 'sql', 'what' => 'both', 'gz' => false]]);
        }, $target);
    }

    public function emptied(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'empty');
        $this->named($found, (string) Input::read($request, ['name' => ['required', 'string', 'max:200']])['name']);

        return $this->alone($found, fn (): Task => Task::query()->create(['server_id' => $server->id, 'database_id' => $found->id, 'user_id' => $request->user()->id, 'kind' => 'empty', 'status' => 'waiting', 'name' => $found->database, 'total' => 0, 'about' => []]));
    }

    /** Stops what runs, forgets what is over. */
    public function stop(Request $request, Server $server, string $base, string $task): Response
    {
        $found = Rules::need($request, $server, $base);
        $one = $this->task($found, $task);
        Rules::need($request, $server, $base, $one->kind);
        if ($one->status === 'running' || $one->status === 'waiting') {
            Task::query()->whereKey($one->id)->whereIn('status', ['running', 'waiting'])->update(['status' => 'stopping']);
        } elseif ($one->status !== 'stopping') {
            $one->clear();
            $one->delete();
        }

        return new Response(status: 204);
    }

    public function file(Request $request, Server $server, string $base, string $task): BinaryFileResponse
    {
        $found = Rules::need($request, $server, $base, 'export');
        $one = $this->task($found, $task, 'done');
        abort_unless($one->kind === 'export' && is_file($one->file('out')), 404);
        // A browser may ask for the rest of a broken download; that is still the same one.
        if (! $request->headers->has('Range')) {
            Activity::event('server:databases.download')->subject($server, $found)->property(['file' => $one->name, 'name' => $found->database])->log();
        }
        $answer = response()->download($one->file('out'), $one->name, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);

        return $answer;
    }

    private function task(Database $base, string $id, ?string $status = null, ?int $user = null): Task
    {
        $one = Task::query()->where('database_id', $base->id)->when($status !== null, fn (Builder $query) => $query->where('status', $status))->when($user !== null, fn (Builder $query) => $query->where('user_id', $user))->find($id);
        abort_if($one === null, 404);

        return $one;
    }

    private function named(Database $base, string $typed): void
    {
        if ($typed !== $base->database) {
            throw Trouble::say('wrong_name');
        }
    }

    /**
     * @param  list<string>|null  $wanted  null for all
     * @return array{list<string>, list<string>} what is written, and what this extension cannot write
     */
    private function tables(Database $base, ?array $wanted, bool $csv): array
    {
        try {
            $all = Table::all(Link::look($base));
        } catch (Throwable $error) {
            throw Trouble::from($error);
        }
        $names = $left = [];
        foreach ($all as $table) {
            if ($wanted !== null && ! in_array($table['name'], $wanted, true)) {
                continue;
            }
            // A view has no rows of its own; as CSV it is written when it was picked.
            if ($table['type'] === 'SEQUENCE') {
                $left[] = 'sequence '.$table['name'];
            } elseif (! ($csv && $wanted === null && $table['view'])) {
                $names[] = $table['name'];
            }
        }
        if ($names === []) {
            throw Trouble::say('nothing_to_write');
        }

        return [$names, $left];
    }

    /** One task at a time for a database. @param Closure(): Task $make */
    private function alone(Database $base, Closure $make, ?Database $other = null): JsonResponse
    {
        $task = Cache::lock("dbplus:server:$base->server_id", 30)->block(10, function () use ($base, $other, $make): Task {
            if (Task::busy($base->id) || ($other !== null && Task::busy($other->id))) {
                throw Trouble::say('already_working', status: 409);
            }

            return $make();
        });
        Work::dispatch($task->id);

        return new JsonResponse(['id' => $task->id]);
    }
}
