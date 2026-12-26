<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Pterodactyl\Exceptions\Service\Database\TooManyDatabasesException;
use Pterodactyl\Models\Server;
use Throwable;

/** Databases of our kinds: made, given a new password and removed, with the panel's own rights for databases. And how to reach any of them. */
final class OwnController extends Controller
{
    public function make(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('database.create', $server) && $request->user()->can('database.read', $server), 403, Rules::say('not_allowed'));
        $want = Input::read($request, ['kind' => ['required', 'string', Rule::in(Host::KINDS)], 'name' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/D']]);
        abort_unless(Rules::kind($want['kind'], $server), 403, Rules::say('switched_off'));
        abort_unless((bool) config('pterodactyl.client_features.databases.enabled'), 403, Rules::say('switched_off'));
        try {
            $own = Making::make($server, $want['kind'], $want['name']);
        } catch (TooManyDatabasesException) {
            throw Trouble::say('limit', ['count' => (int) $server->database_limit]);
        }

        return new JsonResponse(['id' => Base::from($own)->id]);
    }

    /** How to reach it. The password is only in it for people who may see passwords. */
    public function access(Request $request, Server $server, string $base): JsonResponse
    {
        abort_unless($request->user()->can('database.read', $server), 403, Rules::say('not_allowed'));
        $found = Base::find($server, $base) ?? abort(404);
        $secret = $request->user()->can('database.view_password', $server);

        return (new JsonResponse($found->place() + [
            'name' => $found->name, 'user' => $found->username, 'kind' => $found->kind, 'password' => $secret ? $found->secret() : null, 'prefix' => $found->kind === 'redis' ? $found->own?->prefix() : null,
            'texts' => $secret ? Texts::of($found, $found->username, $found->secret()) : [],
        ]))->header('Cache-Control', 'no-store');
    }

    public function renew(Request $request, Server $server, string $base): Response
    {
        $own = $this->own($request, $server, $base, 'database.update');
        try {
            Making::renew($own);
        } catch (Throwable $error) {
            throw Trouble::from($error);
        }
        Base::from($own)->told('renew', $server)->log();

        return new Response(status: 204);
    }

    public function remove(Request $request, Server $server, string $base): Response
    {
        $own = $this->own($request, $server, $base, 'database.delete');
        if (Input::read($request, ['name' => ['required', 'string', 'max:200']])['name'] !== $own->name) {
            throw Trouble::say('wrong_name');
        }
        if (Task::busy(Base::from($own))) {
            throw Trouble::say('already_working', status: 409);
        }
        Making::remove($own);
        Base::from($own)->told('gone', $server)->log();

        return new Response(status: 204);
    }

    /** Only where it is at home: whoever uses it from another server does not decide about it. */
    private function own(Request $request, Server $server, string $id, string $right): Own
    {
        abort_unless($request->user()->can('database.read', $server) && $request->user()->can($right, $server), 403, Rules::say('not_allowed'));

        return Base::find($server, $id, false)->own ?? abort(404);
    }
}
