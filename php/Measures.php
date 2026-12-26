<?php

declare(strict_types=1);

namespace Databases;

use Databases\Wire\Socket;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\DatabaseHost;
use Throwable;

/** Size, rows and connections of every database, once an hour. Asking the hosts is work for the queue, see Rounds. */
final class Measures
{
    public const int DAYS = 30;

    /** Databases asked about at once. Redis is walked through once for all of a host. */
    private const int PIECE = 50;

    /** Seconds for one piece. A host that has not answered by then is left out until the next hour. */
    private const int EACH = 8;

    /** The hour begins at minute 7, when most other planned work is over. */
    private static function hour(): string
    {
        return now('UTC')->subMinutes(7)->format('YmdH');
    }

    /** @return array{hour: string, at: string, over: bool, done: list<string>, deaf: list<string>, after: string|null} */
    private static function state(): array
    {
        $state = Cache::get('dbplus:measure');

        return is_array($state) && ($state['hour'] ?? '') === self::hour() ? $state : ['hour' => self::hour(), 'at' => now('UTC')->startOfMinute()->toDateTimeString(), 'over' => false, 'done' => [], 'deaf' => [], 'after' => null];
    }

    /** Asked by the planner every minute, of our own tables only: whether something is still to be measured in this hour. */
    public static function waits(): bool
    {
        return ! self::state()['over'] && (Database::query()->exists() || Host::query()->where('enabled', true)->whereHas('bases')->exists());
    }

    /** Hosts that did not answer in this hour: "o" for ours, "p" for those of the panel. @return list<int> */
    public static function deaf(string $kind = 'o'): array
    {
        return array_values(array_map(fn (string $key): int => (int) substr($key, 1), array_filter(self::state()['deaf'], fn (string $key): bool => $key[0] === $kind)));
    }

    public static function leave(int $host, string $kind = 'o'): void
    {
        $state = self::state();
        $state['deaf'][] = $kind.$host;
        $state['done'][] = $kind.$host;
        $state['after'] = null;
        Cache::put('dbplus:measure', $state, 7200);
    }

    /** Piece after piece until all are done or no time for another one is left. The next minute goes on where this one ended. */
    public static function work(float $until): int
    {
        $state = self::state();
        $count = 0;
        while (! $state['over'] && microtime(true) + self::EACH <= $until) {
            $key = self::next($state['done']);
            if ($key === null) {
                $state['over'] = true;
                DB::table('dbplus_measures')->where('at', '<', now('UTC')->subDays(self::DAYS))->limit(5000)->delete();
                Cache::put('dbplus:measure', $state, 7200);
                break;
            }
            // Written before it is asked: if this process is ended in the middle, the host does not hold up the others again.
            Cache::put('dbplus:measure', ['done' => [...$state['done'], $key], 'deaf' => [...$state['deaf'], $key], 'after' => null] + $state, 7200);
            try {
                [$n, $state['after']] = Socket::by(microtime(true) + self::EACH, fn (): array => self::piece($key, $state['after'], $state['at']));
                $count += $n;
            } catch (Throwable) {
                $state['after'] = null;
                $state['deaf'][] = $key;
            }
            if ($state['after'] === null) {
                $state['done'][] = $key;
            }
            Cache::put('dbplus:measure', $state, 7200);
        }

        return $count;
    }

    /** "p" and the number of a host of the panel, or "o" and that of one of ours. @param list<string> $done */
    private static function next(array $done): ?string
    {
        $without = fn (string $kind): array => array_map(fn (string $key): int => (int) substr($key, 1), array_values(array_filter($done, fn (string $key): bool => $key[0] === $kind)));
        $panel = Database::query()->whereNotIn('database_host_id', $without('p'))->min('database_host_id');
        if ($panel !== null) {
            return "p$panel";
        }
        $own = Host::query()->where('enabled', true)->whereHas('bases')->whereNotIn('id', $without('o'))->min('id');

        return $own === null ? null : "o$own";
    }

    /** @return array{int, string|null} how many, and the last one when there are more */
    private static function piece(string $key, ?string $after, string $at): array
    {
        $id = (int) substr($key, 1);
        if ($key[0] === 'p') {
            $bases = Database::query()->where('database_host_id', $id)->when($after !== null, fn ($query) => $query->where('id', '>', (int) $after))->orderBy('id')->limit(self::PIECE)->get()->all();

            return $bases === [] ? [0, null] : self::save(new Engines\Mysql(DatabaseHost::query()->findOrFail($id), 3, 3), $bases, 'database_id', $at);
        }
        $host = Host::query()->findOrFail($id);
        $engine = $host->engine();
        $all = $host->bases()->whereNull('leaving_at')->when($after !== null, fn ($query) => $query->where('id', '>', $after))->orderBy('id')->when(! $engine instanceof Engines\Redis, fn ($query) => $query->limit(self::PIECE))->get()->each(fn (Own $own) => $own->setRelation('host', $host))->all();
        if ($all === []) {
            return [0, null];
        }
        if ($engine instanceof Engines\Redis) {
            $engine->heal($all);

            return [self::save($engine, $all, 'own_id', $at)[0], null];
        }

        return self::save($engine, $all, 'own_id', $at);
    }

    /** Everything at once, by hand. */
    public static function take(): int
    {
        Cache::forget('dbplus:measure');

        return self::work(microtime(true) + 600);
    }

    /** @param non-empty-list<Database|Own> $bases @return array{int, string|null} */
    private static function save(object $engine, array $bases, string $key, string $at): array
    {
        $before = $key === 'database_id' ? [] : DB::table('dbplus_measures')->whereIn('id', DB::table('dbplus_measures')->selectRaw('MAX(id)')->whereIn('own_id', array_column($bases, 'id'))->groupBy('own_id'))->get(['own_id', 'things', 'mark'])
            ->mapWithKeys(fn (object $row): array => [$row->own_id => ['things' => $row->things === null ? null : (int) $row->things, 'mark' => $row->mark]])->all();
        $rows = [];
        foreach ($engine->measure($bases, $before) as $id => $one) {
            $rows[] = [$key => $id] + $one + ['database_id' => null, 'own_id' => null, 'mark' => null, 'at' => $at];
        }
        foreach (array_chunk($rows, 500) as $part) {
            DB::table('dbplus_measures')->insert($part);
        }
        // Where the time was over in the middle, the next piece begins after the last one that was measured.
        $last = Socket::near() && $rows !== [] ? $rows[count($rows) - 1][$key] : $bases[count($bases) - 1]->id;

        return [count($rows), count($bases) < self::PIECE && $last === $bases[count($bases) - 1]->id ? null : (string) $last];
    }

    /** @return array{now: array{size: int|null, things: int|null, connections: int|null}, days: list<array{at: string, size: int|null, things: int|null, connections: int|null}>} */
    public static function of(Base $base): array
    {
        $now = $base->panel !== null ? (new Engines\Mysql($base->panel->host))->measure([$base->panel])[$base->panel->id] : ($base->engine()->measure([$base->own])[$base->own->id] ?? ['size' => null, 'things' => null, 'connections' => null]);
        $rows = DB::table('dbplus_measures')->where(array_filter($base->key()))->where('at', '>=', now('UTC')->subDays(self::DAYS))->orderBy('at')->get(['at', 'size', 'things', 'connections']);
        $number = fn (mixed $one): ?int => $one === null ? null : (int) $one;

        return ['now' => array_map($number, ['size' => $now['size'], 'things' => $now['things'], 'connections' => $now['connections']]), 'days' => $rows->map(fn (object $row): array => ['at' => date('c', (int) strtotime("$row->at UTC")), 'size' => $number($row->size), 'things' => $number($row->things), 'connections' => $number($row->connections)])->all()];
    }
}
