<?php

// What stays on the hosts themselves when a server goes, once while they answer and once while they do not. bench.php runs it.
declare(strict_types=1);

use Databases\Host;
use Databases\Left;
use Databases\Making;
use Databases\Own;
use Databases\Reader;
use Databases\Rounds;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Contracts\Databases\CreatesDatabases;
use Pterodactyl\Contracts\Databases\DeletesDatabases;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Facades\Hashids;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\DatabaseHost;

require __DIR__.'/desk.php';
$settings->setMany(['share_on' => true]);
$is('hosts of all kinds', ['postgres', 'mongo', 'redis'], array_keys($hosts));
$ids = array_map($add, $hosts);
$others = Host::query()->whereNotIn('id', $ids)->where('enabled', true)->pluck('id')->all();
Host::query()->whereKey($others)->update(['enabled' => false]);
register_shutdown_function(fn () => Host::query()->whereKey($others)->update(['enabled' => true]));
$as = fn (string $kind): Host => Host::query()->findOrFail($ids[$kind])->forceFill(['port' => $hosts[$kind]['port']]);
// Everything a host still knows whose name begins with that of the server: databases, logins, rights, keys.
$look = function (int $id) use ($root, $as, $hosts): array {
    $like = "s{$id}\\_%";
    $mine = fn (string $name): bool => preg_match("/^[sur]{$id}_/", $name) === 1;
    $all = ['mysql' => [
        ...$root->query("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE '$like'")->fetchAll(PDO::FETCH_COLUMN),
        ...array_filter($root->query('SELECT User FROM mysql.user')->fetchAll(PDO::FETCH_COLUMN), $mine),
        ...array_map(fn (string $user): string => "right of $user", array_filter($root->query('SELECT User FROM mysql.db')->fetchAll(PDO::FETCH_COLUMN), $mine)),
    ]];
    foreach (array_keys($hosts) as $kind) {
        $engine = $as($kind)->engine();
        $admin = (new ReflectionMethod($engine, 'admin'))->invoke($engine);
        $all[$kind] = match ($kind) {
            'postgres' => array_filter(array_column($admin->run('SELECT datname FROM pg_database UNION ALL SELECT rolname FROM pg_roles')['rows'], 0), $mine),
            'mongo' => array_filter([
                ...array_column($admin->run(['listDatabases' => 1, 'nameOnly' => true])->databases, 'name'),
                ...array_column($admin->run(['usersInfo' => ['forAllDBs' => true]])->users, 'user'),
            ], $mine),
            'redis' => array_filter([...$admin->run('ACL', 'USERS'), ...$admin->run('KEYS', "s{$id}_*")], $mine),
        };
    }

    return array_map(array_values(...), $all);
};
$none = ['mysql' => [], 'postgres' => [], 'mongo' => [], 'redis' => []];
$fill = function ($to) use ($as, $hosts, $ask, $admin, $is, $json): void {
    $to->forceFill(['database_limit' => 9, 'status' => null])->save();
    $base = app(CreatesDatabases::class)->create($to->fresh(), ['database' => "s{$to->id}_left", 'remote' => '%', 'database_host_id' => DatabaseHost::query()->value('id')]);
    $bases = ['mysql' => Hashids::encode($base->id)];
    foreach (array_keys($hosts) as $kind) {
        $bases[$kind] = 'x-'.Making::make($to, $kind, 'left')->id;
    }
    foreach ($bases as $kind => $id) {
        $area = "//api/client/servers/$to->uuid/extensions/databases-plus/$id";
        $is("$kind: a user who reads", 204, $ask($admin, 'POST', "$area/readers"));
        $is("$kind: a copy", 200, $ask($admin, 'POST', "$area/copies"));
    }
};
foreach (['answers' => false, 'is silent' => true] as $word => $dead) {
    if ($dead) {
        $servers[] = $to = $make("Dbplus left $mark");
        for ($wait = 0; $wait < 40 && $to->fresh()->status !== null; $wait++) {
            sleep(1);
        }
    } else {
        $to = $other;
    }
    $id = $to->id;
    $fill($to);
    $before = $look($id);
    $is("host $word: all there first", [$dead ? 5 : 8, 3, 2, 2], [count($before['mysql']), count($before['postgres']), count($before['mongo']), count($before['redis'])]) || print(json_encode($before)."\n");
    $host = DatabaseHost::query()->first();
    $real = [$host->port, array_map(fn (string $kind): int => $hosts[$kind]['port'], array_combine(array_keys($hosts), array_keys($hosts)))];
    if ($dead) {
        $mute = stream_socket_server('tcp://0.0.0.0:0');
        $port = (int) substr(strrchr(stream_socket_get_name($mute, false), ':'), 1);
        $was = [$host->host, Host::query()->pluck('host', 'id')->all()];
        register_shutdown_function(fn () => DB::table('database_hosts')->where('id', $host->id)->update(['host' => $was[0], 'port' => $real[0]]));
        DB::table('database_hosts')->where('id', $host->id)->update(['host' => '127.0.0.1', 'port' => $port]);
        DB::table('dbplus_hosts')->whereIn('id', $ids)->update(['host' => '127.0.0.1', 'port' => $port]);
        ini_set('mysqlnd.net_read_timeout', '3');
    }
    if ($dead) {
        // One database alone: the panel keeps it, so nothing is open, and a new user is not lost either.
        $one = Database::query()->where('server_id', $id)->first();
        $is('silent: the panel keeps the database', true, rescue(fn () => app(DeletesDatabases::class)->delete($one->fresh()), 'refused', false) === 'refused' && $one->fresh() !== null);
        $is('silent: nothing is noted for it', 0, DB::table('dbplus_left')->where('server', $id)->count());
        $ask($admin, 'POST', '//api/client/servers/'.$to->uuid.'/extensions/databases-plus/'.Hashids::encode($one->id).'/readers');
        $is('silent: the user stays known', 2, DB::table('dbplus_readers')->where('database_id', $one->id)->count());
        DB::table('dbplus_readers')->where('database_id', $one->id)->latest('id')->limit(1)->delete();
        // A server that is not deleted after all, because its node does not answer.
        $node = $to->node;
        $was_node = $node->only($places = array_values(array_intersect(array_keys($node->getAttributes()), ['fqdn', 'daemonListen', 'daemon_listen', 'daemon_connect', 'daemonConnect'])));
        DB::table('nodes')->where('id', $node->id)->update(array_map(fn (mixed $value): mixed => is_numeric($value) ? 1 : '127.0.0.1', $was_node));
        $is('the node is away: not deleted', true, rescue(fn () => app(DeletesServers::class)->withForce(false)->delete($to->fresh()), 'refused', false) === 'refused' && $to->fresh() !== null);
        DB::table('nodes')->where('id', $node->id)->update($was_node);
        $is('and nothing is noted', 0, DB::table('dbplus_left')->where('server', $id)->count());
    }
    $began = microtime(true);
    app(DeletesServers::class)->withForce()->delete($to->fresh());
    echo "      deleted in ", round(microtime(true) - $began, 1), " s\n";
    $is("host $word: the server is gone", false, DB::table('servers')->where('id', $id)->exists());
    if ($dead) {
        $is('the panel knows of every one', [2, 3], [Schema::hasTable('dbplus_left') ? DB::table('dbplus_left')->where('server', $id)->count() : 0, Own::query()->whereNotNull('leaving_at')->whereNull('server_id')->whereIn('host_id', $ids)->count()]);
        $ask($admin, 'GET', "$area/hosts");
        $is('the administrator sees them', [["s{$id}_left"], [1, 1, 1]], [array_column(array_filter($json('left') ?? [], fn (array $one): bool => str_contains(json_encode($one), "s{$id}_")), 'name'), array_values(array_map(fn (array $one): int => $one['leaving'], array_filter($json('hosts'), fn (array $one): bool => in_array($one['id'], $ids, true))))]);
        $is('and nobody else', true, $ask($full, 'GET', "$area/hosts") >= 400);
        $theirs = DB::table('dbplus_left')->where('server', $id)->value('database_id');
        $is('not for others', true, $ask($full, 'DELETE', "$area/left/$theirs", ['name' => "s{$id}_left"]) >= 400);
        $is('by a wrong name', 422, $ask($admin, 'DELETE', "$area/left/$theirs", ['name' => 'x']));
        $is('still silent', 422, $ask($admin, 'DELETE', "$area/left/$theirs", ['name' => "s{$id}_left"]));
        $later = function () use ($id): void {
            Schema::hasTable('dbplus_left') && DB::table('dbplus_left')->update(['updated_at' => now()->subHours(2)]);
            DB::table('dbplus_bases')->whereNull('server_id')->update(['updated_at' => now()->subHours(2)]);
            Cache::forget('dbplus:measure');
        };
        $later();
        $began = microtime(true);
        (new Rounds)->handle();
        $is('tried again while silent, not for long', true, microtime(true) - $began < 30);
        $is('nothing is forgotten', [2, 3], [Schema::hasTable('dbplus_left') ? DB::table('dbplus_left')->where('server', $id)->count() : 0, Own::query()->whereNull('server_id')->whereIn('host_id', $ids)->count()]);
        DB::table('database_hosts')->where('id', $host->id)->update(['host' => $was[0], 'port' => $real[0]]);
        foreach ($ids as $kind => $one) {
            DB::table('dbplus_hosts')->where('id', $one)->update(['host' => $was[1][$one], 'port' => $real[1][$kind]]);
        }
        $later();
        for ($n = 0; $n < 3; $n++) {
            (new Rounds)->handle();
        }
    }
    $is("host $word: nothing left on it", $none, $look($id));
    $is("host $word: nothing left to do", [0, 0], [Schema::hasTable('dbplus_left') ? DB::table('dbplus_left')->where('server', $id)->count() : 0, Own::query()->whereNull('server_id')->whereIn('host_id', $ids)->count()]);
}
// Forgotten by hand, when a host never answers again.
DB::table('dbplus_left')->insert(['server' => 0, 'database_id' => 4000000000, 'host_id' => 4000000000, 'name' => 's0_forget', 'username' => 'u0_x', 'remote' => '%', 'created_at' => now(), 'updated_at' => now()]);
$is('forget', [204, false], [$ask($admin, 'DELETE', "$area/left/4000000000", ['name' => 's0_forget', 'forget' => true]), DB::table('dbplus_left')->where('server', 0)->exists()]);

// What the panel notes is the state of the moment in which it forgets a database, whatever was tried before.
$host = DatabaseHost::query()->first();
foreach (['broken off after noting', 'two at once'] as $turn => $word) {
    $one = app(CreatesDatabases::class)->create($server->fresh(), ['database' => "s{$server->id}_again$turn", 'remote' => '%', 'database_host_id' => $host->id]);
    $path = "//api/client/servers/$server->uuid/extensions/databases-plus/".Hashids::encode($one->id).'/readers';
    $here = fn (): int => DB::table('dbplus_left')->where('database_id', $one->id)->count();
    $is("$word: first user", 204, $ask($admin, 'POST', $path));
    if ($turn === 0) {
        Left::note($one); // and here everything stops
        $is("$word: the list is there", 2, $here());
    } else {
        $code = 'require "/app/vendor/autoload.php"; $app = require "/app/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); $one = Pterodactyl\Models\Database::query()->find('.$one->id.'); for ($n = 0; $n < 40; $n++) { Databases\Left::note($one); }';
        $runs = array_map(fn (): mixed => proc_open([PHP_BINARY, '-d', 'opcache.enable_cli=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[]), [1, 2, 3]);
        $ends = array_map(function (mixed $run): int {
            while (($state = proc_get_status($run))['running']) {
                usleep(50_000);
            }

            return $state['exitcode'];
        }, $runs);
        $is("$word: none fails", [0, 0, 0], $ends);
        $is("$word: every entry once", 2, $here());
    }
    // A login made after that, a new password, and another address people may come from.
    $is("$word: second user", 204, $ask($admin, 'POST', $path));
    $ask($admin, 'GET', $path);
    $is("$word: a new password", 204, $ask($admin, 'POST', $path.'/'.$json('0.id')));
    foreach ([[$one->username, 'databases', 'id'], [(string) DB::table('dbplus_readers')->where('database_id', $one->id)->value('username'), 'dbplus_readers', 'database_id']] as [$user, $table, $by]) {
        $root->exec("RENAME USER '$user'@'%' TO '$user'@'10.%'");
        DB::table($table)->where($by, $one->id)->where('username', $user)->update(['remote' => '10.%']);
    }
    $fetched = $one->fresh();
    if ($turn === 0) {
        app(DeletesDatabases::class)->delete($fetched);
    } else {
        // As with a whole server: the panel forgets it, and only then asks the host. Nothing of that is lost in between.
        DB::transaction(fn () => $fetched->delete());
        $is("$word: all three users are noted", 3, $here());
        Left::note($one);
        $is("$word: noting what is forgotten wipes nothing", 3, $here());
        app(DeletesDatabases::class)->delete($fetched);
    }
    $gone = $look($server->id)['mysql'];
    $is("$word: nothing left on the host", [], array_values(array_filter($gone, fn (string $name): bool => str_contains($name, 'again') || str_contains($name, "r{$server->id}_") || str_contains($name, $one->username))));
    $is("$word: nothing left to do", 0, $here());
}
$one = app(CreatesDatabases::class)->create($server->fresh(), ['database' => "s{$server->id}_undone", 'remote' => '%', 'database_host_id' => $host->id]);
rescue(fn () => DB::transaction(function () use ($one): void {
    $one->delete();
    throw new RuntimeException('taken back');
}), report: false);
$one = Database::query()->find($one->id);
$is('taken back: nothing is noted', [true, 0], [$one !== null, DB::table('dbplus_left')->where('database_id', $one->id)->count()]);
Left::note($one->fresh());
DB::table('dbplus_left')->where('database_id', $one->id)->update(['created_at' => now()->subHours(2)]);
$is('of a try that broke off', true, Databases\CleanCommand::waits());
Databases\CleanCommand::piece();
$is('tidied away, and nothing is touched', [0, true], [DB::table('dbplus_left')->where('database_id', $one->id)->count(), in_array("s{$server->id}_undone", $look($server->id)['mysql'], true)]);
$late = new Reader(['database_id' => $one->id, 'username' => "r{$server->id}_late", 'remote' => '%', 'password' => 'x']);
Left::late($one, $late);
$is('a new user of a database that stays', 0, DB::table('dbplus_left')->where('database_id', $one->id)->count());
app(DeletesDatabases::class)->delete($one->fresh());
Left::late($one, $late);
$is('one who came too late', 1, DB::table('dbplus_left')->where(['database_id' => $one->id, 'username' => "r{$server->id}_late"])->count());
DB::table('dbplus_left')->where('database_id', $one->id)->delete();
