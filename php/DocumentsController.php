<?php

declare(strict_types=1);

namespace Databases;

use Closure;
use Databases\Mongo\Documents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;
use Throwable;

/** The desk of MongoDB. */
final class DocumentsController extends Controller
{
    private const array COLLECTION = ['required', 'string', 'max:255'];

    private const array GIVEN = ['text' => ['string', 'max:2000000'], 'fields' => ['array', 'max:2000'], 'fields.*.name' => ['present', 'string', 'max:1024'], 'fields.*.kind' => ['required', 'in:null,text,bool,int,double,long,decimal,oid,date,json'], 'fields.*.value' => ['present', 'string', 'max:1100000']];

    public function collections(Request $request, Server $server, string $base): JsonResponse
    {
        return new JsonResponse(['collections' => $this->at($request, $server, $base, 'see', fn (Documents $desk): array => $desk->collections())]);
    }

    public function indexes(Request $request, Server $server, string $base): JsonResponse
    {
        $want = Input::read($request, ['collection' => self::COLLECTION]);

        return new JsonResponse($this->at($request, $server, $base, 'see', fn (Documents $desk): array => $desk->indexes($want['collection'])));
    }

    public function index(Request $request, Server $server, string $base): JsonResponse
    {
        $want = Input::read($request, ['collection' => self::COLLECTION, 'filter' => ['nullable', 'string', 'max:20000'], 'sort' => ['nullable', 'string', 'max:2000'], 'page' => ['integer', 'between:1,100000'], 'per' => ['integer', 'between:10,100']]);

        return new JsonResponse($this->at($request, $server, $base, 'see', fn (Documents $desk): array => $desk->page(['collection' => $want['collection'], 'filter' => $want['filter'] ?? null, 'sort' => $want['sort'] ?? null, 'page' => (int) ($want['page'] ?? 1), 'per' => (int) ($want['per'] ?? 25)])));
    }

    public function show(Request $request, Server $server, string $base): JsonResponse
    {
        $want = Input::read($request, ['collection' => self::COLLECTION, 'id' => ['required', 'string', 'max:20000']]);

        return new JsonResponse($this->at($request, $server, $base, 'see', fn (Documents $desk): array => $desk->read($want['collection'], $want['id'])));
    }

    public function store(Request $request, Server $server, string $base): JsonResponse
    {
        $want = Input::read($request, ['collection' => self::COLLECTION] + self::GIVEN);
        $id = $this->at($request, $server, $base, 'change', fn (Documents $desk): string => $desk->add($want['collection'], $want), ['document.add', $want['collection']]);

        return new JsonResponse(['id' => $id]);
    }

    public function update(Request $request, Server $server, string $base): Response
    {
        $want = Input::read($request, ['collection' => self::COLLECTION, 'id' => ['required', 'string', 'max:20000'], 'mark' => ['required', 'string', 'size:64']] + self::GIVEN);
        $this->at($request, $server, $base, 'change', fn (Documents $desk) => $desk->change($want['collection'], $want['id'], $want, $want['mark']), ['document.change', $want['collection']]);

        return new Response(status: 204);
    }

    public function destroy(Request $request, Server $server, string $base): Response
    {
        $want = Input::read($request, ['collection' => self::COLLECTION, 'id' => ['required', 'string', 'max:20000'], 'mark' => ['required', 'string', 'size:64']]);
        $this->at($request, $server, $base, 'change', fn (Documents $desk) => $desk->remove($want['collection'], $want['id'], $want['mark']), ['document.remove', $want['collection']]);

        return new Response(status: 204);
    }

    public function pipeline(Request $request, Server $server, string $base): JsonResponse
    {
        $want = Input::read($request, ['collection' => self::COLLECTION, 'text' => ['required', 'string', 'max:262144']]);

        return new JsonResponse($this->at($request, $server, $base, 'sql', fn (Documents $desk): array => $desk->pipeline($want['collection'], $want['text'], max(1, Rules::number('sql_rows'))), ['pipeline', $want['collection']]));
    }

    public function create(Request $request, Server $server, string $base): Response
    {
        $want = Input::read($request, ['collection' => self::COLLECTION]);
        $this->at($request, $server, $base, 'change', fn (Documents $desk) => $desk->create($want['collection']), ['collection.add', $want['collection']]);

        return new Response(status: 204);
    }

    public function drop(Request $request, Server $server, string $base): Response
    {
        $want = Input::read($request, ['collection' => self::COLLECTION, 'name' => ['required', 'string', 'max:255']]);
        if ($want['name'] !== $want['collection']) {
            throw Trouble::say('wrong_name');
        }
        $this->at($request, $server, $base, 'empty', fn (Documents $desk) => $desk->drop($want['collection']), ['collection.remove', $want['collection']]);

        return new Response(status: 204);
    }

    /**
     * @template T
     *
     * @param  Closure(Documents): T  $work
     * @param  array{string, string}|null  $told
     * @return T
     */
    private function at(Request $request, Server $server, string $base, string $part, Closure $work, ?array $told = null): mixed
    {
        $found = Rules::need($request, $server, $base, $part);
        if ($found->kind !== 'mongo') {
            throw Trouble::say('other_kind');
        }
        try {
            $result = $work(new Documents($found));
        } catch (Throwable $error) {
            throw Trouble::from($error);
        }
        if ($told !== null) {
            $found->told($told[0], $server)->property('table', $told[1])->log();
        }

        return $result;
    }
}
