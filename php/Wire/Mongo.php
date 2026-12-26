<?php

declare(strict_types=1);

namespace Databases\Wire;

use Closure;
use stdClass;

/** MongoDB over its own protocol (OP_MSG, MongoDB 3.6 and newer), because the panel's PHP has no driver for it. One host, no search for others. */
final class Mongo
{
    private const int MOST = 48_000_000 + 65536;

    private readonly Socket $socket;

    private int $number = 0;

    public readonly stdClass $hello;

    /** @param string|null $user without one nobody signs in: only to see whether that is enough there */
    public function __construct(Address $address, public readonly ?string $user, #[\SensitiveParameter] string $password, public readonly string $database, string $source = 'admin', private float $seconds = 15, float $connect = 8)
    {
        $this->socket = new Socket($address, $connect);
        if ($address->tls !== 'off') {
            $this->socket->secure();
        }
        $this->hello = $this->send(['hello' => 1, 'client' => ['application' => ['name' => 'panel'], 'driver' => ['name' => 'panel', 'version' => '2'], 'os' => ['type' => 'panel']], '$db' => 'admin'], 65536);
        if (($this->hello->maxWireVersion ?? 0) < 6) {
            throw new Fault('too_old');
        }
        if ($user !== null) {
            $scram = new Scram($user, $password);
            $answer = $this->send(['saslStart' => 1, 'mechanism' => 'SCRAM-SHA-256', 'payload' => $this->bytes($scram->first()), 'options' => ['skipEmptyExchange' => true], '$db' => $source], 65536);
            $answer = $this->send(['saslContinue' => 1, 'conversationId' => $answer->conversationId ?? 1, 'payload' => $this->bytes($scram->second($this->payload($answer))), '$db' => $source], 65536);
            $scram->last($this->payload($answer));
            for ($n = 0; ! ($answer->done ?? false); $n++) {
                if ($n > 2) {
                    throw new Fault('not_it');
                }
                $answer = $this->send(['saslContinue' => 1, 'conversationId' => $answer->conversationId ?? 1, 'payload' => $this->bytes(''), '$db' => $source], 65536);
            }
        }
        $this->socket->within($this->seconds);
    }

    private function bytes(string $bytes): stdClass
    {
        return (object) ['$binary' => (object) ['base64' => base64_encode($bytes), 'subType' => '00']];
    }

    private function payload(stdClass $answer): string
    {
        $text = $answer->payload->{'$binary'}->base64 ?? null;

        return is_string($text) ? (string) base64_decode($text) : throw new Fault('not_it');
    }

    public function seconds(float $seconds): void
    {
        $this->seconds = $seconds;
    }

    /**
     * One command in our own database, or in the one of '$db'.
     *
     * @param  array<string, mixed>  $command
     * @param  array{string, list<string>}|null  $many  documents as they are, under this name: for writing many at once
     */
    public function run(array $command, ?array $many = null): stdClass
    {
        $this->socket->within($this->seconds);

        return $this->send($command + ['$db' => $this->database], self::MOST, $many);
    }

    /** @param array<string, mixed> $command @param array{string, list<string>}|null $many */
    private function send(array $command, int $most, ?array $many = null): stdClass
    {
        $body = "\0\0\0\0\0".Bson::encode($command);
        if ($many !== null) {
            $documents = implode('', $many[1]);
            $body .= "\1".pack('V', strlen($documents) + strlen($many[0]) + 5).$many[0]."\0".$documents;
        }
        $this->number++;
        $this->socket->write(pack('VVVV', strlen($body) + 16, $this->number, 0, 2013).$body);
        $head = unpack('Vsize/Vid/Vto/Vkind', $this->socket->read(16));
        if ($head['kind'] !== 2013 || $head['to'] !== $this->number || $head['size'] < 26) {
            throw new Fault('not_it');
        }
        if ($head['size'] > $most) {
            throw new Fault($most === self::MOST ? 'too_large' : 'not_it');
        }
        $answer = $this->socket->read($head['size'] - 16);
        // No checksum, no more answers to come, one document: we asked for nothing else.
        if ($answer[4] !== "\0" || (unpack('V', $answer)[1] & 0x3) !== 0) {
            throw new Fault('not_it');
        }
        $document = Bson::decode(substr($answer, 5), ['firstBatch', 'nextBatch']);
        if ((float) self::number($document->ok ?? 0) !== 1.0) {
            throw self::no($document->code ?? 0, $document->errmsg ?? '', $document->codeName ?? '');
        }
        $wrong = $document->writeErrors[0] ?? $document->writeConcernError ?? null;
        if ($wrong instanceof stdClass) {
            throw self::no($wrong->code ?? 0, $wrong->errmsg ?? '', '');
        }

        return $document;
    }

    private static function no(mixed $code, mixed $text, mixed $name): Fault
    {
        $code = (int) self::number($code);

        return new Fault($code === 18 ? 'signin' : ($code === 334 ? 'signin_kind' : 'said'), Fault::clean(is_string($text) ? $text : ''), (string) $code, ['name' => is_string($name) ? $name : '']);
    }

    /** A number, however it was written. */
    public static function number(mixed $value): int|float
    {
        if ($value instanceof stdClass) {
            $value = $value->{'$numberLong'} ?? $value->{'$numberDecimal'} ?? $value->{'$numberDouble'} ?? 0;
        }

        return is_int($value) || is_float($value) ? $value : (is_numeric($value) ? $value + 0 : 0);
    }

    /**
     * Every document a command with a cursor finds, one after the other. The cursor is closed when $each says false.
     *
     * @param  array<string, mixed>  $command
     * @param  Closure(Raw): (bool|void)  $each
     */
    public function each(array $command, Closure $each): void
    {
        $cursor = $this->run($command)->cursor ?? throw new Fault('not_it');
        $batch = $cursor->firstBatch ?? [];
        [$database, $collection] = explode('.', (string) ($cursor->ns ?? ''), 2) + ['', ''];
        while (true) {
            $id = $cursor->id ?? null;
            $more = (string) self::number($id) !== '0';
            foreach ($batch as $document) {
                if ($each($document) === false) {
                    if ($more) {
                        $this->run(['killCursors' => $collection, 'cursors' => [$id], '$db' => $database]);
                    }

                    return;
                }
            }
            if (! $more) {
                return;
            }
            $cursor = $this->run(['getMore' => $id, 'collection' => $collection, '$db' => $database])->cursor ?? throw new Fault('not_it');
            $batch = $cursor->nextBatch ?? [];
        }
    }

    /** @param array<string, mixed> $command @return list<Raw> */
    public function all(array $command): array
    {
        $all = [];
        $this->each($command, function (Raw $one) use (&$all): void {
            $all[] = $one;
        });

        return $all;
    }
}
