<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * The way into phpMyAdmin. The browser gets a ticket and hands it to the script next to phpMyAdmin, in the body of a form. That script
 * exchanges it here, from machine to machine, for the sign-in. The password never passes the browser and never stands in an address.
 */
final class SignonController extends Controller
{
    private const int SECONDS = 45;

    public function open(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'open');
        $ticket = Str::random(64);
        Cache::put(self::place($ticket), ['user' => $request->user()->id, 'server' => $server->id, 'base' => $found->mysql()->id], self::SECONDS);

        return new JsonResponse(['address' => trim((string) Rules::get('pma_address')), 'ticket' => $ticket]);
    }

    public function redeem(Request $request): JsonResponse
    {
        abort_unless(Rules::on('open'), 404);
        abort_unless(hash_equals((string) Rules::get('pma_key'), (string) $request->bearerToken()), 403);
        $place = self::place((string) $request->header('X-Ticket'));
        // Two at the same moment: only the first one gets it.
        $about = Cache::lock("$place:lock", 10)->get(fn (): mixed => Cache::pull($place));
        abort_unless(is_array($about), 410);
        $user = User::query()->find($about['user']);
        $server = Server::query()->find($about['server']);
        $base = Database::query()->with('host')->where('server_id', $about['server'])->find($about['base']);
        abort_unless($user !== null && $server !== null && ! $server->isSuspended() && $base !== null && Rules::covers($base->host) && Rules::on('open', $server) && Rules::may($user, $server, 'open'), 403);
        Activity::event('server:databases.open')->subject($server, $base)->actor($user)->property('name', $base->database)->log();

        return (new JsonResponse(['host' => $base->host->host, 'port' => $base->host->port, 'user' => $base->username, 'password' => Crypt::decrypt($base->password), 'database' => $base->database]))
            ->header('Cache-Control', 'no-store');
    }

    private static function place(string $ticket): string
    {
        return 'dbplus:ticket:'.hash('sha256', $ticket);
    }
}
