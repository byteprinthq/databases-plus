<?php

declare(strict_types=1);

namespace Databases;

use Closure;

/** Writes one database of a kind to a file and reads such a file again. Used for files of people, copies, and copying from one to the other. */
interface Mover
{
    /**
     * @param  Closure(string): void  $put  the next piece of the file
     * @param  Closure(int, int): void  $beat  how much of how much is done; also where a stop is noticed
     * @param  array{only?: list<string>|null, what?: 'both'|'structure'|'data', form?: string, for?: string}  $want
     * @return list<string> what stands in the database and could not be written
     */
    public function write(Closure $put, Closure $beat, array $want = []): array;

    /**
     * @param  Closure(int): string  $take  at most so many bytes of the unpacked file, "" at its end
     * @param  Closure(): void  $beat
     * @param  bool  $fresh  everything that is there goes first, and only what the file holds is there at the end
     * @return array{ran: int, skipped: int}
     */
    public function read(Closure $take, Closure $beat, bool $fresh = false): array;

    /** Takes everything out of the database, but not the database itself. @param Closure(): void $beat */
    public function clear(Closure $beat): void;
}
