<?php

declare(strict_types=1);

namespace Databases;

use Pterodactyl\Models\Database;

/** Drops everything in a database: tables, views, procedures, functions, events. Triggers go with their tables. */
final readonly class Emptying
{
    public function __construct(private Task $task, private Database $base) {}

    public function go(float $until): bool
    {
        $link = Link::open($this->base, 40)->write();
        $link->run('SET SESSION foreign_key_checks=0');
        $lists = [
            ["SELECT IF(TABLE_TYPE LIKE '%VIEW%', 'VIEW', IF(TABLE_TYPE = 'SEQUENCE', 'SEQUENCE', 'TABLE')) AS kind, TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()"],
            ['SELECT ROUTINE_TYPE AS kind, ROUTINE_NAME AS name FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()'],
            ["SELECT 'EVENT' AS kind, EVENT_NAME AS name FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()"],
        ];
        foreach ($lists as [$list]) {
            foreach ($link->all($list) as $row) {
                if (microtime(true) > $until) {
                    return false;
                }
                $this->task->still();
                $kind = in_array($row['kind'], ['VIEW', 'SEQUENCE', 'TABLE', 'PROCEDURE', 'FUNCTION', 'EVENT'], true) ? $row['kind'] : 'TABLE';
                $link->run("DROP $kind IF EXISTS ".Link::name((string) $row['name']));
            }
        }

        return true;
    }
}
