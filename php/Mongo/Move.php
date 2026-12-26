<?php

declare(strict_types=1);

namespace Databases\Mongo;

use Closure;
use Databases\Base;
use Databases\Engines\Mongo as Engine;
use Databases\Mover;
use Databases\Trouble;
use Databases\Wire\Bson;
use Databases\Wire\Fault;
use Databases\Wire\Mongo;
use Databases\Wire\Raw;
use stdClass;
use Throwable;

/** Whole databases in the form of "mongodump --archive", which "mongorestore --archive" reads as well, and collections as lines of JSON. */
final class Move implements Mover
{
    /** Collections that are being filled stand beside the old ones under such a name. */
    public const string AWAY = 'dbplus_away_';

    private const int MAGIC = 0x8199E26D;

    private const string OVER = "\xff\xff\xff\xff";

    private const int BATCH = 6 << 20;

    /** @var array<int, array<int, int>> */
    private static array $table = [];

    private ?Mongo $wire = null;

    public function __construct(private readonly Base $base) {}

    private function wire(): Mongo
    {
        return $this->wire ??= Engine::as($this->base->own ?? throw Trouble::say('other_kind'), 600);
    }

    /** @return list<stdClass> what is there: first the collections, then the views, which look at them */
    private function all(): array
    {
        $all = array_filter(array_map(fn (Raw $one): stdClass => $one->read(), $this->wire()->all(['listCollections' => 1, 'cursor' => new stdClass])), fn (stdClass $one): bool => ! str_starts_with((string) $one->name, 'system.') && ! str_starts_with((string) $one->name, self::AWAY));
        usort($all, fn (stdClass $a, stdClass $b): int => [($a->type ?? '') === 'view', (string) $a->name] <=> [($b->type ?? '') === 'view', (string) $b->name]);

        return $all;
    }

    /** Mongo's own CRC-64, eight bytes at a time. */
    private static function sum(string $bytes, int $sum): int
    {
        if (self::$table === []) {
            for ($n = 0; $n < 256; $n++) {
                $one = $n;
                for ($bit = 0; $bit < 8; $bit++) {
                    $one = ($one & 1) !== 0 ? (($one >> 1) & PHP_INT_MAX) ^ -3932672073523589310 : ($one >> 1) & PHP_INT_MAX;
                }
                self::$table[0][$n] = $one;
            }
            for ($n = 0; $n < 256; $n++) {
                for ($t = 1; $t < 8; $t++) {
                    $before = self::$table[$t - 1][$n];
                    self::$table[$t][$n] = self::$table[0][$before & 255] ^ (($before >> 8) & 0xFFFFFFFFFFFFFF);
                }
            }
        }
        [$a, $b, $c, $d, $e, $f, $g, $h] = self::$table;
        $sum = ~$sum;
        $whole = strlen($bytes) & ~7;
        for ($from = 0; $from < $whole; $from += 65536) {
            foreach (unpack('P*', substr($bytes, $from, min(65536, $whole - $from))) as $word) {
                $word ^= $sum;
                $sum = $h[$word & 255] ^ $g[($word >> 8) & 255] ^ $f[($word >> 16) & 255] ^ $e[($word >> 24) & 255] ^ $d[($word >> 32) & 255] ^ $c[($word >> 40) & 255] ^ $b[($word >> 48) & 255] ^ $a[($word >> 56) & 255];
            }
        }
        for ($at = $whole, $end = strlen($bytes); $at < $end; $at++) {
            $sum = $a[($sum ^ ord($bytes[$at])) & 255] ^ (($sum >> 8) & 0xFFFFFFFFFFFFFF);
        }

        return ~$sum;
    }

    public function write(Closure $put, Closure $beat, array $want = []): array
    {
        $only = $want['only'] ?? null;
        $all = array_values(array_filter($this->all(), fn (stdClass $one): bool => $only === null || in_array((string) $one->name, $only, true)));
        if ($all === []) {
            throw Trouble::say('nothing_to_write');
        }
        $name = $this->base->name;
        $left = [];
        // mongorestore refuses an archive that does not name the version it came from.
        preg_match('/^\d+\.\d+\.\d+/', (string) ($this->wire()->run(['buildInfo' => 1])->version ?? ''), $from);
        $put(pack('V', self::MAGIC).Bson::encode(['concurrent_collections' => 1, 'version' => '0.1', 'server_version' => $from[0] ?? '0.0.0', 'tool_version' => '100.0.0']));
        $full = [];
        foreach ($all as $one) {
            $view = ($one->type ?? '') === 'view';
            if (($one->type ?? '') === 'timeseries') {
                $left[] = "time series $one->name";

                continue;
            }
            $indexes = $view ? [] : array_map(fn (Raw $index): stdClass => $index->read(), $this->wire()->all(['listIndexes' => (string) $one->name, 'cursor' => new stdClass]));
            $about = ['options' => $one->options ?? new stdClass, 'indexes' => $indexes, 'uuid' => '', 'collectionName' => (string) $one->name, 'type' => $view ? 'view' : 'collection'];
            $put(Bson::encode(['db' => $name, 'collection' => (string) $one->name, 'metadata' => self::canonical($about), 'size' => 0, 'type' => $about['type']]));
            if (! $view) {
                $full[] = (string) $one->name;
            }
        }
        $put(self::OVER);
        foreach ($full as $at => $collection) {
            $beat($at, count($full));
            $sum = 0;
            $held = '';
            $flush = function () use ($put, $name, $collection, &$held, &$sum): void {
                if ($held !== '') {
                    $sum = self::sum($held, $sum);
                    $put(Bson::encode(['db' => $name, 'collection' => $collection, 'EOF' => false, 'CRC' => (object) ['$numberLong' => '0']]).$held.self::OVER);
                    $held = '';
                }
            };
            if (($want['what'] ?? 'both') !== 'structure') {
                $this->wire()->each(['find' => $collection, 'filter' => new stdClass, 'hint' => ['_id' => 1], 'noCursorTimeout' => false], function (Raw $raw) use ($flush, $beat, $at, $full, &$held): void {
                    $held .= $raw->bytes;
                    if (strlen($held) > 1 << 20) {
                        $flush();
                        $beat($at, count($full));
                    }
                });
            }
            $flush();
            $put(Bson::encode(['db' => $name, 'collection' => $collection, 'EOF' => true, 'CRC' => (object) ['$numberLong' => (string) $sum]]).self::OVER);
        }
        $beat(count($full), max(1, count($full)));

        return $left;
    }

    /** With the kinds of all numbers, so that an index on 1 stays one on 1. @param array<string, mixed> $about */
    private static function canonical(array $about): string
    {
        return Bson::json(Bson::decode(Bson::encode($about)));
    }

    /** @param Closure(string, string): void $put @param list<string>|null $only */
    public function json(Closure $put, Closure $beat, ?array $only): void
    {
        $all = array_values(array_filter($this->all(), fn (stdClass $one): bool => $only === null ? ($one->type ?? '') !== 'view' : in_array((string) $one->name, $only, true)));
        if ($all === []) {
            throw Trouble::say('nothing_to_write');
        }
        foreach ($all as $at => $one) {
            $put((string) $one->name, '');
            $count = 0;
            $this->wire()->each(['find' => (string) $one->name, 'filter' => new stdClass], function (Raw $raw) use ($put, $beat, $one, $at, $all, &$count): void {
                $put((string) $one->name, Bson::json($raw->read())."\n");
                if (++$count % 500 === 0) {
                    $beat($at, count($all));
                }
            });
        }
    }

    /** Lines of JSON, or one list of documents, into a collection. One with the same _id is replaced. @return array{ran: int, skipped: int} */
    public function lines(Closure $take, Closure $beat, string $collection): array
    {
        $held = '';
        $ran = $line = 0;
        $batch = [];
        $list = null;
        $save = function () use ($collection, $beat, &$batch): void {
            if ($batch !== []) {
                $this->wire()->run(['update' => $collection, 'ordered' => true], ['updates', $batch]);
                $batch = [];
                $beat();
            }
        };
        $size = 0;
        $one = function (stdClass $document) use ($save, &$batch, &$ran, &$size): void {
            if (! property_exists($document, '_id')) {
                $document = (object) (['_id' => (object) ['$oid' => bin2hex(pack('N', time()).random_bytes(8))]] + get_object_vars($document));
            }
            $bytes = Bson::encode(['q' => ['_id' => ['$eq' => $document->_id]], 'u' => $document, 'upsert' => true]);
            $batch[] = $bytes;
            $ran++;
            if (($size += strlen($bytes)) > self::BATCH || count($batch) >= 1000) {
                $save();
                $size = 0;
            }
        };
        do {
            $piece = $take(1 << 18);
            $held .= $piece;
            $list ??= trim($held, " \t\r\n\u{FEFF}") === '' ? null : ltrim($held, " \t\r\n\u{FEFF}")[0] === '[';
            if (strlen($held) > ($list ? 32 << 20 : 48 << 20)) {
                throw Trouble::say($list ? 'json_list_too_long' : 'statement_too_long', ['line' => $line + 1, 'size' => 48]);
            }
            if ($list) {
                continue;
            }
            $lines = explode("\n", $held);
            $held = $piece === '' ? '' : (string) array_pop($lines);
            foreach ($lines as $text) {
                $line++;
                $text = trim($text, " \t\r\n\u{FEFF}");
                if ($text === '') {
                    continue;
                }
                try {
                    $document = Bson::unjson($text);
                    $one($document instanceof stdClass ? $document : throw Trouble::say('unfit_json'));
                } catch (Throwable $error) {
                    $why = Trouble::from($error);
                    throw isset($why->about['halts']) ? $why : new Trouble(\Databases\Rules::say('at_line', ['line' => $line]).' '.$why->getMessage(), $why->status, $why->about);
                }
            }
        } while ($piece !== '');
        if ($list) {
            foreach ((array) Bson::unjson(trim($held, " \t\r\n\u{FEFF}")) as $document) {
                $one($document instanceof stdClass ? $document : throw Trouble::say('unfit_json'));
            }
        }
        $save();

        return $ran === 0 ? throw Trouble::say('nothing_in_it') : ['ran' => $ran, 'skipped' => 0];
    }

    /**
     * Every collection is filled beside the one that is there and takes its place in one step, so a file that breaks off in the middle
     * leaves what was there.
     */
    public function read(Closure $take, Closure $beat, bool $fresh = false): array
    {
        $held = '';
        $need = function (int $size) use (&$held, $take): string {
            while (strlen($held) < $size) {
                $piece = $take(max(1 << 16, $size - strlen($held)));
                if ($piece === '') {
                    throw Trouble::say('archive_broken');
                }
                $held .= $piece;
            }
            $part = substr($held, 0, $size);
            $held = substr($held, $size);

            return $part;
        };
        $document = function () use ($need): ?string {
            $head = $need(4);
            if ($head === self::OVER) {
                return null;
            }
            $size = unpack('V', $head)[1];

            return $size >= 5 && $size <= 17 << 20 ? $head.$need($size - 4) : throw Trouble::say('archive_broken');
        };
        if (unpack('V', $need(4))[1] !== self::MAGIC) {
            throw Trouble::say('archive_other');
        }
        $document();
        $about = [];
        $skipped = 0;
        while (($bytes = $document()) !== null) {
            $one = Bson::decode($bytes);
            [$db, $collection] = [(string) ($one->db ?? ''), (string) ($one->collection ?? '')];
            if ($db === 'admin' || $db === 'config' || $db === '' || str_starts_with($collection, 'system.') || ($one->type ?? '') === 'timeseries') {
                $skipped++;

                continue;
            }
            $about[$db][$collection] = $one;
        }
        if (count($about) !== 1) {
            throw Trouble::say($about === [] ? 'nothing_in_it' : 'archive_many');
        }
        $db = (string) array_key_first($about);
        $all = reset($about);
        $away = [];
        $n = 0;
        foreach ($all as $name => $one) {
            $away[$name] = self::AWAY.(++$n);
        }
        $ran = 0;
        $sums = [];
        $batch = [];
        $size = 0;
        $save = function (string $name) use ($away, $beat, &$batch, &$size, &$ran): void {
            if ($batch !== []) {
                $this->wire()->run(['insert' => $away[$name], 'ordered' => true, 'bypassDocumentValidation' => false], ['documents', $batch]);
                $ran += count($batch);
                $batch = [];
                $size = 0;
                $beat();
            }
        };
        $this->tidy();
        try {
            foreach ($all as $name => $one) {
                if (($one->type ?? '') !== 'view') {
                    $this->wire()->run(['create' => $away[$name]] + $this->options($one));
                }
            }
            $open = array_filter($all, fn (stdClass $one): bool => ($one->type ?? '') !== 'view');
            while ($open !== []) {
                $head = Bson::decode($document() ?? throw Trouble::say('archive_broken'));
                $name = (string) ($head->collection ?? '');
                $ours = (string) ($head->db ?? '') === $db && isset($open[$name]);
                $sum = $sums[$name] ?? 0;
                $piece = '';
                while (($bytes = $document()) !== null) {
                    if (! $ours) {
                        continue;
                    }
                    $batch[] = $bytes;
                    $piece .= $bytes;
                    if (($size += strlen($bytes)) > self::BATCH || count($batch) >= 1000) {
                        $sum = self::sum($piece, $sum);
                        $piece = '';
                        $save($name);
                    }
                }
                if (! $ours) {
                    continue;
                }
                $sums[$name] = self::sum($piece, $sum);
                $save($name);
                if (($head->EOF ?? false) === true) {
                    if ((string) Mongo::number($head->CRC ?? 0) !== (string) $sums[$name]) {
                        throw Trouble::say('archive_broken');
                    }
                    unset($open[$name]);
                }
            }
            foreach ($all as $name => $one) {
                $indexes = ($one->type ?? '') === 'view' ? [] : $this->indexes($one);
                if ($indexes !== []) {
                    $this->wire()->run(['createIndexes' => $away[$name], 'indexes' => $indexes]);
                }
                $beat();
            }
            // Everything is there and whole. Only now the old ones go.
            if ($fresh) {
                foreach ($this->all() as $one) {
                    if (! isset($all[(string) $one->name])) {
                        $this->drop((string) $one->name);
                    }
                }
            }
            foreach ($all as $name => $one) {
                if (($one->type ?? '') === 'view') {
                    $this->drop((string) $name);
                    $this->wire()->run(['create' => (string) $name] + $this->options($one));
                } else {
                    $this->wire()->run(['renameCollection' => "{$this->base->name}.{$away[$name]}", 'to' => "{$this->base->name}.$name", 'dropTarget' => true, '$db' => 'admin']);
                }
            }
        } catch (Throwable $error) {
            rescue(fn () => $this->tidy(), report: false);
            throw $error;
        }

        return ['ran' => max($ran, count($all)), 'skipped' => $skipped];
    }

    /** @return array<string, mixed> */
    private function options(stdClass $one): array
    {
        $given = Bson::unjson((string) ($one->metadata ?? '{}') ?: '{}');

        return array_diff_key(get_object_vars($given->options ?? new stdClass), ['uuid' => 1, 'create' => 1, 'autoIndexId' => 1]);
    }

    /** @return list<stdClass> */
    private function indexes(stdClass $one): array
    {
        $given = Bson::unjson((string) ($one->metadata ?? '{}') ?: '{}');
        $all = [];
        foreach ((array) ($given->indexes ?? []) as $index) {
            if ($index instanceof stdClass && ($index->name ?? '') !== '_id_') {
                unset($index->ns, $index->background);
                $all[] = $index;
            }
        }

        return $all;
    }

    private function drop(string $collection): void
    {
        try {
            $this->wire()->run(['drop' => $collection]);
        } catch (Fault $fault) {
            if ($fault->sign !== '26') {
                throw $fault;
            }
        }
    }

    /** What an earlier try left lying. */
    private function tidy(): void
    {
        foreach ($this->wire()->all(['listCollections' => 1, 'nameOnly' => true, 'cursor' => new stdClass]) as $raw) {
            $name = (string) $raw->read()->name;
            if (str_starts_with($name, self::AWAY)) {
                $this->drop($name);
            }
        }
    }

    public function clear(Closure $beat): void
    {
        $this->tidy();
        foreach (array_reverse($this->all()) as $one) {
            $this->drop((string) $one->name);
            $beat();
        }
    }
}
