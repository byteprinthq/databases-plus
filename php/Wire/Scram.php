<?php

declare(strict_types=1);

namespace Databases\Wire;

use Normalizer;

/** Signing in with SCRAM-SHA-256 (RFC 5802 and 7677): the password never travels, and the other side has to show that it knows it too. */
final class Scram
{
    /** Fewer rounds would make guessing the password cheap for whoever pretends to be the host; more would only keep us busy. */
    private const int LEAST = 4096;

    private const int MOST = 600_000;

    private readonly string $nonce;

    private string $proof = '';

    public function __construct(private readonly string $user, #[\SensitiveParameter] private readonly string $password, ?string $nonce = null)
    {
        $this->nonce = $nonce ?? base64_encode(random_bytes(18));
    }

    private function bare(): string
    {
        return 'n='.strtr($this->user, ['=' => '=3D', ',' => '=2C']).',r='.$this->nonce;
    }

    public function first(): string
    {
        return 'n,,'.$this->bare();
    }

    public function second(string $answer): string
    {
        $parts = self::parts($answer);
        $salt = base64_decode($parts['s'] ?? '', true);
        $rounds = (int) ($parts['i'] ?? 0);
        if (! str_starts_with($parts['r'] ?? '', $this->nonce) || strlen($parts['r']) <= strlen($this->nonce) || $salt === false || strlen($salt) < 8 || $rounds < self::LEAST || $rounds > self::MOST) {
            throw new Fault('not_it');
        }
        $salted = hash_pbkdf2('sha256', self::prepared($this->password), $salt, $rounds, 32, true);
        $key = hash_hmac('sha256', 'Client Key', $salted, true);
        $bare = 'c=biws,r='.$parts['r'];
        $all = $this->bare().','.$answer.','.$bare;
        $this->proof = base64_encode(hash_hmac('sha256', $all, hash_hmac('sha256', 'Server Key', $salted, true), true));

        return $bare.',p='.base64_encode($key ^ hash_hmac('sha256', $all, hash('sha256', $key, true), true));
    }

    public function last(string $answer): void
    {
        if ($this->proof === '' || ! hash_equals($this->proof, self::parts($answer)['v'] ?? '')) {
            throw new Fault('not_it');
        }
    }

    /** What PostgreSQL stores instead of the password. Given to it in this form, the password never stands in one of its logs. */
    public static function stored(#[\SensitiveParameter] string $password): string
    {
        $salt = random_bytes(16);
        $salted = hash_pbkdf2('sha256', self::prepared($password), $salt, self::LEAST, 32, true);

        return 'SCRAM-SHA-256$'.self::LEAST.':'.base64_encode($salt).'$'.base64_encode(hash('sha256', hash_hmac('sha256', 'Client Key', $salted, true), true)).':'.base64_encode(hash_hmac('sha256', 'Server Key', $salted, true));
    }

    /** SASLprep, as far as passwords of people need it. What it forbids is used as it is, like PostgreSQL does. */
    private static function prepared(#[\SensitiveParameter] string $password): string
    {
        if (preg_match('/^[\x20-\x7E]*$/D', $password) === 1 || ! mb_check_encoding($password, 'UTF-8')) {
            return $password;
        }
        $mapped = (string) preg_replace(['/[\x{00AD}\x{034F}\x{1806}\x{180B}-\x{180D}\x{200B}-\x{200D}\x{2060}\x{FE00}-\x{FE0F}\x{FEFF}]/u', '/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u'], ['', ' '], $password);

        return Normalizer::normalize($mapped, Normalizer::FORM_KC) ?: $password;
    }

    /** @return array<string, string> */
    private static function parts(string $text): array
    {
        $parts = [];
        foreach (explode(',', $text) as $part) {
            $parts[$part[0] ?? ''] ??= substr($part, 2);
        }

        return $parts;
    }
}
