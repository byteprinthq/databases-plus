<?php

declare(strict_types=1);

namespace Databases;

use Closure;
use Pterodactyl\Models\Server;

/** The files the work of our own kinds is written to and read from, packed or not. */
final class Files
{
    /**
     * Hands out a way to write, and closes the file at the end.
     *
     * @template T
     *
     * @param  Closure(Closure(string): void): T  $work
     * @return T
     */
    public static function write(string $path, bool $gz, int $most, Closure $work): mixed
    {
        $file = @fopen($path, 'wb') ?: throw Trouble::say('no_room');
        $packer = $gz ? deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]) : null;
        $held = '';
        $size = 0;
        $next = 0;
        $flush = function (bool $end) use ($file, $packer, $most, &$held, &$size, &$next): void {
            $text = $packer === null ? $held : (string) deflate_add($packer, $held, $end ? ZLIB_FINISH : ZLIB_NO_FLUSH);
            $held = '';
            $size += strlen($text);
            if ($size > $most) {
                throw Trouble::say('export_too_big', ['size' => intdiv($most, 1024 * 1024)]);
            }
            if ($size >= $next) {
                $next = $size + (32 << 20);
                Room::disk(32 << 20);
            }
            if ($text !== '' && fwrite($file, $text) !== strlen($text)) {
                throw Trouble::say('no_room');
            }
        };
        try {
            $result = $work(function (string $text) use (&$held, $flush): void {
                $held .= $text;
                if (strlen($held) >= 1 << 18) {
                    $flush(false);
                }
            });
            $flush(true);
        } finally {
            fclose($file);
        }

        return $result;
    }

    /** Bytes of the file as they were before packing. @return Closure(int): string "" at the end */
    public static function read(string $path, int $most): Closure
    {
        $file = @fopen($path, 'rb') ?: throw Trouble::say('file_gone');
        $packed = fread($file, 2) === "\x1f\x8b";
        rewind($file);
        $unpacker = null;
        $held = '';
        $size = 0;

        return function (int $want) use ($file, $packed, $most, &$unpacker, &$held, &$size): string {
            if (! $packed) {
                return (string) fread($file, max(1, $want));
            }
            while ($held === '') {
                $piece = (string) fread($file, 16 * 1024);
                if ($piece === '') {
                    if ($unpacker !== null) {
                        throw Trouble::say('broken_gz');
                    }

                    return '';
                }
                if ($unpacker === null) {
                    if (! str_starts_with($piece, "\x1f\x8b")) {
                        // Whatever follows the packed part is no part of it.
                        fseek($file, 0, SEEK_END);

                        return '';
                    }
                    $unpacker = inflate_init(ZLIB_ENCODING_GZIP);
                }
                $before = inflate_get_read_len($unpacker);
                $held = @inflate_add($unpacker, $piece);
                if ($held === false) {
                    $held = '';
                    throw Trouble::say('broken_gz');
                }
                if (inflate_get_status($unpacker) === ZLIB_STREAM_END) {
                    fseek($file, inflate_get_read_len($unpacker) - $before - strlen($piece), SEEK_CUR);
                    $unpacker = null;
                }
                $size += strlen($held);
                if ($size > $most) {
                    throw Trouble::say('unpacked_too_big', ['size' => intdiv($most, 1024 * 1024)]);
                }
            }
            $piece = substr($held, 0, max(1, $want));
            $held = substr($held, strlen($piece));

            return $piece;
        };
    }

    public static function mover(Base $base): Mover
    {
        return match ($base->kind) {
            'postgres' => new Postgres\Move($base), 'mongo' => new Mongo\Move($base), 'redis' => new Redis\Move($base), default => throw Trouble::say('other_kind')
        };
    }

    /** The ending of a file of the whole database. */
    public static function ending(string $kind): string
    {
        return ['mongo' => 'archive', 'redis' => 'redis'][$kind] ?? 'sql';
    }
}
