<?php

declare(strict_types=1);

namespace Databases;

use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Models\Server;

/** With a server go its databases of our kinds. What cannot be reached now is tried again every hour and shown to the administrator. */
final readonly class ClearsServer implements DeletesServers
{
    public function __construct(private DeletesServers $inner) {}

    public function withForce(bool $bool = true): self
    {
        $this->inner->withForce($bool);

        return $this;
    }

    public function delete(Server $server): void
    {
        $ours = Own::query()->where('server_id', $server->id)->pluck('id');
        $this->inner->delete($server);
        $until = microtime(true) + 15;
        foreach (Own::query()->with('host')->whereKey($ours)->get() as $own) {
            $own->forceFill(['leaving_at' => $own->leaving_at ?? now()])->save();
            if (microtime(true) < $until) {
                rescue(fn () => Making::remove($own, 5));
            }
        }
    }
}
