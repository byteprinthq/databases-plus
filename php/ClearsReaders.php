<?php

declare(strict_types=1);

namespace Databases;

use Pterodactyl\Contracts\Databases\DeletesDatabases;
use Pterodactyl\Models\Database;

/** The panel removes a database and its user. The users who only read, and the copies, are ours to clear away. */
final readonly class ClearsReaders implements DeletesDatabases
{
    public function __construct(private DeletesDatabases $inner) {}

    public function delete(Database $database): ?bool
    {
        $copies = Copies::of(Base::from($database))->pluck('id')->all();
        // In here Left::note() is asked, in the moment the panel forgets the database. When a whole server goes, that was before.
        $gone = $this->inner->delete($database);
        Left::query()->where('database_id', $database->id)->whereNotNull('name')->delete();
        foreach (Left::query()->where('database_id', $database->id)->get() as $left) {
            // What does not work now is tried again every hour, see Rounds.
            rescue(fn () => $left->clear(5), report: false);
        }
        Copies::erase($copies);

        return $gone;
    }
}
