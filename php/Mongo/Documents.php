<?php

declare(strict_types=1);

namespace Databases\Mongo;

use Databases\Base;
use Databases\Engines\Mongo as Engine;
use Databases\Rules;
use Databases\Trouble;
use Databases\Wire\Bson;
use Databases\Wire\Fault;
use Databases\Wire\Mongo;
use Databases\Wire\Raw;
use Databases\Wire\Unfit;
use stdClass;

/** Collections and documents, as the user of the database. Documents travel as MongoDB's Extended JSON, written here and never by the browser. */
final class Documents
{
    private const int EDITED = 1024 * 1024;

    private const int PREVIEW = 8;

    /** They run programs inside the database, or write from within a reading statement. */
    private const array NEVER = ['$where', '$function', '$accumulator', '$out', '$merge'];

    private readonly Mongo $wire;

    private readonly int $limit;

    public function __construct(Base $base)
    {
        $seconds = max(3, Rules::number('seconds'));
        $this->limit = $seconds * 1000;
        $this->wire = Engine::as($base->own ?? throw Trouble::say('other_kind'), $seconds + 3);
    }

    /** @return list<array<string, mixed>> */
    public function collections(): array
    {
        $all = [];
        $end = microtime(true) + 5;
        foreach ($this->wire->all(['listCollections' => 1, 'cursor' => new stdClass]) as $raw) {
            $one = $raw->read();
            $name = (string) $one->name;
            if (str_starts_with($name, 'system.') || str_starts_with($name, Move::AWAY)) {
                continue;
            }
            $view = ($one->type ?? '') === 'view';
            // Each one is asked for by itself, so on a slow host the last ones stay without numbers.
            $about = $view || microtime(true) > $end ? null : rescue(fn (): ?stdClass => ($this->wire->all(['aggregate' => $name, 'pipeline' => [['$collStats' => ['storageStats' => new stdClass]], ['$project' => ['c' => '$storageStats.count', 's' => ['$add' => ['$storageStats.storageSize', '$storageStats.totalIndexSize']], 'i' => '$storageStats.nindexes']]], 'cursor' => new stdClass])[0] ?? null)?->read(), null, false);
            $all[] = ['name' => $name, 'view' => $view, 'type' => (string) ($one->type ?? 'collection'), 'rows' => $about === null ? null : (int) Mongo::number($about->c ?? 0), 'size' => $about === null ? null : (int) Mongo::number($about->s ?? 0), 'indexes' => $about === null ? null : (int) Mongo::number($about->i ?? 0)];
        }
        usort($all, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $all;
    }

    /** @return list<array<string, mixed>> */
    public function indexes(string $collection): array
    {
        return array_map(function (Raw $raw): array {
            $one = $raw->read();

            return ['name' => (string) $one->name, 'keys' => Bson::json($one->key ?? new stdClass), 'unique' => ($one->unique ?? false) === true || $one->name === '_id_', 'expires' => isset($one->expireAfterSeconds) ? (int) Mongo::number($one->expireAfterSeconds) : null];
        }, $this->wire->all(['listIndexes' => $collection, 'cursor' => new stdClass]));
    }

    /** A part of a question, from what a person typed. */
    public static function given(?string $text): stdClass
    {
        if ($text === null || trim($text) === '') {
            return new stdClass;
        }
        $given = Bson::unjson($text);

        return $given instanceof stdClass ? self::harmless($given) : throw new Unfit('json');
    }

    /**
     * @template T of mixed
     *
     * @param  T  $given
     * @return T
     */
    private static function harmless(mixed $given): mixed
    {
        foreach (is_array($given) || $given instanceof stdClass ? $given : [] as $name => $value) {
            if (in_array($name, self::NEVER, true)) {
                throw Trouble::say('mongo_never', ['name' => (string) $name]);
            }
            self::harmless($value);
        }

        return $given;
    }

    /** @param array{collection: string, filter: string|null, sort: string|null, page: int, per: int} $want @return array<string, mixed> */
    public function page(array $want): array
    {
        $filter = self::given($want['filter']);
        $sort = self::given($want['sort']);
        $rows = [];
        $room = 8 << 20;
        $this->wire->each(['find' => $want['collection'], 'filter' => $filter, 'sort' => $sort, 'skip' => ($want['page'] - 1) * $want['per'], 'limit' => $want['per'] + 1, 'batchSize' => 20, 'maxTimeMS' => $this->limit], function (Raw $raw) use (&$rows, &$room): bool {
            $rows[] = self::shown($raw);

            return ($room -= strlen($raw->bytes)) > 0;
        });
        $more = count($rows) > $want['per'];
        $empty = get_object_vars($filter) === [];
        // Exact up to a hundred thousand. Without a question the database knows its own number.
        $total = $empty ? (int) Mongo::number($this->wire->run(['count' => $want['collection'], 'maxTimeMS' => $this->limit])->n ?? 0)
            : rescue(fn (): int => (int) Mongo::number($this->wire->run(['count' => $want['collection'], 'query' => $filter, 'limit' => 100_001, 'maxTimeMS' => min(3000, $this->limit)])->n ?? 0), null, false);

        return ['rows' => array_slice($rows, 0, $want['per']), 'more' => $more, 'total' => $total === null ? null : ($empty ? $total : min($total, 100_000)), 'beyond' => ! $empty && $total > 100_000];
    }

    /** Answers to a pipeline that only reads. @return array<string, mixed> */
    public function pipeline(string $collection, string $text, int $most): array
    {
        $given = Bson::unjson($text);
        if ($given instanceof stdClass) {
            $given = [$given];
        }
        if (! is_array($given) || ! array_all($given, fn (mixed $step): bool => $step instanceof stdClass)) {
            throw new Unfit('json');
        }
        self::harmless($given);
        $rows = [];
        $room = 4 << 20;
        $this->wire->each(['aggregate' => $collection, 'pipeline' => [...$given, ['$limit' => $most + 1]], 'cursor' => new stdClass, 'maxTimeMS' => $this->limit], function (Raw $raw) use (&$rows, &$room): bool {
            $rows[] = self::shown($raw);

            return ($room -= strlen($raw->bytes)) > 0;
        });

        return ['rows' => array_slice($rows, 0, $most), 'more' => count($rows) > $most || $room <= 0];
    }

    /** @return array<string, mixed> one line of the list */
    private static function shown(Raw $raw): array
    {
        $document = $raw->read();
        $fields = [];
        foreach (get_object_vars($document) as $name => $value) {
            if (count($fields) === self::PREVIEW) {
                break;
            }
            [$kind, $text] = self::plain($value);
            $fields[] = ['name' => (string) $name, 'kind' => $kind, 'value' => mb_strimwidth($text, 0, 120, '…')];
        }

        return ['id' => property_exists($document, '_id') ? Bson::json($document->_id) : null, 'fields' => $fields, 'count' => count(get_object_vars($document)), 'size' => strlen($raw->bytes)];
    }

    /** @return array{string, string} the kind of a value and how people write it */
    private static function plain(mixed $value): array
    {
        $special = $value instanceof stdClass && count(get_object_vars($value)) === 1 ? (string) array_key_first(get_object_vars($value)) : '';

        return match (true) {
            $value === null => ['null', ''],
            is_bool($value) => ['bool', $value ? 'true' : 'false'],
            is_int($value) => ['int', (string) $value],
            is_float($value) => ['double', trim(Bson::json($value))],
            is_string($value) => ['text', $value],
            $special === '$oid' => ['oid', (string) $value->{'$oid'}],
            $special === '$numberLong' => ['long', (string) $value->{'$numberLong'}],
            $special === '$numberDecimal' => ['decimal', (string) $value->{'$numberDecimal'}],
            $special === '$date' && is_string($value->{'$date'}) => ['date', $value->{'$date'}],
            default => ['json', Bson::json($value, true)],
        };
    }

    /** Back from the form. */
    private static function value(string $kind, string $text): mixed
    {
        return match ($kind) {
            'null' => null,
            'text' => $text,
            'bool' => $text === 'true',
            'int' => preg_match('/^-?\d{1,10}$/D', trim($text)) === 1 && abs((int) $text) <= 2147483647 ? (int) $text : throw new Unfit('number'),
            'double' => is_numeric(trim($text)) ? (float) $text : (object) ['$numberDouble' => trim($text)],
            'long' => (object) ['$numberLong' => trim($text)], 'decimal' => (object) ['$numberDecimal' => trim($text)],
            'oid' => (object) ['$oid' => trim($text)], 'date' => (object) ['$date' => trim($text)],
            'json' => Bson::unjson($text),
            default => throw Trouble::say('wrong_input'),
        };
    }

    private function find(string $collection, string $id): Raw
    {
        $found = $this->wire->all(['find' => $collection, 'filter' => ['_id' => ['$eq' => Bson::unjson($id)]], 'limit' => 1, 'singleBatch' => true, 'maxTimeMS' => $this->limit]);

        return $found[0] ?? throw Trouble::say('document_gone', status: 409);
    }

    /** @return array<string, mixed> */
    public function read(string $collection, string $id): array
    {
        $raw = $this->find($collection, $id);
        if (strlen($raw->bytes) > self::EDITED) {
            return ['long' => true, 'size' => strlen($raw->bytes), 'text' => mb_strcut(Bson::json($raw->read(), true), 0, 100_000), 'fields' => [], 'mark' => $raw->mark(), 'strange' => false];
        }
        $document = $raw->read();
        $fields = [];
        foreach (get_object_vars($document) as $name => $value) {
            [$kind, $text] = self::plain($value);
            $fields[] = ['name' => (string) $name, 'kind' => $kind, 'value' => $text];
        }

        // What this page cannot write back exactly may be looked at, not changed.
        return ['long' => false, 'size' => strlen($raw->bytes), 'text' => Bson::json($document, true), 'fields' => $fields, 'mark' => $raw->mark(), 'strange' => Bson::strange($document, $raw->bytes)];
    }

    /** @param array{text?: string, fields?: list<array{name: string, kind: string, value: string}>} $given */
    private static function document(array $given): stdClass
    {
        if (isset($given['text'])) {
            $document = Bson::unjson($given['text']);

            return $document instanceof stdClass ? $document : throw new Unfit('json');
        }
        $document = new stdClass;
        foreach ($given['fields'] ?? [] as $field) {
            if ($field['name'] === '' || property_exists($document, $field['name'])) {
                throw Trouble::say('field_name', ['name' => $field['name']]);
            }
            $document->{$field['name']} = self::value($field['kind'], $field['value']);
        }

        return $document;
    }

    /** @param array<string, mixed> $given */
    public function add(string $collection, array $given): string
    {
        $document = self::document($given);
        if (! property_exists($document, '_id')) {
            $with = new stdClass;
            $with->_id = (object) ['$oid' => bin2hex(pack('N', time()).random_bytes(8))];
            foreach (get_object_vars($document) as $name => $value) {
                $with->{$name} = $value;
            }
            $document = $with;
        }
        $this->wire->run(['insert' => $collection, 'documents' => [new Raw(Bson::encode($document))]]);

        return Bson::json($document->_id);
    }

    /** @param array<string, mixed> $given */
    public function change(string $collection, string $id, array $given, string $mark): void
    {
        $document = self::document($given);
        $now = $this->same($collection, $id, $mark);
        if (Bson::json($document->_id ?? null) !== Bson::json($now->read()->_id)) {
            throw Trouble::say('id_stays');
        }
        $answer = $this->wire->run(['update' => $collection, 'updates' => [['q' => $this->exactly($id, $now), 'u' => new Raw(Bson::encode($document)), 'multi' => false]]]);
        if ((int) Mongo::number($answer->n ?? 0) !== 1) {
            throw Trouble::say('document_changed', status: 409);
        }
    }

    public function remove(string $collection, string $id, string $mark): void
    {
        $now = $this->same($collection, $id, $mark);
        if ((int) Mongo::number($this->wire->run(['delete' => $collection, 'deletes' => [['q' => $this->exactly($id, $now), 'limit' => 1]]])->n ?? 0) !== 1) {
            throw Trouble::say('document_changed', status: 409);
        }
    }

    private function same(string $collection, string $id, string $mark): Raw
    {
        $now = $this->find($collection, $id);

        return hash_equals($now->mark(), $mark) ? $now : throw Trouble::say('document_changed', status: 409);
    }

    /** Only if it still is what we just saw, also in the moment it is written. @return array<string, mixed> */
    private function exactly(string $id, Raw $now): array
    {
        return ['_id' => ['$eq' => Bson::unjson($id)], '$expr' => ['$eq' => ['$$ROOT', ['$literal' => $now]]]];
    }

    public function create(string $collection): void
    {
        if (preg_match('/^(?!system\.)[^$\0]{1,120}$/uD', $collection) !== 1 || str_starts_with($collection, Move::AWAY)) {
            throw Trouble::say('collection_name');
        }
        $this->wire->run(['create' => $collection]);
    }

    public function drop(string $collection): void
    {
        try {
            $this->wire->run(['drop' => $collection]);
        } catch (Fault $fault) {
            throw $fault->sign === '26' ? Trouble::say('no_collection', status: 404) : $fault;
        }
    }
}
