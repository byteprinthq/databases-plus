<?php

declare(strict_types=1);

namespace Databases\Engines;

use Closure;
use Databases\Trouble;
use Databases\Wire\Fault;
use Throwable;

/**
 * Signing in to a host as its administrator. When the host refuses that, the people of a server can do nothing about it: a new password for
 * their database would not help, and the name the host was given is none of their business.
 */
final class Boss
{
    /**
     * @template T
     *
     * @param  Closure(): T  $enter
     * @return T
     */
    public static function in(Closure $enter): mixed
    {
        try {
            return $enter();
        } catch (Throwable $error) {
            $refused = $error instanceof Fault ? $error->kind === 'signin' : Trouble::code($error) === 1045;
            if (! $refused) {
                throw $error;
            }
            $trouble = Trouble::from($error);
            throw Trouble::say('host_signin', about: ['why' => 'host_signin'] + (auth()->user()?->root_admin ? array_intersect_key($trouble->about, ['details' => 1]) : []));
        }
    }
}
