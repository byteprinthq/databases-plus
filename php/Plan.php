<?php

declare(strict_types=1);

namespace Databases;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Database;

/** When copies are made by themselves. Hours are those of the panel. */
final class Plan
{
    public const array EVERY = ['six', 'twelve', 'day', 'week', 'month'];

    public static function next(string $every, int $hour, int $day, ?CarbonImmutable $from = null): CarbonImmutable
    {
        $from ??= CarbonImmutable::now(config('app.timezone'));
        $at = $from->startOfDay()->setHour($hour);

        return match ($every) {
            'six', 'twelve' => (function () use ($at, $from, $every): CarbonImmutable {
                $at = $at->subDay();
                while ($at <= $from) {
                    $at = $at->addHours($every === 'six' ? 6 : 12);
                }

                return $at;
            })(),
            'day' => $at > $from ? $at : $at->addDay(),
            'week' => (function () use ($at, $from, $day): CarbonImmutable {
                $at = $at->startOfWeek()->addDays(max(1, min(7, $day)) - 1)->setHour($at->hour);

                return $at > $from ? $at : $at->addWeek();
            })(),
            default => (function () use ($at, $from, $day): CarbonImmutable {
                $in = fn (CarbonImmutable $month): CarbonImmutable => $month->setDay(min($day, $month->daysInMonth));
                $this_month = $in($at->startOfMonth()->setHour($at->hour));

                return $this_month > $from ? $this_month : $in($at->startOfMonth()->addMonthNoOverflow()->setHour($at->hour));
            })(),
        };
    }

    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => DB::table('dbplus_plans')->where('next_at', '<=', now('UTC'))->exists(), false, false);
    }

    public static function run(): int
    {
        $count = 0;
        foreach (DB::table('dbplus_plans')->where('next_at', '<=', now('UTC'))->orderBy('next_at')->limit(200)->get() as $plan) {
            $one = $plan->own_id !== null ? Own::query()->with(['host', 'server'])->whereNull('leaving_at')->find($plan->own_id) : Database::query()->with(['host', 'server'])->find($plan->database_id);
            $server = $one?->server;
            if ($server !== null && Planned::working($server->id)) {
                continue;
            }
            // First the next time: whatever happens now does not happen again every minute.
            DB::table('dbplus_plans')->where('id', $plan->id)->update(['next_at' => self::next($plan->every, (int) $plan->hour, (int) $plan->day)->utc()]);
            if ($server === null || ! Rules::on('copies', $server)) {
                continue;
            }
            rescue(function () use ($one, $server, $plan): void {
                Copies::task(Base::from($one), $server, null, 'save', ['planned' => true, 'keep' => (int) $plan->keep]);
            }, report: false);
            $count++;
        }

        return $count;
    }

    /** For the calendar of Planner. */
    public static function show(object $entries): void
    {
        $rows = DB::table('dbplus_plans')->leftJoin('databases', 'databases.id', '=', 'dbplus_plans.database_id')->leftJoin('dbplus_bases', 'dbplus_bases.id', '=', 'dbplus_plans.own_id')
            ->when($entries->servers() !== null, fn ($query) => $query->whereIn(DB::raw('COALESCE(databases.server_id, dbplus_bases.server_id)'), $entries->servers()))
            ->limit(5000)->get(['dbplus_plans.*', DB::raw('COALESCE(databases.server_id, dbplus_bases.server_id) AS server'), DB::raw('COALESCE(databases.database, dbplus_bases.name) AS name')]);
        foreach ($rows as $row) {
            $at = $row->next_at === null || $row->server === null ? null : CarbonImmutable::parse($row->next_at, 'UTC')->setTimezone(config('app.timezone'));
            for ($n = 0; $at !== null && $at->getTimestamp() < $entries->to() && $n < 200; $n++) {
                if ($at->getTimestamp() >= $entries->from()) {
                    $entries->add('databases-plus', "plan-$row->id", (int) $row->server, Rules::say('planned_copy', ['name' => $row->name]), $at->getTimestamp(), minutes: 5, does: 'backup', right: 'ext.databases-plus.copies', page: 'database-tools');
                }
                $at = self::next($row->every, (int) $row->hour, (int) $row->day, $at);
            }
        }
    }
}
