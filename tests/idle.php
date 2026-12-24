<?php

// php idle.php in a panel with Databases: only a task that got lost starts a command. Everything written here is rolled back.
declare(strict_types=1);

use Databases\ReviveCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$wrong = 0;
$is = function (string $what, bool $wanted) use (&$wrong): void { $got = ReviveCommand::waits(); $wrong += (int) ($got !== $wanted); echo $got === $wanted ? 'ok    ' : 'WRONG ', $what, "\n"; };
$busy = (new ReflectionClass(Databases\Task::class))->getConstant('BUSY')[0];
DB::beginTransaction();
DB::statement('SET FOREIGN_KEY_CHECKS=0');
DB::table('dbplus_tasks')->delete();
$is('no task', false);
DB::table('dbplus_tasks')->insert(['id' => $id = (string) Str::uuid(), 'server_id' => 1, 'database_id' => 1, 'kind' => 'export', 'status' => $busy, 'name' => 'x', 'about' => '{}', 'created_at' => now(), 'updated_at' => now()]);
$is('a task at work', false);
DB::table('dbplus_tasks')->where('id', $id)->update(['updated_at' => now()->subMinutes(6)]);
$is('a task that got lost', true);
DB::table('dbplus_tasks')->where('id', $id)->update(['status' => 'done']);
$is('a finished task', false);
DB::rollBack();
DB::statement('SET FOREIGN_KEY_CHECKS=1');
echo $wrong ? "$wrong wrong\n" : "all right\n";
exit($wrong ? 1 : 0);
