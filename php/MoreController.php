<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/** What every kind has: figures, connections, people who only read, kept queries, other servers, copies, and taking over from elsewhere. */
final class MoreController extends Controller
{
    /** Users who only read, for one database. */
    private const int READERS = 5;

    private const int QUERIES = 200;

    private static function done(): Response
    {
        return new Response(status: 204);
    }

    /** @template T @param \Closure(): T $work @return T */
    private static function try(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (Throwable $error) {
            throw Trouble::from($error);
        }
    }

    public function figures(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'see');

        return new JsonResponse(self::try(fn (): array => Measures::of($found)));
    }

    public function people(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'see');
        $all = self::try(fn (): array => $found->panel !== null ? (new Engines\Mysql($found->panel->host))->people($found->panel) : $found->engine()->people($found->own));
        // What runs may hold a value of a row or a password, so it is only for those who may run something themselves.
        $sql = Rules::may($request->user(), $server, 'sql');

        return new JsonResponse(array_map(fn (array $one): array => ($sql ? [] : ['what' => '']) + $one, $all));
    }

    public function end(Request $request, Server $server, string $base): Response
    {
        $found = Rules::need($request, $server, $base, 'end');
        $id = (string) Input::read($request, ['id' => ['required', 'string', 'max:64']])['id'];
        $gone = self::try(fn (): bool => $found->panel !== null ? (new Engines\Mysql($found->panel->host))->end($found->panel, $id) : $found->engine()->end($found->own, $id));
        if (! $gone) {
            throw Trouble::say('connection_gone', status: 404);
        }
        $found->told('connection.end', $server)->log();

        return self::done();
    }

    // Users who only read. Their passwords are passwords: the panel's own rights for those count.

    private function guard(Request $request, Server $server, string $base, string ...$rights): Base
    {
        abort_unless(array_all(['database.read', ...$rights], fn (string $right): bool => $request->user()->can($right, $server)), 403, Rules::say('not_allowed'));

        // Only at the server it belongs to.
        return Base::find($server, $base, false) ?? abort(404);
    }

    public function readers(Request $request, Server $server, string $base): JsonResponse
    {
        abort_unless($request->user()->can('database.read', $server), 403, Rules::say('not_allowed'));
        $found = Base::find($server, $base) ?? abort(404);
        $secret = $request->user()->can('database.view_password', $server);

        return (new JsonResponse(Reader::query()->where(array_filter($found->key()))->orderBy('id')->get()->map(fn (Reader $one): array => ['id' => $one->id, 'user' => $one->username, 'at' => $one->created_at?->toIso8601String(),
            'password' => $secret ? $one->secret() : null, 'texts' => $secret ? Texts::of($found, $one->username, $one->secret()) : []])->all()))->header('Cache-Control', 'no-store');
    }

    public function addReader(Request $request, Server $server, string $base): Response
    {
        $found = $this->guard($request, $server, $base, 'database.update', 'database.view_password');
        Cache::lock('dbplus:readers:'.$found->id, 30)->block(10, function () use ($found, $server): void {
            if (Reader::query()->where(array_filter($found->key()))->count() >= self::READERS) {
                throw Trouble::say('readers_full', ['count' => self::READERS]);
            }
            $one = new Reader($found->key() + ['username' => 'r'.$server->id.'_'.Str::lower(Str::random(10)), 'remote' => $found->panel?->remote, 'password' => Crypt::encryptString(Making::password())]);
            if ($found->own !== null && Own::query()->whereKey($found->own->id)->whereNull('leaving_at')->doesntExist()) {
                throw new NotFoundHttpException;
            }
            // Written first, so that no user is at a host the panel does not know of.
            $one->save();
            try {
                self::try(fn () => $found->panel !== null ? (new Engines\Mysql($found->panel->host))->reader($found->panel, $one->username, $one->secret()) : $found->engine()->reader($found->own, $one->username, $one->secret()));
            } catch (Throwable $error) {
                rescue(function () use ($found, $one): void {
                    self::away($found, $one);
                    $one->delete();
                }, report: false);
                throw $error;
            } finally {
                $found->panel !== null && Left::late($found->panel, $one);
            }
        });
        $found->told('reader.add', $server)->log();

        return self::done();
    }

    public function renewReader(Request $request, Server $server, string $base, int $reader): Response
    {
        $found = $this->guard($request, $server, $base, 'database.update', 'database.view_password');
        $one = Reader::query()->where(array_filter($found->key()))->findOrFail($reader);
        $password = Making::password();
        self::try(function () use ($found, $one, $password): void {
            if ($found->panel !== null) {
                (new Engines\Mysql($found->panel->host))->password($found->panel, $one->username, $password);
            } elseif ($found->kind === 'redis') {
                $found->engine()->reader($found->own, $one->username, $password);
            } else {
                $found->engine()->unread($found->own, $one->username);
                $found->engine()->reader($found->own, $one->username, $password);
            }
        });
        $one->forceFill(['password' => Crypt::encryptString($password)])->save();
        $found->told('reader.renew', $server)->log();

        return self::done();
    }

    public function dropReader(Request $request, Server $server, string $base, int $reader): Response
    {
        $found = $this->guard($request, $server, $base, 'database.update');
        $one = Reader::query()->where(array_filter($found->key()))->findOrFail($reader);
        self::try(fn () => self::away($found, $one));
        $one->delete();
        $found->told('reader.remove', $server)->log();

        return self::done();
    }

    private static function away(Base $base, Reader $one): void
    {
        $base->panel !== null ? (new Engines\Mysql($base->panel->host))->unread($one->username, (string) $one->remote) : $base->engine()->unread($base->own, $one->username);
    }

    // Kept queries. They belong to a server and a kind, so one of them can be used in each of its databases of that kind.

    /** @param int $user */
    private static function queries(Server $server, Base $base, int $user): Builder
    {
        return DB::table('dbplus_queries')->where(['dbplus_queries.server_id' => $server->id, 'kind' => $base->kind])->where(fn (Builder $query) => $query->where('user_id', $user)->orWhere('shared', true));
    }

    public function kept(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'sql');
        $me = $request->user()->id;

        return new JsonResponse(self::queries($server, $found, $me)->join('users', 'users.id', '=', 'dbplus_queries.user_id')->orderBy('name')->orderBy('dbplus_queries.id')->limit(500)->get(['dbplus_queries.*', 'users.username'])
            ->map(fn (object $one): array => ['id' => $one->id, 'name' => $one->name, 'shared' => (bool) $one->shared, 'mine' => $one->user_id === $me, 'by' => $one->username, 'text' => rescue(fn (): string => Crypt::decryptString($one->text), '', false)])->all());
    }

    public function keep(Request $request, Server $server, string $base, ?int $query = null): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'sql');
        $want = Input::read($request, ['name' => ['required', 'string', 'max:100'], 'text' => ['required', 'string', 'max:262144'], 'shared' => ['required', 'boolean']]);
        $me = $request->user()->id;
        $row = ['name' => trim($want['name']), 'text' => Crypt::encryptString($want['text']), 'shared' => $want['shared'], 'updated_at' => now()];
        if ($row['name'] === '') {
            throw Trouble::say('wrong_input');
        }
        if ($query === null) {
            if (DB::table('dbplus_queries')->where(['server_id' => $server->id, 'user_id' => $me])->count() >= self::QUERIES) {
                throw Trouble::say('queries_full', ['count' => self::QUERIES]);
            }
            $query = DB::table('dbplus_queries')->insertGetId($row + ['server_id' => $server->id, 'user_id' => $me, 'kind' => $found->kind, 'created_at' => now()]);
        } else {
            // Only one's own can be changed, shared or not.
            abort_if(DB::table('dbplus_queries')->where(['id' => $query, 'server_id' => $server->id, 'user_id' => $me])->update($row) === 0, 404);
        }

        return new JsonResponse(['id' => $query]);
    }

    public function unkeep(Request $request, Server $server, string $base, int $query): Response
    {
        Rules::need($request, $server, $base, 'sql');
        $all = DB::table('dbplus_queries')->where(['id' => $query, 'server_id' => $server->id]);
        // The owner of the server may tidy up what others share there.
        if ($server->owner_id !== $request->user()->id && ! $request->user()->root_admin) {
            $all->where('user_id', $request->user()->id);
        } else {
            $all->where(fn (Builder $query) => $query->where('user_id', $request->user()->id)->orWhere('shared', true));
        }
        abort_if($all->delete() === 0, 404);

        return self::done();
    }

    // Other servers of the same owner that use this database.

    private function sharing(Request $request, Server $server, string $base): Base
    {
        abort_unless(Rules::on('share', $server), 403, Rules::say('switched_off'));

        return $this->guard($request, $server, $base, 'database.create', 'database.view_password');
    }

    public function shares(Request $request, Server $server, string $base): JsonResponse
    {
        $found = $this->sharing($request, $server, $base);
        $on = DB::table('dbplus_shares')->where(array_filter($found->key()))->pluck('server_id')->flip();

        // Only servers at which this person may do the same.
        return new JsonResponse(Server::query()->where('owner_id', $server->owner_id)->whereKeyNot($server->id)->orderBy('name')->limit(1000)->get()
            ->filter(fn (Server $one): bool => $request->user()->can('database.create', $one) && $request->user()->can('database.view_password', $one))
            ->map(fn (Server $one): array => ['id' => $one->uuidShort, 'name' => $one->name, 'on' => $on->has($one->id)])->values()->all());
    }

    public function share(Request $request, Server $server, string $base): Response
    {
        $found = $this->sharing($request, $server, $base);
        $want = Input::read($request, ['server' => ['required', 'string', 'max:36'], 'on' => ['required', 'boolean']]);
        $other = Server::query()->where(['uuidShort' => $want['server'], 'owner_id' => $server->owner_id])->whereKeyNot($server->id)->first() ?? abort(404);
        abort_unless($request->user()->can('database.create', $other) && $request->user()->can('database.view_password', $other), 404);
        $row = $found->key() + ['server_id' => $other->id];
        $want['on'] ? DB::table('dbplus_shares')->insertOrIgnore($row + ['created_at' => now()]) : DB::table('dbplus_shares')->where(array_filter($row))->delete();
        foreach ([$server, $other] as $one) {
            $found->told($want['on'] ? 'share.add' : 'share.remove', $one)->property('other', $one->is($server) ? $other->name : $server->name)->log();
        }

        return self::done();
    }

    // Copies.

    public function copies(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'copies');
        $plan = DB::table('dbplus_plans')->where(array_filter($found->key()))->first();

        return new JsonResponse([
            'copies' => Copies::of($found)->leftJoin('users', 'users.id', '=', 'dbplus_copies.user_id')->orderByDesc('dbplus_copies.created_at')->orderByDesc('dbplus_copies.id')->get(['dbplus_copies.*', 'users.username'])->map(fn (object $one): array => ['id' => $one->id, 'at' => date('c', (int) strtotime("$one->created_at UTC")), 'by' => $one->username,
                'planned' => (bool) $one->planned, 'before' => $one->version === 'before', 'locked' => (bool) $one->locked, 'size' => (int) $one->size, 'left' => json_decode($one->left ?? '[]', true), 'file' => $one->file, 'there' => is_file(Copies::path($one->id))])->all(),
            'plan' => $plan === null ? null : ['every' => $plan->every, 'hour' => (int) $plan->hour, 'day' => (int) $plan->day, 'keep' => (int) $plan->keep, 'next' => $plan->next_at === null ? null : date('c', (int) strtotime("$plan->next_at UTC"))],
            'most' => Rules::number('copies_each'), 'room' => Rules::number('copies_megabytes') << 20, 'used' => Copies::used($found->home), 'zone' => config('app.timezone'),
        ]);
    }

    public function save(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'copies');
        if (Copies::of($found)->count() >= Rules::number('copies_each')) {
            throw Trouble::say('copies_full', ['count' => Rules::number('copies_each')]);
        }

        return new JsonResponse(['id' => Copies::task($found, $server, $request->user(), 'save')->id]);
    }

    public function back(Request $request, Server $server, string $base, string $copy): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'back');
        $one = $this->copy($found, $copy);
        if (Input::read($request, ['name' => ['required', 'string', 'max:200']])['name'] !== $found->name) {
            throw Trouble::say('wrong_name');
        }

        return new JsonResponse(['id' => Copies::task($found, $server, $request->user(), 'back', ['copy' => $copy], $one->file)->id]);
    }

    public function lock(Request $request, Server $server, string $base, string $copy): Response
    {
        $found = Rules::need($request, $server, $base, 'copies');
        $this->copy($found, $copy);
        DB::table('dbplus_copies')->where('id', $copy)->update(['locked' => Input::read($request, ['locked' => ['required', 'boolean']])['locked']]);

        return self::done();
    }

    public function dropCopy(Request $request, Server $server, string $base, string $copy): Response
    {
        $found = Rules::need($request, $server, $base, 'copies');
        $one = $this->copy($found, $copy);
        if ($one->locked) {
            throw Trouble::say('copy_locked');
        }
        if (Task::busy($found)) {
            throw Trouble::say('already_working', status: 409);
        }
        Copies::erase([$copy]);
        $found->told('copy.remove', $server)->property('file', $one->file)->log();

        return self::done();
    }

    public function download(Request $request, Server $server, string $base, string $copy): BinaryFileResponse
    {
        // The whole content, so it asks for the same as writing a file.
        Rules::need($request, $server, $base, 'export');
        $found = Rules::need($request, $server, $base, 'copies');
        $one = $this->copy($found, $copy);
        abort_unless(is_file(Copies::path($copy)), 404);
        $found->told('download', $server)->property('file', $one->file)->log();

        return response()->download(Copies::path($copy), $one->file, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    private function copy(Base $base, string $id): object
    {
        return Copies::of($base)->where('id', $id)->first() ?? abort(404);
    }

    public function plan(Request $request, Server $server, string $base): Response
    {
        $found = Rules::need($request, $server, $base, 'copies');
        $want = Input::read($request, ['on' => ['required', 'boolean'], 'every' => ['required_if:on,true', 'in:'.implode(',', Plan::EVERY)], 'hour' => ['integer', 'between:0,23'], 'day' => ['integer', 'between:1,31'], 'keep' => ['integer', 'min:1', 'max:'.Rules::number('copies_each')]]);
        Cache::lock('dbplus:plan:'.$found->id, 10)->block(5, function () use ($found, $want): void {
            DB::table('dbplus_plans')->where(array_filter($found->key()))->delete();
            if ($want['on']) {
                [$every, $hour, $day] = [$want['every'], (int) ($want['hour'] ?? 4), (int) ($want['day'] ?? 1)];
                DB::table('dbplus_plans')->insert($found->key() + ['every' => $every, 'hour' => $hour, 'day' => $day, 'keep' => (int) ($want['keep'] ?? 7), 'next_at' => Plan::next($every, $hour, $day)->utc()]);
            }
        });
        $found->told($want['on'] ? 'plan.set' : 'plan.end', $server)->log();

        return self::done();
    }

    // From another host.

    private const array FROM = ['host' => ['required', 'string', 'max:253'], 'port' => ['required', 'integer', 'between:1,65535'], 'database' => ['required', 'string', 'max:64'], 'username' => ['required', 'string', 'max:128'], 'password' => ['present', 'string', 'max:500'], 'tls' => ['required', 'in:off,on,strict']];

    /** @return array{Base, array<string, mixed>} */
    private function from(Request $request, Server $server, string $base, array $more = []): array
    {
        $found = Rules::need($request, $server, $base, 'fetch');
        if (! in_array($found->kind, ['mysql', 'postgres'], true)) {
            throw Trouble::say('other_kind');
        }

        // PDO cannot check a certificate against a name when it is given the address, so MySQL goes without encryption, and the page says so.
        return [$found, Input::read($request, ($found->kind === 'mysql' ? ['tls' => ['required', 'in:off']] : []) + self::FROM + $more)];
    }

    public function look(Request $request, Server $server, string $base): JsonResponse
    {
        [$found, $want] = $this->from($request, $server, $base);

        return new JsonResponse(self::try(fn (): array => Fetch::check($found->kind, $want)));
    }

    public function fetch(Request $request, Server $server, string $base): JsonResponse
    {
        [$found, $want] = $this->from($request, $server, $base, ['fresh' => ['required', 'boolean'], 'name' => ['nullable', 'string', 'max:200']]);
        if ($want['fresh']) {
            Rules::need($request, $server, $base, 'empty');
            if (($want['name'] ?? '') !== $found->name) {
                throw Trouble::say('wrong_name');
            }
        }
        self::try(fn (): array => Fetch::check($found->kind, $want));
        $about = ['fresh' => $want['fresh'], 'from' => Crypt::encryptString(json_encode(array_intersect_key($want, self::FROM), JSON_THROW_ON_ERROR))];

        return new JsonResponse(['id' => Copies::task($found, $server, $request->user(), 'fetch', $about, "{$want['host']}, {$want['database']}")->id]);
    }
}
