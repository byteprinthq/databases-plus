<?php

// The desk on Redis: keys, values by their type, commands, files. bench.php runs it.
declare(strict_types=1);

use Databases\Engines\Redis as Engine;

require __DIR__.'/desk.php';
[$own, $two, $theirs] = $open('redis') ?? exit("no host\n");
$base = "x-$own->id";
$inside = Engine::as($own);
$n = $own->name;
$id = fn (string $name): string => rtrim(strtr(base64_encode($name), '+/', '-_'), '=');
$inside->run('SET', "$n:word", 'مرحبا');
$inside->run('SET', "$n:soon", 'x', 'EX', '500');
$inside->run('SET', "$n:raw", "\x00\xff\x01");
$inside->run('HSET', "$n:hash", 'a', '1', 'b', '2');
$inside->run('RPUSH', "$n:list", 'one', 'two', 'three');
$inside->run('SADD', "$n:set", 'x', 'y');
$inside->run('ZADD', "$n:zset", '1.5', 'x', '2', 'y');
$inside->run('XADD', "$n:stream", '*', 'a', '1');
$inside->run('SET', "$n:glob*[x]?", 'odd');
for ($at = 0; $at < 3000; $at += 500) {
    $inside->many(array_map(fn (int $k): array => ['SET', "$n:many:$k", (string) $k], range($at, $at + 499)));
}
$outside = Engine::as($theirs);
$outside->run('SET', "$theirs->name:secret", 'nobody sees this');

$walls([
    ['GET', '/keys', [], []], ['GET', '/key?id='.$id('word'), [], []], ['POST', '/key', ['key' => $id('word'), 'do' => 'time', 'seconds' => null], ['looker', 'asker']], ['DELETE', '/keys', ['keys' => [$id('word')]], ['looker', 'asker']], ['POST', '/command', ['text' => 'GET x'], ['looker']],
]);
$all = [];
$at = '0';
$asked = 0;
do {
    $is('keys', 200, $ask($looker, 'GET', "/keys?at=$at"));
    array_push($all, ...array_column($json('keys'), 'name'));
    $at = $json('at');
} while ($at !== null && ++$asked < 200);
$is('every key once found', 3009, count(array_unique($all)));
$is('none of others', [], array_values(array_filter($all, fn (string $name): bool => str_contains($name, 'secret'))));
$search = function (string $find) use ($ask, $json, $looker): array {
    [$got, $at] = [[], '0'];
    do {
        $ask($looker, 'GET', "/keys?at=$at&find=".rawurlencode($find));
        array_push($got, ...array_column($json('keys'), 'name'));
        $at = $json('at');
    } while ($at !== null);

    return array_values(array_unique($got));
};
$is('a part of a name', ['glob*[x]?'], $search('lob'));
$is('a pattern', 10, count($search('many:299?')));
$is('a pattern for those of others', [], $search('*secret*'));
foreach (['word' => 'string', 'hash' => 'hash', 'list' => 'list', 'set' => 'set', 'zset' => 'zset', 'stream' => 'stream'] as $name => $type) {
    $is("read $name", [200, $type], [$ask($looker, 'GET', '/key?id='.$id($name)), $json('type')]);
}
$ask($looker, 'GET', '/key?id='.$id('raw'));
$is('bytes as hex', [true, '00ff01'], [$json('whole.hex'), str_replace(' ', '', $json('whole.text'))]);

// Changes.
$ask($looker, 'GET', '/key?id='.$id('soon'));
$mark = $json('whole.mark');
$is('set', 204, $ask($full, 'POST', '/key', ['key' => $id('soon'), 'do' => 'set', 'value' => 'new', 'hex' => false, 'mark' => $mark]));
$is('keeps its time', ['new', true], [$inside->run('GET', "$n:soon"), $inside->run('TTL', "$n:soon") > 400]);
$is('by an old page', 409, $ask($full, 'POST', '/key', ['key' => $id('soon'), 'do' => 'set', 'value' => 'again', 'hex' => false, 'mark' => $mark]));
$ask($looker, 'GET', '/key?id='.$id('list'));
$item = $json('items.1');
$is('one of a list', 204, $ask($full, 'POST', '/key', ['key' => $id('list'), 'do' => 'put', 'type' => 'list', 'value' => 'TWO', 'place' => $item['place'], 'mark' => $item['mark']]));
$is('in its place', ['one', 'TWO', 'three'], $inside->run('LRANGE', "$n:list", '0', '-1'));
$is('new field', 204, $ask($full, 'POST', '/key', ['key' => $id('hash'), 'do' => 'put', 'type' => 'hash', 'name' => 'c', 'value' => '3']));
$is('a field twice', 409, $ask($full, 'POST', '/key', ['key' => $id('hash'), 'do' => 'put', 'type' => 'hash', 'name' => 'c', 'value' => '4']));
$ask($looker, 'GET', '/key?id='.$id('zset'));
$item = $json('items.0');
$is('take', 204, $ask($full, 'POST', '/key', ['key' => $id('zset'), 'do' => 'take', 'type' => 'zset', 'id' => $item['id'], 'mark' => $item['mark']]));
$is('taken', 1, $inside->run('ZCARD', "$n:zset"));
$is('no number', 422, $ask($full, 'POST', '/key', ['key' => $id('zset'), 'do' => 'put', 'type' => 'zset', 'name' => 'q', 'value' => 'many']));
foreach (['string', 'hash', 'list', 'set', 'zset', 'stream'] as $type) {
    $is("new $type", 204, $ask($full, 'POST', '/key', ['key' => $id("new $type"), 'do' => 'new', 'type' => $type, 'name' => 'f', 'value' => '1']));
}
$is('there already', 409, $ask($full, 'POST', '/key', ['key' => $id('new list'), 'do' => 'new', 'type' => 'list', 'name' => '', 'value' => '1']));
$is('time', 204, $ask($full, 'POST', '/key', ['key' => $id('word'), 'do' => 'time', 'seconds' => 100]));
$is('for good', 204, $ask($full, 'POST', '/key', ['key' => $id('word'), 'do' => 'time', 'seconds' => null]));
$is('stays', -1, $inside->run('TTL', "$n:word"));
$is('rename onto another', 409, $ask($full, 'POST', '/key', ['key' => $id('word'), 'do' => 'rename', 'to' => 'soon']));
$is('rename', 204, $ask($full, 'POST', '/key', ['key' => $id('word'), 'do' => 'rename', 'to' => 'words']));
$is('delete', 200, $ask($full, 'DELETE', '/keys', ['keys' => [$id('words'), $id('nothing')]]));
$is('one was there', 1, $json('gone'));

// Commands.
$is('command', 200, $ask($asker, 'POST', '/command', ['text' => "HGETALL $n:hash"]));
$is('its answer', 6, count($json('answer.list')));
$is('writes are asked for', 200, $ask($full, 'POST', '/command', ['text' => "SET $n:c \"a b\""]));
$is('so', 'SET', $json('ask.verb'));
$is('one who only asks does not write', 403, $ask($asker, 'POST', '/command', ['text' => "SET $n:c 1", 'sure' => true]));
$is('sure', 200, $ask($full, 'POST', '/command', ['text' => "SET $n:c \"a b\"", 'sure' => true]));
$is('written', 'a b', $inside->run('GET', "$n:c"));
foreach (['FLUSHALL', 'CONFIG GET *', 'KEYS *', 'ACL LIST', 'SHUTDOWN', 'DEBUG SLEEP 5', "EVAL 'return 1' 0", 'SUBSCRIBE x', 'MONITOR', "BLPOP $n:none 0", 'SELECT 1', 'CLIENT KILL ID 1', 'AUTH a b', 'HELLO 3', 'RESET', 'QUIT', "SET \"$n:x", "GET $n:a\r\nFLUSHALL"] as $bad) {
    $began = microtime(true);
    $code = $ask($full, 'POST', '/command', ['text' => $bad, 'sure' => true]);
    $is('refused: '.json_encode($bad), true, $code >= 400 || isset($json('answer')['wrong']));
    $is('quickly', true, microtime(true) - $began < 6);
}
$ask($full, 'POST', '/command', ['text' => "GET $theirs->name:secret"]);
$is('a key of others is only looked for among ours', null, $json('answer'));
$is('the other one is untouched', 'nobody sees this', $outside->run('GET', "$theirs->name:secret"));

// Who is connected.
$held = Engine::as($own);
$held->run('GET', "$n:c");
$ask($looker, 'GET', '/people');
$is('connected', true, count($json()) >= 1);
$is('ended', 204, $ask($admin, 'DELETE', '/people', ['id' => $json('0.id')]));
$is('not one of others', true, $ask($admin, 'DELETE', '/people', ['id' => '1']) >= 400);

// Files.
$inside = Engine::as($own);
$file = $take($full, ['form' => 'sql']);
file_put_contents('/tmp/dbplus-redis.txt', $file);
$is('a file', true, str_contains($file, "$n:hash"));
$base = "x-$two->id";
$there = Engine::as($two);
$is('and it says whose it is', true, str_contains($file, 'zrzur-bloxent 1 '));
$done = $bring($full, 'a.redis', $file);
$is('import', ['done', null], [$done['status'], $done['trouble'] ?? null]);
// As files began until 2.0.2.
$done = $bring($full, 'b.redis', preg_replace_callback('/\$(\d+)\r\nzrzur-bloxent 1 /', fn (array $one): string => '$'.($one[1] + 2)."\r\nzrzur-byteprint 1 ", $file, 1));
$is('import of a file from before', ['done', null], [$done['status'], $done['trouble'] ?? null]);
// The user of a database may not SCAN: it would see the names of all the others.
$root = new Databases\Wire\Redis(new Databases\Wire\Address($hosts['redis']['host'], $hosts['redis']['port']), null, $hosts['redis']['password']);
$sum = function (string $name) use ($root): array {
    [$at, $all] = ['0', []];
    do {
        [$at, $some] = $root->run('SCAN', $at, 'MATCH', "$name:*", 'COUNT', '1000');
        foreach ($some as $word) {
            $all[substr($word, strlen($name))] = md5((string) $root->run('DUMP', $word));
        }
    } while ($at !== '0');
    ksort($all);

    return $all;
};
$is('the same keys', [], array_diff_assoc($sum($n), $sum($two->name)));
foreach (["*1\r\n\$8\r\nFLUSHALL\r\n", "*3\r\n\$3\r\nSET\r\n\$1\r\na\r\n\$99999999999\r\nx", 'SET a b', "*2\r\n\$6\r\nCONFIG\r\n\$3\r\nGET\r\n"] as $bad) {
    $is('a bad file '.json_encode($bad), 'failed', $bring($full, 'b.redis', $bad)['status']);
}
