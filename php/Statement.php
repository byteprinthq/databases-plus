<?php

declare(strict_types=1);

namespace Databases;

/** What one statement of a person does. What is not known here is refused, and what looks like reading runs in a transaction that cannot write. */
final class Statement
{
    private const array READS = ['SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'WITH', 'TABLE', 'VALUES', 'CHECKSUM', 'CHECK', '('];

    private const array CHANGES = ['INSERT', 'REPLACE', 'UPDATE', 'DELETE', 'TRUNCATE', 'CALL', 'OPTIMIZE', 'REPAIR', 'ANALYZE'];

    private const array SHAPES = ['CREATE', 'ALTER', 'DROP', 'RENAME'];

    /** What may be made, changed and dropped. */
    private const array THINGS = ['TABLE', 'TABLES', 'VIEW', 'INDEX', 'TRIGGER', 'PROCEDURE', 'FUNCTION', 'EVENT', 'SEQUENCE'];

    private const array FORBIDDEN_THINGS = ['DATABASE', 'SCHEMA', 'USER', 'ROLE', 'SERVER', 'TABLESPACE', 'UNDO', 'LOGFILE', 'PACKAGE', 'INSTANCE', 'RESOURCE', 'SPATIAL', 'LIBRARY'];

    /** Inside of procedures, triggers and events: words that reach past the tables, or hide what is run. */
    private const array NOT_INSIDE = ['PREPARE', 'EXECUTE', 'GRANT', 'REVOKE', 'LOAD', 'KILL', 'OUTFILE', 'DUMPFILE', 'SHUTDOWN', 'INSTALL', 'UNINSTALL'];

    /**
     * @param  'read'|'change'|'shape'  $kind
     * @param  string  $verb  its first word, in capitals
     * @param  string|null  $what  the table or other thing it is about
     * @param  bool  $whole  it takes every row, or the thing itself
     */
    private function __construct(public readonly string $text, public readonly string $kind, public readonly string $verb, public readonly ?string $what = null, public readonly bool $whole = false) {}

    /** @param string $sql one statement, its comments for some versions already opened by Words::plain() */
    public static function of(string $sql): self
    {
        $words = Words::of($sql);
        if ($words === []) {
            throw Trouble::say('nothing_to_run');
        }
        $verb = $words[0][1];
        if ($words[0][0] !== Words::WORD && $verb !== '(') {
            throw Trouble::say('unknown_statement', ['verb' => mb_strimwidth(mb_scrub($verb), 0, 40, '…')]);
        }
        self::reaches($words);
        if ($verb === 'SET') {
            foreach (self::settings($words) as $name) {
                if ($name === null || str_starts_with($name, '@@') || ! str_starts_with($name, '@')) {
                    throw Trouble::say('forbidden_statement', ['verb' => 'SET']);
                }
            }

            // "SET @a = f()" does what f() does.
            return new self($sql, self::plainly($words) ? 'read' : 'change', 'SET');
        }
        if (in_array($verb, self::SHAPES, true)) {
            $thing = self::thing($words);
            self::inside($words, $thing);

            return new self($sql, 'shape', $verb, self::target($sql, $words, $thing), $verb === 'DROP');
        }
        // EXPLAIN shows a plan, but with ANALYZE the statement behind it is carried out.
        $inner = in_array($verb, ['EXPLAIN', 'DESCRIBE', 'DESC', 'ANALYZE', 'WITH'], true) ? self::inner($words) : null;
        if ($inner !== null) {
            return new self($sql, 'change', $words[$inner][1], self::target($sql, $words, $inner), self::whole($words, $inner));
        }
        if ($verb === 'ANALYZE' && ! in_array($words[1][1] ?? '', ['TABLE', 'TABLES', 'LOCAL', 'NO_WRITE_TO_BINLOG'], true)) {
            return new self($sql, 'read', 'ANALYZE');
        }
        if (in_array($verb, self::READS, true)) {
            $shown = ($words[1][1] ?? '').(($words[1][1] ?? '') === 'CREATE' ? ' '.($words[2][1] ?? '') : '');
            if ($verb === 'SHOW' && in_array($shown, ['GRANTS', 'CREATE USER'], true)) {
                throw Trouble::say('forbidden_statement', ['verb' => "SHOW $shown"]);
            }

            return new self($sql, 'read', $verb === '(' ? 'SELECT' : $verb);
        }
        if (in_array($verb, self::CHANGES, true)) {
            return new self($sql, 'change', $verb, self::target($sql, $words, 0), self::whole($words, 0));
        }
        $known = [...self::READS, ...self::CHANGES, ...self::SHAPES, 'SET'];
        $transaction = in_array($verb, ['BEGIN', 'START', 'COMMIT', 'ROLLBACK', 'SAVEPOINT'], true);
        $near = $transaction ? null : array_find($known, fn (string $one): bool => strlen($one) > 2 && levenshtein(substr($verb, 0, 40), $one) === 1) ?? array_find($known, fn (string $one): bool => strlen($one) > 4 && levenshtein(substr($verb, 0, 40), $one) === 2);
        if ($near !== null) {
            throw Trouble::say('misspelt_statement', ['verb' => mb_strimwidth(mb_scrub($verb), 0, 40, '…'), 'near' => $near]);
        }
        throw Trouble::say($transaction ? 'no_transactions' : 'forbidden_statement', ['verb' => mb_strimwidth($verb, 0, 40, '…')]);
    }

    /**
     * What a file may bring in: "run" it, or "skip" what has no place here, such as USE and LOCK TABLES.
     *
     * @return 'run'|'skip'
     */
    public static function fits(string $sql): string
    {
        // Rows are most of a file. They need no closer look: whatever is in them only writes where this user may write.
        $words = Words::of($sql, 2);
        if ($words === []) {
            return 'skip';
        }
        $verb = $words[0][1];
        if (in_array($verb, ['INSERT', 'REPLACE', 'UPDATE', 'DELETE', 'TRUNCATE'], true)) {
            return 'run';
        }
        if (in_array($verb, ['LOCK', 'UNLOCK', 'USE', 'START', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE', 'FLUSH', 'ANALYZE', 'OPTIMIZE', 'CHECK', 'SELECT', 'SHOW', 'DO', 'GRANT', 'REVOKE'], true)) {
            return 'skip';
        }
        $words = Words::of($sql);
        if ($verb === 'SET') {
            $names = self::settings($words);
            $good = ['NAMES', 'CHARACTER SET', 'CHARACTER_SET_CLIENT', 'CHARACTER_SET_RESULTS', 'CHARACTER_SET_CONNECTION', 'COLLATION_CONNECTION', 'FOREIGN_KEY_CHECKS', 'UNIQUE_CHECKS', 'SQL_MODE', 'TIME_ZONE', 'SQL_NOTES', 'INSERT_ID', 'TIMESTAMP', 'EXPLICIT_DEFAULTS_FOR_TIMESTAMP', 'DEFAULT_STORAGE_ENGINE', 'STORAGE_ENGINE', 'CHECK_CONSTRAINT_CHECKS'];

            return array_all($names, fn (?string $name): bool => $name !== null && (preg_match('/^@[^@]/', $name) === 1 || in_array(preg_replace('/^@@(SESSION\.|LOCAL\.)?/i', '', $name), $good, true))) ? 'run' : 'skip';
        }
        if (in_array($verb, self::SHAPES, true)) {
            if (in_array($words[1][1] ?? '', ['DATABASE', 'SCHEMA', 'USER', 'ROLE'], true) && $words[1][0] === Words::WORD) {
                return 'skip';
            }
            self::inside($words, self::thing($words));

            return 'run';
        }
        throw Trouble::say('forbidden_statement', ['verb' => mb_strimwidth(mb_scrub($verb), 0, 40, '…')]);
    }

    /** The names SET gives a value. Null stands for forms we do not take apart, such as SET PASSWORD. @param list<array{int, string, int}> $words @return non-empty-list<string|null> */
    public static function settings(array $words): array
    {
        $names = [];
        $deep = 0;
        $new = true;
        for ($at = 1, $count = count($words); $at < $count; $at++) {
            [$kind, $text] = $words[$at];
            if ($kind === Words::SIGN) {
                $deep += match ($text) {
                    '(' => 1, ')' => -1, default => 0
                };
                if ($text === ',' && $deep === 0) {
                    $new = true;

                    continue;
                }
            }
            if (! $new) {
                continue;
            }
            $new = false;
            if ($kind === Words::WORD && in_array($text, ['SESSION', 'LOCAL'], true) && ($words[$at + 1][0] ?? null) === Words::WORD) {
                $text = $words[++$at][1];
            }
            if ($text === 'CHARSET' || ($text === 'CHARACTER' && ($words[$at + 1][1] ?? '') === 'SET')) {
                $names[] = 'CHARACTER SET';
            } elseif ($text === 'NAMES') {
                $names[] = 'NAMES';
            } elseif ($kind === Words::VARIABLE || $kind === Words::WORD || $kind === Words::NAME) {
                // Only "name =" and "name :=". Everything else (PASSWORD FOR, ROLE x, STATEMENT x FOR, GLOBAL x) is something else.
                $next = $words[$at + 1][1] ?? '';
                $names[] = $next === '=' || ($next === ':' && ($words[$at + 2][1] ?? '') === '=') ? ($kind === Words::VARIABLE && ! str_starts_with($text, '@@') ? $text : strtoupper($text)) : null;
            } else {
                $names[] = null;
            }
        }

        return $names === [] ? [null] : $names;
    }

    /** Whether SET gives nothing but finished values: numbers, texts and NULL. @param list<array{int, string, int}> $words */
    private static function plainly(array $words): bool
    {
        $form = implode('', array_map(fn (array $word): string => match (true) {
            $word[0] === Words::VARIABLE => 'v',
            in_array($word[0], [Words::NUMBER, Words::TEXT], true), $word[0] === Words::WORD && in_array($word[1], ['NULL', 'TRUE', 'FALSE'], true) => 'x',
            $word[0] === Words::SIGN && strlen($word[1]) === 1 && str_contains('=:,+-', $word[1]) => $word[1],
            default => '?',
        }, array_slice($words, 1)));

        return preg_match('/^v:?=[+-]?x(?:,v:?=[+-]?x)*$/D', $form) === 1;
    }

    /** Which made, changed or dropped thing it is about, as a place in the words. @param list<array{int, string, int}> $words */
    private static function thing(array $words): int
    {
        foreach ($words as $at => [$kind, $text]) {
            if ($kind !== Words::WORD || $at === 0) {
                continue;
            }
            if (in_array($text, self::THINGS, true)) {
                return $at;
            }
            // CREATE SPATIAL INDEX is fine, CREATE SPATIAL REFERENCE SYSTEM is not.
            if (in_array($text, self::FORBIDDEN_THINGS, true) && ! ($text === 'SPATIAL' && in_array($words[$at + 1][1] ?? '', ['INDEX', 'KEY'], true))) {
                break;
            }
        }
        throw Trouble::say('forbidden_statement', ['verb' => trim($words[0][1].' '.(($words[1][0] ?? null) === Words::WORD ? $words[1][1] : ''))]);
    }

    /** What is written in a procedure, function, trigger or event. @param list<array{int, string, int}> $words */
    private static function inside(array $words, int $thing): void
    {
        self::reaches($words);
        if (! in_array($words[$thing][1], ['PROCEDURE', 'FUNCTION', 'TRIGGER', 'EVENT'], true)) {
            return;
        }
        foreach ($words as $at => [$kind, $text]) {
            if ($kind !== Words::WORD || $at === 0 || ($words[$at - 1][1] ?? '') === '.') {
                continue;
            }
            $next = ($words[$at + 1][0] ?? null) === Words::WORD ? $words[$at + 1][1] : '';
            if ($text === 'SET' && ! in_array($words[$at - 1][1], ['CHARACTER', 'CHAR'], true) && ! self::columns($words, $thing, $at)) {
                self::sets($words, $at);
            }
            $bad = match (true) {
                in_array($text, self::NOT_INSIDE, true) => $text,
                $text === 'SONAME' => 'SONAME',
                in_array($text, ['CREATE', 'ALTER', 'DROP', 'RENAME', 'SET'], true) && in_array($next, ['USER', 'ROLE', 'PASSWORD', 'DATABASE', 'SCHEMA', 'SERVER'], true) => "$text $next",
                default => null,
            };
            // A column may be called "execute"; as a statement something follows that is no sign.
            if ($bad !== null && ! (in_array($text, ['PREPARE', 'EXECUTE'], true) && in_array($words[$at + 1][0] ?? Words::SIGN, [Words::SIGN, Words::NUMBER], true))) {
                throw Trouble::say('forbidden_statement', ['verb' => $bad]);
            }
        }
    }

    /** Whether this SET belongs to an UPDATE or INSERT, where "password" is a column. @param list<array{int, string, int}> $words */
    private static function columns(array $words, int $thing, int $set): bool
    {
        for ($at = $set - 1; $at > $thing; $at--) {
            [$kind, $text] = $words[$at];
            if ($text === ';' || ($kind === Words::WORD && in_array($text, ['BEGIN', 'THEN', 'ELSE', 'DO', 'LOOP', 'REPEAT', 'ROW', 'SET'], true))) {
                return false;
            }
            // INSERT(…) and REPLACE(…) are functions as well, and SELECT … FOR UPDATE changes nothing.
            if ($kind === Words::WORD && in_array($text, ['UPDATE', 'INSERT', 'REPLACE'], true) && $words[$at + 1][1] !== '(' && $words[$at - 1][1] !== 'FOR') {
                return true;
            }
        }

        return false;
    }

    /** Every single thing a SET statement gives a value: the password may stand behind a harmless one. @param list<array{int, string, int}> $words */
    private static function sets(array $words, int $set): void
    {
        $deep = 0;
        for ($at = $set + 1, $new = true; isset($words[$at]) && $words[$at][1] !== ';'; $at++) {
            [$kind, $text] = $words[$at];
            if ($new && (($kind === Words::WORD || $kind === Words::NAME) && strtoupper($text) === 'PASSWORD')) {
                throw Trouble::say('forbidden_statement', ['verb' => 'SET PASSWORD']);
            }
            $deep += $kind === Words::SIGN ? ['(' => 1, ')' => -1][$text] ?? 0 : 0;
            $new = $kind === Words::SIGN && $text === ',' && $deep === 0;
        }
    }

    /** Files of the machine. The user of a database has no right to them anyway; this says so before the database does. @param list<array{int, string, int}> $words */
    private static function reaches(array $words): void
    {
        foreach ($words as $at => [$kind, $text]) {
            if ($kind === Words::WORD && ((in_array($text, ['OUTFILE', 'DUMPFILE'], true) && ($words[$at - 1][1] ?? '') === 'INTO') || ($text === 'LOAD_FILE' && ($words[$at + 1][1] ?? '') === '('))) {
                throw Trouble::say('forbidden_statement', ['verb' => $text]);
            }
        }
    }

    /** Where the changing statement begins behind EXPLAIN ANALYZE or WITH, if there is one. @param list<array{int, string, int}> $words */
    private static function inner(array $words): ?int
    {
        $deep = 0;
        $runs = in_array($words[0][1], ['ANALYZE', 'WITH'], true);
        foreach ($words as $at => [$kind, $text]) {
            $runs = $runs || ($deep === 0 && $kind === Words::WORD && $text === 'ANALYZE');
            if ($text === '(' || $text === ')') {
                $deep += $text === '(' ? 1 : -1;
            } elseif ($at > 0 && $deep === 0 && $kind === Words::WORD && in_array($text, ['INSERT', 'REPLACE', 'UPDATE', 'DELETE'], true)
                // REPLACE(…) and INSERT(…) are functions as well.
                && ($words[$at + 1][1] ?? '') !== '(' && ! ($text === 'UPDATE' && ($words[$at - 1][1] ?? '') === 'FOR')) {
                return $runs ? $at : null;
            }
        }

        return null;
    }

    /** The name that follows, for the question before it runs. @param list<array{int, string, int}> $words */
    private static function target(string $sql, array $words, int $from): ?string
    {
        $over = ['TABLE', 'TABLES', 'INTO', 'FROM', 'IF', 'NOT', 'EXISTS', 'IGNORE', 'LOW_PRIORITY', 'HIGH_PRIORITY', 'DELAYED', 'QUICK', 'LOCAL', 'NO_WRITE_TO_BINLOG', 'ONLY'];
        for ($at = $from + 1; $at < min(count($words), $from + 12); $at++) {
            [$kind, $text, $begin] = $words[$at];
            if ($kind === Words::NAME || ($kind === Words::WORD && ! in_array($text, $over, true))) {
                $text = $kind === Words::NAME ? $text : substr($sql, $begin, strlen($text));

                return mb_strimwidth(mb_scrub($text), 0, 80, '…');
            }
            if ($kind !== Words::WORD) {
                break;
            }
        }

        return null;
    }

    /** Whether nothing holds it back from taking every row. @param list<array{int, string, int}> $words */
    private static function whole(array $words, int $from): bool
    {
        if ($words[$from][1] === 'TRUNCATE') {
            return true;
        }
        if (! in_array($words[$from][1], ['UPDATE', 'DELETE'], true)) {
            return false;
        }
        $deep = 0;
        foreach (array_slice($words, $from) as [$kind, $text]) {
            $deep += match ($text) {
                '(' => 1, ')' => -1, default => 0
            };
            if ($deep === 0 && $kind === Words::WORD && ($text === 'WHERE' || $text === 'LIMIT')) {
                return false;
            }
        }

        return true;
    }

    /** Without "DEFINER=…", which only an administrator of the host may name: the thing then belongs to the user of this database. */
    public static function ownerless(string $sql): string
    {
        $words = Words::of($sql, 24);
        if (($words[0][1] ?? '') !== 'CREATE' && ($words[0][1] ?? '') !== 'ALTER') {
            return $sql;
        }
        foreach ($words as $at => [$kind, $text, $begin]) {
            if ($kind === Words::WORD && in_array($text, self::THINGS, true)) {
                break;
            }
            if ($kind === Words::WORD && $text === 'DEFINER' && ($words[$at + 1][1] ?? '') === '=') {
                $end = $at + 2;
                if (($words[$end + 1][0] ?? null) === Words::VARIABLE) {
                    $end++;
                } elseif (($words[$end + 1][1] ?? '') === '(') {
                    $end += 2;
                }

                return substr($sql, 0, $begin).substr($sql, $words[$end + 1][2] ?? strlen($sql));
            }
        }

        return $sql;
    }
}
