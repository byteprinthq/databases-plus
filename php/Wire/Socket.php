<?php

declare(strict_types=1);

namespace Databases\Wire;

/** One connection with an end: nothing here waits longer than until the deadline, and nothing longer than it was told is read. */
final class Socket
{
    /** @var resource */
    private $stream;

    private float $end;

    private ?string $ca = null;

    private string $ahead = '';

    private int $from = 0;

    /** The end for every connection at work inside by(). */
    private static float $last = INF;

    /**
     * Whatever this does with hosts is over by then: asked before every reading and writing, however many requests it makes.
     *
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    public static function by(float $until, \Closure $work): mixed
    {
        $before = self::$last;
        self::$last = min($before, $until);
        try {
            return $work();
        } finally {
            self::$last = $before;
        }
    }

    /** For what asks a host in another way than through here. */
    public static function due(): void
    {
        if (microtime(true) >= self::$last) {
            throw new Fault('silent');
        }
    }

    /** Whether that end is near, so that who works through a list can stop with what is done. */
    public static function near(float $seconds = 1.5): bool
    {
        return microtime(true) + $seconds > self::$last;
    }

    public function __construct(private readonly Address $address, float $seconds = 8)
    {
        $this->within($seconds);
        $options = ['ssl' => [
            'peer_name' => $address->host, 'SNI_enabled' => true, 'verify_peer' => $address->tls === 'strict', 'verify_peer_name' => $address->tls === 'strict',
            'allow_self_signed' => $address->tls !== 'strict', 'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, 'disable_compression' => true,
        ]];
        if ($address->tls === 'strict' && trim((string) $address->ca) !== '') {
            $this->ca = (string) tempnam(sys_get_temp_dir(), 'dbca');
            file_put_contents($this->ca, $address->ca);
            $options['ssl']['cafile'] = $this->ca;
        }
        $code = 0;
        $why = '';
        $said = '';
        set_error_handler(function (int $level, string $text) use (&$said): bool {
            $said .= $text;

            return true;
        });
        try {
            $stream = stream_socket_client($address->to(), $code, $why, $this->left(), STREAM_CLIENT_CONNECT, stream_context_create($options));
        } finally {
            restore_error_handler();
        }
        if ($stream === false) {
            throw new Fault(match (true) {
                str_contains($said, 'getaddrinfo') || str_contains($said, 'php_network_getaddresses') => 'unknown_name',
                stripos("$why $said", 'timed out') !== false => 'silent',
                default => 'refused',
            });
        }
        $this->stream = $stream;
        stream_set_chunk_size($stream, 65536);
        stream_set_blocking($stream, true);
    }

    public function __destruct()
    {
        $this->close();
    }

    public function close(): void
    {
        if (isset($this->stream) && is_resource($this->stream)) {
            fclose($this->stream);
        }
        if ($this->ca !== null) {
            @unlink($this->ca);
            $this->ca = null;
        }
    }

    /** From now on, everything together may take this long. */
    public function within(float $seconds): void
    {
        $this->end = min(self::$last, microtime(true) + $seconds);
    }

    private function left(): float
    {
        $left = $this->end - microtime(true);
        if ($left <= 0) {
            throw new Fault('silent');
        }

        return $left;
    }

    private function limit(): void
    {
        $left = $this->left();
        stream_set_timeout($this->stream, (int) $left, (int) (($left - (int) $left) * 1e6));
    }

    public function secure(): void
    {
        // Whatever came before the encryption did not come from who we think: nobody may slip it in.
        if (strlen($this->ahead) > $this->from) {
            throw new Fault('not_it');
        }
        $this->limit();
        $said = '';
        set_error_handler(function (int $level, string $text) use (&$said): bool {
            $said .= " $text";

            return true;
        });
        try {
            $done = stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
        } finally {
            restore_error_handler();
        }
        if ($done !== true) {
            if (microtime(true) >= $this->end) {
                throw new Fault('silent');
            }
            throw new Fault(stripos($said, 'certificate') !== false || stripos($said, 'did not match') !== false ? 'tls_name' : 'tls', Fault::clean((string) preg_replace('/stream_socket_enable_crypto\(\): /', '', $said)));
        }
    }

    public function write(string $bytes): void
    {
        for ($at = 0, $all = strlen($bytes); $at < $all;) {
            $this->limit();
            $sent = @fwrite($this->stream, $at === 0 && $all <= 65536 ? $bytes : substr($bytes, $at, 65536));
            if ($sent === false || $sent === 0) {
                throw new Fault((stream_get_meta_data($this->stream)['timed_out'] ?? false) || microtime(true) >= $this->end ? 'silent' : 'lost');
            }
            $at += $sent;
        }
    }

    public function read(int $bytes): string
    {
        while (strlen($this->ahead) - $this->from < $bytes) {
            $this->more($bytes - (strlen($this->ahead) - $this->from));
        }
        $got = substr($this->ahead, $this->from, $bytes);
        $this->from += $bytes;
        if ($this->from >= strlen($this->ahead)) {
            $this->ahead = '';
            $this->from = 0;
        } elseif ($this->from > 1 << 20) {
            $this->ahead = substr($this->ahead, $this->from);
            $this->from = 0;
        }

        return $got;
    }

    /** Up to the end of a line, without it. */
    public function line(int $most = 65536): string
    {
        while (($end = strpos($this->ahead, "\r\n", $this->from)) === false) {
            if (strlen($this->ahead) - $this->from > $most) {
                throw new Fault('not_it');
            }
            $this->more(1);
        }
        $line = $this->read($end - $this->from);
        $this->read(2);

        return $line;
    }

    /** Whether something lies here already, without waiting for it. */
    public function waits(): bool
    {
        return strlen($this->ahead) > $this->from;
    }

    private function more(int $bytes): void
    {
        $this->limit();
        $got = @fread($this->stream, max(65536, min($bytes, 1 << 20)));
        if ($got === false || $got === '') {
            $about = stream_get_meta_data($this->stream);
            if ($about['timed_out'] || microtime(true) >= $this->end) {
                throw new Fault('silent');
            }
            if ($about['eof'] || feof($this->stream) || $got === false) {
                throw new Fault('lost');
            }

            return;
        }
        $this->ahead = $this->from > 0 ? substr($this->ahead, $this->from).$got : $this->ahead.$got;
        $this->from = 0;
    }
}
