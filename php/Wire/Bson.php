<?php

declare(strict_types=1);

namespace Databases\Wire;

use DateTimeImmutable;
use DateTimeZone;
use stdClass;

/**
 * Documents of MongoDB. Read, they are what MongoDB calls Extended JSON: a document is a stdClass, because in a PHP array the key "0"
 * would turn into a number, and a value JSON has no word for is a small document such as {"$oid": "…"}. Nothing is lost on the way there
 * and back: a whole number of 32 bits is an int, one of 64 bits {"$numberLong": "…"}, one with a point a float.
 *
 * Given as PHP arrays, the keys are taken as they are; that is how our own commands are written.
 */
final class Bson
{
    /** As deep as MongoDB itself allows. */
    private const int DEPTH = 100;

    public const int LARGEST = 16 * 1024 * 1024;

    /** @param list<string> $raw arrays of these names keep their documents as they came */
    public static function decode(string $bytes, array $raw = []): stdClass
    {
        $at = 0;
        $document = self::document($bytes, $at, strlen($bytes), 0, false, $raw);
        if ($at !== strlen($bytes)) {
            throw new Fault('not_it');
        }

        return $document;
    }

    /** @param list<string> $raw */
    private static function document(string $bytes, int &$at, int $end, int $depth, bool $list, array $raw, bool $keep = false): stdClass|array
    {
        if ($depth > self::DEPTH + 20 || $at + 5 > $end) {
            throw new Fault('not_it');
        }
        $size = unpack('V', $bytes, $at)[1];
        if ($size < 5 || $at + $size > $end || $bytes[$at + $size - 1] !== "\0") {
            throw new Fault('not_it');
        }
        $stop = $at + $size - 1;
        $at += 4;
        $result = $list ? [] : new stdClass;
        while ($at < $stop) {
            $type = ord($bytes[$at++]);
            $name = self::word($bytes, $at, $stop);
            if ($keep && $type === 3) {
                $length = $at + 4 <= $stop ? unpack('V', $bytes, $at)[1] : 0;
                if ($length < 5 || $at + $length > $stop) {
                    throw new Fault('not_it');
                }
                $value = new Raw(substr($bytes, $at, $length));
                $at += $length;
            } else {
                $value = self::value($bytes, $at, $stop, $type, $depth, $raw, $type === 4 && in_array($name, $raw, true));
            }
            if ($list) {
                $result[] = $value;
            } else {
                if ($name !== '' && $name[0] === "\0") {
                    throw new Fault('not_it');
                }
                $result->{$name} = $value;
            }
        }
        $at++;

        return $result;
    }

    private static function word(string $bytes, int &$at, int $stop): string
    {
        $end = strpos($bytes, "\0", $at);
        if ($end === false || $end >= $stop) {
            throw new Fault('not_it');
        }
        $word = substr($bytes, $at, $end - $at);
        $at = $end + 1;

        return $word;
    }

    private static function take(string $bytes, int &$at, int $stop, int $size): string
    {
        if ($size < 0 || $at + $size > $stop) {
            throw new Fault('not_it');
        }
        $got = substr($bytes, $at, $size);
        $at += $size;

        return $got;
    }

    private static function text(string $bytes, int &$at, int $stop): string
    {
        $size = unpack('V', self::take($bytes, $at, $stop, 4))[1];
        if ($size < 1) {
            throw new Fault('not_it');
        }

        return substr(self::take($bytes, $at, $stop, $size), 0, -1);
    }

    /** @param list<string> $raw */
    private static function value(string $bytes, int &$at, int $stop, int $type, int $depth, array $raw, bool $keep): mixed
    {
        switch ($type) {
            case 0x01:
                $number = unpack('e', self::take($bytes, $at, $stop, 8))[1];

                return is_finite($number) ? $number : self::one('$numberDouble', is_nan($number) ? 'NaN' : ($number > 0 ? 'Infinity' : '-Infinity'));
            case 0x02:
                return self::text($bytes, $at, $stop);
            case 0x03: case 0x04:
                return self::document($bytes, $at, $stop, $depth + 1, $type === 0x04, $raw, $keep);
            case 0x05:
                $size = unpack('V', self::take($bytes, $at, $stop, 4))[1];
                $kind = bin2hex(self::take($bytes, $at, $stop, 1));

                return self::one('$binary', (object) ['base64' => base64_encode(self::take($bytes, $at, $stop, $size)), 'subType' => $kind]);
            case 0x06:
                return self::one('$undefined', true);
            case 0x07:
                return self::one('$oid', bin2hex(self::take($bytes, $at, $stop, 12)));
            case 0x08:
                return self::take($bytes, $at, $stop, 1) !== "\0";
            case 0x09:
                return self::one('$date', self::date(unpack('P', self::take($bytes, $at, $stop, 8))[1]));
            case 0x0A:
                return null;
            case 0x0B:
                return self::one('$regularExpression', (object) ['pattern' => self::word($bytes, $at, $stop), 'options' => self::word($bytes, $at, $stop)]);
            case 0x0C:
                return self::one('$dbPointer', (object) ['$ref' => self::text($bytes, $at, $stop), '$id' => self::one('$oid', bin2hex(self::take($bytes, $at, $stop, 12)))]);
            case 0x0D:
                return self::one('$code', self::text($bytes, $at, $stop));
            case 0x0E:
                return self::one('$symbol', self::text($bytes, $at, $stop));
            case 0x0F:
                self::take($bytes, $at, $stop, 4);
                $code = self::text($bytes, $at, $stop);

                return (object) ['$code' => $code, '$scope' => self::document($bytes, $at, $stop, $depth + 1, false, [])];
            case 0x10:
                return unpack('l', pack('l', unpack('V', self::take($bytes, $at, $stop, 4))[1]))[1];
            case 0x11:
                $two = unpack('Vi/Vt', self::take($bytes, $at, $stop, 8));

                return self::one('$timestamp', (object) ['t' => $two['t'], 'i' => $two['i']]);
            case 0x12:
                return self::one('$numberLong', (string) unpack('P', self::take($bytes, $at, $stop, 8))[1]);
            case 0x13:
                return self::one('$numberDecimal', self::decimal(self::take($bytes, $at, $stop, 16)));
            case 0xFF:
                return self::one('$minKey', 1);
            case 0x7F:
                return self::one('$maxKey', 1);
        }
        throw new Fault('not_it');
    }

    private static function one(string $name, mixed $value): stdClass
    {
        $one = new stdClass;
        $one->{$name} = $value;

        return $one;
    }

    private static function date(int $ms): string|stdClass
    {
        // Years people write. Everything else stays a number, so that it comes back as it was.
        if ($ms < 0 || $ms > 253402300799999) {
            return self::one('$numberLong', (string) $ms);
        }

        return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)).($ms % 1000 === 0 ? '' : sprintf('.%03d', $ms % 1000)).'Z';
    }

    private static function decimal(string $bytes): string
    {
        ['l' => $low, 'h' => $high] = unpack('Pl/Ph', $bytes);
        $sign = $high < 0 ? '-' : '';
        $five = ($high >> 58) & 0x1F;
        if ($five === 0x1F) {
            return 'NaN';
        }
        if ($five === 0x1E) {
            return $sign.'Infinity';
        }
        if (($five >> 3) === 3) {
            // More digits than allowed: by the rules of the format that is a zero.
            $power = ($high >> 47) & 0x3FFF;
            $digits = '0';
        } else {
            $power = ($high >> 49) & 0x3FFF;
            $digits = bcadd(bcmul((string) ($high & 0x1FFFFFFFFFFFF), '18446744073709551616', 0), sprintf('%u', $low), 0);
            if (strlen($digits) > 34) {
                $digits = '0';
            }
        }
        $power -= 6176;
        $shift = $power + strlen($digits) - 1;
        if ($power <= 0 && $shift >= -6) {
            if ($power === 0) {
                return $sign.$digits;
            }
            $digits = str_pad($digits, 1 - $power, '0', STR_PAD_LEFT);

            return $sign.substr($digits, 0, $power).'.'.substr($digits, $power);
        }

        return $sign.$digits[0].(strlen($digits) > 1 ? '.'.substr($digits, 1) : '').'E'.($shift >= 0 ? '+' : '').$shift;
    }

    private static function undecimal(string $text): string
    {
        if (preg_match('/^([+-]?)(?:(inf(?:inity)?)|(nan)|(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:e([+-]?\d{1,6}))?)$/Di', trim($text), $found, PREG_UNMATCHED_AS_NULL) !== 1) {
            throw new Unfit('decimal');
        }
        $sign = $found[1] === '-' ? PHP_INT_MIN : 0;
        if ($found[2] !== null) {
            return pack('PP', 0, $sign | 0x7800000000000000);
        }
        if ($found[3] !== null) {
            return pack('PP', 0, 0x7C00000000000000);
        }
        $rest = $found[5] ?? $found[6] ?? '';
        $digits = ltrim(($found[4] ?? '').$rest, '0');
        $power = (int) ($found[7] ?? 0) - strlen($rest);
        while (strlen($digits) > 34 && str_ends_with($digits, '0')) {
            $digits = substr($digits, 0, -1);
            $power++;
        }
        while ($power > 6111 && $digits !== '' && strlen($digits) < 34) {
            $digits .= '0';
            $power--;
        }
        while ($power < -6176 && str_ends_with($digits, '0')) {
            $digits = substr($digits, 0, -1);
            $power++;
        }
        if ($digits === '') {
            $digits = '0';
            $power = max(-6176, min(6111, $power));
        }
        if (strlen($digits) > 34 || $power > 6111 || $power < -6176) {
            throw new Unfit('decimal');
        }
        $high = (int) bcdiv($digits, '18446744073709551616', 0);
        $low = bcmod($digits, '18446744073709551616', 0);
        $low = bccomp($low, '9223372036854775807') > 0 ? (int) bcsub($low, '18446744073709551616', 0) : (int) $low;

        return pack('PP', $low, $sign | (($power + 6176) << 49) | $high);
    }

    /** @param array<mixed>|stdClass $document */
    public static function encode(array|stdClass $document, int $depth = 0): string
    {
        if ($depth > self::DEPTH) {
            throw new Unfit('deep');
        }
        $body = '';
        foreach ($document as $name => $value) {
            $name = (string) $name;
            if (str_contains($name, "\0") || ! mb_check_encoding($name, 'UTF-8')) {
                throw new Unfit('name');
            }
            [$type, $bytes] = self::typed($value, $depth);
            $body .= chr($type).$name."\0".$bytes;
        }

        return pack('V', strlen($body) + 5).$body."\0";
    }

    private static function string(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new Unfit('text');
        }

        return pack('V', strlen($text) + 1).$text."\0";
    }

    /** @return array{int, string} */
    private static function typed(mixed $value, int $depth): array
    {
        return match (true) {
            $value === null => [0x0A, ''],
            is_bool($value) => [0x08, $value ? "\1" : "\0"],
            is_int($value) => $value >= -2147483648 && $value <= 2147483647 ? [0x10, pack('V', $value & 0xFFFFFFFF)] : [0x12, pack('P', $value)],
            is_float($value) => [0x01, pack('e', $value)],
            is_string($value) => [0x02, self::string($value)],
            $value instanceof Raw => [0x03, $value->bytes],
            is_array($value) => [array_is_list($value) ? 0x04 : 0x03, self::encode($value, $depth + 1)],
            $value instanceof stdClass => self::special($value, $depth) ?? [0x03, self::encode($value, $depth + 1)],
            default => throw new Unfit('value'),
        };
    }

    /** A document whose first key says that it is something else. @return array{int, string}|null */
    private static function special(stdClass $value, int $depth): ?array
    {
        $first = array_key_first(get_object_vars($value));
        if (! is_string($first) || ! str_starts_with($first, '$')) {
            return null;
        }
        $is = $value->{$first};
        $keys = count(get_object_vars($value));
        $good = $keys === 1;
        $has = fn (string $a, string $b): bool => $good && $is instanceof stdClass && count(get_object_vars($is)) === 2 && isset($is->{$a}, $is->{$b});
        $whole = fn (mixed $text): bool => is_string($text) && preg_match('/^-?\d{1,19}$/D', $text) === 1 && bccomp($text, (string) PHP_INT_MAX) <= 0 && bccomp($text, (string) PHP_INT_MIN) >= 0;
        switch ($first) {
            case '$oid':
                return $good && is_string($is) && preg_match('/^[0-9a-f]{24}$/Di', $is) === 1 ? [0x07, (string) hex2bin($is)] : throw new Unfit('oid');
            case '$numberLong':
                return $good && $whole($is) ? [0x12, pack('P', (int) $is)] : throw new Unfit('number');
            case '$numberInt':
                return $good && $whole($is) && abs((int) $is) <= 2147483648 && (int) $is !== 2147483648 ? [0x10, pack('V', (int) $is & 0xFFFFFFFF)] : throw new Unfit('number');
            case '$numberDouble':
                $number = match (true) {
                    $is === 'Infinity' => INF, $is === '-Infinity' => -INF, $is === 'NaN' => NAN,
                    is_string($is) && is_numeric($is) => (float) $is, default => throw new Unfit('number'),
                };

                return $good ? [0x01, pack('e', $number)] : throw new Unfit('number');
            case '$numberDecimal':
                return $good && is_string($is) ? [0x13, self::undecimal($is)] : throw new Unfit('decimal');
            case '$date':
                if ($good && $is instanceof stdClass && $whole($is->{'$numberLong'} ?? null)) {
                    return [0x09, pack('P', (int) $is->{'$numberLong'})];
                }

                return $good && is_string($is) ? [0x09, pack('P', self::undate($is))] : throw new Unfit('date');
            case '$binary':
                $bytes = $has('base64', 'subType') && is_string($is->base64) ? base64_decode($is->base64, true) : false;
                if ($bytes === false || ! is_string($is->subType) || preg_match('/^[0-9a-f]{1,2}$/Di', $is->subType) !== 1) {
                    throw new Unfit('binary');
                }

                return [0x05, pack('V', strlen($bytes)).chr((int) hexdec($is->subType)).$bytes];
            case '$regularExpression':
                if (! $has('pattern', 'options') || ! is_string($is->pattern) || ! is_string($is->options) || str_contains($is->pattern.$is->options, "\0")) {
                    throw new Unfit('value');
                }

                return [0x0B, $is->pattern."\0".$is->options."\0"];
            case '$timestamp':
                return $has('t', 'i') && is_int($is->t) && is_int($is->i) ? [0x11, pack('VV', $is->i, $is->t)] : throw new Unfit('value');
            case '$symbol':
                return $good && is_string($is) ? [0x0E, self::string($is)] : throw new Unfit('value');
            case '$dbPointer':
                return $has('$ref', '$id') && is_string($is->{'$ref'}) && preg_match('/^[0-9a-f]{24}$/Di', (string) ($is->{'$id'}->{'$oid'} ?? '')) === 1 ? [0x0C, self::string($is->{'$ref'}).hex2bin($is->{'$id'}->{'$oid'})] : throw new Unfit('value');
            case '$undefined':
                return [0x06, ''];
            case '$minKey':
                return [0xFF, ''];
            case '$maxKey':
                return [0x7F, ''];
            case '$code':
                if (! is_string($is)) {
                    throw new Unfit('value');
                }
                if ($keys === 1) {
                    return [0x0D, self::string($is)];
                }
                if ($keys !== 2 || ! ($value->{'$scope'} ?? null) instanceof stdClass) {
                    throw new Unfit('value');
                }
                $both = self::string($is).self::encode($value->{'$scope'}, $depth + 1);

                return [0x0F, pack('V', strlen($both) + 4).$both];
        }

        return null;
    }

    /** Milliseconds since 1970. */
    private static function undate(string $text): int
    {
        if (preg_match('/^\d{4}-\d\d-\d\d(?:[T ]\d\d:\d\d(?::\d\d(?:\.(\d{1,9}))?)?(?:Z|[+-]\d\d:?\d\d)?)?$/D', $text, $found) !== 1) {
            throw new Unfit('date');
        }
        $date = date_create_immutable((string) preg_replace('/\.\d+/', '', $text), new DateTimeZone('UTC'));
        // "2026-02-31" would quietly become the 3rd of March.
        if (! $date instanceof DateTimeImmutable || ! str_starts_with($date->format('Y-m-d'), substr($text, 0, 10))) {
            throw new Unfit('date');
        }

        return $date->getTimestamp() * 1000 + (int) str_pad(substr($found[1] ?? '0', 0, 3), 3, '0');
    }

    public static function json(mixed $value, bool $pretty = false): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | ($pretty ? JSON_PRETTY_PRINT : 0), 512);
    }

    /** What a person wrote, as a document. */
    public static function unjson(string $text): mixed
    {
        $value = json_decode($text, false, self::DEPTH + 5);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Unfit('json');
        }

        return $value;
    }

    /** Whether a stored document has names of its own that our JSON would take for something else. It can be looked at, not changed. */
    public static function strange(mixed $value, string $bytes): bool
    {
        return $value instanceof stdClass && self::encode($value) !== $bytes;
    }
}
