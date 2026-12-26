<?php

declare(strict_types=1);

namespace Databases;

use Closure;
use Databases\Redis\Keys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;
use Throwable;

/** The desk of Redis and Valkey. */
final class KeysController extends Controller
{
    private const array ID = ['required', 'string', 'max:20000'];

    public function index(Request $request, Server $server, string $base): JsonResponse
    {
        $want = Input::read($request, ['find' => ['nullable', 'string', 'max:500'], 'type' => ['nullable', 'in:string,list,hash,set,zset,stream'], 'at' => ['nullable', 'string', 'regex:/^\d{1,20}$/D']]);

        return new JsonResponse($this->at($request, $server, $base, 'see', fn (Keys $keys): array => $keys->list($want['find'] ?? '', $want['type'] ?? null, $want['at'] ?? '0')));
    }

    public function show(Request $request, Server $server, string $base): JsonResponse
    {
        $want = Input::read($request, ['id' => self::ID, 'at' => ['nullable', 'string', 'max:64']]);

        return new JsonResponse($this->at($request, $server, $base, 'see', fn (Keys $keys): array => $keys->read(Keys::plain($want['id']), $want['at'] ?? '0')));
    }

    public function change(Request $request, Server $server, string $base): Response
    {
        $want = Input::read($request, ['key' => self::ID, 'do' => ['required', 'in:new,set,put,take,time,rename'], 'type' => ['in:string,list,hash,set,zset,stream'], 'name' => ['string', 'max:100000'], 'id' => ['string', 'max:200000'], 'value' => ['string', 'max:2100000'], 'hex' => ['boolean'],
            'place' => ['integer', 'min:0'], 'mark' => ['string', 'size:64'], 'to' => ['string', 'max:2000'], 'seconds' => ['nullable', 'integer', 'between:1,3153600000']]);
        $short = Keys::plain($want['key']);
        $this->at($request, $server, $base, 'change', fn (Keys $keys) => $keys->change($short, $want), [$want['do'] === 'new' ? 'key.add' : 'key.change', $short]);

        return new Response(status: 204);
    }

    public function destroy(Request $request, Server $server, string $base): JsonResponse
    {
        $want = Input::read($request, ['keys' => ['required', 'array', 'min:1', 'max:500'], 'keys.*' => ['string', 'max:20000']]);
        $all = array_map(Keys::plain(...), array_values($want['keys']));
        $gone = $this->at($request, $server, $base, 'change', fn (Keys $keys): int => $keys->remove($all), ['key.remove', count($all) === 1 ? $all[0] : (string) count($all)]);

        return new JsonResponse(['gone' => $gone]);
    }

    public function command(Request $request, Server $server, string $base): JsonResponse
    {
        $want = Input::read($request, ['text' => ['required', 'string', 'max:262144'], 'sure' => ['boolean']]);
        $sure = $want['sure'] ?? false;
        if ($sure) {
            Rules::need($request, $server, $base, 'change');
        }
        $answer = $this->at($request, $server, $base, 'sql', fn (Keys $keys): array => $keys->command($want['text'], $sure));
        if (isset($answer['ask'])) {
            Rules::need($request, $server, $base, 'change');
        } else {
            Rules::need($request, $server, $base, 'sql')->told('sql', $server)->property(['what' => $answer['verb'], 'worked' => true])->log();
        }

        return new JsonResponse($answer);
    }

    /**
     * @template T
     *
     * @param  Closure(Keys): T  $work
     * @param  array{string, string}|null  $told
     * @return T
     */
    private function at(Request $request, Server $server, string $base, string $part, Closure $work, ?array $told = null): mixed
    {
        $found = Rules::need($request, $server, $base, $part);
        if ($found->kind !== 'redis') {
            throw Trouble::say('other_kind');
        }
        try {
            $result = $work(new Keys($found));
        } catch (Throwable $error) {
            throw Trouble::from($error);
        }
        if ($told !== null) {
            $found->told($told[0], $server)->property('table', mb_strimwidth(mb_scrub($told[1], 'UTF-8'), 0, 120, '…'))->log();
        }

        return $result;
    }
}
