<?php

// For tests/zrzur.php. Lay the extension and a copy of Zrzur Bot side by side and run it inside a test panel:
//   /tmp/wire-z/<id>/{extension.json,zrzur.json,php,resources,tests,database}  and  /tmp/wire-z/zrzurbot (a copy of the installed bot)
//   php /tmp/wire-z/<id>/tests/zrzur.php stand    a stand-in for ZrzurBot\Hand that writes down what it was handed
//   php /tmp/wire-z/<id>/tests/zrzur.php real     the real bot: what it queues and how it reads it; nothing is sent
// Everything written to the database is rolled back; no letter and no job leaves.
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';

$mode = ($GLOBALS['argv'][1] ?? 'stand') === 'real' ? 'real' : 'stand';
$root = dirname(__DIR__);
$id = basename($root);
$trees = [];
foreach ([$id => $root, 'zrzurbot' => dirname($root).'/zrzurbot'] as $one => $folder) {
    $manifest = json_decode((string) file_get_contents("$folder/extension.json"), true);
    $trees[$one] = [array_key_first($manifest['autoload']), $folder];
}
if ($mode === 'stand') {
    unset($trees['zrzurbot']);
    eval('namespace ZrzurBot; final class Hand {
        public static array $heard = []; public static array $takes = [];
        public static function person(string $extension, $user, string $kind, array $words, ?string $url = null, array $actions = []): bool {
            self::$heard[] = ["person", "$extension.$kind", $user->id, $words, $url]; return self::$takes[$kind] ?? false; }
        public static function event(string $extension, string $kind, $server, array $facts, ?string $url = null): bool {
            self::$heard[] = ["event", "$extension.$kind", null, $facts, $url]; return true; }
    }');
}
$here = function () use ($trees): void {
    spl_autoload_register(function (string $class) use ($trees): void {
        foreach ($trees as [$namespace, $folder]) {
            $file = "$folder/php/".str_replace('\\', '/', substr($class, strlen($namespace))).'.php';
            if (str_starts_with($class, $namespace) && is_file($file)) {
                require $file;

                return;
            }
        }
    }, true, true);
};
$here();
$app->make(Kernel::class)->bootstrap();
$here();
$app->instance('request', Illuminate\Http\Request::create((string) config('app.url')));
foreach ($trees as $one => [, $folder]) {
    app('translator')->getLoader()->addNamespace("ext-$one", "$folder/resources/lang");
}
app('translator')->setLoaded([]);
app()->setLocale('en');
config(['queue.default' => 'null']);
Notification::fake();
Bus::fake();

$repository = app(ExtensionRepository::class);
$enabled = new ReflectionProperty(ExtensionRepository::class, 'enabled');
$bot = function (bool $on) use ($repository, $enabled, $id): void {
    $all = $repository->enabled()->put($id, true);
    $enabled->setValue($repository, $on ? $all->put('zrzurbot', true) : $all->forget('zrzurbot'));
};
$bot(true);

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', mb_substr((string) json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 600), "\n";
    }
};

/** Tables and columns of the extension that are not there yet: made for this test, taken away after it. */
$made = [];
foreach (glob("$root/database/migrations/*.php") ?: [] as $file) {
    $source = (string) file_get_contents($file);
    preg_match("/Schema::(create|table)\('(\w+)'/", $source, $found);
    preg_match_all("/->(?:dateTime|timestamp|unsignedBigInteger)\('(\w+)'/", $source, $columns);
    if ($found[1] === 'create' ? ! Schema::hasTable($found[2]) : ! Schema::hasColumn($found[2], $columns[1][0])) {
        $migration = require $file;
        $migration->up();
        array_unshift($made, $migration);
    }
}
DB::beginTransaction();
$end = function () use (&$made, &$wrong, &$asked, $mode): never {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    foreach ($made as $migration) {
        $migration->down();
    }
    echo "$mode: $asked asked, $wrong wrong\n";
    exit($wrong === 0 ? 0 : 1);
};
set_exception_handler(function (Throwable $problem) use (&$wrong, $end): void {
    $wrong++;
    echo 'BROKE: ', $problem::class, ': ', mb_substr($problem->getMessage(), 0, 600), "\n  at ", $problem->getFile(), ':', $problem->getLine(), "\n";
    $end();
});

$server = Server::query()->orderBy('id')->firstOrFail();
$owner = User::query()->findOrFail($server->owner_id);

/** The person is connected and has said yes to these kinds (mail as given); only needed with the real bot. */
$connect = function (User $user, array $choices = []) use ($mode): void {
    if ($mode !== 'real') {
        return;
    }
    foreach (['token' => 'pretended', 'bot_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA'] as $key => $value) {
        if (! ZrzurBot\Bot::ready()) {
            $key === 'token' ? ZrzurBot\Bot::settings()->setSecret($key, $value) : ZrzurBot\Bot::settings()->set($key, $value);
        }
    }
    ZrzurBot\Prefs::query()->updateOrCreate(['user_id' => $user->id], ['chosen_at' => now(), 'left_at' => null, 'choices' => $choices]);
    if (! ZrzurBot\Link::query()->where('user_id', $user->id)->exists()) {
        ZrzurBot\Link::query()->create(['user_id' => $user->id, 'zrzur_id' => '01ZB0T0000000000000'.str_pad((string) $user->id, 7, '0', STR_PAD_LEFT), 'name' => 'test']);
    }
    ZrzurBot\Entry::query()->where('kind', 'person')->delete();
};

/** What reached the bot for people since the last call: [kind, user, the message as it would be written in $language]. */
$seen = 0;
$heard = function (string $language = 'en') use ($mode, &$seen): array {
    if ($mode === 'stand') {
        $new = array_slice(ZrzurBot\Hand::$heard, $seen);
        $seen = count(ZrzurBot\Hand::$heard);

        return array_values(array_map(fn (array $one): array => [$one[1], $one[2], trans('ext-'.explode('.', $one[1])[0].'::zrzur.'.explode('.', $one[1])[1].'_text', $one[3], $language)],
            array_filter($new, fn (array $one): bool => $one[0] === 'person')));
    }
    $new = ZrzurBot\Entry::query()->where('kind', 'person')->where('id', '>', $seen)->orderBy('id')->get();
    $seen = (int) ($new->max('id') ?? $seen);

    return $new->map(fn (ZrzurBot\Entry $entry): array => [$entry->event, $entry->user_id, ZrzurBot\ToPerson::message($entry, $language)['content']])->all();
};
/** No :name left in a message, and no address of somebody in it. */
$clean = fn (string $text): bool => preg_match('/(^|[\s"«“(]):[a-z_]{2,}|@[a-z0-9-]+\.[a-z]{2,}/iu', $text) === 0;

/** How many letters of this kind were handed out since Notification::fake() was last called (a live panel has no PHPUnit). */
$letters = function (string $class): int {
    $count = 0;
    foreach (Notification::getFacadeRoot()->sentNotifications() as $byKey) {
        foreach ($byKey as $byClass) {
            $count += count($byClass[$class] ?? []);
        }
    }

    return $count;
};
