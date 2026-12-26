<?php

// Hosts of the administrator, and databases of every kind made on them. bench.php runs it.
declare(strict_types=1);

use Databases\Base;
use Databases\Host;
use Databases\Making;
use Databases\Own;
use Databases\Wire\Address;
use Databases\Wire\Fault;
use Databases\Wire\Mongo;
use Databases\Wire\Postgres;
use Databases\Wire\Redis;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Models\Server;

require __DIR__.'/hosts.php';
$no = function (callable $do): string {
    try {
        $do();

        return 'nothing';
    } catch (Fault $fault) {
        return trim("$fault->kind $fault->sign");
    }
};
$server->update(['database_limit' => 50]);

// Only administrators.
foreach ([['GET', '/hosts'], ['POST', '/hosts']] as [$method, $path]) {
    $is("hosts for nobody $method $path", 401, $ask(null, $method, "$area$path"));
    $is("hosts for people $method $path", 403, $ask($full, $method, "$area$path"));
}
$ids = [];
$real = $add(['kind' => 'postgres', 'name' => "$mark dead", 'host' => '127.0.0.1', 'port' => 1, 'username' => 'x', 'password' => 'x', 'tls' => 'off', 'connections' => 1, 'enabled' => false]);
foreach ([['PATCH', "/hosts/$real"], ['POST', "/hosts/$real/check"], ['DELETE', "/hosts/$real"], ['GET', "/hosts/$real/bases"]] as [$method, $path]) {
    $is("hosts for nobody $method $path", 401, $ask(null, $method, "$area$path"));
    $is("hosts for people $method $path", 403, $ask($full, $method, "$area$path"));
}
$is('an unused host goes', 204, $ask($admin, 'DELETE', "$area/hosts/$real"));
foreach ($hosts as $kind => $data) {
    $is("$kind without a password", 422, $ask($admin, 'POST', "$area/hosts", ['password' => ''] + $data));
    $is("$kind with a bad name", 422, $ask($admin, 'POST', "$area/hosts", ['host' => 'a b;c'] + $data));
    $is("$kind with a wrong password is kept", 200, $ask($admin, 'POST', "$area/hosts", ['password' => 'wrong'] + $data));
    $is("$kind says what is wrong", [false, 'reach', false], [$json('checked.good'), $json('checked.steps.0.step'), $json('checked.steps.0.good')]);
    $is("$kind in words", true, is_string($json('checked.steps.0.why')) && ! str_contains($json('checked.steps.0.why'), '::'));
    $is('no password in the answer', false, str_contains($content, 'wrong"') || str_contains($content, 'eyJ'));
    $id = $ids[$kind] = $json('id');
    $is("$kind elsewhere without its password", 422, $ask($admin, 'PATCH', "$area/hosts/$id", ['host' => 'elsewhere.example', 'password' => ''] + array_diff_key($data, ['kind' => 1])));
    $is("$kind repaired", 200, $ask($admin, 'PATCH', "$area/hosts/$id", array_diff_key($data, ['kind' => 1])));
    $is("$kind works", true, $json('checked.good'));
    if (! $json('checked.good')) {
        echo json_encode($json('checked'), JSON_PRETTY_PRINT), "\n";
    }
    echo $json('checked.version'), ' ', json_encode($json('checked.notes')), "\n";
}
$ask($full, 'GET', '/');
$is('nobody without the right to make', [], $json('kinds'));
$ask($plain, 'GET', '/');
$is('kinds to make', array_keys($hosts), $json('kinds'));
$is('and one of the panel behind the same button', true, $json('panel'));

$there = [];
foreach (array_keys($hosts) as $kind) {
    $base = '';
    $is("$kind: make without the right", 403, $ask($full, 'POST', '//api/client/servers/'.$server->uuid.'/extensions/databases-plus/make', ['kind' => $kind, 'name' => 'game']));
    $is("$kind: stranger", 404, $ask($stranger, 'POST', '//api/client/servers/'.$server->uuid.'/extensions/databases-plus/make', ['kind' => $kind, 'name' => 'game']));
    foreach (['a', 'x y z', "a'b\"c", '../../x', 'a:b*c', ''] as $bad) {
        $is("$kind: bad name $bad", 422, $ask($plain, 'POST', '//api/client/servers/'.$server->uuid.'/extensions/databases-plus/make', ['kind' => $kind, 'name' => $bad]));
    }
    $is("$kind: make", 200, $ask($plain, 'POST', '//api/client/servers/'.$server->uuid.'/extensions/databases-plus/make', ['kind' => $kind, 'name' => 'Game']));
    $base = $json('id');
    $is("$kind: twice", 422, $ask($plain, 'POST', '//api/client/servers/'.$server->uuid.'/extensions/databases-plus/make', ['kind' => $kind, 'name' => 'game']));
    $is("$kind: access without the password", 200, $ask($looker, 'GET', '/access'));
    $is("$kind: hidden", [null, []], [$json('password'), $json('texts')]);
    $is("$kind: access of a stranger", 404, $ask($stranger, 'GET', '/access'));
    $is("$kind: access", 200, $ask($full, 'GET', '/access'));
    $is("$kind: name", "s{$server->id}_game", $json('name'));
    $is("$kind: texts", false, in_array(false, array_map(fn (array $one): bool => str_contains($one['text'], $json('password')) && ! str_contains($one['hidden'], $json('password')), $json('texts')), true));
    $there[$kind] = [$base, $json()];

    // Another server's, by its real id.
    $mine = $server;
    $server = $other;
    $is("$kind: from another server", 404, $ask($admin, 'GET', '/access'));
    $server = $mine;

    // It works, and only where it should.
    $own = Own::query()->find(substr($base, 2));
    $beside = Making::make($other, $kind, 'beside');
    [$to, $user, $password] = [new Address($hosts[$kind]['host'], $hosts[$kind]['port']), $there[$kind][1]['user'], $there[$kind][1]['password']];
    [$name, $besideName] = [$own->name, $beside->name];
    if ($kind === 'postgres') {
        $wire = new Postgres($to, $user, $password, $name);
        $wire->run('CREATE TABLE t (a int)');
        $is('postgres: into the one beside', 'said 42501', $no(fn () => new Postgres($to, $user, $password, $besideName)));
        $is('postgres: no new databases', 'said 42501', $no(fn () => $wire->run('CREATE DATABASE more')));
        $is('postgres: no users', 'said 42501', $no(fn () => $wire->run('CREATE ROLE more')));
        $is('postgres: no files', 'said 42501', $no(fn () => $wire->run("SELECT pg_read_file('/etc/passwd')")));
        $is('postgres: no programs', 'said 42501', $no(fn () => $wire->run("COPY t FROM PROGRAM 'id'")));
        $is('postgres: no signs of others', '0', $wire->value('SELECT count(*) FROM pg_stat_activity WHERE datname = $1 AND query <> $2', [$besideName, '']));
        $log = (new Postgres($to, $hosts[$kind]['username'], $hosts[$kind]['password'], 'postgres'))->value('SELECT rolpassword FROM pg_authid WHERE rolname = $1', [$user]);
        $is('postgres: stored as SCRAM', true, str_starts_with((string) $log, 'SCRAM-SHA-256$'));
    } elseif ($kind === 'mongo') {
        $wire = new Mongo($to, $user, $password, $name, $name);
        $wire->run(['insert' => 't', 'documents' => [['a' => 1]]]);
        $is('mongo: read beside', 'said 13', $no(fn () => $wire->run(['find' => 't', '$db' => $besideName])));
        $is('mongo: write beside', 'said 13', $no(fn () => $wire->run(['insert' => 't', 'documents' => [['a' => 1]], '$db' => $besideName])));
        $is('mongo: users', 'said 13', $no(fn () => $wire->run(['usersInfo' => 1, '$db' => 'admin'])));
        $is('mongo: more rights', 'said 13', $no(fn () => $wire->run(['grantRolesToUser' => $user, 'roles' => ['root']])));
        $is('mongo: aggregate across', 'said 13', $no(fn () => $wire->run(['aggregate' => 't', 'pipeline' => [['$out' => ['db' => $besideName, 'coll' => 'x']]], 'cursor' => new stdClass])));
        $is('mongo: list all', [$name], array_map(fn (stdClass $one): string => $one->name, $wire->run(['listDatabases' => 1, '$db' => 'admin'])->databases));
    } else {
        $wire = new Redis($to, $user, $password);
        $wire->run('SET', "$name:a", '1');
        $wire->run('SELECT', 0);
        $root = new Redis($to, $hosts[$kind]['username'] ?: null, $hosts[$kind]['password']);
        $root->run('SET', "$besideName:a", 'secret');
        foreach ([['GET', "$besideName:a"], ['SET', "$besideName:a", 1], ['GET', $name], ['RENAME', "$name:a", 'x'], ['SCAN', 0], ['KEYS', '*'], ['RANDOMKEY'], ['DBSIZE'], ['FLUSHALL'], ['FLUSHDB'], ['CONFIG', 'GET', '*'], ['ACL', 'LIST'], ['ACL', 'SETUSER', $user, '+@all'], ['CLIENT', 'LIST'], ['CLIENT', 'KILL', 'TYPE', 'normal'],
            ['INFO'], ['MONITOR'], ['SHUTDOWN'], ['DEBUG', 'SLEEP', 0], ['SAVE'], ['EVAL', 'return 1', 0], ['SCRIPT', 'FLUSH'], ['FUNCTION', 'LIST'], ['PUBLISH', "$besideName:c", 'x'], ['SUBSCRIBE', "$besideName:c"], ['PSUBSCRIBE', '*'], ['PUBSUB', 'CHANNELS'], ['SELECT', 1], ['SWAPDB', 0, 1], ['MOVE', "$name:a", 1], ['REPLICAOF', 'x', 1], ['MODULE', 'LIST'], ['SORT', "$name:a", 'BY', '*'], ['COPY', "$besideName:a", "$name:b"], ['BITOP', 'OR', "$name:b", "$besideName:a"], ['SLOWLOG', 'GET'], ['LATENCY', 'LATEST'], ['MEMORY', 'STATS'], ['CLUSTER', 'INFO'], ['MIGRATE', 'x', 1, "$name:a", 0, 10], ['RESTORE', "$name:q", 0, 'x']] as $not) {
            // A pub/sub command that works would leave the connection in another state, so each gets its own.
            $answer = $no(fn () => (new Redis($to, $user, $password))->run(...$not));
            $is('redis: '.implode(' ', $not), true, in_array($answer, ['said NOPERM', 'said ERR'], true) && $answer !== 'nothing');
        }
        $is('redis: still the same beside', 'secret', $root->run('GET', "$besideName:a"));
        $is('redis: many commands of games work', ['OK', 1, 1, 1, 1, 'OK'], array_map(fn (mixed $one): mixed => $one instanceof Fault ? "$one->sign $one->theirs" : $one, $wire->many([['SET', "$name:s", 'x', 'EX', 100], ['HSET', "$name:h", 'f', 1], ['LPUSH', "$name:l", 1], ['ZADD', "$name:z", 1, 'm'], ['SADD', "$name:m", 1], ['MSET', "$name:x", 1, "$name:y", 2]])));
        $is('redis: publish', 0, $wire->run('PUBLISH', "$name:c", 'x'));
        $is('redis: many keys in one', 'QUEUED', $wire->many([['MULTI'], ['GET', "$name:x"], ['EXEC']])[1]);
    }

    $is("$kind: new password without the right", 403, $ask($full, 'POST', '/password'));
    $is("$kind: new password", 204, $ask($plain, 'POST', '/password'));
    $ask($full, 'GET', '/access');
    $is("$kind: it is another one", false, $json('password') === $password);
    $sign = fn (string $word): string => $no(fn () => match ($kind) {
        'postgres' => new Postgres($to, $user, $word, $name), 'mongo' => new Mongo($to, $user, $word, $name, $name), 'redis' => new Redis($to, $user, $word)
    });
    $is("$kind: the old one is closed", true, str_starts_with($sign($password), 'signin'));
    $is("$kind: the new one opens", 'nothing', $sign($json('password')));

    // A user who only reads.
    $own = $own->fresh();
    $engine = $own->host->engine();
    $engine->reader($own, $watcher = 'r'.$server->id.'_'.$mark, 'ReadOnly12345');
    if ($kind === 'postgres') {
        (new Postgres($to, $user, $json('password'), $name))->run('CREATE TABLE later (a int)');
        (new Postgres($to, $user, $json('password'), $name))->run('CREATE SCHEMA extra');
        (new Postgres($to, $user, $json('password'), $name))->run('CREATE TABLE extra.t (a int)');
        $eye = new Postgres($to, $watcher, 'ReadOnly12345', $name);
        $eye->run('SET default_transaction_read_only = off');
        $is('reader sees', ['0', '0', '0'], [$eye->value('SELECT count(*) FROM t'), $eye->value('SELECT count(*) FROM later'), $eye->value('SELECT count(*) FROM extra.t')]);
        foreach (['INSERT INTO t VALUES (1)', 'DROP TABLE t', 'CREATE TABLE mine (a int)', 'CREATE TEMP TABLE mine (a int)', 'TRUNCATE t', 'CREATE SCHEMA mine'] as $not) {
            $is("reader: $not", 'said 42501', $no(fn () => $eye->run($not)));
        }
    } elseif ($kind === 'mongo') {
        $eye = new Mongo($to, $watcher, 'ReadOnly12345', $name, $name);
        $is('reader sees', 1, count($eye->all(['find' => 't'])));
        foreach ([['insert' => 't', 'documents' => [['a' => 1]]], ['drop' => 't'], ['create' => 'x'], ['delete' => 't', 'deletes' => [['q' => new stdClass, 'limit' => 0]]]] as $not) {
            $is('reader: '.array_key_first($not), 'said 13', $no(fn () => $eye->run($not)));
        }
    } else {
        $eye = new Redis($to, $watcher, 'ReadOnly12345');
        $is('reader sees', '1', $eye->run('GET', "$name:a"));
        foreach ([['SET', "$name:a", 2], ['DEL', "$name:a"], ['GET', "$besideName:a"], ['SCAN', 0], ['EXPIRE', "$name:a", 1], ['GETDEL', "$name:a"], ['PUBLISH', "$name:c", 1], ['EVAL', 'return 1', 0], ['FLUSHALL']] as $not) {
            $is('reader: '.implode(' ', $not), 'said NOPERM', $no(fn () => $eye->run(...$not)));
        }
    }
    // MongoDB does not tell whose waiting connections are, and Redis is asked for the users the panel keeps: people.php looks at those.
    $kind === 'postgres' && $is("$kind: who is connected", true, count(array_filter($engine->people($own), fn (array $one): bool => $one['reads'])) >= 1);
    $measured = $engine->measure([$own, $beside]);
    $is("$kind: measured", [true, true, true], [$measured[$own->id]['size'] > 0, $measured[$own->id]['things'] !== null, $measured[$own->id]['connections'] >= ($kind === 'mongo' ? 0 : 1)]);
    $engine->unread($own, $watcher);
    $is("$kind: reader gone", true, str_starts_with($no(fn () => match ($kind) {
        'postgres' => new Postgres($to, $watcher, 'ReadOnly12345', $name), 'mongo' => new Mongo($to, $watcher, 'ReadOnly12345', $name, $name), 'redis' => new Redis($to, $watcher, 'ReadOnly12345')
    }), 'signin'));

    $is("$kind: host in use", 422, $ask($admin, 'DELETE', "$area/hosts/{$ids[$kind]}"));
    $is("$kind: what is on it", 200, $ask($admin, 'GET', "$area/hosts/{$ids[$kind]}/bases"));
    $is("$kind: two", 2, $json('total'));
    $is("$kind: remove without the right", 403, $ask($looker, 'DELETE', '//api/client/servers/'.$server->uuid."/extensions/databases-plus/$base", ['name' => $name]));
    $is("$kind: remove by a wrong name", 422, $ask($plain, 'DELETE', '//api/client/servers/'.$server->uuid."/extensions/databases-plus/$base", ['name' => 'x']));
    $is("$kind: remove", 204, $ask($plain, 'DELETE', '//api/client/servers/'.$server->uuid."/extensions/databases-plus/$base", ['name' => $name]));
    $is("$kind: gone", 404, $ask($full, 'GET', '/access'));
    $is("$kind: nobody signs in any more", true, str_starts_with($sign($json('password') ?? 'x'), 'signin'));
    if ($kind === 'redis') {
        $is('redis: no keys left', [], $root->run('KEYS', "$name:*"));
        $is('redis: those beside are there', 1, count($root->run('KEYS', "$besideName:*")));
        // As after a restart of a host that has nowhere to write its users down.
        $root->run('ACL', 'DELUSER', $beside->username);
        $engine->heal([$beside]);
        $is('redis: users come back', 'nothing', $no(fn () => new Redis($to, $beside->username, $beside->secret())));
    }
}

// A name another panel took on the same host: nobody gets into what is there.
foreach (array_keys($hosts) as $kind) {
    $strange = Making::make($server, $kind, "strange_$kind");
    match ($kind) {
        'mongo' => Databases\Engines\Mongo::as($strange)->run(['insert' => 'secret', 'documents' => [['a' => 1]]]),
        'redis' => Databases\Engines\Redis::as($strange)->run('SET', "$strange->name:secret", '1'),
        default => null,
    };
    Own::query()->whereKey($strange->id)->delete();
    $is("$kind: a name that is taken on the host", 422, $ask($plain, 'POST', '//api/client/servers/'.$server->uuid.'/extensions/databases-plus/make', ['kind' => $kind, 'name' => "strange_$kind"]));
    $is("$kind: in words", Databases\Rules::say('name_there'), $json('message'));
    $is("$kind: nothing of ours stays", false, Own::query()->where('name', $strange->name)->exists());
    if ($kind === 'redis') {
        $strange->host->engine()->admin()->run('ACL', 'DELUSER', $strange->username);
        $is('redis: keys alone count as well', true, $strange->host->engine()->taken($strange));
    }
    rescue(fn () => $strange->host->engine()->drop($strange, microtime(true) + 10));
    $is("$kind: free again", false, $strange->host->engine()->taken($strange));
}

// The limit counts all kinds together, in both directions.
if ($hosts !== []) {
    $kind = array_key_first($hosts);
    $count = Making::count($server);
    $server->update(['database_limit' => $count + 1]);
    $make = '//api/client/servers/'.$server->uuid.'/extensions/databases-plus/make';
    $is('one more', 200, $ask($plain, 'POST', $make, ['kind' => $kind, 'name' => 'last']));
    $is('and no more', 422, $ask($plain, 'POST', $make, ['kind' => $kind, 'name' => 'over']));
    $is('nor of the panel', 400, $ask($plain, 'POST', "//api/client/servers/$server->uuid/databases", ['database' => 'over', 'remote' => '%']));
    $server->update(['database_limit' => $count + 2]);
    $is('of the panel again', 200, $ask($plain, 'POST', "//api/client/servers/$server->uuid/databases", ['database' => 'fits', 'remote' => '%']));
    $server->update(['database_limit' => 50]);

    // Switched off, full, and of another node.
    $settings->set("{$kind}_on", false);
    $is('kind switched off', 403, $ask($plain, 'POST', $make, ['kind' => $kind, 'name' => 'off']));
    $settings->set("{$kind}_on", true);
    // Hosts of others in this panel would take the new one.
    $others = Host::query()->where(['kind' => $kind, 'enabled' => true])->whereKeyNot($ids[$kind])->pluck('id');
    Host::query()->whereKey($others)->update(['enabled' => false]);
    $one = Host::query()->find($ids[$kind]);
    foreach ([['enabled' => false], ['most' => $one->bases()->count()], ['node_id' => 999999]] as $not) {
        $one->forceFill($not)->save();
        $is('no host: '.key($not), 422, $ask($plain, 'POST', $make, ['kind' => $kind, 'name' => 'none']));
        $one->forceFill(['enabled' => true, 'most' => null, 'node_id' => null])->save();
    }

    // A host that is dead: nothing half made, and removing says so and keeps the entry.
    $last = Own::query()->where(['server_id' => $server->id, 'name' => "s{$server->id}_last"])->first();
    $one->forceFill(['port' => 1])->save();
    $early = Own::query()->count();
    $is('dead host', 422, $ask($plain, 'POST', $make, ['kind' => $kind, 'name' => 'dead']));
    $is('nothing is left', $early, Own::query()->count());
    $is('dead host: remove', 422, $ask($plain, 'DELETE', '//api/client/servers/'.$server->uuid.'/extensions/databases-plus/x-'.$last->id, ['name' => $last->name]));
    $is('it stays', null, $last->fresh()->leaving_at);

    // The server goes while the host is dead: what it leaves is shown to the administrator and cleared away later.
    $gone = Making::class;
    $one->forceFill(['port' => $hosts[$kind]['port']])->save();
    $orphan = Making::make($other, $kind, 'orphan');
    $one->forceFill(['port' => 1])->save();
    app(DeletesServers::class)->withForce()->delete($other->fresh());
    $is('left behind', [true, null], [$orphan->fresh()?->leaving_at !== null, $orphan->fresh()?->server_id]);
    $ask($admin, 'GET', "$area/hosts/{$ids[$kind]}/bases");
    $is('shown first', [true, null], [$json('bases.0.leaving'), $json('bases.0.server')]);
    $one->forceFill(['port' => $hosts[$kind]['port']])->save();
    Illuminate\Support\Facades\Artisan::call('databases-plus:clean');
    $is('cleared away later', null, $orphan->fresh());
    Host::query()->whereKey($others)->update(['enabled' => true]);
}
