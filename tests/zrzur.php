<?php

// What Zrzur Bot hears about long imports and exports. See tests/zstand.php for how to run it.
declare(strict_types=1);

use Databases\Task;
use Databases\Work;
use Pterodactyl\Models\Database;

require __DIR__.'/zstand.php';

$base = (new Database)->forceFill(['id' => 999999, 'server_id' => $server->id, 'database' => 's1_world', 'username' => 'u1_world']);
$owner->language = 'ar';
$finish = function (string $kind, string $how, int $seconds) use ($server, $owner, $base): void {
    $task = (new Task)->forceFill(['id' => (string) Illuminate\Support\Str::uuid(), 'server_id' => $server->id, 'database_id' => 999999, 'user_id' => $owner->id, 'kind' => $kind,
        'status' => 'running', 'name' => 'dump.sql', 'done' => 0, 'total' => 1, 'about' => [], 'created_at' => now()->subSeconds($seconds)]);
    $task->exists = true;
    $task->setRelation('server', $server)->setRelation('user', $owner)->setRelation('base', $base);
    Databases\Language::of($owner, fn () => (new ReflectionMethod(Work::class, 'end'))->invoke(new Work($task->id), $task, $how));
};
$connect($owner);
$heard();
$finish('import', 'done', 300);
$got = $heard('ar');
$is('a long import: once, to who started it', [['databases-plus.task_done', $owner->id]], array_map(fn ($one) => array_slice($one, 0, 2), $got));
$is('in their words', true, isset($got[0]) && str_contains($got[0][2], 'الاستيراد') && str_contains($got[0][2], 's1') && $clean($got[0][2]));
$finish('export', 'failed', 300);
$is('a long export that failed', ['databases-plus.task_failed'], array_column($heard(), 0));
$finish('import', 'done', 10);
$finish('import', 'stopped', 300);
$finish('empty', 'done', 300);
$is('short, stopped, emptying: nothing', [], $heard());
$bot(false);
$finish('import', 'done', 300);
$is('without the bot: nothing', [], $heard());
$end();
