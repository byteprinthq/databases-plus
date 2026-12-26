<?php

declare(strict_types=1);

namespace Databases;

use Pterodactyl\Models\Database;
use Throwable;

/**
 * Reads a file of SQL into a database, statement by statement. After every batch the place in the file is kept, so the next part goes
 * on exactly there. "open" is true from just before a batch is saved until its place is: who finds it true does not know what was
 * saved, and must not run it twice.
 */
final class Import
{
    /** Client character sets in which a quote is always a quote. In others, such as GBK, it can be the half of a letter. */
    private const array CHARSETS = ['utf8', 'utf8mb3', 'utf8mb4', 'binary', 'ascii', 'latin1', 'latin2', 'latin5', 'latin7', 'cp1250', 'cp1251', 'cp1256', 'cp1257', 'cp850', 'cp852', 'cp866', 'koi8r', 'koi8u', 'greek', 'hebrew'];

    private const int PIECE = 256 * 1024;

    private const int BATCH = 500;

    private Link $link;

    private bool $saving = false;

    private int $batch = 0;

    private float $since = 0;

    /** @var array<string, true> variables of the file, as mysqldump keeps the settings from before in them */
    private array $variables = [];

    private bool $settings = false;

    /** @param int $before bytes of the task that were done before this file, when it is only half of the way */
    public function __construct(private readonly Task $task, private readonly Database $base, private readonly int $before = 0) {}

    public function go(float $until): bool
    {
        $about = $this->task->about;
        if ($about['open'] ?? false) {
            throw Trouble::say('interrupted_at', ['line' => $about['line'] ?? 1]);
        }
        $file = $this->task->file('in');
        if (! ($about['unpacked'] ?? false)) {
            $this->unpack($file);
            $about = $this->task->about;
        }
        $this->link = Link::open($this->base, 40)->write();
        $this->restore($about['session'] ?? null);
        $limit = (int) $this->link->value('SELECT @@max_allowed_packet');
        $most = min(16 * 1024 * 1024, max(1024, $limit));

        $cutter = new Cutter((int) ($about['at'] ?? 0), (int) ($about['line'] ?? 1), $about['delimiter'] ?? ';', $most);
        $from = @fopen($file, 'rb') ?: throw Trouble::say('file_gone');
        fseek($from, $cutter->offset());
        $line = $cutter->line();
        $this->since = microtime(true);
        try {
            do {
                $piece = (string) fread($from, self::PIECE);
                $last = $piece === '' || feof($from);
                $cutter->feed($piece);
                while (($next = $cutter->next($last)) !== null) {
                    [$sql, $line] = $next;
                    $this->one($sql, $cutter);
                    if (microtime(true) > $until) {
                        $this->keep($cutter);
                        $this->task->note(['session' => $this->session()]);

                        return false;
                    }
                }
            } while (! $last);
        } catch (Throwable $error) {
            throw $this->stumble($error, $line);
        } finally {
            fclose($from);
        }
        $this->keep($cutter);
        if (($this->task->about['ran'] ?? 0) === 0) {
            throw Trouble::say('nothing_in_it');
        }

        return true;
    }

    private function one(string $sql, Cutter $cutter): void
    {
        $sql = Words::plain($sql, $this->link->version, $this->link->maria);
        if (Statement::fits($sql) === 'skip') {
            if (Words::of($sql, 1) !== []) {
                $this->task->about = [...$this->task->about, 'skipped' => ($this->task->about['skipped'] ?? 0) + 1];
            }

            return;
        }
        [$first] = Words::of($sql, 1);
        if ($first[1] === 'SET') {
            $this->set($sql);

            return;
        }
        $rows = in_array($first[1], ['INSERT', 'REPLACE', 'UPDATE', 'DELETE'], true);
        if (! $rows) {
            // Saves by itself, together with whatever came before it.
            $this->keep($cutter, false);
            $this->task->note(['open' => true]);
            try {
                $this->link->run(Statement::ownerless($sql));
            } catch (Throwable $error) {
                $this->task->note(['open' => false]);
                throw $error;
            }
            $this->ran();
            $this->keep($cutter);

            return;
        }
        if (! $this->saving) {
            $this->link->pdo->beginTransaction();
            $this->saving = true;
        }
        $this->link->run($sql);
        $this->ran();
        if (++$this->batch >= self::BATCH || microtime(true) - $this->since > 2) {
            $this->keep($cutter);
        }
    }

    /** Saves what came before the mistake, so that the line we name is the truth, and says so when that did not work. */
    private function stumble(Throwable $error, int $line): Trouble
    {
        $trouble = Trouble::from($error);
        $why = $trouble->getMessage();
        if ($trouble->about['halts'] ?? false) {
            // Between two batches: everything up to here is saved.
            return $trouble;
        }
        if ($trouble->about['lost'] ?? false) {
            return Trouble::say('stopped_unknown', ['line' => $line, 'saved' => $this->task->about['line'] ?? 1, 'why' => $why]);
        }
        // After a deadlock the database has already taken back the whole batch.
        if ($this->saving && (Trouble::code($error) === 1213 || ! rescue(fn (): bool => $this->link->pdo->commit(), false, false))) {
            return Trouble::say('stopped_saved_to', ['line' => $line, 'saved' => $this->task->about['line'] ?? 1, 'why' => $why], about: $trouble->about);
        }

        return Trouble::say('stopped_at_line', ['line' => $line, 'why' => $why], about: $trouble->about);
    }

    private function ran(): void
    {
        $this->task->about = [...$this->task->about, 'ran' => ($this->task->about['ran'] ?? 0) + 1];
    }

    /** @param bool $here whether the statement before the place of the cutter is done; if not, only the batch before it is saved */
    private function keep(Cutter $cutter, bool $here = true): void
    {
        if ($this->saving) {
            $this->task->note(['open' => true]);
            $this->link->commit();
            $this->saving = false;
        }
        $this->batch = 0;
        $this->since = microtime(true);
        if ($here) {
            $this->task->note(['open' => false, 'at' => $cutter->offset(), 'line' => $cutter->line(), 'delimiter' => $cutter->delimiter()], $this->before + $cutter->offset());
            $this->task->still();
        }
    }

    private function set(string $sql): void
    {
        $this->link->run($sql);
        $this->settings = true;
        foreach (Statement::settings(Words::of($sql)) as $name) {
            if ($name !== null && str_starts_with($name, '@') && ! str_starts_with($name, '@@') && count($this->variables) < 200) {
                $this->variables[$name] = true;
            }
        }
        $charset = (string) $this->link->value('SELECT @@SESSION.character_set_client');
        if (! in_array($charset, self::CHARSETS, true)) {
            throw Trouble::say('charset', ['name' => $charset]);
        }
        $this->link->tame();
    }

    /** How the file set up its connection, for the next part. @return array<string, mixed> */
    private function session(): array
    {
        $session = ['set' => []];
        foreach (['character_set_client', 'character_set_connection', 'character_set_results', 'collation_connection', 'sql_mode', 'time_zone', 'foreign_key_checks', 'unique_checks'] as $name) {
            $session['set'][$name] = $this->link->value("SELECT @@SESSION.$name");
        }
        foreach (array_keys($this->variables) as $name) {
            $session['variables'][$name] = $this->link->value("SELECT $name");
        }

        return $session;
    }

    /** @param array<string, mixed>|null $session */
    private function restore(?array $session): void
    {
        if ($session === null) {
            // As the program "mysql" would have it: the mode of the host, not our stricter one.
            $this->link->run('SET SESSION sql_mode=@@GLOBAL.sql_mode');
            $this->link->tame();

            return;
        }
        foreach ($session['variables'] ?? [] as $name => $value) {
            $this->variables[$name] = true;
            $this->link->run("SET $name = ".($value === null ? 'NULL' : $this->link->pdo->quote($value)));
        }
        foreach ($session['set'] as $name => $value) {
            $this->link->run("SET SESSION $name = ".($value === null ? 'NULL' : (ctype_digit((string) $value) ? $value : $this->link->pdo->quote($value))));
        }
    }

    /** Unpacks a .gz in one go, so that every later part can jump to its place. */
    private function unpack(string $file): void
    {
        $head = (string) file_get_contents($file, length: 4);
        if (str_starts_with($head, "\x1f\x8b")) {
            // The size that was allowed when the file was handed over.
            $most = (int) ($this->task->about['most'] ?? Rules::number('import_megabytes')) * 1024 * 1024 * 8;
            $in = @fopen($file, 'rb') ?: throw Trouble::say('file_gone');
            $out = @fopen("$file.open", 'wb') ?: throw Trouble::say('no_room');
            $size = $next = 0;
            $end = microtime(true) + ($this->task->byItself() ? 3600 : 45);
            $unpacker = inflate_init(ZLIB_ENCODING_GZIP);
            $whole = false;
            try {
                // Small pieces, because each may become a thousand times as large. gzread() says nothing when a file is broken.
                while (($packed = (string) fread($in, 16 * 1024)) !== '') {
                    if ($whole) {
                        // A packed file may be followed by another one. Anything else behind it is ignored, as gzip does.
                        if (! str_starts_with($packed, "\x1f\x8b")) {
                            break;
                        }
                        $unpacker = inflate_init(ZLIB_ENCODING_GZIP);
                        $whole = false;
                    }
                    $before = inflate_get_read_len($unpacker);
                    $piece = @inflate_add($unpacker, $packed);
                    if ($piece === false) {
                        throw Trouble::say('broken_gz');
                    }
                    if ($whole = inflate_get_status($unpacker) === ZLIB_STREAM_END) {
                        fseek($in, inflate_get_read_len($unpacker) - $before - strlen($packed), SEEK_CUR);
                    }
                    $size += strlen($piece);
                    if ($size >= $next) {
                        // 16 KiB packed can be 16 MiB, so the reserve is far larger than one step.
                        $next = $size + 1024 * 1024;
                        Room::need(strlen($piece));
                        $this->task->still();
                    }
                    if ($size > $most || microtime(true) > $end) {
                        throw Trouble::say('unpacked_too_big', ['size' => intdiv($most, 1024 * 1024)]);
                    }
                    if (fwrite($out, $piece) !== strlen($piece)) {
                        throw Trouble::say('no_room');
                    }
                }
            } finally {
                fclose($in);
                fclose($out);
            }
            if (! $whole) {
                throw Trouble::say('broken_gz');
            }
            rename("$file.open", $file);
            $head = (string) file_get_contents($file, length: 4);
        }
        if (str_starts_with($head, "\xff\xfe") || str_starts_with($head, "\xfe\xff")) {
            throw Trouble::say('utf16');
        }
        if (str_starts_with($head, 'PK') || str_starts_with($head, 'BZh') || str_starts_with($head, "\xfd7zX") || str_starts_with($head, "\x28\xb5\x2f\xfd")) {
            throw Trouble::say('other_packing');
        }
        if ($head === 'PGDM' || str_starts_with($head, 'SQLi')) {
            throw Trouble::say('other_database');
        }
        $this->task->total = $this->before > 0 ? $this->task->total : (int) filesize($file);
        $this->task->note(['unpacked' => true, 'at' => str_starts_with($head, "\xef\xbb\xbf") ? 3 : 0]);
    }
}
