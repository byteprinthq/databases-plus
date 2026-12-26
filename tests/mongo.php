<?php

// The desk on MongoDB: collections, documents, pipelines, files. bench.php runs it.
declare(strict_types=1);

use Databases\Engines\Mongo as Engine;

require __DIR__.'/desk.php';
[$own, $two, $theirs] = $open('mongo') ?? exit("no host\n");
$base = "x-$own->id";
$inside = Engine::as($own);
$inside->run(['insert' => 'players', 'documents' => array_map(fn (int $n): array => ['name' => "player $n", 'level' => $n, 'clan' => $n % 3 ? 'red' : 'blue', 'bag' => ['wood' => $n, 'list' => [1, 2]], 'on' => $n % 2 === 0], range(1, 120))]);
$inside->run(['createIndexes' => 'players', 'indexes' => [['key' => ['name' => 1], 'name' => 'by_name', 'unique' => true]]]);
$count = fn (string $of = 'players'): int => (int) Databases\Wire\Mongo::number($inside->run(['count' => $of])->n);

$walls([
    ['GET', '/collections', [], []], ['GET', '/documents?collection=players', [], []], ['POST', '/document', ['collection' => 'players', 'text' => '{}'], ['looker', 'asker']], ['POST', '/collections', ['collection' => 'x'], ['looker', 'asker']],
    ['DELETE', '/collections', ['collection' => 'players', 'name' => 'players'], ['looker', 'asker']], ['POST', '/pipeline', ['collection' => 'players', 'text' => '[]'], ['looker']],
]);
$is('collections', 200, $ask($looker, 'GET', '/collections'));
$is('named', ['players'], array_column($json('collections'), 'name'));
$is('indexes', 200, $ask($looker, 'GET', '/indexes?collection=players'));
$is('two of them', 2, count($json()));
$is('documents', 200, $ask($looker, 'GET', '/documents?collection=players&page=2&per=25&sort='.rawurlencode('{"level": 1}')));
$is('second page', ['player 26', 25, 120], [array_column($json('rows.0.fields'), 'value', 'name')['name'] ?? null, count($json('rows')), $json('total')]);
$is('filter', 200, $ask($looker, 'GET', '/documents?collection=players&filter='.rawurlencode('{"clan": "blue", "level": {"$gte": 60}}')));
$is('filtered', 21, count($json('rows')));
foreach (['{', '{"$where": "sleep(1000)"}', '{"$expr": {"$function": {"body": "function(){}", "args": [], "lang": "js"}}}', '[]', '{"level": {"$bad": 1}}', str_repeat('{"a":', 300).'1'.str_repeat('}', 300)] as $bad) {
    $is('filter '.mb_substr($bad, 0, 60), 422, $ask($looker, 'GET', '/documents?collection=players&filter='.rawurlencode($bad)));
}
foreach (['system.users', '$cmd', "a\0b", ''] as $bad) {
    $is('collection '.json_encode($bad), true, $ask($looker, 'GET', '/documents?collection='.rawurlencode($bad)) >= 400);
}

// Documents.
$is('add as a form', 200, $ask($full, 'POST', '/document', ['collection' => 'players', 'fields' => [['name' => 'name', 'kind' => 'text', 'value' => 'مرحبا'], ['name' => 'coins', 'kind' => 'long', 'value' => '9007199254740993'], ['name' => 'price', 'kind' => 'decimal', 'value' => '0.10'], ['name' => 'at', 'kind' => 'date', 'value' => '2026-12-25T18:30:00Z']]]));
$id = $json('id');
$is('read it', 200, $ask($looker, 'GET', '/document?collection=players&id='.rawurlencode($id)));
$fields = array_column($json('fields'), null, 'name');
$is('exactly kept', [['long', '9007199254740993'], ['decimal', '0.10'], ['date', '2026-12-25T18:30:00Z']], array_map(fn (string $name): array => [$fields[$name]['kind'], preg_replace('/\.000/', '', $fields[$name]['value'])], ['coins', 'price', 'at']));
$mark = $json('mark');
$is('changed by JSON', 204, $ask($full, 'PATCH', '/document', ['collection' => 'players', 'id' => $id, 'mark' => $mark, 'text' => str_replace('مرحبا', 'أهلا', $json('text'))]));
$is('changed by an old page', 409, $ask($full, 'PATCH', '/document', ['collection' => 'players', 'id' => $id, 'mark' => $mark, 'text' => '{}']));
$is('a double name', 422, $ask($full, 'POST', '/document', ['collection' => 'players', 'text' => '{"name": "player 1"}']));
$ask($full, 'GET', '/document?collection=players&id='.rawurlencode($id));
$mark = $json('mark');
$is('another id', 422, $ask($full, 'PATCH', '/document', ['collection' => 'players', 'id' => $id, 'mark' => $mark, 'text' => '{"_id": 5, "name": "z"}']));
$is('delete', 204, $ask($full, 'DELETE', '/document', ['collection' => 'players', 'id' => $id, 'mark' => $mark]));
$is('gone', 120, $count());

// Pipelines only read.
$is('group', 200, $ask($asker, 'POST', '/pipeline', ['collection' => 'players', 'text' => '[{"$group": {"_id": "$clan", "n": {"$sum": 1}}}, {"$sort": {"_id": 1}}]']));
$is('two clans', 2, count($json('rows')));
foreach (['[{"$out": "x"}]', '[{"$merge": {"into": "x"}}]', '[{"$facet": {"a": [{"$out": "x"}]}}]', '[{"$lookup": {"from": "players", "pipeline": [{"$merge": "x"}], "as": "b"}}]', '[{"$unionWith": {"coll": "players", "pipeline": [{"$out": "x"}]}}]', '[{"$addFields": {"a": {"$function": {"body": "function(){}", "args": [], "lang": "js"}}}}]', '[{"$currentOp": {}}]', '{}', '[1]'] as $bad) {
    $is("pipeline $bad", 422, $ask($full, 'POST', '/pipeline', ['collection' => 'players', 'text' => $bad]));
}
$is('nothing written', ['players'], array_values(array_filter(array_map(fn ($one) => $one->read()->name ?? '', $inside->all(['listCollections' => 1])), fn (string $name): bool => $name !== '')));
$is('many documents', 200, $ask($full, 'POST', '/pipeline', ['collection' => 'players', 'text' => '[{"$lookup": {"from": "players", "pipeline": [], "as": "a"}}, {"$unwind": "$a"}]']));
$is('are cut', [500, true], [count($json('rows')), $json('more')]);

// Who is at work, and stopping it.
$slow = proc_open([PHP_BINARY, '-r', 'require "/app/vendor/autoload.php"; $app = require "/app/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); try { Databases\Engines\Mongo::as(Databases\Own::query()->findOrFail($argv[1]))->run(["find" => "players", "filter" => [chr(36)."where" => "sleep(200) || true"]]); echo "ran"; } catch (Throwable $e) { echo $e->getMessage(); }', $own->id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
for ($wait = 0; $wait < 40; $wait++) {
    $ask($looker, 'GET', '/people');
    if ($json('0.state') === 'busy') {
        break;
    }
    usleep(200_000);
}
$is('at work', ['busy', true], [$json('0.state'), $json('0.ends')]);
$who = $json('0.id');
$is('a looker does not stop it', 403, $ask($looker, 'DELETE', '/people', ['id' => $who]));
$is('stopped', 204, $ask($admin, 'DELETE', '/people', ['id' => $who]));
$is('really', true, str_contains(stream_get_contents($pipes[1]), 'interrupted') || ! proc_get_status($slow)['running']);

// Files.
$archive = $take($full, ['form' => 'sql']);
file_put_contents('/tmp/dbplus-mongo.archive', $archive);
$is('an archive', true, strlen($archive) > 5000 && str_starts_with($archive, "\x6d\xe2\x99\x81"));
$lines = $take($full, ['form' => 'json', 'tables' => ['players']]);
$is('lines', 120, count(explode("\n", trim($lines))));
$first = $base;
$base = "x-$two->id";
$there = Engine::as($two);
$done = $bring($full, 'a.archive', $archive);
$is('import', ['done', null], [$done['status'], $done['trouble'] ?? null]);
$hash = fn ($wire): string => (string) $wire->run(['dbHash' => 1])->md5;
$same = fn ($wire): string => md5(implode('', array_map(fn ($one): string => json_encode($one->read()), $wire->all(['find' => 'players', 'sort' => ['_id' => 1]]))));
$is('the same documents', $same($inside), $same($there));
$ask($looker, 'GET', '/indexes?collection=players');
$is('with its index', ['_id_', 'by_name'], array_column($json(), 'name'));
$is('half an archive', 'failed', $bring($full, 'b.archive', substr($archive, 0, 4000))['status']);
$is('leaves all as it was', $same($inside), $same($there));
$done = $bring($full, 'x.jsonl', $lines, 'again');
$is('lines back', 'done', $done['status']);
$is('nothing left behind', ['again', 'players'], (function () use ($there): array {
    $names = array_map(fn ($one): string => $one->read()->name, $there->all(['listCollections' => 1]));
    sort($names);

    return $names;
})());
$is('drop by a wrong name', 422, $ask($full, 'DELETE', '/collections', ['collection' => 'again', 'name' => 'x']));
$is('drop', 204, $ask($full, 'DELETE', '/collections', ['collection' => 'again', 'name' => 'again']));
