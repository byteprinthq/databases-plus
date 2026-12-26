<?php

declare(strict_types=1);

namespace Databases\Wire;

/** Redis and Valkey over their own protocol (RESP 2). An answer is a text, a number, a list or null. */
final class Redis
{
    /** The longest single text, and how much one answer may hold altogether. */
    private const int LONGEST = 64 << 20;

    private const int MOST = 128 << 20;

    private const int THINGS = 2_000_000;

    private readonly Socket $socket;

    private int $room = 0;

    private int $things = 0;

    public function __construct(Address $address, public readonly ?string $user, #[\SensitiveParameter] ?string $password, private float $seconds = 15, float $connect = 8)
    {
        $this->socket = new Socket($address, $connect);
        if ($address->tls !== 'off') {
            $this->socket->secure();
        }
        if ($password !== null) {
            $this->told(...($user === null || $user === '' ? ['AUTH', $password] : ['AUTH', $user, $password]));
        }
    }

    public function seconds(float $seconds): void
    {
        $this->seconds = $seconds;
    }

    private function told(string ...$words): void
    {
        $this->socket->write(self::words($words));
        $this->room = $this->things = 65536;
        $answer = $this->answer(0);
        if ($answer instanceof Fault) {
            throw $answer;
        }
        if ($answer !== 'OK') {
            throw new Fault('not_it');
        }
    }

    public function run(string|int|float ...$words): mixed
    {
        $answer = $this->many([$words])[0];

        return $answer instanceof Fault ? throw $answer : $answer;
    }

    /**
     * Several at once. What did not work is a Fault in its place, and the others are done all the same.
     *
     * @param  list<list<string|int|float>>  $commands
     * @return list<mixed>
     */
    public function many(array $commands): array
    {
        $answers = [];
        // Not all in one go: while we still write, the answers would fill up the way back.
        foreach (array_chunk($commands, 500) as $part) {
            $this->socket->within($this->seconds);
            $this->socket->write(implode('', array_map(self::words(...), $part)));
            $this->room = self::MOST;
            $this->things = self::THINGS;
            foreach ($part as $ignored) {
                $answers[] = $this->answer(0);
            }
        }

        return $answers;
    }

    /** @param list<string|int|float> $words */
    public static function words(array $words): string
    {
        $line = '*'.count($words)."\r\n";
        foreach ($words as $word) {
            $word = (string) $word;
            $line .= '$'.strlen($word)."\r\n$word\r\n";
        }

        return $line;
    }

    private function answer(int $depth): mixed
    {
        if ($depth > 16 || --$this->things < 0) {
            throw new Fault('too_large');
        }
        $line = $this->socket->line();
        $rest = substr($line, 1);
        switch ($line[0] ?? '') {
            case '+':
                return $rest;
            case '-':
                $sign = explode(' ', $rest, 2)[0];

                return new Fault(in_array($sign, ['WRONGPASS', 'NOAUTH'], true) || str_contains($rest, 'invalid password') || str_contains($rest, 'without any password') ? 'signin' : 'said', Fault::clean($rest), $sign);
            case ':':
                return (int) $rest;
            case '$':
                $size = $this->size($rest);
                if ($size === null) {
                    return null;
                }
                if ($size > self::LONGEST || ($this->room -= $size) < 0) {
                    throw new Fault('too_large');
                }
                $text = $this->socket->read($size + 2);
                if (! str_ends_with($text, "\r\n")) {
                    throw new Fault('not_it');
                }

                return substr($text, 0, -2);
            case '*':
                $size = $this->size($rest);
                if ($size === null) {
                    return null;
                }
                if ($size > $this->things) {
                    throw new Fault('too_large');
                }
                $list = [];
                while ($size-- > 0) {
                    $list[] = $this->answer($depth + 1);
                }

                return $list;
        }
        throw new Fault('not_it');
    }

    private function size(string $text): ?int
    {
        if ($text === '-1') {
            return null;
        }

        return preg_match('/^\d{1,10}$/D', $text) === 1 ? (int) $text : throw new Fault('not_it');
    }
}
