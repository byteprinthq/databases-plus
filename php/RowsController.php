<?php

declare(strict_types=1);

namespace Databases;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;
use Throwable;

final class RowsController extends Controller
{
    public function index(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'see');
        $want = Input::read($request, [
            'table' => ['required', 'string', 'max:140'], 'page' => ['integer', 'min:1', 'max:1000000'], 'per' => ['integer', 'min:10', 'max:100'],
            'sort' => ['nullable', 'string', 'max:140'], 'down' => ['boolean'], 'column' => ['nullable', 'string', 'max:140'],
            'how' => ['in:has,is,starts,more,less,null,filled'], 'value' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->with($found, $want['table'], fn (Rows|Postgres\Rows $rows): JsonResponse => new JsonResponse($rows->page([
            'page' => (int) ($want['page'] ?? 1), 'per' => (int) ($want['per'] ?? 25), 'sort' => $want['sort'] ?? null, 'down' => (bool) ($want['down'] ?? false),
            'column' => $want['column'] ?? null, 'how' => $want['how'] ?? 'has', 'value' => $want['value'] ?? null,
        ])));
    }

    public function show(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'see');
        $want = Input::read($request, ['table' => ['required', 'string', 'max:140'], 'key' => ['required', 'array', 'max:32']]);

        return $this->with($found, $want['table'], fn (Rows|Postgres\Rows $rows): JsonResponse => new JsonResponse($rows->read($want['key'])));
    }

    /** Also puts a deleted row back, when "was" says how it has to look then. */
    public function store(Request $request, Server $server, string $base): Response
    {
        $found = Rules::need($request, $server, $base, 'change');
        $want = Input::read($request, ['table' => ['required', 'string', 'max:140'], 'values' => ['present', 'array', 'max:4096'], 'was' => ['string', 'size:64']]);
        $this->with($found, $want['table'], fn (Rows|Postgres\Rows $rows) => $rows->add($want['values'], $want['was'] ?? null), true);
        $this->log(isset($want['was']) ? 'row.undo' : 'row.add', $server, $found, $want['table']);

        return new Response(status: 204);
    }

    public function update(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'change');
        $want = Input::read($request, ['table' => ['required', 'string', 'max:140'], 'key' => ['required', 'array', 'max:32'], 'values' => ['required', 'array', 'max:4096'], 'mark' => ['required', 'string', 'size:64'], 'was' => ['string', 'size:64']]);
        $undo = $this->with($found, $want['table'], fn (Rows|Postgres\Rows $rows): ?array => $rows->change($want['key'], $want['values'], $want['mark'], $want['was'] ?? null), true);
        $this->log(isset($want['was']) ? 'row.undo' : 'row.change', $server, $found, $want['table']);

        return $this->answer($request, $server, $undo);
    }

    public function destroy(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'change');
        $want = Input::read($request, ['table' => ['required', 'string', 'max:140'], 'key' => ['required', 'array', 'max:32'], 'mark' => ['required', 'string', 'size:64']]);
        $undo = $this->with($found, $want['table'], fn (Rows|Postgres\Rows $rows): ?array => $rows->remove($want['key'], $want['mark']), true);
        $this->log('row.remove', $server, $found, $want['table']);

        return $this->answer($request, $server, $undo);
    }

    /** What takes it back holds the old values, so it is only for those who may see them. @param array<string, mixed>|null $undo */
    private function answer(Request $request, Server $server, ?array $undo): JsonResponse
    {
        return (new JsonResponse(['undo' => Rules::may($request->user(), $server, 'see') ? $undo : null]))->header('Cache-Control', 'no-store');
    }

    /**
     * @template T
     *
     * @param  Closure(Rows|Postgres\Rows): T  $work
     * @return T
     */
    private function with(Base $base, string $table, Closure $work, bool $write = false): mixed
    {
        try {
            if ($base->kind === 'postgres') {
                $wire = $write ? Postgres\Look::open($base) : Postgres\Look::only($base);

                return $work(new Postgres\Rows($wire, Postgres\Table::find($wire, $table)));
            }
            $link = $write ? Link::open($base->mysql())->write() : Link::look($base->mysql());

            return $work(new Rows($link, Table::find($link, $table)));
        } catch (Throwable $error) {
            throw Trouble::from($error);
        }
    }

    private function log(string $what, Server $server, Base $base, string $table): void
    {
        $base->told($what, $server)->property('table', $table)->log();
    }
}
