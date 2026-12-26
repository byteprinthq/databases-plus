<?php

declare(strict_types=1);

namespace Databases;

use Pterodactyl\Contracts\Databases\DeploysServerDatabases;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Server;

/** The panel counts only its own databases when people make one. Ours take a place as well. */
final readonly class CountsAll implements DeploysServerDatabases
{
    public function __construct(private DeploysServerDatabases $inner) {}

    public function deploy(Server $server, array $input): Database
    {
        return Making::within($server, fn (): Database => $this->inner->deploy($server, $input));
    }
}
