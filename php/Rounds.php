<?php

declare(strict_types=1);

namespace Databases;

use Databases\Wire\Socket;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * What regularly asks the database hosts: measuring, and removing what could not be removed before. Never inside the planner, where a host that
 * does not answer would hold up the schedules of all servers. There is one at a time, it is short, and what is left waits for the next minute.
 */
final class Rounds implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Seconds for all of it. */
    private const int SPAN = 20;

    public int $tries = 1;

    public int $timeout = 50;

    /** If a worker dies with it, the next one may come after this many seconds. */
    public int $uniqueFor = 300;

    public function __construct()
    {
        $this->onQueue('low');
    }

    /** Asked by the planner every minute. It looks into our own tables and nowhere else. */
    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => Measures::waits() || self::leaving()->exists() || self::left()->exists(), false, false);
    }

    public static function send(): void
    {
        rescue(fn () => dispatch(new self), report: false);
    }

    public function handle(): void
    {
        $until = microtime(true) + self::SPAN;
        foreach (self::leaving()->with('host')->orderBy('updated_at')->limit(10)->get() as $own) {
            if (microtime(true) + 10 > $until) {
                break;
            }
            if (in_array($own->host_id, Measures::deaf(), true)) {
                continue;
            }
            // Its turn comes again in an hour, however this ends.
            $own->touch();
            try {
                Socket::by(microtime(true) + 8, fn () => Making::remove($own, 6));
            } catch (Trouble) {
                Measures::leave($own->host_id);
            }
        }
        foreach (self::left()->orderBy('updated_at')->limit(20)->get() as $left) {
            if (microtime(true) + 10 > $until) {
                break;
            }
            if (in_array($left->host_id, Measures::deaf('p'), true)) {
                continue;
            }
            $left->touch();
            try {
                Socket::by(microtime(true) + 8, fn () => $left->clear());
            } catch (Throwable) {
                Measures::leave($left->host_id, 'p');
            }
        }
        Measures::work($until);
    }

    /** The same on the hosts of the panel. @return Builder<Left> */
    private static function left(): Builder
    {
        return Left::open()->where('updated_at', '<', now()->subMinutes(55));
    }

    /** Databases whose server is gone, or that were too large to go at once, and that nobody tried in the last hour. @return Builder<Own> */
    private static function leaving(): Builder
    {
        return CleanCommand::leaving()->where('updated_at', '<', now()->subMinutes(55));
    }
}
