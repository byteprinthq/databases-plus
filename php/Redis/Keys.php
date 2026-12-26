<?php

declare(strict_types=1);

namespace Databases\Redis;

use Databases\Base;
use Databases\Engines\Redis as Engine;
use Databases\Own;
use Databases\Rules;
use Databases\Trouble;
use Databases\Wire\Fault;
use Databases\Wire\Redis;

/**
 * Keys of one database. Its own user reads and writes them. Only looking for names goes through the administrator of the host, because
 * SCAN shows everything there is: the names of others are left out here and reach nobody.
 */
final class Keys
{
    private const int EDITED = 1024 * 1024;

    private const int PER = 100;

    /** Of a console: what changes nothing but would still be more than an answer. */
    private const array NEVER = ['SUBSCRIBE', 'PSUBSCRIBE', 'SSUBSCRIBE', 'MONITOR', 'MULTI', 'EXEC', 'WATCH', 'BLPOP', 'BRPOP', 'BLMOVE', 'BRPOPLPUSH', 'BZPOPMIN', 'BZPOPMAX', 'BLMPOP', 'BZMPOP', 'AUTH', 'HELLO', 'RESET', 'QUIT', 'CLIENT', 'SELECT'];

    private readonly Own $own;

    private ?Redis $wire = null;

    private ?Redis $admin = null;

    private readonly string $prefix;

    public function __construct(Base $base)
    {
        $this->own = $base->own ?? throw Trouble::say('other_kind');
        $this->prefix = $this->own->prefix();
    }

    private function wire(): Redis
    {
        return $this->wire ??= Engine::as($this->own, max(3, Rules::number('seconds')));
    }

    private function admin(): Redis
    {
        $engine = $this->own->host->engine();

        return $this->admin ??= $engine instanceof Engine ? $engine->admin() : throw Trouble::say('other_kind');
    }

    /** A name as the browser hands it back: names may hold any bytes. */
    public static function code(string $name): string
    {
        return rtrim(strtr(base64_encode($name), '+/', '-_'), '=');
    }

    public static function plain(string $code): string
    {
        $name = preg_match('/^[A-Za-z0-9_-]*$/D', $code) === 1 ? base64_decode(strtr($code, '-_', '+/'), true) : false;

        return $name === false ? throw Trouble::say('wrong_key') : $name;
    }

    /** A value for the page: as it is when it is text, otherwise in hex. @return array{text: string, hex: bool, size: int, cut: bool} */
    private static function shown(string $value, int $most): array
    {
        $size = strlen($value);
        $part = $size > $most ? substr($value, 0, $most) : $value;
        $text = $size > $most ? mb_strcut($part, 0, $most, 'UTF-8') : $part;
        $hex = ! mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0");

        return ['text' => $hex ? bin2hex(substr($part, 0, intdiv($most, 2))) : $text, 'hex' => $hex, 'size' => $size, 'cut' => $size > $most];
    }

    public static function given(string $text, bool $hex): string
    {
        if (! $hex) {
            return $text;
        }

        return preg_match('/^(?:[0-9a-f]{2})*$/Di', $text) === 1 ? (string) hex2bin($text) : throw Trouble::say('hex_needed');
    }

    /** @return array{keys: list<array<string, mixed>>, at: string|null} */
    public function list(string $find, ?string $type, string $at): array
    {
        $match = addcslashes($this->prefix, '*?[]\\').($find === '' ? '*' : (strpbrk($find, '*?[') !== false ? $find : '*'.addcslashes($find, '*?[]\\').'*'));
        $names = [];
        $until = microtime(true) + 1.5;
        do {
            [$at, $found] = $this->admin()->run('SCAN', $at, 'MATCH', $match, 'COUNT', 1000, ...($type === null ? [] : ['TYPE', $type]));
            foreach ($found as $name) {
                // Whatever pattern was typed, only our own.
                if (str_starts_with($name, $this->prefix)) {
                    $names[$name] = true;
                }
            }
        } while ($at !== '0' && count($names) < self::PER && microtime(true) < $until);
        $names = array_map(strval(...), array_keys($names));
        sort($names);
        $keys = [];
        foreach (array_chunk($names, 200) as $part) {
            $about = $this->admin()->many(array_merge(...array_map(fn (string $name): array => [['TYPE', $name], ['PTTL', $name], ['MEMORY', 'USAGE', $name, 'SAMPLES', 1]], $part)));
            foreach ($part as $n => $name) {
                if ($about[$n * 3] !== 'none') {
                    $short = substr($name, strlen($this->prefix));
                    $keys[] = ['id' => self::code($short), 'name' => mb_scrub($short, 'UTF-8'), 'type' => is_string($about[$n * 3]) ? $about[$n * 3] : '', 'left' => is_int($about[$n * 3 + 1]) && $about[$n * 3 + 1] >= 0 ? $about[$n * 3 + 1] : null, 'size' => is_int($about[$n * 3 + 2]) ? $about[$n * 3 + 2] : null];
                }
            }
        }

        return ['keys' => $keys, 'at' => $at === '0' ? null : $at];
    }

    /** @return array<string, mixed> */
    public function read(string $short, string $at): array
    {
        $key = $this->prefix.$short;
        [$type, $left] = $this->wire()->many([['TYPE', $key], ['PTTL', $key]]);
        if ($type instanceof Fault) {
            throw $type;
        }
        $item = function (?string $name, string $value): array {
            return ['name' => $name === null ? null : self::shown($name, 1000), 'id' => $name === null ? null : self::code($name), 'value' => self::shown($value, 2000), 'mark' => hash('sha256', $value)];
        };
        $next = null;
        $count = null;
        $items = [];
        $whole = null;
        $from = ctype_digit($at) ? (int) $at : 0;
        switch ($type) {
            case 'none':
                throw Trouble::say('key_gone', status: 404);
            case 'string':
                $count = (int) $this->wire()->run('STRLEN', $key);
                $value = (string) ($count > self::EDITED ? $this->wire()->run('GETRANGE', $key, 0, 65535) : $this->wire()->run('GET', $key));
                $whole = ['size' => $count, 'cut' => $count > self::EDITED] + self::shown($value, self::EDITED * 2) + ['mark' => hash('sha256', $value)];
                break;
            case 'list':
                $count = (int) $this->wire()->run('LLEN', $key);
                foreach ($this->wire()->run('LRANGE', $key, $from, $from + self::PER - 1) as $n => $value) {
                    $items[] = ['place' => $from + $n] + $item(null, $value);
                }
                $next = $from + self::PER < $count ? (string) ($from + self::PER) : null;
                break;
            case 'hash': case 'set':
                $count = (int) $this->wire()->run($type === 'hash' ? 'HLEN' : 'SCARD', $key);
                $at = ctype_digit($at) ? $at : '0';
                do {
                    [$at, $found] = $this->wire()->run($type === 'hash' ? 'HSCAN' : 'SSCAN', $key, $at, 'COUNT', self::PER);
                    foreach (array_chunk($found, $type === 'hash' ? 2 : 1) as $one) {
                        $items[] = $type === 'hash' ? $item($one[0], $one[1]) : $item($one[0], $one[0]);
                    }
                } while ($at !== '0' && count($items) < self::PER);
                $next = $at === '0' ? null : $at;
                break;
            case 'zset':
                $count = (int) $this->wire()->run('ZCARD', $key);
                foreach (array_chunk($this->wire()->run('ZRANGE', $key, $from, $from + self::PER - 1, 'WITHSCORES'), 2) as [$name, $score]) {
                    $items[] = $item($name, $score);
                }
                $next = $from + self::PER < $count ? (string) ($from + self::PER) : null;
                break;
            case 'stream':
                $count = (int) $this->wire()->run('XLEN', $key);
                $start = preg_match('/^\d+-\d+$/D', $at) === 1 ? "($at" : '-';
                $found = $this->wire()->run('XRANGE', $key, $start, '+', 'COUNT', self::PER);
                foreach ($found as [$id, $pairs]) {
                    $items[] = $item($id, json_encode(array_map(fn (array $one): array => [mb_scrub($one[0], 'UTF-8'), mb_scrub($one[1] ?? '', 'UTF-8')], array_chunk($pairs, 2)), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                }
                $next = count($found) === self::PER ? $found[self::PER - 1][0] : null;
                break;
        }

        return ['type' => $type, 'left' => is_int($left) && $left >= 0 ? $left : null, 'count' => $count, 'items' => $items, 'at' => $next, 'whole' => $whole, 'known' => in_array($type, ['string', 'list', 'hash', 'set', 'zset', 'stream'], true)];
    }

    /**
     * One change of one key. Where something is replaced, the page says what it saw, and a change of somebody else in between is noticed:
     * the key is watched until it is written.
     *
     * @param  array{do: string, type?: string, name?: string, value?: string, hex?: bool, place?: int, mark?: string, to?: string, seconds?: int|null, id?: string}  $want
     */
    public function change(string $short, array $want): void
    {
        if ($short === '') {
            throw Trouble::say('key_name');
        }
        $key = $this->prefix.$short;
        $hex = $want['hex'] ?? false;
        $value = self::given($want['value'] ?? '', $hex);
        // A field that is there comes back by its code; a new one is typed.
        $name = isset($want['id']) ? self::plain($want['id']) : ($want['name'] ?? '');
        $mark = $want['mark'] ?? null;
        $wire = $this->wire();
        $score = fn (): string => is_numeric($value) || in_array(strtolower($value), ['inf', '-inf', '+inf'], true) ? $value : throw Trouble::say('score_needed');
        $type = $want['type'] ?? '';
        [$look, $do] = match ($want['do']) {
            'new' => [['EXISTS', $key], [match ($type) {
                'string' => ['SET', $key, $value], 'list' => ['RPUSH', $key, $value], 'set' => ['SADD', $key, $value], 'hash' => ['HSET', $key, $name, $value], 'zset' => ['ZADD', $key, $score(), $name], 'stream' => ['XADD', $key, '*', $name, $value],
                default => throw Trouble::say('wrong_input'),
            }]],
            'set' => [['GET', $key], [['SET', $key, $value, 'KEEPTTL']]],
            'put' => match ($type) {
                'list' => isset($want['place']) ? [['LINDEX', $key, $want['place']], [['LSET', $key, $want['place'], $value]]] : [null, [['RPUSH', $key, $value]]],
                'set' => $mark === null ? [null, [['SADD', $key, $value]]] : [['SISMEMBER', $key, $name], [['SREM', $key, $name], ['SADD', $key, $value]]],
                'hash' => [$mark === null ? ['HEXISTS', $key, $name] : ['HGET', $key, $name], [['HSET', $key, $name, $value]]],
                'zset' => [$mark === null ? null : ['ZSCORE', $key, $name], [['ZADD', $key, $score(), $name]]],
                'stream' => [null, [['XADD', $key, '*', $name, $value]]],
                default => throw Trouble::say('wrong_input'),
            },
            'take' => match ($type) {
                // A list has no names, so the one at this place is marked first and then taken out.
                'list' => [['LINDEX', $key, $want['place'] ?? 0], [['LSET', $key, $want['place'] ?? 0, $gone = 'gone:'.bin2hex(random_bytes(16))], ['LREM', $key, 1, $gone]]],
                'set' => [null, [['SREM', $key, $name]]], 'hash' => [['HGET', $key, $name], [['HDEL', $key, $name]]], 'zset' => [null, [['ZREM', $key, $name]]], 'stream' => [null, [['XDEL', $key, $name]]],
                default => throw Trouble::say('wrong_input'),
            },
            'time' => [null, [($want['seconds'] ?? null) === null ? ['PERSIST', $key] : ['EXPIRE', $key, $want['seconds']]]],
            'rename' => [['EXISTS', $this->prefix.($want['to'] ?? '')], [['RENAME', $key, $this->prefix.($want['to'] ?? '')]]],
            default => throw Trouble::say('wrong_input'),
        };
        if ($want['do'] === 'rename' && ($want['to'] ?? '') === '') {
            throw Trouble::say('key_name');
        }
        $wire->run('WATCH', ...$want['do'] === 'rename' ? [$key, $this->prefix.$want['to']] : [$key]);
        if (! in_array($want['do'], ['new', 'rename'], true) && $wire->run('EXISTS', $key) !== 1) {
            throw Trouble::say('key_gone', status: 409);
        }
        if ($look !== null) {
            $now = $wire->run(...$look);
            $free = in_array($look[0], ['EXISTS', 'HEXISTS'], true);
            if ($free && $now !== 0) {
                throw Trouble::say($look[0] === 'EXISTS' ? 'key_there' : 'field_there', status: 409);
            }
            if (! $free && ($look[0] === 'SISMEMBER' ? $now !== 1 : (! is_string($now) || $mark === null || ! hash_equals(hash('sha256', $now), $mark)))) {
                throw Trouble::say('value_changed', status: 409);
            }
        }
        $answers = $wire->many([['MULTI'], ...$do, ['EXEC']]);
        $last = $answers[count($answers) - 1];
        foreach ([...$answers, ...(is_array($last) ? $last : [])] as $one) {
            if ($one instanceof Fault && $one->sign !== 'EXECABORT') {
                throw $one;
            }
        }
        if ($last === null) {
            throw Trouble::say('value_changed', status: 409);
        }
    }

    /** @param list<string> $all names without the prefix */
    public function remove(array $all): int
    {
        return $all === [] ? 0 : (int) $this->wire()->run('UNLINK', ...array_map(fn (string $one): string => $this->prefix.$one, $all));
    }

    /** One line, cut the way redis-cli does. @return list<string> */
    public static function words(string $line): array
    {
        $words = [];
        $at = 0;
        $line = trim($line);
        $end = strlen($line);
        while ($at < $end) {
            if (ctype_space($line[$at])) {
                $at++;

                continue;
            }
            $quote = $line[$at] === '"' || $line[$at] === "'" ? $line[$at++] : '';
            $word = '';
            $closed = $quote === '';
            while ($at < $end) {
                $sign = $line[$at];
                if ($quote === '' ? ctype_space($sign) : $sign === $quote) {
                    $closed = true;
                    $at += $quote === '' ? 0 : 1;
                    break;
                }
                if ($sign === '\\' && $quote === '"' && $at + 1 < $end) {
                    if (preg_match('/\G\\\\x([0-9a-fA-F]{2})/', $line, $found, 0, $at) === 1) {
                        $word .= chr((int) hexdec($found[1]));
                        $at += 4;

                        continue;
                    }
                    $word .= ['n' => "\n", 'r' => "\r", 't' => "\t"][$line[$at + 1]] ?? $line[$at + 1];
                    $at += 2;

                    continue;
                }
                $word .= $sign;
                $at++;
            }
            if (! $closed || ($quote !== '' && $at < $end && ! ctype_space($line[$at]))) {
                throw Trouble::say('open_quote');
            }
            $words[] = $word;
        }

        return $words;
    }

    /**
     * One command, as the user of the database: the host itself refuses what is not allowed. Names get the prefix when it is missing.
     *
     * @return array{ask: array{verb: string, what: string|null}}|array{answer: mixed, ms: int, verb: string, wrote: bool}
     */
    public function command(string $line, bool $sure): array
    {
        $words = self::words($line);
        if ($words === []) {
            throw Trouble::say('nothing_to_run');
        }
        $verb = strtoupper($words[0]);
        if (in_array($verb, self::NEVER, true) || ($verb === 'XREAD' || $verb === 'XREADGROUP') && in_array('BLOCK', array_map(strtoupper(...), $words), true)) {
            throw Trouble::say('forbidden_statement', ['verb' => $verb]);
        }
        $about = $this->admin()->run('COMMAND', 'INFO', $verb)[0] ?? null;
        if (! is_array($about)) {
            throw Trouble::say('no_command', ['verb' => mb_scrub($verb)]);
        }
        $flags = array_map(strval(...), $about[2]);
        // Where the names stand, the host knows best.
        $places = $this->admin()->many([['COMMAND', 'GETKEYS', ...$words]])[0];
        if (is_array($places)) {
            [$first, $last, $step] = [(int) $about[3], (int) $about[4], max(1, (int) $about[5])];
            $last = $last < 0 ? count($words) + $last : $last;
            for ($at = $first; $first > 0 && $at <= $last && $at < count($words); $at += $step) {
                if (! str_starts_with($words[$at], $this->prefix)) {
                    $words[$at] = $this->prefix.$words[$at];
                }
            }
        }
        $reads = in_array('readonly', $flags, true) || in_array($verb, ['PING', 'ECHO', 'TIME'], true);
        if (! $reads && ! $sure) {
            return ['ask' => ['verb' => $verb, 'what' => $words[1] ?? null]];
        }
        $began = microtime(true);
        $answer = $this->wire()->run(...$words);
        $room = 2 << 20;

        return ['answer' => self::told($answer, $room), 'ms' => (int) round((microtime(true) - $began) * 1000), 'verb' => $verb, 'wrote' => ! $reads];
    }

    private static function told(mixed $answer, int &$room): mixed
    {
        if ($answer instanceof Fault) {
            return ['wrong' => $answer->theirs];
        }
        if (is_string($answer)) {
            $shown = self::shown($answer, max(0, min(20_000, $room)));
            $room -= strlen($shown['text']);

            return $shown;
        }
        if (is_array($answer)) {
            $list = [];
            foreach ($answer as $one) {
                if ($room <= 0 || count($list) >= 5000) {
                    return ['list' => $list, 'cut' => count($answer)];
                }
                $room -= 16;
                $list[] = self::told($one, $room);
            }

            return ['list' => $list];
        }

        return $answer;
    }
}
