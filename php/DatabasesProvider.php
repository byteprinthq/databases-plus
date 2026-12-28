<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Contracts\Databases\DeploysServerDatabases;
use Pterodactyl\Contracts\Databases\DeletesDatabases;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Database;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class DatabasesProvider extends ExtensionProvider
{
    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if (method_exists($loader, 'addPath')) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), Rules::form()));
        $say = fn (string $key): string => (string) trans("ext-databases-plus::settings.$key");
        $this->registerPermissions($say('rights'), array_combine(Rules::RIGHTS, array_map(fn (string $right): string => $say("right_$right"), Rules::RIGHTS)));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // Asked by the script next to phpMyAdmin, not by a browser. It has no session: its key and a ticket are what counts.
        if (OwnRoutes::needed($this->id())) {
            $this->registerWebRoutes($this->extensionPath('routes', 'signon.php'));
        }
        $this->registerCommands([CleanCommand::class, ReviveCommand::class, WorkCommand::class, LookCommand::class, MeasureCommand::class, CopiesCommand::class]);
        $this->wrapAction(DeploysServerDatabases::class, fn (DeploysServerDatabases $inner): DeploysServerDatabases => new CountsAll($inner));
        $this->wrapAction(DeletesServers::class, fn (DeletesServers $inner): DeletesServers => new ClearsServer($inner));
        $this->wrapAction(DeletesDatabases::class, fn (DeletesDatabases $inner): DeletesDatabases => new ClearsReaders($inner));
        Event::listen('eloquent.deleting: '.Database::class, static function (Database $database): void {
            Left::note($database);
        });
        Planned::show(static function (object $entries): void {
            Plan::show($entries);
        });
        $this->registerSchedule(function (Schedule $schedule): void {
            // Everything only when its question, of our own tables, says that something waits. Hosts are asked by the queue, never by the planner.
            $schedule->call(Rounds::send(...))->name('databases-plus:rounds')->everyMinute()->when(Rounds::waits(...))->withoutOverlapping(5);
            $schedule->call(CleanCommand::piece(...))->name('databases-plus:clean')->hourlyAt(23)->when(CleanCommand::waits(...))->withoutOverlapping(5);
            $schedule->command('databases-plus:copies')->everyMinute()->when(Plan::waits(...))->withoutOverlapping(5);
            $schedule->command('databases-plus:revive')->everyMinute()->when(ReviveCommand::waits(...))->withoutOverlapping(5);
        });
        // The panel forgets settings and rights by itself. Its files are gone at that moment, so nothing of ours is used here.
        $root = Task::root();
        Event::listen(static function (ExtensionRemoved $removed) use ($root): void {
            if ($removed->identifier === 'databases-plus') {
                foreach (['copies', 'plans', 'queries', 'left', 'readers', 'shares', 'measures', 'history', 'tasks', 'bases', 'hosts'] as $table) {
                    Schema::dropIfExists("dbplus_$table");
                }
                DB::table('migrations')->where('migration', 'like', '%_create_dbplus_%')->delete();
                File::deleteDirectory($root);
                File::deleteDirectory("$root-copies");
            }
        });
    }
}
