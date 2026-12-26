<?php

declare(strict_types=1);

namespace Databases;

/** What one kind of host can be asked to do. All of it as the administrator the host was added with; the desk itself never comes this way. */
interface Engine
{
    /**
     * Tries everything the host has to be able to do, with a database that is gone again at the end.
     *
     * @return array{good: bool, version: string|null, steps: list<array{step: string, good: bool, why?: string, details?: string}>, notes: list<string>}
     */
    public function check(): array;

    /** Makes the database and its user. If something goes wrong, nothing of it stays. */
    public function make(Own $base): void;

    /** Gives its user this password, and makes the user again if the host has forgotten it. */
    public function password(Own $base, #[\SensitiveParameter] string $password): void;

    /** Takes the database and all its users away. False when it is not done yet and wants to be called again. */
    public function drop(Own $base, float $until): bool;

    /**
     * Size, rows or keys, and open connections, in one pass. What cannot be told is null.
     *
     * @param  list<Own>  $bases
     * @param  array<string, array{things: int|null, mark: string|null}>  $before  what was measured last, by id
     * @return array<string, array{size: int|null, things: int|null, connections: int|null, mark?: string|null}>
     */
    public function measure(array $bases, array $before = []): array;

    /** @return list<array{id: string, from: string, program: string, state: string, since: int|null, what: string, reads: bool, ends: bool}> */
    public function people(Own $base): array;

    /** Ends one connection, if it really is one of this database. */
    public function end(Own $base, string $id): bool;

    /** A second user who may only read, enforced by the host itself. */
    public function reader(Own $base, string $user, #[\SensitiveParameter] string $password): void;

    public function unread(Own $base, string $user): void;
}
