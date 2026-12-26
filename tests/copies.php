<?php

// Copies in the panel's storage: by hand and by plan, kept, locked, brought back, for every kind there is a host of. bench.php runs it.
declare(strict_types=1);

use Databases\Copies;
use Databases\Engines;
use Databases\Plan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Hashids;

require __DIR__.'/desk.php';
$settings->setMany(['copies_each' => 4]);
$first = Hashids::encode($main->id);
$root->exec("CREATE TABLE `$main->database`.t (id INT PRIMARY KEY, w TEXT)");
$root->exec("INSERT INTO `$main->database`.t VALUES (1, 'one'), (2, 'zwei')");
$kinds = ['mysql' => [$first, $main->database, fn () => (int) $root->query("SELECT COUNT(*) FROM `$main->database`.t")->fetchColumn(), fn () => $root->exec("DELETE FROM `$main->database`.t WHERE id = 1; CREATE TABLE `$main->database`.later (a INT)"), 2]];
foreach (array_keys($hosts) as $kind) {
    [$own] = $open($kind);
    $kinds[$kind] = ["x-$own->id", $own->name, ...match ($kind) {
        'postgres' => (function () use ($own): array {
            Engines\Postgres::as($own)->run('CREATE TABLE t AS SELECT generate_series(1, 5) AS id');

            return [fn () => (int) Engines\Postgres::as($own)->value('SELECT count(*) FROM t'), function () use ($own): void {
                Engines\Postgres::as($own)->run('DELETE FROM t WHERE id < 3');
                Engines\Postgres::as($own)->run('CREATE TABLE later (a int)');
            }, 5];
        })(),
        'mongo' => (function () use ($own): array {
            Engines\Mongo::as($own)->run(['insert' => 't', 'documents' => [['a' => 1], ['a' => 2]]]);

            return [fn () => count(Engines\Mongo::as($own)->all(['find' => 't'])), fn () => Engines\Mongo::as($own)->run(['delete' => 't', 'deletes' => [['q' => ['a' => 1], 'limit' => 0]]]), 2];
        })(),
        'redis' => (function () use ($own): array {
            Engines\Redis::as($own)->run('MSET', "$own->name:a", '1', "$own->name:b", '2');

            return [fn () => (int) Engines\Redis::as($own)->run('EXISTS', "$own->name:a", "$own->name:b"), fn () => Engines\Redis::as($own)->run('DEL', "$own->name:a"), 2];
        })(),
    }];
}
foreach ($kinds as $kind => [$base, $name, $has, $harm, $whole]) {
    $is("$kind: nobody without the right", [403, 403, 404], [$ask($looker, 'GET', '/copies'), $ask($looker, 'POST', '/copies'), $ask($stranger, 'GET', '/copies')]);
    $is("$kind: copy", 200, $ask($full, 'POST', '/copies'));
    $done = $over();
    $is("$kind: made", ['save', 'done'], [$done['kind'], $done['status']]) || print(json_encode($done)."\n");
    $ask($full, 'GET', '/copies');
    $copy = $json('copies.0');
    $is("$kind: it is there", [1, true, false, $full->username], [count($json('copies')), $copy['there'], $copy['locked'], $copy['by']]);
    $is("$kind: made a moment ago", true, abs(time() - strtotime($copy['at'])) < 90);
    $harm();
    $is("$kind: harm was done", true, $has() < $whole);
    $is("$kind: back by a wrong name", 422, $ask($full, 'POST', "/copies/{$copy['id']}/back", ['name' => 'x']));
    $is("$kind: back without the right to change", 403, $ask($looker, 'POST', "/copies/{$copy['id']}/back", ['name' => $name]));
    $is("$kind: back", 200, $ask($full, 'POST', "/copies/{$copy['id']}/back", ['name' => $name]));
    $done = $over();
    $is("$kind: is back", ['back', 'done', null], [$done['kind'], $done['status'], $done['trouble'] ?? null]);
    $is("$kind: all of it", $whole, $has());
    $kind === 'mysql' && $is('mysql: what came later is gone', 0, (int) $root->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$name' AND table_name = 'later'")->fetchColumn());
    $ask($full, 'GET', '/copies');
    $is("$kind: one from before", [2, 1], [count($json('copies')), count(array_filter($json('copies'), fn (array $one): bool => $one['before']))]);
    $is("$kind: lock", 204, $ask($full, 'PATCH', "/copies/{$copy['id']}", ['locked' => true]));
    $is("$kind: a locked one stays", 422, $ask($full, 'DELETE', "/copies/{$copy['id']}"));
    $is("$kind: download", 200, $ask($full, 'GET', "/copies/{$copy['id']}/file"));
    $is("$kind: download without the right", 403, $ask($looker, 'GET', "/copies/{$copy['id']}/file"));
    $here = $base;
    $base = $first === $here ? Hashids::encode($second->id) : $first;
    $is("$kind: a copy of another database", 404, $ask($full, 'POST', "/copies/{$copy['id']}/back", ['name' => $first === $here ? $second->database : $main->database]));
    $base = $here;

    // By plan, keeping two.
    $is("$kind: plan", 204, $ask($full, 'PUT', '/plan', ['on' => true, 'every' => 'day', 'hour' => 4, 'keep' => 2]));
    $is("$kind: too many", 422, $ask($full, 'PUT', '/plan', ['on' => true, 'every' => 'day', 'hour' => 4, 'keep' => 9]));
    for ($turn = 0; $turn < 3; $turn++) {
        DB::table('dbplus_plans')->latest('id')->limit(1)->update(['next_at' => now()->subMinute()->utc()]);
        $is("$kind: one waits", true, Plan::waits());
        Plan::run();
        $is("$kind: by plan", ['save', 'done'], [$over()['kind'], $json('0.status')]);
    }
    $is("$kind: nothing waits any more", false, Plan::waits());
    $ask($full, 'GET', '/copies');
    $is("$kind: the newest two of the plan, and those by hand", [2, 2], [count(array_filter($json('copies'), fn (array $one): bool => $one['planned'])), count(array_filter($json('copies'), fn (array $one): bool => ! $one['planned']))]);
    $is("$kind: next one", true, strtotime($json('plan.next')) > time());
    $is("$kind: full", 422, $ask($full, 'POST', '/copies'));
    $is("$kind: plan off", 204, $ask($full, 'PUT', '/plan', ['on' => false]));
    $files = array_map(fn (array $one): string => Copies::path($one['id']), $json('copies') ?? []);
}
// Version 1 breaks off at a kind of work it does not know, so it must find none of them with a database of the panel after "byp undo".
$is('nothing version 1 cannot read', [], Databases\Task::query()->whereNotNull('database_id')->whereNotIn('kind', ['import', 'export', 'copy', 'empty'])->pluck('kind')->all());
$is('and they are there', true, Databases\Task::query()->where('panel_id', $main->id)->exists());
// When the next one is, by day, week and month, also at the end of a month.
$from = fn (string $time) => CarbonImmutable::parse($time, config('app.timezone'));
foreach ([['day', 4, 1, '2026-12-25 05:00', '2026-12-26 04:00'], ['day', 6, 1, '2026-12-25 05:00', '2026-12-25 06:00'], ['week', 4, 1, '2026-12-25 05:00', '2026-12-28 04:00'], ['week', 4, 5, '2026-12-25 03:00', '2026-12-25 04:00'], ['month', 4, 31, '2027-01-31 05:00', '2027-02-28 04:00'], ['six', 4, 1, '2026-12-25 05:00', '2026-12-25 10:00'], ['twelve', 4, 1, '2026-12-25 17:00', '2026-12-26 04:00']] as [$every, $hour, $day, $now, $then]) {
    $is("next $every after $now", $then, Plan::next($every, $hour, $day, $from($now))->format('Y-m-d H:i'));
}
// A database that goes takes its copies along.
$ask($full, 'GET', '/copies');
$paths = array_map(fn (array $one): string => Copies::path($one['id']), $json('copies'));
$is('files are there', true, $paths !== [] && array_all($paths, fn (string $one): bool => is_file($one)));
if (str_starts_with($base, 'x-')) {
    Databases\Making::remove(Databases\Own::query()->findOrFail(substr($base, 2)));
    $is('and go', false, array_any($paths, fn (string $one): bool => is_file($one)));
}
