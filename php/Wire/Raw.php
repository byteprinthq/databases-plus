<?php

declare(strict_types=1);

namespace Databases\Wire;

/** A document exactly as the database wrote it, byte for byte. */
final readonly class Raw
{
    public function __construct(public string $bytes) {}

    public function read(): \stdClass
    {
        return Bson::decode($this->bytes);
    }

    /** The same after every reading: whoever changed something in between has another one. */
    public function mark(): string
    {
        return hash('sha256', $this->bytes);
    }
}
