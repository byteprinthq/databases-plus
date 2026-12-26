<?php

// Boots the panel, makes servers, people and databases of its own, runs one of the tests beside it, and takes everything away again.
// Copy the whole folder into a test panel with a database host, and run it as the user of the web server, or the panel cannot write
// into the folder it makes:
// docker cp tests/. <panel>:/tmp/dbplus-tests && docker exec -u nginx <panel> php /tmp/dbplus-tests/bench.php panel|walls "<name of the host>"
declare(strict_types=1);

use Databases\Making;
use Databases\Own;
use Databases\Task;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Databases\CreatesDatabases;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Facades\Hashids;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\DatabaseHost;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->instance('request', Request::create('/'));
$pass = fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
};
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, $pass);
$app->bind(Illuminate\Routing\Middleware\ThrottleRequests::class, $pass);
// Tasks run here and now, part by part, instead of in the worker of the panel.
config(['queue.default' => 'sync']);

$test = in_array($argv[1] ?? '', ['panel', 'walls', 'undo', 'kinds', 'postgres', 'mongo', 'redis', 'copies', 'shares', 'fetch', 'outside', 'rights', 'leftovers'], true) ? $argv[1] : exit("Name a test, such as panel, walls, undo or kinds.\n");
$mark = strtolower(Str::random(6));
$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): bool {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', mb_strimwidth((string) json_encode($got, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 0, 700, '…'), "\n";
    }

    return $want === $got;
};
$content = '';
$server = null;
$base = '';
$ask = function (?User $user, string $method, string $path, array|string $body = [], array $headers = []) use ($app, $kernel, &$content, &$server, &$base): int {
    $app->forgetScopedInstances();
    $at = str_starts_with($path, '//') ? substr($path, 1) : "/api/client/servers/$server->uuid/extensions/databases-plus".($path === '/' ? '' : "/$base$path");
    if ($method === 'GET' && $body !== []) {
        $at .= '?'.http_build_query(array_map(fn (mixed $one): mixed => is_array($one) ? json_encode($one) : $one, $body));
    }
    $request = Request::create($at, $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => is_string($body) ? 'application/octet-stream' : 'application/json'] + $headers, content: $method === 'GET' ? null : (is_string($body) ? $body : json_encode((object) $body)));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh());
    }
    $answer = $kernel->handle($request);
    if ($answer instanceof Symfony\Component\HttpFoundation\BinaryFileResponse) {
        $content = (string) file_get_contents($answer->getFile()->getPathname());
    } else {
        $content = (string) $answer->getContent();
    }
    if ($answer->getStatusCode() >= 500) {
        echo $answer->getStatusCode(), " $path: ", mb_substr($content, 0, 900), "\n";
    }

    return $answer->getStatusCode();
};
$json = function (?string $key = null) use (&$content): mixed {
    return data_get(json_decode($content, true), $key);
};

$host = DatabaseHost::query()->where('name', $argv[2] ?? '')->first() ?? exit("Name a database host.\n");
$admin = User::query()->where('username', 'admin')->firstOrFail();
$person = fn (string $name): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "dbplus-$mark-$name", 'email' => "dbplus-$mark-$name@example.test", 'name_first' => 'Data', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
$settings = Extensions::settings('databases-plus');
$fresh = ['change_on' => true, 'sql_on' => true, 'import_on' => true, 'export_on' => true, 'copy_on' => true, 'empty_on' => true, 'seconds' => 3, 'sql_rows' => 500, 'history' => 50, 'import_megabytes' => 512, 'export_megabytes' => 2048, 'total_megabytes' => 20480, 'keep_hours' => 24, 'hosts_off' => [], 'pma_address' => '',
    'postgres_on' => true, 'mongo_on' => true, 'redis_on' => true, 'copies_on' => true, 'share_on' => true, 'fetch_on' => false, 'copies_each' => 14, 'copies_megabytes' => 1024];
$before = collect(array_keys($fresh))->mapWithKeys(fn (string $key): array => [$key => $settings->get($key)])->all();
$key = $settings->get('pma_key');
$make = fn (string $name): Server => app(CreatesServers::class)->create(['name' => $name, 'description' => '', 'owner_id' => $admin->id, 'egg_id' => Egg::query()->where('name', 'Test game')->value('id'), 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => [],
    'memory' => 128, 'swap' => 0, 'disk' => 200, 'io' => 500, 'cpu' => 50, 'database_limit' => 5, 'allocation_limit' => 1, 'backup_limit' => 0, 'allocation_id' => Allocation::query()->whereNull('server_id')->value('id')]);
$servers = $people = [];

try {
    $server = $servers[] = $make("Dbplus test $mark");
    $other = $servers[] = $make("Dbplus other $mark");
    for ($wait = 0; $wait < 40 && Server::query()->whereKey([$server->id, $other->id])->whereNotNull('status')->exists(); $wait++) {
        sleep(1);
    }
    // A busy node may take longer to install than this test wants to wait; nothing here needs the node.
    Server::query()->whereKey([$server->id, $other->id])->update(['status' => null]);
    [$server, $other] = [$server->fresh(), $other->fresh()];
    $settings->setMany($fresh);
    $new = fn (Server $for, string $name): Database => app(CreatesDatabases::class)->create($for, ['database' => "s{$for->id}_$name", 'remote' => '%', 'database_host_id' => $host->id]);
    $main = $new($server, 'main');
    $second = $new($server, 'second');
    $foreign = $new($other, 'secret');
    // As the owner of the host, to look behind the panel.
    $root = new PDO("mysql:host=$host->host;port=$host->port;charset=utf8mb4", $host->username, Crypt::decrypt($host->password), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $maria = str_contains((string) $root->query('SELECT VERSION()')->fetchColumn(), 'MariaDB');
    $root->exec("CREATE TABLE `$foreign->database`.hidden (id INT PRIMARY KEY, word TEXT)");
    $root->exec("INSERT INTO `$foreign->database`.hidden VALUES (1, 'nobody sees this')");

    $names = ['see', 'change', 'sql', 'import', 'export', 'copies', 'open'];
    foreach (['full' => ['database.read', 'database.delete', 'database.view_password', ...array_map(fn (string $right): string => "ext.databases-plus.$right", $names)], 'plain' => ['database.read', 'database.create', 'database.update', 'database.delete', 'database.view_password'],
        'looker' => ['database.read', 'ext.databases-plus.see'], 'asker' => ['database.read', 'ext.databases-plus.see', 'ext.databases-plus.sql'], 'stranger' => null, 'noread' => array_map(fn (string $right): string => "ext.databases-plus.$right", $names), 'nopass' => ['database.read', 'ext.databases-plus.open', 'ext.databases-plus.see']] as $name => $rights) {
        $people[$name] = $person($name);
        if ($rights !== null) {
            Subuser::query()->forceCreate(['user_id' => $people[$name]->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', ...$rights]]);
        }
    }
    ['full' => $full, 'plain' => $plain, 'looker' => $looker, 'asker' => $asker, 'stranger' => $stranger, 'noread' => $noread, 'nopass' => $nopass] = $people;
    $base = Hashids::encode($main->id);
    $sql = function (User $user, string $text, bool $sure = true) use ($ask, $json): mixed {
        $code = $ask($user, 'POST', '/sql', ['sql' => $text, 'sure' => $sure]);

        return $code === 200 ? $json() : $json('message') ?? $code;
    };
    require __DIR__."/$test.php";
} catch (Throwable $error) {
    $wrong++;
    echo $error::class, ' ', $error->getMessage(), ' ', $error->getFile(), ':', $error->getLine(), "\n", mb_substr($error->getTraceAsString(), 0, 900), "\n";
} finally {
    // What nobody had set stays without an entry, so that the defaults go on applying.
    $settings->setMany(array_filter($before, fn (mixed $value): bool => $value !== null));
    foreach (array_keys($before, null, true) as $unset) {
        $settings->forget($unset);
    }
    $key === null ? $settings->forget('pma_key') : $settings->setSecret('pma_key', $key);
    foreach ($servers as $one) {
        foreach (Task::query()->where('server_id', $one->id)->get() as $task) {
            $task->clear();
        }
        // First its databases of our kinds: a host of a test is gone a moment later.
        Own::query()->where('server_id', $one->id)->get()->each(fn (Own $own) => rescue(fn () => Making::remove($own)));
        rescue(fn () => app(DeletesServers::class)->withForce()->delete($one->fresh()));
    }
    foreach ($people as $user) {
        $user->delete();
    }
}
echo $wrong === 0 ? "$asked right\n" : "$wrong of $asked wrong\n";
exit($wrong === 0 ? 0 : 1);
