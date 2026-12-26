<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Throwable;

final class SqlController extends Controller
{
    public function run(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'sql');
        $want = Input::read($request, ['sql' => ['required', 'string', 'max:262144'], 'sure' => ['boolean']]);
        // One at a time for a person: every one keeps a process of the panel busy.
        $lock = Cache::lock('dbplus:sql:'.$request->user()->id, 90);
        if (! $lock->get()) {
            throw Trouble::say('one_at_a_time', status: 429);
        }
        if (($limit = ini_parse_quantity((string) ini_get('memory_limit'))) > 0 && $limit < 256 << 20) {
            ini_set('memory_limit', '256M');
        }
        try {
            if ($found->kind === 'postgres') {
                return $this->postgres($request, $server, $found, $base, $want);
            }
            $link = Link::open($found->mysql());
            $statements = Runner::read($want['sql'], $link->version, $link->maria);
            $changing = array_values(array_filter($statements, fn (Statement $one): bool => $one->kind !== 'read'));
            if ($changing !== []) {
                Rules::need($request, $server, $base, 'change');
                // Whatever changes is named and asked for first.
                if (! ($want['sure'] ?? false)) {
                    return new JsonResponse(['ask' => array_map(fn (Statement $one): array => ['verb' => $one->verb, 'what' => $one->what, 'whole' => $one->whole], $changing)]);
                }
            }
            if ($changing !== []) {
                $link->write();
            }
            $this->remember($request->user()->id, $found, $want['sql']);
            $answer = Runner::run($link, $statements, max(1, Rules::number('sql_rows')));
        } catch (Throwable $error) {
            throw Trouble::from($error);
        } finally {
            $lock->release();
        }
        // Only the kinds of statements. What was written may hold data.
        $done = array_count_values(array_slice(array_map(fn (Statement $one): string => $one->verb, $statements), 0, count($answer['results']) + ($answer['trouble'] === null ? 0 : 1)));
        $found->told('sql', $server)->property(['what' => implode(', ', array_map(fn (string $verb, int $count): string => $count > 1 ? "$verb ($count)" : $verb, array_keys($done), $done)), 'worked' => $answer['trouble'] === null])->log();

        return new JsonResponse($answer);
    }

    /** @param array<string, mixed> $want */
    private function postgres(Request $request, Server $server, Base $found, string $base, array $want): JsonResponse
    {
        $statements = Postgres\Runner::read($want['sql']);
        $sure = $want['sure'] ?? false;
        if ($sure) {
            Rules::need($request, $server, $base, 'change');
        }
        $seconds = max(3, Rules::number('seconds'));
        $answer = Postgres\Runner::run(Postgres\Look::open($found, $seconds), $statements, max(1, Rules::number('sql_rows')), $sure, $seconds);
        if (isset($answer['ask'])) {
            Rules::need($request, $server, $base, 'change');

            return new JsonResponse($answer);
        }
        $this->remember($request->user()->id, $found, $want['sql']);
        $done = array_count_values(array_map(fn (string $one): string => Postgres\Cutter::words($one, 1)[0] ?? '', array_slice($statements, 0, count($answer['results']) + ($answer['trouble'] === null ? 0 : 1))));
        $found->told('sql', $server)->property(['what' => implode(', ', array_map(fn (string $verb, int $count): string => $count > 1 ? "$verb ($count)" : $verb, array_keys($done), $done)), 'worked' => $answer['trouble'] === null])->log();

        return new JsonResponse($answer);
    }

    public function history(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'sql');

        return new JsonResponse(DB::table('dbplus_history')->where(array_filter($found->key()) + ['user_id' => $request->user()->id])->orderByDesc('id')->limit(500)->get()
            ->map(fn (object $one): array => ['id' => $one->id, 'text' => rescue(fn (): string => Crypt::decryptString($one->text), '', false), 'at' => date('c', (int) strtotime($one->created_at.' UTC'))])
            ->filter(fn (array $one): bool => $one['text'] !== '')->values());
    }

    public function forget(Request $request, Server $server, string $base): Response
    {
        $found = Rules::need($request, $server, $base, 'sql');
        DB::table('dbplus_history')->where(array_filter($found->key()) + ['user_id' => $request->user()->id])->delete();

        return new Response(status: 204);
    }

    private function remember(int $user, Base $base, string $sql): void
    {
        $keep = Rules::number('history');
        $mine = array_filter($base->key()) + ['user_id' => $user];
        if ($keep > 0) {
            $mark = hash_hmac('sha256', $sql, (string) config('app.key'));
            // The same text again moves up instead of standing there twice.
            DB::table('dbplus_history')->where($mine + ['mark' => $mark])->delete();
            DB::table('dbplus_history')->insert($mine + ['mark' => $mark, 'text' => Crypt::encryptString($sql), 'created_at' => gmdate('Y-m-d H:i:s')]);
        }
        $last = $keep > 0 ? DB::table('dbplus_history')->where($mine)->orderByDesc('id')->skip($keep)->value('id') : PHP_INT_MAX;
        if ($last !== null) {
            DB::table('dbplus_history')->where($mine)->where('id', '<=', $last)->delete();
        }
    }
}
