<?php

declare(strict_types=1);

namespace Databases\Redis;

use Closure;
use Databases\Base;
use Databases\Engines\Redis as Engine;
use Databases\Mover;
use Databases\Own;
use Databases\Trouble;
use Databases\Wire\Fault;
use Databases\Wire\Redis;
use Throwable;

/** All keys of a database as the commands that make them again, in the form "redis-cli --pipe" reads. */
final class Move implements Mover
{
    /** Where the name of a key stands: first behind the word. Nothing else is taken out of a file. */
    private const array TAKES = ['DEL', 'UNLINK', 'SET', 'SETEX', 'PSETEX', 'SETNX', 'APPEND', 'SETRANGE', 'HSET', 'HMSET', 'HSETNX', 'RPUSH', 'LPUSH', 'SADD', 'ZADD', 'XADD', 'XSETID', 'PFADD', 'EXPIRE', 'PEXPIRE', 'EXPIREAT', 'PEXPIREAT', 'HPEXPIREAT', 'HEXPIREAT', 'PERSIST', 'INCRBY', 'SETBIT'];

    private const int BATCH = 4 << 20;

    private readonly Own $own;

    private ?Redis $wire = null;

    private ?Redis $admin = null;

    public function __construct(Base $base)
    {
        $this->own = $base->own ?? throw Trouble::say('other_kind');
    }

    private function wire(): Redis
    {
        return $this->wire ??= Engine::as($this->own, 60);
    }

    private function admin(): Redis
    {
        $engine = $this->own->host->engine();

        return $this->admin ??= $engine instanceof Engine ? $engine->admin() : throw Trouble::say('other_kind');
    }

    /** @param Closure(list<string>): void $each names, some of them maybe twice */
    private function names(Closure $each): void
    {
        $at = '0';
        do {
            [$at, $found] = $this->admin()->run('SCAN', $at, 'MATCH', addcslashes($this->own->prefix(), '*?[]\\').'*', 'COUNT', 1000);
            if ($found !== []) {
                $each($found);
            }
        } while ($at !== '0');
    }

    public function write(Closure $put, Closure $beat, array $want = []): array
    {
        $left = $seen = [];
        $done = 0;
        $say = fn (string|int|float ...$words) => $put(Redis::words($words));
        $say('ECHO', 'zrzur-bloxent 1 '.$this->own->prefix());
        $times = true;
        $this->names(function (array $names) use ($say, $beat, &$left, &$seen, &$done, &$times): void {
            // A name the walk shows twice is written once. Only a short mark of each is kept.
            $names = array_values(array_filter($names, function (string $name) use (&$seen): bool {
                $mark = hash('xxh64', $name, true);

                return isset($seen[$mark]) ? false : $seen[$mark] = true;
            }));
            $about = $names === [] ? [] : $this->wire()->many(array_merge(...array_map(fn (string $name): array => [['TYPE', $name], ['PTTL', $name]], $names)));
            foreach ($names as $n => $key) {
                $type = $about[$n * 2];
                if ($type === 'none') {
                    continue;
                }
                if (! in_array($type, ['string', 'list', 'hash', 'set', 'zset', 'stream'], true)) {
                    if (count($left) < 100) {
                        $left[] = (is_string($type) ? $type : 'key').' '.mb_scrub($key, 'UTF-8');
                    }

                    continue;
                }
                $say('DEL', $key);
                $this->value($key, $type, $say, $times, $left);
                if (is_int($about[$n * 2 + 1]) && $about[$n * 2 + 1] >= 0) {
                    $say('PEXPIREAT', $key, (int) (microtime(true) * 1000) + $about[$n * 2 + 1]);
                }
                $beat(++$done, $done);
            }
        });
        if ($done === 0) {
            throw Trouble::say('nothing_to_write');
        }

        return $left;
    }

    /** @param list<string> $left */
    private function value(string $key, string $type, Closure $say, bool &$times, array &$left): void
    {
        $wire = $this->wire();
        switch ($type) {
            case 'string':
                $value = $wire->run('GET', $key);
                if (is_string($value)) {
                    $say('SET', $key, $value);
                }

                return;
            case 'list':
                for ($at = 0; ($part = $wire->run('LRANGE', $key, $at, $at + 499)) !== []; $at += 500) {
                    $say('RPUSH', $key, ...$part);
                }

                return;
            case 'zset':
                $at = '0';
                do {
                    [$at, $part] = $wire->run('ZSCAN', $key, $at, 'COUNT', 500);
                    if ($part !== []) {
                        $say('ZADD', $key, ...array_merge(...array_map(fn (array $one): array => [$one[1], $one[0]], array_chunk($part, 2))));
                    }
                } while ($at !== '0');

                return;
            case 'set': case 'hash':
                $at = '0';
                do {
                    [$at, $part] = $wire->run($type === 'set' ? 'SSCAN' : 'HSCAN', $key, $at, 'COUNT', 500);
                    if ($part === []) {
                        continue;
                    }
                    $say($type === 'set' ? 'SADD' : 'HSET', $key, ...$part);
                    if ($type === 'hash' && $times) {
                        // Since Redis 7.4 a single field may have an end of its own.
                        $fields = array_map(fn (array $one): string => $one[0], array_chunk($part, 2));
                        $ends = $wire->many([['HPEXPIRETIME', $key, 'FIELDS', count($fields), ...$fields]])[0];
                        $times = is_array($ends);
                        foreach (is_array($ends) ? $ends : [] as $n => $end) {
                            if (is_int($end) && $end > 0) {
                                $say('HPEXPIREAT', $key, $end, 'FIELDS', 1, $fields[$n]);
                            }
                        }
                    }
                } while ($at !== '0');

                return;
            case 'stream':
                $from = '-';
                while (($part = $wire->run('XRANGE', $key, $from, '+', 'COUNT', 500)) !== []) {
                    foreach ($part as [$id, $pairs]) {
                        $say('XADD', $key, $id, ...$pairs);
                        $from = "($id";
                    }
                }
                if (($wire->many([['XINFO', 'GROUPS', $key]])[0] ?: []) !== [] && count($left) < 100) {
                    $left[] = 'groups of '.mb_scrub($key, 'UTF-8');
                }
        }
    }

    public function read(Closure $take, Closure $beat, bool $fresh = false): array
    {
        $held = '';
        $number = 0;
        $ran = $skipped = 0;
        $prefix = $this->own->prefix();
        $before = null;
        $batch = [];
        $size = 0;
        $cleared = false;
        $fill = function () use (&$held, $take): bool {
            $piece = $take(1 << 18);
            $held .= $piece;

            return $piece !== '';
        };
        $line = function () use (&$held, $fill): ?string {
            while (($end = strpos($held, "\r\n")) === false) {
                if (strlen($held) > 65536 || ! $fill()) {
                    return $held === '' ? null : throw Trouble::say('redis_file');
                }
            }
            $one = substr($held, 0, $end);
            $held = substr($held, $end + 2);

            return $one;
        };
        $save = function () use (&$batch, &$size, $beat): void {
            foreach ($batch === [] ? [] : $this->wire()->many($batch) as $answer) {
                if ($answer instanceof Fault) {
                    throw $answer;
                }
            }
            $batch = [];
            $size = 0;
            $beat();
        };
        try {
            while (($head = $line()) !== null) {
                $number++;
                if (preg_match('/^\*(\d{1,7})$/D', $head, $found) !== 1 || (int) $found[1] < 1) {
                    throw Trouble::say('redis_file');
                }
                $words = [];
                for ($left = (int) $found[1]; $left > 0; $left--) {
                    if (preg_match('/^\$(\d{1,9})$/D', (string) $line(), $found) !== 1 || (int) $found[1] > 64 << 20) {
                        throw Trouble::say('redis_file');
                    }
                    $want = (int) $found[1] + 2;
                    while (strlen($held) < $want) {
                        if (! $fill()) {
                            throw Trouble::say('redis_file');
                        }
                    }
                    $words[] = substr($held, 0, $want - 2);
                    $held = substr($held, $want);
                }
                $verb = strtoupper($words[0]);
                if ($verb === 'ECHO') {
                    $before = preg_match('/^zrzur-(?:bloxent|byteprint) 1 (\S+:)$/D', $words[1] ?? '', $found) === 1 ? $found[1] : $before;

                    continue;
                }
                if ($verb === 'SELECT' || $verb === 'MULTI' || $verb === 'EXEC') {
                    $skipped++;

                    continue;
                }
                if (! in_array($verb, self::TAKES, true) || ! isset($words[1])) {
                    throw Trouble::say('command_not_taken', ['verb' => mb_strimwidth(mb_scrub($verb, 'UTF-8'), 0, 40, '…')]);
                }
                // Only DEL and UNLINK take more than one, and there every word is a name.
                for ($at = 1, $end = in_array($verb, ['DEL', 'UNLINK'], true) ? count($words) : 2; $at < $end; $at++) {
                    $name = $before !== null && str_starts_with($words[$at], $before) ? substr($words[$at], strlen($before)) : (str_starts_with($words[$at], $prefix) ? substr($words[$at], strlen($prefix)) : $words[$at]);
                    $words[$at] = $prefix.$name;
                }
                if ($fresh && ! $cleared) {
                    // Not before the file has shown that it is one.
                    $this->clear($beat);
                    $cleared = true;
                }
                $batch[] = $words;
                $ran++;
                if (($size += array_sum(array_map(strlen(...), $words)) + 32) > self::BATCH || count($batch) >= 500) {
                    $save();
                }
            }
            $save();
        } catch (Throwable $error) {
            $why = Trouble::from($error);
            throw isset($why->about['halts']) ? $why : new Trouble(\Databases\Rules::say('at_command', ['number' => $number]).' '.$why->getMessage(), $why->status, $why->about);
        }

        return $ran === 0 ? throw Trouble::say('nothing_in_it') : ['ran' => $ran, 'skipped' => $skipped];
    }

    public function clear(Closure $beat): void
    {
        $this->names(function (array $names) use ($beat): void {
            $this->admin()->run('UNLINK', ...$names);
            $beat();
        });
    }
}
