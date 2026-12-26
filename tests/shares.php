<?php

// One database at several servers, users who only read, saved queries, and the figures of each hour. bench.php runs it.
declare(strict_types=1);

use Databases\Making;
use Databases\Measures;
use Databases\Own;
use Databases\Wire;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Hashids;
use Pterodactyl\Models\Subuser;

require __DIR__.'/desk.php';
$root->exec("CREATE TABLE `$main->database`.t (id INT PRIMARY KEY); INSERT INTO `$main->database`.t VALUES (1), (2)");
$kinds = ['mysql' => [Hashids::encode($main->id), $main->database]];
$owns = [];
foreach (array_keys($hosts) as $kind) {
    [$own] = $owns[$kind] = $open($kind);
    $kinds[$kind] = ["x-$own->id", $own->name];
}
$settings->setMany(['share_on' => true]);
$at = function ($user, $where, string $method, string $path, array $body = []) use ($ask): int {
    return $ask($user, $method, "//api/client/servers/$where->uuid/extensions/databases-plus$path", $body);
};
// Somebody who may do everything here, but nothing at the other server.
$helper = $people['helper'] = $person('helper');
Subuser::query()->forceCreate(['user_id' => $helper->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', 'database.create', 'database.read', 'database.update', 'database.delete', 'database.view_password', 'ext.databases-plus.see', 'ext.databases-plus.sql', 'ext.databases-plus.change']]);
foreach ($kinds as $kind => [$base, $name]) {
    // Shares.
    $is("$kind: not there yet", 404, $at($admin, $other, 'GET', "/$base/access"));
    $is("$kind: a helper of one server sees no others", [200, []], [$ask($helper, 'GET', '/shares'), $json()]);
    $is("$kind: nor shares with them", 404, $ask($helper, 'POST', '/shares', ['server' => $other->uuidShort, 'on' => true]));
    $is("$kind: nor does a looker", 403, $ask($looker, 'GET', '/shares'));
    $is("$kind: the owner does", [200, true], [$ask($admin, 'GET', '/shares'), in_array($other->uuidShort, array_column($json(), 'id'), true)]);
    $is("$kind: share", 204, $ask($admin, 'POST', '/shares', ['server' => $other->uuidShort, 'on' => true]));
    $is("$kind: there now", 200, $at($admin, $other, 'GET', "/$base/access"));
    $at($admin, $other, 'GET', '');
    $seen = array_column($json('databases') ?? [], null, 'id');
    $is("$kind: in the list, as a guest", false, $seen[$base]['home'] ?? null);
    $is("$kind: a guest does not remove it", true, $at($admin, $other, 'DELETE', "/$base", ['name' => $name]) >= 400);
    $is("$kind: nor sets its password", true, $at($admin, $other, 'POST', "/$base/password") >= 400);
    $is("$kind: nor shares it on", true, $at($admin, $other, 'POST', "/$base/shares", ['server' => $server->uuidShort, 'on' => true]) >= 400);
    $other->update(['owner_id' => $full->id]);
    $is("$kind: gone with another owner", 404, $at($admin, $other->fresh(), 'GET', "/$base/access"));
    $other->update(['owner_id' => $admin->id]);
    $is("$kind: end", 204, $ask($admin, 'POST', '/shares', ['server' => $other->uuidShort, 'on' => false]));
    $is("$kind: gone", 404, $at($admin, $other, 'GET', "/$base/access"));

    // Users who only read, through the page.
    $is("$kind: reader without the right", [403, 403], [$ask($looker, 'POST', '/readers'), $ask($full, 'POST', '/readers')]);
    $is("$kind: reader", 204, $ask($helper, 'POST', '/readers'));
    $ask($looker, 'GET', '/readers');
    $is("$kind: its password is not for everybody", [null, []], [$json('0.password'), $json('0.texts')]);
    $ask($helper, 'GET', '/readers');
    $reader = $json('0');
    $is("$kind: texts with its own name", true, $reader['texts'] !== [] && array_all($reader['texts'], fn (array $one): bool => str_contains($one['text'], $reader['user'])));
    $open_it = function (string $password) use ($kind, $hosts, $host, $reader, $name): string {
        try {
            $to = $kind === 'mysql' ? null : new Wire\Address($hosts[$kind]['host'], $hosts[$kind]['port']);
            match ($kind) {
                'mysql' => (new PDO("mysql:host=$host->host;port=$host->port;dbname=$name", $reader['user'], $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]))->query('SELECT * FROM t')->fetchAll(),
                'postgres' => (new Wire\Postgres($to, $reader['user'], $password, $name))->run('SELECT 1'),
                'mongo' => (new Wire\Mongo($to, $reader['user'], $password, $name, $name))->run(['listCollections' => 1]),
                'redis' => (new Wire\Redis($to, $reader['user'], $password))->run('GET', "$name:x"),
            };

            return 'open';
        } catch (Throwable) {
            return 'closed';
        }
    };
    $is("$kind: reads", 'open', $open_it($reader['password']));
    if ($kind === 'mysql') {
        $eye = new PDO("mysql:host=$host->host;port=$host->port;dbname=$name", $reader['user'], $reader['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (['INSERT INTO t VALUES (9)', 'DELETE FROM t', 'DROP TABLE t', 'CREATE TABLE x (a INT)', 'CREATE TEMPORARY TABLE x (a INT)', "SELECT * FROM `$foreign->database`.hidden", "SELECT 1 INTO OUTFILE '/tmp/x'"] as $not) {
            try {
                $eye->exec($not);
                $is("mysql: reader: $not", 'refused', 'done');
            } catch (PDOException) {
                $is("mysql: reader: $not", 'refused', 'refused');
            }
        }
    }
    $is("$kind: another password", 204, $ask($helper, 'POST', "/readers/{$reader['id']}"));
    $ask($helper, 'GET', '/readers');
    $is("$kind: the new one opens, the old does not", ['open', 'closed'], [$open_it($json('0.password')), $open_it($reader['password'])]);
    $new = $json('0.password');
    $is("$kind: a new password of the database leaves it", [true, 'open'], [$kind === 'mysql' || $ask($helper, 'POST', '/password') === 204, $open_it($new)]);
    $is("$kind: away without the right", 403, $ask($looker, 'DELETE', "/readers/{$reader['id']}"));
    $is("$kind: away", 204, $ask($helper, 'DELETE', "/readers/{$reader['id']}"));
    $is("$kind: closed", 'closed', $open_it($new));
    $ask($helper, 'POST', '/readers');

    // Saved queries.
    $is("$kind: save without the right", 403, $ask($looker, 'POST', '/queries', ['name' => 'a', 'text' => 'x', 'shared' => false]));
    $is("$kind: mine", 200, $ask($asker, 'POST', '/queries', ['name' => 'mine', 'text' => "SELECT 'geheim'", 'shared' => false]));
    $mine = $json('id');
    $is("$kind: ours", 200, $ask($asker, 'POST', '/queries', ['name' => 'ours', 'text' => 'SELECT 2', 'shared' => true]));
    $ours = $json('id');
    $ask($helper, 'GET', '/queries');
    $is("$kind: another person sees the shared one", ['ours'], array_column($json(), 'name'));
    $is("$kind: but does not change it", [404, 404, 404], [$ask($helper, 'PUT', "/queries/$ours", ['name' => 'x', 'text' => 'x', 'shared' => true]), $ask($helper, 'DELETE', "/queries/$ours"), $ask($helper, 'DELETE', "/queries/$mine")]);
    $is("$kind: change", 200, $ask($asker, 'PUT', "/queries/$ours", ['name' => 'ours 2', 'text' => 'SELECT 3', 'shared' => true]));
    $ask($asker, 'GET', '/queries');
    $is("$kind: both, changed", [['mine', 'ours 2'], 'SELECT 3'], [array_column($json(), 'name'), $json('1.text')]);
    $is("$kind: the owner tidies up", [204, 404], [$ask($admin, 'DELETE', "/queries/$ours"), $ask($admin, 'DELETE', "/queries/$mine")]);
    $is("$kind: not in plain words in the table", false, str_contains(json_encode(DB::table('dbplus_queries')->get()), 'geheim'));
    $ask($asker, 'DELETE', "/queries/$mine");
}
// Figures: one pass for all.
$began = microtime(true);
$count = Measures::take();
echo "measured $count in ", round(microtime(true) - $began, 2), " s\n";
foreach ($kinds as $kind => [$base, $name]) {
    $is("$kind: figures", 200, $ask($looker, 'GET', '/figures'));
    $is("$kind: known", [true, true, true], [$json('now.size') !== null, $json('now.things') !== null, count($json('days')) >= 1]);
    $is("$kind: for a stranger", 404, $ask($stranger, 'GET', '/figures'));
}
$ask($looker, 'GET', '/figures');
// What belongs to a database goes with it, whoever deletes it.
foreach ($owns as $kind => [$own]) {
    Making::remove($own);
    $is("$kind: nothing is left", [0, 0, 0], [DB::table('dbplus_readers')->where('own_id', $own->id)->count(), DB::table('dbplus_measures')->where('own_id', $own->id)->count(), DB::table('dbplus_shares')->where('own_id', $own->id)->count()]);
}
$names = $root->query("SELECT User FROM mysql.user WHERE User LIKE 'r{$server->id}\\_%'")->fetchAll(PDO::FETCH_COLUMN);
$is('the reader of MySQL is there', 1, count($names));
app(Pterodactyl\Contracts\Databases\DeletesDatabases::class)->delete($main->fresh());
$is('and goes with the database, in the panel as well', [], $root->query("SELECT User FROM mysql.user WHERE User LIKE 'r{$server->id}\\_%'")->fetchAll(PDO::FETCH_COLUMN));
$is('its rows too', 0, DB::table('dbplus_readers')->where('database_id', $main->id)->count());
