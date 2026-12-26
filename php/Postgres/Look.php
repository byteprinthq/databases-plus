<?php

declare(strict_types=1);

namespace Databases\Postgres;

use Databases\Base;
use Databases\Engines\Postgres as Engine;
use Databases\Rules;
use Databases\Trouble;
use Databases\Wire\Postgres;

/** The connection of the desk to a PostgreSQL: always as the user of the database, never as the administrator of the host. */
final class Look
{
    public static function open(Base $base, ?int $seconds = null): Postgres
    {
        $seconds ??= max(3, Rules::number('seconds'));
        $wire = Engine::as($base->own ?? throw Trouble::say('other_kind'), $seconds + 3);
        $wire->run("SET statement_timeout = {$seconds}000");
        $wire->run('SET lock_timeout = '.(min(15, max(1, $seconds - 1)) * 1000));
        $wire->run("SET search_path = '\$user', public");

        return $wire;
    }

    /** Everything from one moment, and the database itself refuses to change anything. */
    public static function only(Base $base): Postgres
    {
        $wire = self::open($base);
        $wire->run('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');

        return $wire;
    }
}
