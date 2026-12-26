<?php

// php idle.php in a panel with Databases: where nothing is set up or waits, no job runs; what runs is short. Everything written here is rolled back.
declare(strict_types=1);

use Databases\CleanCommand;
use Databases\ReviveCommand;
use Databases\Rounds;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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

$eq = function (string $what, mixed $wanted, mixed $got) use (&$wrong): void { $wrong += (int) ($got !== $wanted); echo $got === $wanted ? 'ok    ' : 'WRONG '.json_encode($got).' ', $what, "\n"; };
$app->make(Illuminate\Contracts\Console\Kernel::class)->all();
$jobs = array_values(array_filter($app->make(Schedule::class)->events(), fn ($event): bool => str_contains((string) $event->description.$event->command, 'databases-plus:')));
$runs = fn (): array => array_values(array_map(fn ($event): string => preg_replace('/^.*databases-plus:/s', '', (string) $event->description.$event->command), array_filter($jobs, fn ($event): bool => $event->filtersPass($app))));
$eq('four jobs', 4, count($jobs));
$eq('none starts a second process to say that it ended', [], array_filter($jobs, fn ($event): bool => $event->runInBackground));
$eq('none at the full hour', [], array_filter($jobs, fn ($event): bool => str_starts_with($event->expression, '0 ')));
$keep = Cache::get('dbplus:measure');
Cache::forget('dbplus:measure');
// A panel without databases and without anything of ours.
foreach (['tasks', 'plans', 'copies', 'bases', 'hosts', 'measures'] as $table) {
    DB::table("dbplus_$table")->delete();
}
DB::table('databases')->delete();
// The files of the panel this runs in stay out of it: their rows are gone for this moment.
$app->useStoragePath($away = sys_get_temp_dir().'/dbplus-idle-'.getmypid());
$eq('nothing set up, nothing runs', [], $runs());
// Hosts are asked by the queue only: the planner looks at our tables and hands over one job, also when a host does not answer.
$host = DB::table('database_hosts')->first();
$mute = stream_socket_server('tcp://127.0.0.1:0'); // takes every connection and never says a word
$port = (int) substr(strrchr(stream_socket_get_name($mute, false), ':'), 1);
$time = ['created_at' => now(), 'updated_at' => now()];
$dead = DB::table('database_hosts')->insertGetId(['name' => 'mute', 'host' => '127.0.0.1', 'port' => $port, 'username' => 'x', 'password' => encrypt('x')] + $time);
$row = fn (int $on, int $n): array => ['server_id' => 1, 'database_host_id' => $on, 'database' => "s1_idle_{$on}_$n", 'username' => "u1_{$on}_$n", 'remote' => '%', 'password' => encrypt('x')] + $time;
DB::table('databases')->insert($row($dead, 1));
DB::table('databases')->insert(array_map(fn (int $n): array => $row($host->id, $n), range(1, 230)));
$own = DB::table('dbplus_hosts')->insertGetId(['kind' => 'redis', 'name' => 'idle', 'host' => '127.0.0.1', 'port' => $port, 'username' => 'x', 'password' => Illuminate\Support\Facades\Crypt::encryptString('x'), 'tls' => 'off', 'connections' => 1, 'scripts' => false, 'enabled' => true] + $time);
$base = fn (string $name, array $more = []): array => $more + ['id' => (string) Str::uuid(), 'host_id' => $own, 'server_id' => 1, 'kind' => 'redis', 'name' => $name, 'username' => $name, 'password' => Illuminate\Support\Facades\Crypt::encryptString('x')] + $time;
DB::table('dbplus_bases')->insert($base('s1_idle'));
DB::table('dbplus_bases')->insert($base('s1_left', ['server_id' => null, 'leaving_at' => now()->subHours(3), 'updated_at' => now()->subHours(2)]));
Queue::fake();
$began = microtime(true);
$eq('only the job for the hosts', ['rounds'], $runs());
Rounds::send();
Rounds::send();
$eq('the planner is done at once', true, microtime(true) - $began < 0.5);
$eq('one job and no second beside it', 1, Queue::pushed(Rounds::class)->count());
$job = Queue::pushed(Rounds::class)->first();
$eq('one try, shorter than the worker allows', [1, true], [$job->tries, $job->timeout < 60]);
$slowest = 0.0;
for ($n = 0; $n < 8 && Rounds::waits(); $n++) {
    $began = microtime(true);
    $job->handle();
    $slowest = max($slowest, $took = microtime(true) - $began);
    echo '      a job of ', round($took, 1), " s\n";
}
$eq('two mute hosts, and no job is long', true, $slowest < 25);
$eq('nobody waits for them again in this hour', false, Rounds::waits());
$eq('those that answer are measured, each once', [230, 230], [DB::table('dbplus_measures')->count(), DB::table('dbplus_measures')->distinct()->count('database_id')]);
$eq('what could not be removed stays', true, DB::table('dbplus_bases')->where('name', 's1_left')->exists());
$ends = microtime(true) + 1;
$began = microtime(true);
rescue(fn () => Databases\Wire\Socket::by($ends, fn () => Databases\Host::query()->find($own)->engine()->check()), report: false);
$eq('an end holds for every request together', true, microtime(true) - $began < 1.5);
Cache::put('dbplus:measure', ['hour' => '2000010100'] + Cache::get('dbplus:measure'), 60);
$eq('in the next hour', true, Rounds::waits());
Cache::lock('laravel_unique_job:'.Rounds::class.':')->forceRelease();
// A host of our own that is switched off or has no databases is nothing to measure.
DB::table('databases')->delete();
DB::table('dbplus_bases')->where('name', 's1_left')->delete();
DB::table('dbplus_hosts')->update(['enabled' => false]);
$eq('switched off', false, Rounds::waits());
DB::table('dbplus_hosts')->update(['enabled' => true]);
$eq('switched on', true, Rounds::waits());
DB::table('dbplus_bases')->delete();
$eq('no database there', false, Rounds::waits());
// Clearing away: old tasks in the planner.
$old = (string) Str::uuid();
DB::table('dbplus_tasks')->insert(['id' => $old, 'server_id' => 1, 'database_id' => 1, 'kind' => 'export', 'status' => 'done', 'name' => 'x', 'about' => '{}', 'created_at' => now(), 'updated_at' => now()->subDays(60)]);
$eq('something to clear away', true, CleanCommand::waits());
CleanCommand::piece();
$eq('gone', false, DB::table('dbplus_tasks')->where('id', $old)->exists());
foreach ([$stray = Databases\Copies::root().'/'.Str::uuid().'.gz', $fresh = Databases\Copies::root().'/'.Str::uuid().'.gz'] as $n => $file) {
    @mkdir(dirname($file), 0700, true);
    touch($file, time() - ($n === 0 ? 7200 : 0));
}
$eq('a file nobody knows', true, CleanCommand::waits());
CleanCommand::piece();
$eq('goes, a new one stays', [false, true, false], [is_file($stray), is_file($fresh), CleanCommand::waits()]);
Illuminate\Support\Facades\File::deleteDirectory($away);
$keep === null ? Cache::forget('dbplus:measure') : Cache::put('dbplus:measure', $keep, 3600);
DB::rollBack();
DB::statement('SET FOREIGN_KEY_CHECKS=1');
echo $wrong ? "$wrong wrong\n" : "all right\n";
exit($wrong ? 1 : 0);
