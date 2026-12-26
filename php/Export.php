<?php

declare(strict_types=1);

namespace Databases;

use Pterodactyl\Models\Database;
use ZipArchive;

/**
 * Writes a database to a file: as SQL that this extension, phpMyAdmin and the program "mysql" read, or as CSV. Rows go from the
 * connection to the file one by one. Everything one part writes comes from one moment of the database.
 */
final class Export
{
    private const string GAPS = '# ';

    private Link $link;

    /** @var array<string, mixed> */
    private array $about;

    /** @var resource|null */
    private $out;

    /** Bytes in the file before the part that packs it, and what is not written yet. */
    private string $text = '';

    private int $written = 0;

    /** Where the file ended before a table that has to be begun again. */
    private ?int $rewind = null;

    public function __construct(private readonly Task $task, private readonly Database $base) {}

    public function go(float $until): bool
    {
        $began = microtime(true);
        $this->about = $this->task->about + ['tables' => [], 'form' => 'sql', 'what' => 'both', 'gz' => false, 'for' => 'excel', 'i' => 0, 'after' => null, 'size' => 0, 'phase' => 'tables', 'left' => []];
        $this->link = Link::open($this->base, 50);
        // Times of TIMESTAMP columns are written in UTC, and the file says so.
        $this->link->run("SET SESSION time_zone='+00:00', net_write_timeout=120");
        $this->link->run('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->link->run('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        $csv = $this->about['form'] === 'csv';
        if (! $csv && $this->about['phase'] === 'tables' && $this->about['i'] === 0 && $this->about['after'] === null) {
            $this->about['size'] = 0;
            $this->open('out');
            $this->put("-- Zrzur Byteprint, Databases\n-- ".str_replace(["\n", "\r"], self::GAPS, $this->base->database).', '.gmdate('Y-m-d H:i')." UTC\n\nSET NAMES utf8mb4;\nSET @OLD_TIME_ZONE=@@TIME_ZONE, TIME_ZONE='+00:00';\nSET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0;\nSET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0;\nSET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
        }
        for (; $this->about['phase'] === 'tables' && $this->about['i'] < count($this->about['tables']); $this->next()) {
            if (microtime(true) > $until) {
                return $this->pause();
            }
            $this->open($csv ? "t{$this->about['i']}" : 'out');
            $table = Table::find($this->link, $this->about['tables'][$this->about['i']]);
            if ($table->view && ! $csv) {
                $this->standIn($table);

                continue;
            }
            $this->flush();
            $start = $this->about['size'] + $this->written;
            if ($this->about['after'] === null && ! $csv && $this->about['what'] !== 'data') {
                $made = $this->link->ask('SHOW CREATE TABLE '.$table->sql())->fetch(\PDO::FETCH_NUM);
                $this->put("\nDROP TABLE IF EXISTS {$table->sql()};\n{$made[1]};\n");
            }
            if ($this->about['what'] !== 'structure' && ! $this->rows($table, $csv, $until, microtime(true) - $began < 3)) {
                // Without a key it begins again next time, with its structure.
                $this->rewind = $table->key === [] ? $start : null;

                return $this->pause();
            }
        }
        if ($csv) {
            return $this->bundle();
        }
        if ($this->about['phase'] === 'tables') {
            $this->open('out');
            if ($this->about['what'] !== 'data') {
                $this->views();
                $this->programs();
            }
            $this->put("\nSET SQL_MODE=@OLD_SQL_MODE;\nSET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS;\nSET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS;\nSET TIME_ZONE=@OLD_TIME_ZONE;\n");
            $this->about['phase'] = 'end';
            $this->about['size'] = $this->close();
        }
        $this->task->note($this->about);

        return true;
    }

    private function next(): void
    {
        $this->about['i']++;
        $this->about['after'] = null;
        if ($this->about['form'] === 'csv') {
            $this->close();
            $this->about['size'] = 0;
        }
        $this->task->done = min($this->about['i'], $this->task->total);
        $this->task->still();
    }

    private function pause(): bool
    {
        $end = $this->close();
        $this->about['size'] = $this->rewind ?? $end;
        $this->task->note($this->about, $this->task->kind === 'export' ? $this->about['i'] : 0);

        return false;
    }

    /** Goes on at the end of what the last part finished. Whatever a broken part left behind that is cut off. */
    private function open(string $name): void
    {
        if ($this->out !== null) {
            return;
        }
        $file = @fopen($this->task->file($name), 'c+b') ?: throw Trouble::say('no_room');
        ftruncate($file, $this->about['size']);
        fseek($file, 0, SEEK_END);
        $this->out = $file;
        $this->written = 0;
    }

    private function put(string $text): void
    {
        $this->text .= $text;
        if (strlen($this->text) > 1024 * 1024) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        if ($this->text === '' || $this->out === null) {
            return;
        }
        // Several packed pieces one behind the other are one valid .gz.
        $text = $this->packs() ? (string) gzencode($this->text, 6) : $this->text;
        $this->text = '';
        Room::need(strlen($text));
        $this->task->still();
        if (fwrite($this->out, $text) !== strlen($text)) {
            throw Trouble::say('no_room');
        }
        $this->written += strlen($text);
        $most = (int) ($this->about['most'] ?? Rules::number('export_megabytes') << 20);
        if ($this->about['size'] + $this->written > $most) {
            throw Trouble::say('export_too_big', ['size' => $most >> 20]);
        }
    }

    private function packs(): bool
    {
        return $this->about['gz'] && ($this->about['form'] === 'sql' || count($this->about['tables']) === 1);
    }

    private function close(): int
    {
        $this->flush();
        if ($this->out !== null) {
            fclose($this->out);
            $this->out = null;
        }

        return $this->about['size'] + $this->written;
    }

    /** @return bool whether the table is finished */
    private function rows(Table $table, bool $csv, float $until, bool $fresh): bool
    {
        $columns = array_values(array_filter($table->columns, fn (array $column): bool => $csv || ! $column['made']));
        if ($columns === []) {
            return true;
        }
        $names = array_map(fn (array $column): string => Link::name($column['name']), $columns);
        $keyed = array_map($table->keyed(...), $table->key);
        $take = array_map(fn (array $column, string $name): string => match (true) {
            $column['kind'] === 'bits' => "BIN($name + 0)",
            $csv && $column['kind'] === 'shape' => "ST_AsText($name)",
            // For a person 0.1 is enough, for a database only 0.10000000149011612 is the same number.
            $column['about'] && ! $this->harmless() => "$name + 0e0",
            default => $name,
        }, $columns, $names);
        $sql = 'SELECT '.implode(', ', [...$take, ...$keyed]).' FROM '.$table->sql().$this->after($table)
            .($table->key === [] ? '' : ' ORDER BY '.implode(', ', array_map(Link::name(...), $table->key)));
        if ($csv && $this->about['after'] === null) {
            // The mark in front tells spreadsheets that it is UTF-8.
            $this->put("\u{FEFF}".implode(',', array_map(fn (array $column): string => $this->field($column['name'], 'text'), $columns))."\r\n");
        }
        $count = count($columns);
        $begin = "INSERT INTO {$table->sql()} (".implode(', ', $names).") VALUES\n";
        $line = 0;
        $answer = $this->link->stream($sql);
        $last = null;
        // Without a key there is no way to go on in the middle, so such a table gets all the time a job has.
        $end = $table->key === [] ? ($fresh ? $until + 25 : $until) : $until;
        while (($row = $answer->fetch()) !== false) {
            $cells = [];
            for ($at = 0; $at < $count; $at++) {
                $cells[] = $csv ? $this->field($row[$at], $columns[$at]['kind']) : $this->literal($row[$at], $columns[$at]['kind']);
            }
            if ($csv) {
                $this->put(implode(',', $cells)."\r\n");
            } else {
                $values = '('.implode(',', $cells).')';
                $this->put(($line === 0 ? $begin : ",\n").$values);
                $line += strlen($values);
                if ($line > 512 * 1024) {
                    $this->put(";\n");
                    $line = 0;
                }
            }
            $last = $row;
            if (microtime(true) > $end) {
                $this->link->kill();
                rescue(fn () => $answer->closeCursor(), report: false);
                if ($table->key === []) {
                    if ($fresh) {
                        throw Trouble::say('no_key_too_big', ['name' => $table->name]);
                    }
                    return false;
                }
                if ($line > 0) {
                    $this->put(";\n");
                }
                $this->about['after'] = array_slice($last, $count);

                return false;
            }
        }
        if ($line > 0) {
            $this->put(";\n");
        }
        $answer->closeCursor();

        return true;
    }

    private function after(Table $table): string
    {
        if ($this->about['after'] === null || $table->key === []) {
            return '';
        }
        $parts = $same = [];
        foreach ($table->key as $at => $name) {
            $value = (string) $this->about['after'][$at];
            $value = match (true) {
                $table->columns[$name]['kind'] === 'binary' => "x'$value'",
                $table->columns[$name]['kind'] === 'bits' => "b'$value'",
                $table->columns[$name]['about'] => Table::exact($value) ?? throw Trouble::say('wrong_key'),
                default => $this->link->pdo->quote($value),
            };
            $name = Link::name($name);
            $parts[] = '('.implode(' AND ', [...$same, "$name > $value"]).')';
            $same[] = "$name = $value";
        }

        return ' WHERE '.implode(' OR ', $parts);
    }

    private function literal(?string $value, string $kind): string
    {
        return match (true) {
            $value === null => 'NULL',
            $kind === 'number' => $value,
            $kind === 'bits' => "b'$value'",
            $kind === 'binary' || $kind === 'shape' => $value === '' ? "''" : '0x'.bin2hex($value),
            default => $this->link->pdo->quote($value),
        };
    }

    /** Whether it is a CSV for a spreadsheet. */
    private function harmless(): bool
    {
        return $this->about['form'] === 'csv' && $this->about['for'] === 'excel';
    }

    /**
     * A text that begins like a formula is one for Excel, and players choose their own names. An apostrophe in front makes it a text
     * again. Some programs also cut at a semicolon or a new line inside of a text, so what follows there counts as a beginning, too.
     */
    public static function tamed(string $value): string
    {
        return preg_match('/^[+-]?\d+(?:[.,]\d+)?$/D', $value) === 1 ? $value : (string) preg_replace('/(?:^|(?<=[;\t\r\n]))(?=[=+\-@\t\r]|\xEF\xBC[\x8B\x8D\x9D\xA0])/', "'", $value);
    }

    /** NULL is nothing at all, an empty text is a pair of quotes. */
    private function field(?string $value, string $kind): string
    {
        if ($value !== null && ! in_array($kind, ['number', 'bits', 'binary', 'date'], true) && $this->harmless()) {
            $value = self::tamed($value);
        }

        return match (true) {
            $value === null => '',
            $kind === 'binary' => $value === '' ? '""' : '0x'.bin2hex($value),
            $value === '' || strpbrk($value, ",;\"\r\n\t") !== false || $value !== trim($value) => '"'.str_replace('"', '""', $value).'"',
            default => $value,
        };
    }

    /** A view may need another one that comes later. So all get a simple one first, and the real ones follow at the end. */
    private function standIn(Table $view): void
    {
        if ($this->about['what'] === 'data' || $view->columns === []) {
            return;
        }
        $this->put("\nDROP VIEW IF EXISTS {$view->sql()};\nDROP TABLE IF EXISTS {$view->sql()};\nCREATE VIEW {$view->sql()} AS SELECT ".implode(', ', array_map(fn (array $column): string => '1 AS '.Link::name($column['name']), $view->columns)).";\n");
    }

    private function views(): void
    {
        foreach ($this->about['tables'] as $name) {
            $table = Table::find($this->link, $name);
            if ($table->view) {
                // One that points to a table that is gone cannot be shown.
                $made = $table->columns === [] ? null : rescue(fn () => $this->link->ask('SHOW CREATE VIEW '.$table->sql())->fetch(\PDO::FETCH_NUM), report: false);
                if (! is_array($made)) {
                    $this->about['left'][] = "view $name";

                    continue;
                }
                $this->put("\nDROP VIEW IF EXISTS {$table->sql()};\n".Statement::ownerless($made[1]).";\n");
            }
        }
    }

    /** Triggers of the tables, and with the whole database its procedures, functions and events. */
    private function programs(): void
    {
        $tables = $this->about['tables'];
        $lists = [['TRIGGER', 'SELECT TRIGGER_NAME AS name, EVENT_OBJECT_TABLE AS owner FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY EVENT_OBJECT_TABLE, ACTION_ORDER']];
        if ($this->about['all'] ?? false) {
            $lists[] = ['PROCEDURE', "SELECT ROUTINE_NAME AS name, NULL AS owner FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE'"];
            $lists[] = ['FUNCTION', "SELECT ROUTINE_NAME AS name, NULL AS owner FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'FUNCTION'"];
            $lists[] = ['EVENT', 'SELECT EVENT_NAME AS name, NULL AS owner FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()'];
        }
        foreach ($lists as [$kind, $list]) {
            foreach ($this->link->all($list) as $row) {
                if ($row['owner'] !== null && ! in_array($row['owner'], $tables, true)) {
                    continue;
                }
                $name = Link::name((string) $row['name']);
                $made = array_change_key_case($this->link->ask("SHOW CREATE $kind $name")->fetch(), CASE_LOWER);
                $text = $made['create '.strtolower($kind)] ?? $made['sql original statement'] ?? null;
                // The database hides the text of a procedure that somebody else made.
                if (! is_string($text) || $text === '') {
                    $this->about['left'][] = strtolower($kind).' '.$row['name'];

                    continue;
                }
                $delimiter = ';;';
                while (str_contains($text, $delimiter)) {
                    $delimiter .= ';';
                }
                $mode = implode(',', array_intersect(explode(',', strtoupper((string) ($made['sql_mode'] ?? ''))), Link::MODES));
                $this->put("\nDROP $kind IF EXISTS $name;\nSET SQL_MODE='$mode';\nDELIMITER $delimiter\n".Statement::ownerless($text)." $delimiter\nDELIMITER ;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
            }
        }
    }

    /** One table is one file. Several come in a .zip. */
    private function bundle(): bool
    {
        $this->close();
        $tables = $this->about['tables'];
        if (count($tables) === 1) {
            rename($this->task->file('t0'), $this->task->file('out'));
            $this->task->note($this->about);

            return true;
        }
        Room::need(array_sum(array_map(fn (int $at): int => (int) filesize($this->task->file("t$at")), array_keys($tables))));
        $zip = new ZipArchive;
        if ($zip->open($this->task->file('out'), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw Trouble::say('no_room');
        }
        $names = [];
        $total = 0;
        foreach ($tables as $at => $table) {
            $total += (int) filesize($this->task->file("t$at"));
        }
        foreach ($tables as $at => $table) {
            $clean = trim((string) preg_replace('/[^\p{L}\p{N}_. -]+/u', '_', $table), '. ') ?: 'table';
            $name = $clean;
            for ($n = 2; isset($names[mb_strtolower($name)]); $n++) {
                $name = "$clean ($n)";
            }
            $names[mb_strtolower($name)] = true;
            $zip->addFile($this->task->file("t$at"), "$name.csv");
            // Packing much more than this would take longer than a job may.
            $zip->setCompressionName("$name.csv", $total > 300 * 1024 * 1024 ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE);
        }
        if (! $zip->close()) {
            throw Trouble::say('no_room');
        }
        foreach (array_keys($tables) as $at) {
            unlink($this->task->file("t$at"));
        }
        $this->task->note($this->about);

        return true;
    }
}
