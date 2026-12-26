import { http, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

type Say = (key: string, values?: Record<string, string | number>) => string;
type Words = Record<string, string>;

const GROUP = 'ext-databases-plus::ui';

async function load(language: string): Promise<Words> {
    const { data } = await http.get<Record<string, Record<string, Words>>>('/locales/locale.json', { params: { locale: language, namespace: GROUP } });
    return data[language]?.[GROUP] ?? {};
}

const fill = (text: string, values: Record<string, string | number>) => text.replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => String(values[name] ?? all));

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * For any language but English the panel asks its own route for two at once ("ar+en"), and that route refuses. Then people
 * would read the names of the words, so in that case each language is asked for by itself.
 */
export function useWords() {
    const { t: panel, locale, ready } = useExtensionTranslation('ui');
    const missing = ready && panel('title') === 'title';
    const language = locale.slice(0, 2).toLowerCase();
    const { data } = useQuery({
        queryKey: ['dbplus', 'words', language],
        queryFn: async () => {
            const [own, english] = await Promise.all([language, 'en'].map((one) => load(one).catch((): Words => ({}))));
            // Without any words there is nothing to show but their names, so it is asked again until they come.
            if (!own.title && !english.title) throw new Error('No words.');
            return [own, english];
        },
        // Not before the panel has tried: until then nothing is said rather than the names of the words.
        enabled: missing,
        retry: true,
        retryDelay: (times) => Math.min(1000 * 2 ** times, 15_000),
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const own: Say = (key, values = {}) => (data ? fill(data[0][key] ?? data[1][key] ?? key, values) : '');
    // Nothing until the words are there: the page waits for them instead of showing empty buttons.
    const say: Say = !ready ? () => '' : missing ? own : panel;
    // The panel itself always reads from left to right, so the page says how its own words run.
    const dir = language === 'ar' ? ('rtl' as const) : undefined;
    // Names of tables and files keep their own direction inside an Arabic sentence.
    const t: Say = dir ? (key, values = {}) => say(key, Object.fromEntries(Object.entries(values).map(([name, value]) => [name, value === '' ? '' : `\u2068${value}\u2069`]))) : say;
    /** "one=:count row|other=:count rows": the form that this number has in the language. */
    const many = (key: string, number: number, values: Record<string, string> = {}) => {
        // Of a value inside a form only the direction has to be kept; the number itself needs nothing.
        const text = say(key, { count: count(number, locale), ...(dir ? Object.fromEntries(Object.entries(values).map(([name, value]) => [name, `\u2068${value}\u2069`])) : values) });
        const forms = new Map(text.split('|').map((form) => [form.slice(0, form.indexOf('=')), form.slice(form.indexOf('=') + 1)]));
        const kind = number === 0 && forms.has('zero') ? 'zero' : new Intl.PluralRules(language).select(number);
        return forms.get(kind) ?? forms.get('other') ?? '';
    };
    return { t, many, locale, dir };
}

/** "3 hours ago, admin", with the comma of the language. */
export const listed = (all: string[], locale: string) => (locale.startsWith('ar') ? all.map((one) => `\u2068${one}\u2069`).join('، ') : all.join(locale.startsWith('zh') ? '，' : ', '));

/** Something without a letter, such as "-5" or "=1+1", would turn around on an Arabic page. */
/** A stored value reads in its own direction, so its full stops and brackets stay where they were written; without a letter it is left to right. */
export const side = (text: string) => (/\p{L}/u.test(text) ? ('auto' as const) : ('ltr' as const));

export const count = (number: number, locale: string) => new Intl.NumberFormat(locale).format(number);

const steps: [Intl.RelativeTimeFormatUnit, number][] = [
    ['day', 86_400],
    ['hour', 3600],
    ['minute', 60],
];

/** "3 hours ago" in the language of the reader. */
export function when(date: string, locale: string, now = Date.now()): string {
    const seconds = Math.min(0, (new Date(date).getTime() - now) / 1000);
    const [unit, size] = steps.find(([, size]) => -seconds >= size) ?? ['second', 1];
    return new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(unit === 'second' ? 0 : Math.trunc(seconds / size), unit);
}
