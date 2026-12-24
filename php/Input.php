<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * What was sent, letter by letter. Laravel trims every text on the way in and turns empty ones into null, which is right for a form
 * and wrong for data: " a" is another table than "a", and an empty text is not NULL.
 */
final class Input
{
    /**
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, mixed>
     */
    public static function read(Request $request, array $rules): array
    {
        if ($request->isMethod('GET')) {
            parse_str((string) $request->server('QUERY_STRING'), $sent);
            if (is_string($sent['key'] ?? null)) {
                $sent['key'] = json_decode($sent['key'], true);
            }
        } else {
            $sent = json_decode($request->getContent(), true);
        }

        return Validator::make(is_array($sent) ? $sent : [], $rules)->validate();
    }
}
