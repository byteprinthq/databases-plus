<?php

// Every address with a helper who has exactly the rights it needs, with one of them missing, with none, and with a stranger; and the same person with
// a database of another server. bench.php runs it.
declare(strict_types=1);

use Pterodactyl\Facades\Hashids;
use Pterodactyl\Models\Subuser;

require __DIR__.'/desk.php';
$settings->setMany(['fetch_on' => true]);
$root->exec("CREATE TABLE `$main->database`.t (id INT PRIMARY KEY, w TEXT)");
$bases = ['mysql' => [Hashids::encode($main->id), Hashids::encode($foreign->id)]];
foreach (array_keys($hosts) as $kind) {
    [$mine, , $theirs] = $open($kind);
    $bases[$kind] = ["x-$mine->id", "x-$theirs->id"];
    if ($kind === 'postgres') {
        Databases\Engines\Postgres::as($mine)->run('CREATE TABLE t (id int PRIMARY KEY, w text)');
    }
}
$helper = $people['single'] = $person('single');
$seat = Subuser::query()->forceCreate(['user_id' => $helper->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect']]);
$may = fn (array $rights) => $seat->update(['permissions' => ['websocket.connect', ...array_map(fn (string $one): string => str_contains($one, '.') ? $one : "ext.databases-plus.$one", $rights)]]);
$none = '01a2b009-0000-7000-8000-000000000000';
[$see, $change, $run, $copies] = [['database.read', 'see'], ['database.read', 'see', 'change'], ['database.read', 'see', 'sql'], ['database.read', 'see', 'copies']];
$from = ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'x', 'username' => 'x', 'password' => 'x', 'tls' => 'off'];
$copy = ['database.read', 'see', 'change', 'import', 'export'];
// [method, path, what is sent, the rights it needs, the kinds it is there for]
$every = [
    ['GET', '/access', [], ['database.read']], ['POST', '/password', [], ['database.read', 'database.update'], ['postgres', 'mongo', 'redis']],
    ['GET', '/tables', [], $see, ['mysql', 'postgres']], ['GET', '/structure', ['table' => 't'], $see, ['mysql', 'postgres']], ['GET', '/rows', ['table' => 't'], $see, ['mysql', 'postgres']], ['GET', '/row', ['table' => 't', 'key' => ['1']], $see, ['mysql', 'postgres']],
    ['POST', '/row', ['table' => 't', 'values' => ['id' => '5']], $change, ['mysql', 'postgres']], ['PATCH', '/row', ['table' => 't', 'key' => ['1'], 'values' => ['w' => 'x'], 'mark' => 'x'], $change, ['mysql', 'postgres']], ['DELETE', '/row', ['table' => 't', 'key' => ['1'], 'mark' => 'x'], $change, ['mysql', 'postgres']],
    ['POST', '/sql', ['sql' => 'SELECT 1'], $run, ['mysql', 'postgres']], ['POST', '/sql', ['sql' => 'DELETE FROM t'], [...$run, 'change'], ['mysql', 'postgres']], ['POST', '/sql', ['sql' => 'DELETE FROM t', 'sure' => true], [...$run, 'change'], ['mysql', 'postgres']],
    ['GET', '/history', [], $run], ['DELETE', '/history', [], $run],
    ['POST', '/import', ['name' => 'x.sql', 'size' => 5], ['database.read', 'change', 'import']], ['POST', '/export', ['form' => 'sql', 'what' => 'both', 'gz' => true], ['database.read', 'see', 'export']],
    ['POST', '/empty', ['name' => 'wrong'], ['database.read', 'change', 'database.delete']],
    ['GET', '/collections', [], $see, ['mongo']], ['POST', '/collections', ['collection' => 'c'], $change, ['mongo']], ['GET', '/indexes', ['collection' => 'c'], $see, ['mongo']], ['GET', '/documents', ['collection' => 'c'], $see, ['mongo']],
    ['POST', '/document', ['collection' => 'c', 'text' => '{}'], $change, ['mongo']], ['PATCH', '/document', ['collection' => 'c', 'id' => '1', 'text' => '{}', 'mark' => str_repeat('a', 64)], $change, ['mongo']], ['DELETE', '/document', ['collection' => 'c', 'id' => '1', 'mark' => str_repeat('a', 64)], $change, ['mongo']],
    ['POST', '/pipeline', ['collection' => 'c', 'text' => '[]'], $run, ['mongo']],
    ['GET', '/keys', [], $see, ['redis']], ['GET', '/key', ['id' => 'YQ'], $see, ['redis']], ['DELETE', '/keys', ['keys' => ['YQ']], $change, ['redis']], ['POST', '/key', ['key' => 'YQ', 'do' => 'time', 'seconds' => null], $change, ['redis']],
    ['POST', '/command', ['text' => 'GET a'], $run, ['redis']], ['POST', '/command', ['text' => 'SET a 1'], [...$run, 'change'], ['redis']], ['POST', '/command', ['text' => 'SET a 1', 'sure' => true], [...$run, 'change'], ['redis']],
    ['GET', '/figures', [], $see], ['GET', '/people', [], $see], ['DELETE', '/people', ['id' => '1'], $change],
    ['GET', '/readers', [], ['database.read']], ['POST', '/readers', [], ['database.read', 'database.update', 'database.view_password']], ['POST', '/readers/999999', [], ['database.read', 'database.update', 'database.view_password']], ['DELETE', '/readers/999999', [], ['database.read', 'database.update']],
    ['GET', '/queries', [], $run], ['POST', '/queries', ['name' => 'n', 'text' => 'SELECT 1', 'shared' => false], $run], ['PUT', '/queries/999999', ['name' => 'n', 'text' => 'SELECT 1', 'shared' => false], $run], ['DELETE', '/queries/999999', [], $run],
    ['GET', '/shares', [], ['database.read', 'database.create', 'database.view_password']], ['POST', '/shares', ['server' => 'x', 'on' => true], ['database.read', 'database.create', 'database.view_password']],
    ['GET', '/copies', [], $copies], ['POST', '/copies', [], $copies], ['PUT', '/plan', ['on' => false], $copies], ['PATCH', "/copies/$none", ['locked' => true], $copies], ['DELETE', "/copies/$none", [], $copies],
    ['GET', "/copies/$none/file", [], [...$copies, 'export']], ['POST', "/copies/$none/back", ['name' => 'x'], ['database.read', 'copies', 'change', 'import', 'database.delete']],
    ['POST', '/fetch/check', $from, ['database.read', 'change', 'import'], ['mysql', 'postgres']], ['POST', '/fetch', $from + ['fresh' => false], ['database.read', 'change', 'import'], ['mysql', 'postgres']],
    ['POST', '/open', [], ['database.read', 'open', 'database.view_password'], ['mysql']],
    ['DELETE', '', ['name' => 'wrong'], ['database.read', 'database.delete'], ['postgres', 'mongo', 'redis']],
];
$settings->set('pma_address', 'https://pma.example.test/x.php');
$settings->setSecret('pma_key', str_repeat('k', 40));
$everything = ['database.read', 'database.create', 'database.update', 'database.delete', 'database.view_password', 'see', 'change', 'sql', 'import', 'export', 'copies', 'open'];
foreach ($bases as $kind => [$home, $away]) {
    foreach ($every as $one) {
        [$method, $path, $body, $needs] = $one;
        if (! in_array($kind, $one[4] ?? [$kind], true)) {
            continue;
        }
        $name = "$kind $method $path ".mb_substr(json_encode($body), 0, 40);
        $base = $home;
        // Without one of them, and with all others there are.
        foreach ($needs as $right) {
            $may(array_values(array_diff($everything, [$right])));
            $is("$name without $right", 403, $ask($helper, $method, $path, $body));
        }
        $may([]);
        $is("$name with nothing", 403, $ask($helper, $method, $path, $body));
        $is("$name by a stranger", true, in_array($ask($stranger, $method, $path, $body), [403, 404], true));
        $is("$name by nobody", 401, $ask(null, $method, $path, $body));
        $may($needs);
        $is("$name with what it needs", true, $ask($helper, $method, $path, $body) !== 403);
        $may($everything);
        $base = $away;
        $is("$name with a database of another server", 404, $ask($helper, $method, $path, $body));
        // Work that began does not hold up the next one.
        Databases\Task::query()->where('server_id', $server->id)->get()->each(fn (Databases\Task $task) => rescue(function () use ($task): void {
            $task->clear();
            $task->delete();
        }));
    }
}
// Making one, which has no database yet.
foreach (['database.read', 'database.create'] as $right) {
    $may(array_values(array_diff($everything, [$right])));
    $is("make without $right", 403, $ask($helper, 'POST', "//api/client/servers/$server->uuid/extensions/databases-plus/make", ['kind' => 'postgres', 'name' => 'nothere']));
}
// The administrator's part.
foreach ([$helper, $admin->is($full) ? $stranger : $full, $stranger] as $who) {
    foreach ([['GET', '/hosts'], ['POST', '/hosts'], ['PATCH', '/hosts/1'], ['POST', '/hosts/1/check'], ['DELETE', '/hosts/1'], ['GET', '/hosts/1/bases'], ['DELETE', "/hosts/1/bases/$none"]] as [$method, $path]) {
        $is("admin $method $path by $who->username", true, in_array($ask($who, $method, "//api/admin/extensions/databases-plus$path"), [403, 404], true));
    }
}
// The host refuses the panel itself: people hear that an administrator has to look, not to change a password, and not the name used there.
foreach (Databases\Host::query()->where('name', 'like', "$mark%")->get() as $one) {
    $was = $one->password;
    $one->forceFill(['password' => Illuminate\Support\Facades\Crypt::encryptString('wrong')])->save();
    $base = $bases[$one->kind][0];
    $may($everything);
    foreach ([['POST', '/password'], ['POST', '/readers'], ...($one->kind === 'redis' ? [['GET', '/people']] : [])] as [$method, $path]) {
        $is("$one->kind: a host that refuses us, $path", [422, 'host_signin', null, null], [$ask($helper, $method, $path), $json('why'), $json('details'), $json('locked_out')]);
    }
    $ask($admin, 'POST', "//api/admin/extensions/databases-plus/hosts/$one->id/check");
    $is("$one->kind: the administrator reads why", [false, Databases\Rules::say('wire_signin')], [$json('checked.good'), $json('checked.steps.0.why')]);
    $one->forceFill(['password' => $was])->save();
}
