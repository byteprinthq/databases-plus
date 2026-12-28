<?php

declare(strict_types=1);

namespace Databases;

/**
 * On an ordinary panel the scheduler runs as root, the pages and the queue as the web server. What root wrote, for example a planned copy, would then be
 * closed to the page: nobody could download it or bring it back. So work that root begins goes on as the owner of the panel's storage.
 */
final class Place
{
    private const array FOLDERS = ['databases-plus', 'databases-plus-copies'];

    /** Hands over what an earlier version left behind, then this process itself is the owner of the storage until it ends. */
    public static function settle(): void
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        self::mend();
        $owner = posix_getpwuid((int) @fileowner(storage_path('app')));
        if ($owner === false || $owner['uid'] === 0) {
            return;
        }
        // The groups first: afterwards it is not allowed any more.
        posix_initgroups($owner['name'], $owner['gid']) && posix_setgid($owner['gid']) && posix_setuid($owner['uid']);
    }

    /** Only root can do it, and only root has to. */
    public static function mend(): void
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        clearstatcache();
        $owner = (int) @fileowner(storage_path('app'));
        $group = (int) @filegroup(storage_path('app'));
        foreach ($owner === 0 ? [] : self::FOLDERS as $name) {
            self::hand(storage_path("app/$name"), $owner, $group, 2);
        }
        clearstatcache();
    }

    private static function hand(string $one, int $owner, int $group, int $deep): void
    {
        if (is_link($one) || ! file_exists($one)) {
            return;
        }
        if (fileowner($one) === 0) {
            @lchown($one, $owner);
            @lchgrp($one, $group);
        }
        foreach (is_dir($one) && $deep > 0 ? array_diff(scandir($one) ?: [], ['.', '..']) : [] as $inside) {
            self::hand("$one/$inside", $owner, $group, $deep - 1);
        }
    }
}
