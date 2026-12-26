<?php

declare(strict_types=1);

namespace Databases\Wire;

use RuntimeException;

/**
 * What went wrong between us and a database, in one word: "unknown_name", "refused", "silent", "tls", "tls_missing", "signin", "signin_kind",
 * "not_it" (something else answers there), "too_large", "lost", or "said" when the database itself said no. Then its code and its sentence
 * are here as well. A text of the other side is never trusted: it is cut and cleaned before it gets here.
 */
final class Fault extends RuntimeException
{
    /** @param array<string, string> $more fields of the answer, such as the column it is about */
    public function __construct(public readonly string $kind, public readonly string $theirs = '', public readonly string $sign = '', public readonly array $more = [])
    {
        parent::__construct($theirs === '' ? $kind : "$kind: $theirs");
    }

    /** Whether nothing is known about how it ended. */
    public function open(): bool
    {
        return in_array($this->kind, ['silent', 'lost', 'too_large', 'not_it'], true);
    }

    public static function clean(string $text): string
    {
        return mb_strimwidth(trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', mb_scrub(substr($text, 0, 4000), 'UTF-8'))), 0, 600, '…');
    }
}
