<?php

declare(strict_types=1);

namespace Databases\Wire;

use RuntimeException;

/** Something a person wrote cannot be stored like that. Nothing was sent. */
final class Unfit extends RuntimeException
{
    public function __construct(public readonly string $what)
    {
        parent::__construct($what);
    }
}
