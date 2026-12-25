<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class DatabasesProvider extends ExtensionProvider
{
    public function boot(): void
    {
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
        $this->registerCommands([CleanCommand::class, ReviveCommand::class]);
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->command('databases-plus:clean')->hourly()->withoutOverlapping(30)->runInBackground();
            $schedule->command('databases-plus:revive')->everyMinute()->when(ReviveCommand::waits(...))->withoutOverlapping(5);
        });
        // The panel forgets settings and rights by itself. Its files are gone at that moment, so nothing of ours is used here.
        $root = Task::root();
        Event::listen(static function (ExtensionRemoved $removed) use ($root): void {
            if ($removed->identifier === 'databases-plus') {
                Schema::dropIfExists('dbplus_history');
                Schema::dropIfExists('dbplus_tasks');
                DB::table('migrations')->where('migration', '2026_12_23_030000_create_dbplus_tables')->delete();
                File::deleteDirectory($root);
            }
        });
    }
}
