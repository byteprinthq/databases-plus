<?php

declare(strict_types=1);

namespace Databases;

use Closure;
use Illuminate\Http\Request;
use Pterodactyl\Models\User;
use Symfony\Component\HttpFoundation\Response;

/** The panel sets the language of a person for its pages, but not for its API and not for work in the background. */
final class Language
{
    public function handle(Request $request, Closure $next): Response
    {
        return self::of($request->user(), fn (): Response => $next($request));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function of(?User $user, Closure $work): mixed
    {
        $before = app()->getLocale();
        app()->setLocale($user->language ?? $before);
        try {
            return $work();
        } finally {
            app()->setLocale($before);
        }
    }
}
