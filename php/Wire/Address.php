<?php

declare(strict_types=1);

namespace Databases\Wire;

/** Where a database answers. With an ip, only that one is called, whatever the name says by now. */
final readonly class Address
{
    /** @param 'off'|'on'|'strict' $tls "on" encrypts, "strict" also looks whether it is the right host */
    public function __construct(public string $host, public int $port, public string $tls = 'off', public ?string $ca = null, public ?string $ip = null) {}

    public function to(): string
    {
        $where = $this->ip ?? $this->host;

        return 'tcp://'.(filter_var($where, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? "[$where]" : $where).':'.$this->port;
    }
}
