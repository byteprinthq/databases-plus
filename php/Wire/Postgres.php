<?php

declare(strict_types=1);

namespace Databases\Wire;

use Closure;

/**
 * PostgreSQL over its own protocol, version 3, because the panel's PHP has no driver for it. Every statement goes through the extended
 * protocol: the server itself refuses a second statement behind the first one, and values never stand in the text.
 */
final class Postgres
{
    /** An answer in one piece larger than this ends the connection. */
    private const int MOST = 64 << 20;

    private readonly Socket $socket;

    private int $process = 0;

    private string $secret = '';

    /** @var array<string, string> */
    public array $settings = [];

    /** "I" outside of a transaction, "T" in one, "E" in one that failed. */
    public string $state = 'I';

    public function __construct(private readonly Address $address, public readonly string $user, #[\SensitiveParameter] string $password, public readonly string $database, private float $seconds = 15, float $connect = 8)
    {
        $this->socket = new Socket($address, $connect);
        if ($address->tls !== 'off') {
            $this->socket->write(pack('NN', 8, 80877103));
            match ($this->socket->read(1)) {
                'S' => $this->socket->secure(),
                'N' => throw new Fault('tls_missing'),
                default => throw new Fault('not_it'),
            };
        }
        $start = pack('N', 196608)."user\0$user\0database\0$database\0application_name\0panel\0client_encoding\0UTF8\0\0";
        $this->socket->write(pack('N', strlen($start) + 4).$start);
        $this->signIn($user, $password);
        while (true) {
            [$type, $body] = $this->message(65536);
            match ($type) {
                'K' => $this->remember($body),
                'S' => $this->setting($body),
                'Z', 'N', 'v' => null,
                'E' => throw $this->no($body),
                default => throw new Fault('not_it'),
            };
            if ($type === 'Z') {
                $this->state = $body;
                break;
            }
        }
    }

    public function __destruct()
    {
        try {
            $this->socket->within(1);
            $this->socket->write('X'.pack('N', 4));
        } catch (\Throwable) {
            // At the very end PHP may have closed the line before us.
        }
    }

    public function version(): int
    {
        return (int) ($this->settings['server_version'] ?? '0');
    }

    private function remember(string $body): void
    {
        $this->process = unpack('N', $body)[1];
        $this->secret = substr($body, 4);
    }

    private function signIn(string $user, #[\SensitiveParameter] string $password): void
    {
        $scram = null;
        while (true) {
            [$type, $body] = $this->message(65536);
            if ($type === 'E') {
                throw $this->no($body);
            }
            if ($type !== 'R' || strlen($body) < 4) {
                throw new Fault('not_it');
            }
            $rest = substr($body, 4);
            switch (unpack('N', $body)[1]) {
                case 0:
                    // A host that lets us in without a question did not show that it knows the password. Nothing of ours was given away.
                    if ($scram === null) {
                        throw new Fault('signin_open');
                    }

                    return;
                case 10:
                    if (! in_array('SCRAM-SHA-256', explode("\0", $rest), true)) {
                        throw new Fault('signin_kind');
                    }
                    // PostgreSQL takes the name from the start of the connection and wants this one empty.
                    $scram = new Scram('', $password);
                    $first = $scram->first();
                    $this->send('p', "SCRAM-SHA-256\0".pack('N', strlen($first)).$first);
                    break;
                case 11:
                    $this->send('p', ($scram ?? throw new Fault('not_it'))->second($rest));
                    break;
                case 12:
                    ($scram ?? throw new Fault('not_it'))->last($rest);
                    break;
                default:
                    // The password as it is, or as MD5: neither is given to a host.
                    throw new Fault('signin_kind');
            }
        }
    }

    private function send(string $type, string $body = ''): void
    {
        $this->socket->write($type.pack('N', strlen($body) + 4).$body);
    }

    /** @return array{string, string} */
    private function message(int $most = self::MOST): array
    {
        $head = $this->socket->read(5);
        $length = unpack('N', $head, 1)[1] - 4;
        if ($length < 0 || ! ctype_alnum($head[0])) {
            throw new Fault('not_it');
        }
        if ($length > $most) {
            throw new Fault($most < self::MOST ? 'not_it' : 'too_large');
        }

        return [$head[0], $length === 0 ? '' : $this->socket->read($length)];
    }

    private function no(string $body): Fault
    {
        $fields = [];
        foreach (explode("\0", $body) as $field) {
            if ($field !== '') {
                $fields[$field[0]] = substr($field, 1);
            }
        }
        $sign = preg_match('/^[0-9A-Z]{5}$/D', $fields['C'] ?? '') === 1 ? $fields['C'] : 'XX000';
        $more = array_filter(['position' => $fields['P'] ?? '', 'detail' => Fault::clean($fields['D'] ?? ''), 'hint' => Fault::clean($fields['H'] ?? ''), 'table' => $fields['t'] ?? '', 'column' => $fields['c'] ?? '', 'constraint' => $fields['n'] ?? ''], fn (string $one): bool => $one !== '');

        return new Fault(str_starts_with($sign, '28') ? 'signin' : 'said', Fault::clean($fields['M'] ?? ''), $sign, $more);
    }

    public function seconds(float $seconds): void
    {
        $this->seconds = $seconds;
    }

    /**
     * One statement. The rows come as texts or null, as PostgreSQL writes them.
     *
     * @param  list<string|int|null>  $values  for $1, $2 …
     * @param  int  $most  rows; the database stops there by itself. 0 for all
     * @param  (Closure(list<string|null>): (bool|void))|null  $each  gets every row instead of the answer; false for "enough"
     * @return array{columns: list<array{name: string, type: int, size: int, more: int}>, rows: list<list<string|null>>, tag: string, count: int, cut: bool}
     */
    public function run(string $sql, array $values = [], int $most = 0, ?Closure $each = null): array
    {
        $this->socket->within($this->seconds);
        if (str_contains($sql, "\0")) {
            throw new Fault('said', 'The statement holds a character that does not belong in a text.', '42601');
        }
        $bind = '';
        foreach ($values as $value) {
            $bind .= $value === null ? pack('N', 0xFFFFFFFF) : pack('N', strlen((string) $value)).$value;
        }
        $parse = "\0$sql\0".pack('n', 0);
        $bound = "\0\0".pack('n', 0).pack('n', count($values)).$bind.pack('n', 0);
        $execute = "\0".pack('N', $most);
        $this->socket->write('P'.pack('N', strlen($parse) + 4).$parse.'B'.pack('N', strlen($bound) + 4).$bound.'D'.pack('N', 6)."P\0".'E'.pack('N', strlen($execute) + 4).$execute.'S'.pack('N', 4));

        $answer = ['columns' => [], 'rows' => [], 'tag' => '', 'count' => 0, 'cut' => false];
        $trouble = null;
        $enough = false;
        $held = 0;
        while (true) {
            [$type, $body] = $this->message();
            switch ($type) {
                case 'T':
                    $answer['columns'] = $this->columns($body);
                    break;
                case 'D':
                    if ($enough) {
                        break;
                    }
                    $row = $this->row($body);
                    if ($each === null) {
                        // A host of somebody else may send rows without end. A row takes room of its own, even an empty one.
                        if (($held += strlen($body) + 400) > self::MOST) {
                            throw new Fault('too_large');
                        }
                        $answer['rows'][] = $row;
                    } elseif ($each($row) === false) {
                        // What is still on its way is read and forgotten; the database is told to stop.
                        $enough = true;
                        $answer['cut'] = true;
                        $this->cancel();
                    }
                    break;
                case 'C':
                    $answer['tag'] = rtrim($body, "\0");
                    $answer['count'] = preg_match('/(\d+)$/D', $answer['tag'], $found) === 1 ? (int) $found[1] : 0;
                    break;
                case 's':
                    $answer['cut'] = true;
                    break;
                case 'E':
                    $trouble ??= $this->no($body);
                    break;
                case 'G':
                    // Nobody has anything to send here. The end of the statement was overheard while the server waited for data, so it is said again.
                    $this->send('f', "not here\0");
                    $this->send('S');
                    break;
                case 'H': case 'd': case 'c': case '1': case '2': case 'n': case 'I': case 'N': case 'S': case 'A': case 't':
                    if ($type === 'S') {
                        $this->setting($body);
                    }
                    break;
                case 'Z':
                    $this->state = $body;
                    if ($trouble !== null && ! ($enough && $trouble->sign === '57014')) {
                        throw $trouble;
                    }

                    return $answer;
                default:
                    throw new Fault('not_it');
            }
        }
    }

    /** The first value of the first row. @param list<string|int|null> $values */
    public function value(string $sql, array $values = []): ?string
    {
        return $this->run($sql, $values)['rows'][0][0] ?? null;
    }

    /** @param list<string|int|null> $values @return list<array<string, string|null>> */
    public function all(string $sql, array $values = []): array
    {
        $answer = $this->run($sql, $values);
        $names = array_column($answer['columns'], 'name');

        return array_map(fn (array $row): array => array_combine($names, $row), $answer['rows']);
    }

    /** COPY … TO STDOUT, piece by piece. @param Closure(string): void $each */
    public function out(string $sql, Closure $each): void
    {
        $this->socket->within($this->seconds);
        $this->send('Q', "$sql\0");
        $trouble = null;
        while (true) {
            [$type, $body] = $this->message();
            if ($type === 'd') {
                $this->socket->within($this->seconds);
                $each($body);
            } elseif ($type === 'E') {
                $trouble ??= $this->no($body);
            } elseif ($type === 'Z') {
                $this->state = $body;
                if ($trouble !== null) {
                    throw $trouble;
                }

                return;
            } elseif (! in_array($type, ['H', 'c', 'C', 'N', 'S', 'A'], true)) {
                throw new Fault('not_it');
            }
        }
    }

    /** COPY … FROM STDIN. $next gives the next piece, null at the end. @param Closure(): ?string $next */
    public function in(string $sql, Closure $next): int
    {
        $this->socket->within($this->seconds);
        $this->send('Q', "$sql\0");
        $trouble = null;
        $rows = 0;
        while (true) {
            [$type, $body] = $this->message();
            if ($type === 'G') {
                try {
                    while (($piece = $next()) !== null) {
                        $this->socket->within($this->seconds);
                        $this->send('d', $piece);
                    }
                    $this->send('c');
                } catch (Fault $fault) {
                    throw $fault;
                } catch (\Throwable $other) {
                    $this->send('f', "stopped\0");
                    $trouble = $other;
                }
                $this->socket->within($this->seconds);
            } elseif ($type === 'E') {
                $trouble ??= $this->no($body);
            } elseif ($type === 'C') {
                $rows = preg_match('/(\d+)\0?$/D', $body, $found) === 1 ? (int) $found[1] : 0;
            } elseif ($type === 'Z') {
                $this->state = $body;
                if ($trouble !== null) {
                    throw $trouble;
                }

                return $rows;
            } elseif (! in_array($type, ['N', 'S', 'A'], true)) {
                throw new Fault('not_it');
            }
        }
    }

    /** Asks the database, over a second connection as the protocol wants it, to stop what runs here. */
    public function cancel(): void
    {
        try {
            $other = new Socket($this->address, 3);
            if ($this->address->tls !== 'off') {
                $other->write(pack('NN', 8, 80877103));
                if ($other->read(1) !== 'S') {
                    return;
                }
                $other->secure();
            }
            $other->write(pack('NNN', 12 + strlen($this->secret), 80877102, $this->process).$this->secret);
            $other->read(1);
        } catch (Fault) {
            // It closes the connection without a word when it is done.
        }
    }

    private function setting(string $body): void
    {
        [$name, $value] = explode("\0", $body) + ['', ''];
        if (in_array($name, ['server_version', 'is_superuser', 'server_encoding'], true)) {
            $this->settings[$name] = $value;
        }
    }

    /** @return list<array{name: string, type: int, size: int, more: int}> */
    private function columns(string $body): array
    {
        $columns = [];
        for ($at = 2, $left = unpack('n', $body)[1]; $left > 0; $left--) {
            $end = strpos($body, "\0", $at);
            if ($end === false || strlen($body) < $end + 19) {
                throw new Fault('not_it');
            }
            $about = unpack('Ntable/nnumber/Ntype/nsize/Nmore', $body, $end + 1);
            $columns[] = ['name' => mb_scrub(substr($body, $at, $end - $at), 'UTF-8'), 'type' => $about['type'], 'size' => $about['size'], 'more' => $about['more']];
            $at = $end + 19;
        }

        return $columns;
    }

    /** @return list<string|null> */
    private function row(string $body): array
    {
        $row = [];
        for ($at = 2, $left = unpack('n', $body)[1]; $left > 0; $left--) {
            if (strlen($body) < $at + 4) {
                throw new Fault('not_it');
            }
            $size = unpack('N', $body, $at)[1];
            $at += 4;
            if ($size === 0xFFFFFFFF) {
                $row[] = null;

                continue;
            }
            if ($size > strlen($body) - $at) {
                throw new Fault('not_it');
            }
            $row[] = substr($body, $at, $size);
            $at += $size;
        }

        return $row;
    }

    public static function name(string $name): string
    {
        return '"'.str_replace(['"', "\0"], ['""', ''], $name).'"';
    }

    /** Safe whatever the setting for backslashes is. Only for the few places where the protocol takes no values. */
    public static function text(string $text): string
    {
        $text = str_replace("\0", '', $text);

        return str_contains($text, '\\') ? " E'".strtr($text, ['\\' => '\\\\', "'" => "''"])."'" : "'".str_replace("'", "''", $text)."'";
    }
}
