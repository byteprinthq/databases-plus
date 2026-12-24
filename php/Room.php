<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Support\Facades\File;

/** The panel lives on the same disk as our files. A full one would stop the whole panel, so something always stays free. */
final class Room
{
    /** Bytes that stay free on the disk whatever happens. */
    public const int RESERVE = 1024 * 1024 * 1024;

    /** Before and while something is written. @param int $bytes how many more there will be */
    public static function need(int $bytes): void
    {
        self::disk($bytes);
        $most = Rules::number('total_megabytes');
        if (self::used() + $bytes > $most * 1024 * 1024) {
            throw Trouble::say('all_full', ['size' => $most]);
        }
    }

    public static function disk(int $bytes): void
    {
        $root = Task::root();
        $free = disk_free_space(is_dir($root) ? $root : storage_path());
        if ($free !== false && $free - self::RESERVE < $bytes) {
            throw Trouble::say('no_room');
        }
    }

    /** All files of all tasks, and what is still to come of the uploads that have begun. */
    private static function used(): int
    {
        clearstatcache();
        $used = 0;
        foreach (is_dir(Task::root()) ? File::allFiles(Task::root()) : [] as $file) {
            // One that was deleted in this moment takes no room.
            $used += (int) @filesize($file->getPathname());
        }
        foreach (Task::query()->where('status', 'upload')->get() as $task) {
            $used += max(0, $task->total - (int) @filesize(Task::root()."/$task->id/in"));
        }

        return $used;
    }
}
