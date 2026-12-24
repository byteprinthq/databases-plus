import type { Column, Row } from './api';

/** The choices in "enum('a','b''c')". */
export function choices(type: string): string[] {
    const found: string[] = [];
    for (const [, text] of type.matchAll(/'((?:[^'\\]|''|\\.)*)'/gs)) found.push(text.replace(/''/g, "'").replace(/\\(.)/gs, '$1'));
    return found;
}

/** What the form holds for a column that was touched. */
export interface Draft {
    null: boolean;
    text: string;
}

/** What is sent: a text, NULL, or hex and bits as {x}. A text keeps the line ends it had, which a browser would otherwise change. */
export function toSend(column: Column, draft: Draft, before?: Row['values'][string]): null | string | { x: string } {
    if (draft.null) return null;
    if (column.kind === 'binary') return { x: draft.text.replace(/^0x/i, '').replace(/\s+/g, '') };
    if (column.kind === 'bits') return { x: draft.text.trim() };
    const windows = typeof before === 'string' && before.includes('\r\n') && !/(^|[^\r])\n/.test(before);
    return windows ? draft.text.replace(/\r?\n/g, '\r\n') : draft.text;
}

export const asText = (value: Row['values'][string] | undefined): string => (value === null || value === undefined ? '' : typeof value === 'string' ? value : value.x);

/** Whether a value needs more than one line to be written. */
export const tall = (column: Column, text: string) => column.kind === 'json' || (column.kind === 'text' && (/text|varchar\((2[6-9]\d|[3-9]\d\d|\d{4,})\)/i.test(column.type) || /[\r\n]/.test(text) || text.length > 80)) || (column.kind === 'binary' && text.length > 80);

const whole: Record<string, [bigint, bigint]> = { tinyint: [-128n, 255n], smallint: [-32768n, 65535n], mediumint: [-8388608n, 16777215n], int: [-2147483648n, 4294967295n], bigint: [-9223372036854775808n, 18446744073709551615n] };

/** What can be written into a column: a word of ours with its values. Null when its type says too little. */
export function fits(column: Column): { word: string; count?: number; values?: Record<string, string> } | null {
    const type = column.type.toLowerCase();
    const [, name = ''] = /^(\w+)/.exec(type) ?? [];
    if (whole[name]) {
        const [least, most] = whole[name];
        const [from, to] = type.includes('unsigned') ? [0n, most] : [least, -least - 1n];
        return { word: 'fits_range', values: { least: String(from), most: String(to) } };
    }
    if (/^(?:decimal|float|double)/.test(type)) return { word: 'fits_decimal' };
    const like = { date: '2026-12-31', datetime: '2026-12-31 18:30:00', timestamp: '2026-12-31 18:30:00', time: '18:30:00', year: '2026' }[name];
    if (like) return { word: 'fits_like', values: { text: like } };
    if (column.kind === 'json') return { word: 'fits_like', values: { text: '{"level": 5}' } };
    const [, length] = /^(?:var)?char\((\d+)\)/.exec(type) ?? [];
    return length ? { word: 'fits_length', count: Number(length) } : null;
}
