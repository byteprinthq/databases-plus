<?php

declare(strict_types=1);

namespace Databases;

use Databases\Wire\Fault;
use Databases\Wire\Unfit;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use PDOException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Expected, so not for the log of the panel. The message is a sentence for the person. */
final class Trouble extends RuntimeException implements ShouldntReport
{
    /** Mistakes of the database that have a sentence of our own. */
    private const array WORDS = [
        1040 => 'busy', 1203 => 'busy', 1226 => 'busy',
        1044 => 'refused_here', 1142 => 'refused_here', 1143 => 'refused_here', 1227 => 'refused_here', 1370 => 'refused_here', 1410 => 'refused_here',
        1049 => 'refused_here', 1048 => 'empty_not_allowed', 1364 => 'no_default', 1062 => 'twice', 1050 => 'exists', 1060 => 'exists', 1061 => 'exists', 1304 => 'exists', 1359 => 'exists', 1537 => 'exists',
        1217 => 'still_used', 1451 => 'still_used', 1216 => 'nothing_there', 1452 => 'nothing_there',
        1264 => 'wrong_value', 1265 => 'wrong_value', 1292 => 'wrong_value', 1366 => 'wrong_value', 1406 => 'too_long', 3140 => 'wrong_json', 4025 => 'check', 3819 => 'check',
        1064 => 'syntax', 1146 => 'no_table', 1054 => 'no_column', 1273 => 'collation', 1115 => 'collation',
        1205 => 'locked', 1213 => 'locked', 1153 => 'too_big', 1792 => 'reading_only',
        1969 => 'too_slow', 3024 => 'too_slow', 1317 => 'too_slow', 2006 => 'lost', 2013 => 'lost',
    ];

    /** The same for the other kinds: the signs of PostgreSQL, the numbers of MongoDB, the first words of Redis. */
    private const array SIGNS = [
        '53300' => 'busy', '42501' => 'refused_here', '23502' => 'empty_not_allowed', '23505' => 'twice', '42P07' => 'exists', '42710' => 'exists', '42701' => 'exists', '42P06' => 'exists',
        '22P02' => 'wrong_value', '22003' => 'wrong_value', '22007' => 'wrong_value', '22008' => 'wrong_value', '22P05' => 'wrong_value', '22021' => 'wrong_value', '42804' => 'wrong_value', '22001' => 'too_long', '23514' => 'check',
        '42601' => 'syntax', '42P01' => 'no_table', '42703' => 'no_column', '55P03' => 'locked', '40P01' => 'locked', '40001' => 'locked', '25006' => 'reading_only', '57014' => 'too_slow', '57P01' => 'lost', '57P03' => 'busy',
        '53100' => 'host_full', '53200' => 'host_full', '2BP01' => 'still_needed', '3D000' => 'base_gone', '25P02' => 'refused',
        '13' => 'refused_here', '11000' => 'twice', '121' => 'check', '26' => 'no_collection', '48' => 'exists', '50' => 'too_slow', '10334' => 'too_big', '11601' => 'too_slow', '10107' => 'host_not_primary', '9' => 'syntax', '2' => 'refused',
        'NOPERM' => 'refused_here', 'WRONGTYPE' => 'wrong_type', 'OOM' => 'host_full', 'READONLY' => 'host_not_primary', 'MISCONF' => 'host_full', 'BUSY' => 'busy', 'LOADING' => 'busy',
    ];

    /** What the driver says when no answer came. */
    public const array LOST = [2006, 2013];

    /**
     * @param  array<string, bool|string>  $about  for the page: "locked_out", "field" (the column it is about), "why" (our word for the
     *                                             mistake) and "details" (what the database said); for tasks: "lost" and "halts"
     */
    public function __construct(string $message, public readonly int $status = 422, public readonly array $about = [])
    {
        parent::__construct($message);
    }

    /**
     * @param  array<string, string|int>  $values
     * @param  array<string, bool|string>  $about
     */
    public static function say(string $key, array $values = [], int $status = 422, array $about = []): self
    {
        return new self(Rules::say($key, $values), $status, $about);
    }

    public static function code(Throwable $error): int
    {
        return $error instanceof PDOException ? (int) ($error->errorInfo[1] ?? $error->getCode()) : 0;
    }

    /** What the database said, for people. Its own sentence never holds a password; addresses are left out. */
    public static function from(Throwable $error): self
    {
        if ($error instanceof self) {
            return $error;
        }
        if ($error instanceof HttpExceptionInterface) {
            return new self($error->getMessage(), $error->getStatusCode());
        }
        if ($error instanceof Unfit) {
            return self::say("unfit_$error->what");
        }
        if ($error instanceof Fault) {
            return self::wire($error);
        }
        if (! $error instanceof PDOException) {
            report($error);

            return self::say('unknown', status: 500);
        }
        $code = self::code($error);
        $theirs = trim((string) preg_replace('/^SQLSTATE\[\w+\](?: \[\d+\])?:?\s*(?:[^:]{0,60}: )?(?:\d+ )?/', '', $error->getMessage()));
        $theirs = mb_strimwidth(mb_scrub($theirs), 0, 600, '…');
        $key = self::WORDS[$code] ?? 'refused';
        $about = ['why' => $key, 'details' => $theirs];
        // "… for column `base`.`table`.`name` at row 1", "… for column 'name'", "FOREIGN KEY (`name`)"
        if (preg_match('/(?:column|field) \'?(?:`(?:[^`]|``)+`\.){0,2}`?((?:[^`\']|``)+)[`\']/i', $theirs, $found) === 1 || preg_match('/FOREIGN KEY \(`((?:[^`]|``)+)`\)/', $theirs, $found) === 1) {
            $about['field'] = str_replace('``', '`', $found[1]);
        }

        return self::say($key, about: $about);
    }

    private static function wire(Fault $fault): self
    {
        if ($fault->kind !== 'said') {
            return self::say("wire_$fault->kind", about: array_filter(['why' => "wire_$fault->kind", 'details' => $fault->theirs, 'locked_out' => $fault->kind === 'signin'], fn (bool|string $one): bool => $one !== '' && $one !== false));
        }
        $key = match ($fault->sign) {
            // One sign for both ends of a link between two tables.
            '23503' => str_contains($fault->more['detail'] ?? '', 'still referenced') ? 'still_used' : 'nothing_there',
            default => self::SIGNS[$fault->sign] ?? 'refused',
        };
        $about = ['why' => $key, 'details' => trim($fault->theirs.' '.($fault->more['detail'] ?? '').' '.($fault->more['hint'] ?? ''))];
        if (isset($fault->more['column'])) {
            $about['field'] = $fault->more['column'];
        }

        return self::say($key, about: $about);
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage()] + array_intersect_key($this->about, ['locked_out' => 1, 'field' => 1, 'why' => 1, 'details' => 1]), $this->status);
    }
}
