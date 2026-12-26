<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Http\Request;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\DatabaseHost;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;

/** What the owner of the panel decided, and what a person may do. */
final class Rules
{
    public const array RIGHTS = ['see', 'change', 'sql', 'import', 'export', 'copies', 'open'];

    /** What the kinds call themselves. */
    public const array KINDS = ['mysql' => 'MySQL', 'postgres' => 'PostgreSQL', 'mongo' => 'MongoDB', 'redis' => 'Redis'];

    /** Every part and all the rights it needs. */
    private const array NEEDS = [
        'see' => ['database.read', 'ext.databases-plus.see'],
        'change' => ['database.read', 'ext.databases-plus.see', 'ext.databases-plus.change'],
        'sql' => ['database.read', 'ext.databases-plus.see', 'ext.databases-plus.sql'],
        'import' => ['database.read', 'ext.databases-plus.change', 'ext.databases-plus.import'],
        'export' => ['database.read', 'ext.databases-plus.see', 'ext.databases-plus.export'],
        'copy' => ['database.read', 'ext.databases-plus.see', 'ext.databases-plus.change', 'ext.databases-plus.import', 'ext.databases-plus.export'],
        // Emptying is as final as deleting, so it needs the panel's own right to delete a database.
        'empty' => ['database.read', 'ext.databases-plus.change', 'database.delete'],
        // phpMyAdmin can do everything the password can, so nobody gets there who may not see the password.
        'open' => ['database.read', 'ext.databases-plus.open', 'database.view_password'],
        // To end a connection is to disturb what runs on it.
        'end' => ['database.read', 'ext.databases-plus.see', 'ext.databases-plus.change'],
        // Bringing one back replaces everything, so it asks for more: see "back".
        'copies' => ['database.read', 'ext.databases-plus.see', 'ext.databases-plus.copies'],
        'back' => ['database.read', 'ext.databases-plus.copies', 'ext.databases-plus.change', 'ext.databases-plus.import', 'database.delete'],
        'fetch' => ['database.read', 'ext.databases-plus.change', 'ext.databases-plus.import'],
        // Whoever else may use it can see its password there.
        'share' => ['database.read', 'database.create', 'database.view_password'],
    ];

    /** @var array<string, mixed> */
    private const array DEFAULTS = [
        'change_on' => true, 'sql_on' => true, 'import_on' => true, 'export_on' => true, 'copy_on' => true, 'empty_on' => true,
        'seconds' => 15, 'sql_rows' => 500, 'history' => 50, 'import_megabytes' => 512, 'export_megabytes' => 2048, 'total_megabytes' => 20480, 'keep_hours' => 24,
        'postgres_on' => true, 'mongo_on' => true, 'redis_on' => true, 'copies_on' => true, 'share_on' => true, 'fetch_on' => false, 'copies_each' => 14, 'copies_megabytes' => 1024, 'fetch_ports' => '3306-3310, 5432-5440, 6432, 6543, 25060, 25061',
        'hosts_off' => [], 'pma_address' => '', 'pma_key' => '',
    ];

    /** @return list<Setting> */
    public static function form(): array
    {
        $say = fn (string $key): string => (string) trans("ext-databases-plus::settings.$key");
        $make = fn (string $tab, string $key, array $rules): Setting => Setting::make($key, $key, self::DEFAULTS[$key], $rules)->label($say($key))->help($say("{$key}_help"))->tab($say("tab_$tab"));
        $on = fn (string $key): Setting => $make('parts', $key, ['boolean'])->field('toggle');
        $number = fn (string $key, int $least, int $most): Setting => $make('limits', $key, ['integer', "min:$least", "max:$most"])->field('number');
        $known = function (string $field, mixed $value, \Closure $fail) use ($say): void {
            if (is_string($value) && trim($value) !== '' && ! DatabaseHost::query()->where('name', trim($value))->exists()) {
                $fail(str_replace(':name', $value, $say('hosts_unknown')));
            }
        };

        return [
            $on('change_on'), $on('sql_on'), $on('import_on'), $on('export_on'), $on('copy_on'), $on('empty_on'), $on('copies_on'), $on('share_on'), $on('fetch_on'),
            ...array_map(fn (string $key): Setting => $make('kinds', $key, ['boolean'])->field('toggle'), ['postgres_on', 'mongo_on', 'redis_on']),
            $number('seconds', 3, 40),
            $number('sql_rows', 10, 5000),
            $number('history', 0, 500),
            $number('import_megabytes', 1, 100_000),
            $number('export_megabytes', 1, 100_000),
            $number('total_megabytes', 100, 10_000_000),
            $number('keep_hours', 1, 720),
            $number('copies_each', 1, 500),
            $number('copies_megabytes', 1, 1_000_000),
            $make('limits', 'fetch_ports', ['string', 'max:200', 'regex:/^\s*\d{1,5}(\s*-\s*\d{1,5})?(\s*,\s*\d{1,5}(\s*-\s*\d{1,5})?)*\s*$/D']),
            $make('hosts', 'hosts_off', ['array'])->list(['max:191', $known], 100),
            $make('pma', 'pma_address', ['nullable', 'string', 'max:500', 'regex:~^https?://[^\s?#]+\.php$~i']),
            $make('pma', 'pma_key', ['nullable', 'string', 'min:32', 'max:200'])->secret(),
        ];
    }

    public static function get(string $key): mixed
    {
        return Extensions::settings('databases-plus')->get($key, self::DEFAULTS[$key]) ?? self::DEFAULTS[$key];
    }

    /** Whether phpMyAdmin is set up. */
    public static function opens(): bool
    {
        return trim((string) self::get('pma_address')) !== '' && mb_strlen((string) self::get('pma_key')) >= 32;
    }

    public static function number(string $key): int
    {
        return max(0, (int) self::get($key));
    }

    /** Whether the owner left this part on. Looking into tables is the extension itself, so it has no switch. */
    /** With a server, its plan is asked too. Without one only the settings of the panel count: for work that has begun already. */
    public static function on(string $part, ?Server $server = null): bool
    {
        $panel = match ($part) {
            'see', 'end' => true,
            'back' => (bool) self::get('copies_on'),
            'open' => self::opens(),
            default => (bool) self::get("{$part}_on"),
        };

        return $panel && ($server === null || self::planned($part, $server));
    }

    /**
     * What the plan of the server leaves. "change" covers everything that writes, "sql" the console for statements;
     * phpMyAdmin can do both, so it needs both.
     */
    private static function planned(string $part, Server $server): bool
    {
        $may = fn (string $key): bool => (bool) Allowed::limit($server, $key, true);

        return Allowed::open($server) && match ($part) {
            'change', 'import', 'copy', 'empty', 'end', 'back', 'fetch' => $may('change'),
            'sql' => $may('sql'),
            'open' => $may('change') && $may('sql'),
            default => true,
        };
    }

    /** The largest file that may be imported into a database of this server, in MB. The stricter of the panel's setting and the plan. */
    public static function importMegabytes(Server $server): int
    {
        $plan = max(0, (int) Allowed::limit($server, 'import_size', 0));

        return $plan > 0 ? min($plan, self::number('import_megabytes')) : self::number('import_megabytes');
    }

    public static function may(User $user, Server $server, string $part): bool
    {
        return array_all(self::NEEDS[$part], fn (string $right): bool => $user->can($right, $server));
    }

    /** @return array<string, bool> what the page may show this person */
    public static function parts(User $user, Server $server): array
    {
        $parts = [];
        foreach (array_keys(self::NEEDS) as $part) {
            $parts[$part] = self::on($part, $server) && self::may($user, $server, $part);
        }

        return $parts;
    }

    public static function covers(DatabaseHost $host): bool
    {
        $off = array_map(fn (mixed $name): string => mb_strtolower(trim((string) $name)), (array) self::get('hosts_off'));

        return ! in_array(mb_strtolower($host->name), $off, true);
    }

    /** Whether new databases of this kind can be made at all, and at this server. */
    public static function kind(string $kind, Server $server): bool
    {
        return (bool) self::get("{$kind}_on") && Allowed::open($server) && (bool) Allowed::limit($server, $kind, true);
    }

    /** Lets a person through who may do this, and stops everybody else. The database has to be one this server may use. */
    public static function need(Request $request, Server $server, string $id, string ...$parts): Base
    {
        foreach ($parts as $part) {
            abort_unless(self::may($request->user(), $server, $part), 403, self::say('not_allowed'));
            abort_unless(self::on($part, $server), 403, self::say('switched_off'));
        }
        $base = Base::find($server, $id);
        abort_if($base === null, 404);
        abort_unless($base->covered(), 403, self::say('host_off'));

        return $base;
    }

    /** Everything that let a task begin has to be true again before it goes on: hours may have passed. */
    public static function still(Task $task): void
    {
        $halt = fn (string $why): Trouble => Trouble::say($why, about: ['halts' => true]);
        $server = Server::query()->find($task->server_id) ?? throw $halt('halt_gone');
        $base = Base::find($server, $task->held()->id ?? '') ?? throw $halt('halt_gone');
        $user = User::query()->find($task->user_id ?? (($task->about['planned'] ?? false) ? $server->owner_id : 0)) ?? throw $halt('halt_person');
        throw_if($server->isSuspended(), $halt('halt_suspended'));
        throw_if($server->transfer()->exists(), $halt('halt_moving'));
        // A copy that empties first needs the right to empty as well.
        // What nobody began, a plan did: then the owner of the server stands for it.
        foreach ([$task->part(), ...($task->about['first_empty'] ?? false ? ['empty'] : [])] as $part) {
            throw_unless(self::may($user, $server, $part), $halt('halt_rights'));
            throw_unless(self::on($part), $halt('switched_off'));
        }
        throw_unless($base->covered(), $halt('host_off'));
    }

    /** @param array<string, string|int> $values */
    public static function say(string $key, array $values = []): string
    {
        return (string) trans("ext-databases-plus::server.$key", $values);
    }
}
