/** What a file does to the tables it names, as far as its beginning shows. */
export interface Seen {
    /** Deleted and built again. */
    replaces: Set<string>;
    /** Deleted, or rows of them. */
    deletes: Set<string>;
    /** Built although nothing deletes them first: the import stops there when one exists. */
    builds: Set<string>;
    /** Written into. */
    writes: Set<string>;
    /** It runs something that hides what it changes. */
    hidden: boolean;
    /** Only the beginning was read. */
    part: boolean;
}

export const LOOKED = 16 * 1024 * 1024;
/** Of a statement we only need how it begins. */
const HEAD = 4000;
const NAME = '(?:`(?:[^`]|``)+`|"[^"]+"|[^\\s`"\'(),;.]+)';
const FULL = `(?:${NAME}\\s*\\.\\s*)?(${NAME})`;
const drop = new RegExp(`^DROP\\s+(?:TEMPORARY\\s+)?(?:TABLE|VIEW|SEQUENCE)\\s+(?:IF\\s+EXISTS\\s+)?(${NAME}[^;]*)`, 'i');
const create = new RegExp(`^CREATE\\s+(OR\\s+REPLACE\\s+)?(?:(?:TEMPORARY|ALGORITHM\\s*=\\s*\\w+|DEFINER\\s*=\\s*\\S+|SQL\\s+SECURITY\\s+\\w+)\\s+)*(?:TABLE|VIEW|SEQUENCE)\\s+(IF\\s+NOT\\s+EXISTS\\s+)?${FULL}`, 'i');
const remove = new RegExp(`^(?:TRUNCATE(?:\\s+TABLE)?|DELETE(?:\\s+(?:LOW_PRIORITY|QUICK|IGNORE))*\\s+FROM)\\s+${FULL}`, 'i');
const write = new RegExp(`^(?:INSERT|REPLACE|UPDATE|ALTER\\s+(?:IGNORE\\s+)?TABLE|RENAME\\s+TABLE)\\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE|INTO|IF\\s+EXISTS)\\s+)*${FULL}`, 'i');
const plain = (name: string) => (/^[`"]/.test(name) ? name.slice(1, -1).replace(/``/g, '`') : name);

/** Goes over the text once. Texts and comments are left out, so nothing in them is taken for a statement. */
export function scan(text: string, part = false): Seen {
    const seen: Seen = { replaces: new Set(), deletes: new Set(), builds: new Set(), writes: new Set(), hidden: false, part };
    const dropped = new Set<string>();
    let end = ';';
    let head = '';
    let blank = true;
    let at = 0;
    const add = (from: number, to: number) => {
        if (head.length < HEAD) head += text.slice(from, Math.min(to, from + HEAD));
    };
    const over = () => {
        const statement = head.trim();
        head = '';
        blank = true;
        let found = drop.exec(statement);
        if (found) {
            for (const [, name] of found[1].matchAll(new RegExp(`${FULL}\\s*(?:,|$|RESTRICT|CASCADE)`, 'gi'))) dropped.add(plain(name));
            return;
        }
        if ((found = create.exec(statement))) {
            const name = plain(found[3]);
            if (dropped.delete(name) || found[1]) seen.replaces.add(name);
            else if (!found[2] && !seen.replaces.has(name)) seen.builds.add(name);
        } else if ((found = remove.exec(statement))) seen.deletes.add(plain(found[1]));
        else if ((found = write.exec(statement))) seen.writes.add(plain(found[1]));
        else if (/^(?:CALL|PREPARE|EXECUTE)\b/i.test(statement)) seen.hidden = true;
    };
    const signs = /['"`]|--(?=\s|$)|#|\/\*|\*\/|;|\$\$|\/\/|\n/g;
    while (at < text.length) {
        // "DELIMITER $$" stands on a line of its own, before procedures.
        if (blank && (blank = !head.trim())) {
            const line = /[^\S\n]*DELIMITER[ \t]+(\S+)[^\n]*(?:\n|$)/iy;
            line.lastIndex = at;
            const found = line.exec(text);
            if (found) {
                end = found[1];
                at = line.lastIndex;
                continue;
            }
        }
        signs.lastIndex = at;
        const found = signs.exec(text);
        const from = found?.index ?? text.length;
        add(at, from);
        if (!found) break;
        const sign = found[0];
        at = signs.lastIndex;
        if (text.startsWith(end, from)) {
            over();
            at = from + end.length;
        } else if (sign === "'" || sign === '"' || sign === '`') {
            const stop = new RegExp(sign === '`' ? '`' : `[\\\\${sign}]`, 'g');
            stop.lastIndex = at;
            let hit: RegExpExecArray | null;
            while ((hit = stop.exec(text))) {
                if (hit[0] === '\\' || text[hit.index + 1] === sign) stop.lastIndex = hit.index + 2;
                else break;
            }
            at = hit ? hit.index + 1 : text.length;
            if (sign !== "'") add(from, at);
            else if (head.length < HEAD) head += "''";
        } else if (sign === '/*') {
            // What stands in /*!40000 … */ is run.
            const runs = /M?!\d*/y;
            runs.lastIndex = at;
            if (runs.test(text)) at = runs.lastIndex;
            else {
                const close = text.indexOf('*/', at);
                at = close < 0 ? text.length : close + 2;
            }
            if (head.length < HEAD) head += ' ';
        } else if (sign === '--' || sign === '#') {
            const line = text.indexOf('\n', at);
            at = line < 0 ? text.length : line;
        } else if (sign !== '*/') {
            add(from, at);
        }
    }
    over();
    for (const name of dropped) seen.deletes.add(name);
    return seen;
}

/** Reads the beginning of the file, unpacked. Null when it cannot be read here. */
export async function look(file: File, signal: AbortSignal): Promise<Seen | null> {
    try {
        const packed = new Uint8Array(await file.slice(0, 2).arrayBuffer());
        const gz = packed[0] === 0x1f && packed[1] === 0x8b;
        const reader = (gz ? file.stream().pipeThrough(new DecompressionStream('gzip')) : file.stream()).getReader();
        const letters = new TextDecoder();
        let text = '';
        for (;;) {
            const { done, value } = await reader.read();
            if (signal.aborted) return void reader.cancel(), null;
            if (done) return scan(text);
            text += letters.decode(value, { stream: true });
            if (text.length >= LOOKED) return void reader.cancel(), scan(text, true);
        }
    } catch {
        return null;
    }
}
