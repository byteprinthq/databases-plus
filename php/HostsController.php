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
use Illuminate\Validation\Rule;
use Pterodactyl\Models\DatabaseHost;
use Pterodactyl\Models\Node;
use Throwable;

/** The hosts of our kinds, for administrators. */
final class HostsController extends Controller
{
    public function index(): JsonResponse
    {
        $nodes = Node::query()->orderBy('name')->get(['id', 'name']);

        return new JsonResponse([
            'hosts' => Host::query()->withCount(['bases', 'bases as leaving_count' => fn ($query) => $query->whereNotNull('leaving_at')])->orderBy('kind')->orderBy('name')->get()->map($this->show(...))->all(),
            'left' => self::left(),
            'nodes' => $nodes->map(fn (Node $node): array => ['id' => $node->id, 'name' => $node->name])->all(),
            'ports' => Host::PORTS,
            'on' => array_combine(Host::KINDS, array_map(fn (string $kind): bool => (bool) Rules::get("{$kind}_on"), Host::KINDS)),
        ]);
    }

    /** What is still to be removed on the hosts of the panel, by database. @return list<array{id: int, name: string, host: string, users: int}> */
    private static function left(): array
    {
        $open = Left::open()->orderBy('id')->limit(500)->get();
        $hosts = DatabaseHost::query()->whereIn('id', $open->pluck('host_id'))->pluck('name', 'id');

        return $open->groupBy('database_id')->map(fn ($all, int $id): array => ['id' => $id, 'name' => $all->firstWhere('name', '!=', null)->name ?? $all[0]->username, 'host' => (string) $hosts->get($all[0]->host_id), 'users' => $all->count()])->values()->all();
    }

    /** Tries it now, or with "forget" takes only the entry away. */
    public function clear(Request $request, int $left): Response
    {
        $want = Input::read($request, ['name' => ['required', 'string', 'max:200'], 'forget' => ['boolean']]);
        $all = Left::open()->where('database_id', $left)->get();
        abort_if($all->isEmpty(), 404);
        if (! $all->contains(fn (Left $one): bool => $want['name'] === ($one->name ?? $one->username))) {
            throw Trouble::say('wrong_name');
        }
        try {
            $all->each(fn (Left $one) => $want['forget'] ?? false ? $one->delete() : $one->clear(5));
        } catch (Throwable $error) {
            throw Trouble::from($error);
        }

        return new Response(status: 204);
    }

    /** @return array<string, mixed> */
    private function show(Host $host): array
    {
        return ['id' => $host->id, 'kind' => $host->kind, 'name' => $host->name, 'host' => $host->host, 'port' => $host->port, 'username' => $host->username, 'start' => $host->start, 'tls' => $host->tls, 'ca' => $host->ca,
            'node' => $host->node_id, 'most' => $host->most, 'connections' => $host->connections, 'scripts' => $host->scripts, 'shown_host' => $host->shown_host, 'shown_port' => $host->shown_port, 'enabled' => $host->enabled,
            'checked' => $host->checked, 'count' => (int) $host->bases_count, 'leaving' => (int) $host->leaving_count];
    }

    /** Adds or changes one, and tries it at once. It is kept even when the try fails: then it says why. */
    public function store(Request $request, ?Host $host = null): JsonResponse
    {
        $want = Input::read($request, [
            'kind' => [$host === null ? 'required' : 'prohibited', Rule::in(Host::KINDS)], 'name' => ['required', 'string', 'max:100', Rule::unique('dbplus_hosts', 'name')->ignore($host?->id)],
            'host' => ['required', 'string', 'max:255', self::place(...)], 'port' => ['required', 'integer', 'between:1,65535'],
            'username' => ['nullable', 'string', 'max:128'], 'password' => [$host === null ? 'required' : 'nullable', 'string', 'max:500'], 'start' => ['nullable', 'string', 'max:64'],
            'tls' => ['required', 'in:off,on,strict'], 'ca' => ['nullable', 'string', 'max:20000', function (string $field, mixed $value, \Closure $fail): void {
                if (is_string($value) && trim($value) !== '' && @openssl_x509_read($value) === false) {
                    $fail(Rules::say('host_ca'));
                }
            }],
            'node' => ['nullable', 'integer', 'exists:nodes,id'], 'most' => ['nullable', 'integer', 'min:0', 'max:1000000'], 'connections' => ['required', 'integer', 'between:1,1000'], 'scripts' => ['boolean'],
            'shown_host' => ['nullable', 'string', 'max:255', self::place(...)], 'shown_port' => ['nullable', 'integer', 'between:1,65535'], 'enabled' => ['required', 'boolean'],
        ]);
        $kind = $host->kind ?? $want['kind'];
        if ($kind !== 'redis' && trim((string) ($want['username'] ?? '')) === '') {
            throw Trouble::say('host_user');
        }
        $data = ['kind' => $kind, 'name' => trim($want['name']), 'node_id' => $want['node'] ?? null] + array_intersect_key($want, array_flip(['host', 'port', 'username', 'start', 'tls', 'ca', 'most', 'connections', 'scripts', 'shown_host', 'shown_port', 'enabled']));
        if (($want['password'] ?? '') !== '' && $want['password'] !== null) {
            $data['password'] = Crypt::encryptString($want['password']);
        } elseif ($host !== null && ($want['host'] !== $host->host || $want['port'] !== $host->port || $want['tls'] !== $host->tls || ($want['ca'] ?? null) !== $host->ca)) {
            // Whoever got into an administrator's browser could otherwise have the stored password sent to a host of their own.
            throw Trouble::say('host_password_again');
        }
        $host ??= new Host;
        $host->forceFill($data)->save();

        return $this->check($host);
    }

    private static function place(string $field, mixed $value, \Closure $fail): void
    {
        if (! is_string($value) || (filter_var($value, FILTER_VALIDATE_IP) === false && preg_match('/^(?=.{1,253}$)[a-z0-9_](?:[a-z0-9_-]{0,62})(?:\.[a-z0-9_](?:[a-z0-9_-]{0,62}))*$/Di', $value) !== 1)) {
            $fail(Rules::say('host_name'));
        }
    }

    public function check(Host $host): JsonResponse
    {
        $lock = Cache::lock("dbplus:check:$host->id", 60);
        if (! $lock->get()) {
            throw Trouble::say('one_at_a_time', status: 429);
        }
        try {
            $answer = $host->engine()->check();
        } catch (Throwable $error) {
            throw Trouble::from($error);
        } finally {
            $lock->release();
        }
        $host->forceFill(['checked' => $answer + ['at' => now()->toIso8601String()]])->save();
        $host->loadCount(['bases', 'bases as leaving_count' => fn ($query) => $query->whereNotNull('leaving_at')]);

        return new JsonResponse($this->show($host));
    }

    public function remove(Host $host): Response
    {
        if ($host->bases()->exists()) {
            throw Trouble::say('host_used');
        }
        $host->delete();

        return new Response(status: 204);
    }

    /** What was made on it, page by page. */
    public function bases(Request $request, Host $host): JsonResponse
    {
        $want = Input::read($request, ['page' => ['integer', 'min:1', 'max:100000'], 'find' => ['nullable', 'string', 'max:100']]);
        $find = '%'.addcslashes(trim($want['find'] ?? ''), '\\%_').'%';
        $list = $host->bases()->with('server:id,name,uuidShort')->when($find !== '%%', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', $find)->orWhereHas('server', fn ($query) => $query->where('name', 'like', $find))))
            ->orderByRaw('leaving_at IS NULL')->orderBy('name')->paginate(50, ['*'], 'page', (int) ($want['page'] ?? 1));
        $last = DB::table('dbplus_measures')->whereIn('id', DB::table('dbplus_measures')->selectRaw('MAX(id)')->whereIn('own_id', $list->pluck('id'))->groupBy('own_id'))->get()->keyBy('own_id');

        return new JsonResponse(['total' => $list->total(), 'pages' => $list->lastPage(), 'bases' => $list->getCollection()->map(fn (Own $own): array => [
            'id' => $own->id, 'name' => $own->name, 'user' => $own->username, 'server' => $own->server === null ? null : ['name' => $own->server->name, 'id' => $own->server->uuidShort], 'made' => $own->created_at?->toIso8601String(), 'leaving' => $own->leaving_at !== null,
            'size' => $last->get($own->id)?->size, 'things' => $last->get($own->id)?->things, 'connections' => $last->get($own->id)?->connections,
        ])->all()]);
    }

    /** Removes one, also one whose server is gone. With "forget" only our entry, when its host will never answer again. */
    public function drop(Request $request, Host $host, Own $own): Response
    {
        abort_unless($own->host_id === $host->id, 404);
        $want = Input::read($request, ['name' => ['required', 'string', 'max:200'], 'forget' => ['boolean']]);
        if ($want['name'] !== $own->name) {
            throw Trouble::say('wrong_name');
        }
        if ($want['forget'] ?? false) {
            $own->delete();
        } else {
            Making::remove($own);
        }
        if ($own->server !== null) {
            Base::from($own)->told('gone', $own->server)->log();
        }

        return new Response(status: 204);
    }
}
