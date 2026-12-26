import { Button, Dialog, http, queryClient, TextArea, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import { address, refresh, refusal, why, type About, type Base, type Question, type Refusal, type Result } from './api';
import Queries from './Queries';
import Refused from './Refused';
import Value from './Value';
import { count, useWords, when } from './words';
import { mark } from './mark';

type Answer = { ask: Question[] } | { ask?: undefined; results: Result[]; trouble: string | null; details: string | null };
interface Past {
    id: number;
    text: string;
    at: string;
}
const FEW = 5;

export default function Sql({ base, limits }: { base: Base; limits: About['limits'] }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, locale, dir } = useWords();
    // What is being written survives a look into the tables. It stays in this tab of the browser.
    const place = `dbplus:${base.id}`;
    const [text, setText] = useState(() => sessionStorage.getItem(place) ?? '');
    const [busy, setBusy] = useState(false);
    const [asks, setAsks] = useState<{ sql: string; about: Question[] } | null>(null);
    const [answer, setAnswer] = useState<{ results: Result[]; trouble: string | null; details?: string | null } | null>(null);
    const [problem, setProblem] = useState<Refusal | null>(null);
    const [all, setAll] = useState(false);
    const box = useRef<HTMLTextAreaElement>(null);
    const { data: past } = useQuery({ queryKey: ['dbplus-past', uuid, base.id], queryFn: async () => (await http.get<Past[]>(`${address(uuid, base.id)}/history`)).data });

    // Nothing about keys where there are none.
    const keys = matchMedia('(any-pointer: fine)').matches ? (/Mac|iP/.test(navigator.platform) ? '⌘+Enter' : t('ctrl_enter')) : '';
    const write = (next: string) => {
        setText(next);
        try {
            sessionStorage.setItem(place, next.slice(0, 200_000));
        } catch {
            // Full or not allowed: then it is only kept while this is open.
        }
    };
    const run = async (sql: string, sure: boolean) => {
        if (busy || !sql.trim()) return;
        setBusy(true);
        setProblem(null);
        try {
            const { data } = await http.post<Answer>(`${address(uuid, base.id)}/sql`, { sql, sure });
            if (data.ask) {
                setAsks({ sql, about: data.ask });
            } else {
                setAsks(null);
                setAnswer(data);
                void queryClient.invalidateQueries({ queryKey: ['dbplus-past', uuid, base.id] });
                if (sure) void refresh(uuid, base.id);
            }
        } catch (error) {
            setAsks(null);
            setAnswer(null);
            setProblem(refusal(error));
        } finally {
            setBusy(false);
        }
    };
    /** Only what is marked, when something is. */
    const start = () => {
        const field = box.current;
        const marked = field ? field.value.slice(field.selectionStart, field.selectionEnd) : '';
        void run(marked.trim() ? marked : text, false);
    };
    const forget = async () => {
        try {
            await http.delete(`${address(uuid, base.id)}/history`);
            queryClient.setQueryData(['dbplus-past', uuid, base.id], []);
        } catch (error) {
            toast.error(why(error));
        }
    };

    return (
        <div className='dbplus-asking'>
            <form
                className='dbplus-write'
                onSubmit={(event) => {
                    event.preventDefault();
                    start();
                }}
            >
                <TextArea
                    ref={box}
                    className='dbplus-editor'
                    dir='ltr'
                    rows={7}
                    aria-label='SQL'
                    placeholder='SELECT * FROM …'
                    spellCheck={false}
                    autoCapitalize='off'
                    autoComplete='off'
                    maxLength={262_144}
                    value={text}
                    onChange={(event) => write(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
                            event.preventDefault();
                            start();
                        }
                    }}
                />
                <div className='dbplus-write-foot'>
                    <p className='dbplus-help'>{t(keys ? 'sql_help' : 'sql_help_touch', { keys, rows: count(limits.rows, locale), seconds: limits.seconds })}</p>
                    <Button type='submit' isLoading={busy && !asks} disabled={!text.trim()}>
                        {t('run')}
                    </Button>
                </div>
            </form>

            <div className='dbplus-answers' aria-live='polite'>
                {problem && <Refused error={problem} base={base} open />}
                {answer?.results.map((one, at) => (
                    <Shown key={at} result={one} several={answer.results.length > 1} />
                ))}
                {answer?.trouble && <Refused error={{ text: answer.trouble, details: answer.details ?? undefined }} open />}
            </div>

            <Queries
                base={base}
                text={text}
                onTake={(next) => {
                    write(next);
                    box.current?.focus();
                }}
            />

            {!!past?.length && (
                <section className='dbplus-past'>
                    <div className='dbplus-past-head'>
                        <h2 className='dbplus-heading'>{t('past')}</h2>
                        <button type='button' className='dbplus-quiet' onClick={() => void forget()}>
                            {t('forget')}
                        </button>
                    </div>
                    <ul>
                        {(all ? past : past.slice(0, FEW)).map((one) => (
                            <li key={one.id}>
                                <button
                                    type='button'
                                    className='dbplus-again'
                                    title={t('use_again')}
                                    onClick={() => {
                                        write(one.text);
                                        box.current?.focus();
                                    }}
                                >
                                    <bdi className='dbplus-code' dir='ltr'>
                                        {one.text.replace(/\s+/g, ' ').slice(0, 200)}
                                    </bdi>
                                    <time dateTime={one.at}>{when(one.at, locale)}</time>
                                </button>
                            </li>
                        ))}
                    </ul>
                    {past.length > FEW && !all && (
                        <button type='button' className='dbplus-quiet' onClick={() => setAll(true)}>
                            {t('show_all', { count: count(past.length, locale) })}
                        </button>
                    )}
                </section>
            )}

            <Dialog open={!!asks} onClose={busy ? () => {} : () => setAsks(null)} title={t('sure_title')}>
                <div ref={mark} dir={dir} className='dbplus-dialog'>
                    <ul className='dbplus-changes'>
                        {asks?.about.map((one, at) => (
                            <li key={at}>
                                <bdi className='dbplus-code'>
                                    {one.verb} {one.what}
                                </bdi>
                                {one.whole && <strong>{t(one.verb === 'DROP' ? 'sure_gone' : 'sure_all')}</strong>}
                            </li>
                        ))}
                    </ul>
                    <p className='dbplus-help'>{t('sure_text')}</p>
                </div>
                <Dialog.Footer>
                    <Button className='dbplus-act' type='button' color='grey' isSecondary disabled={busy} onClick={() => setAsks(null)}>
                        {t('cancel')}
                    </Button>
                    <Button className='dbplus-act' type='button' color={asks?.about.some((one) => one.whole) ? 'red' : 'primary'} isLoading={busy} onClick={() => asks && void run(asks.sql, true)}>
                        {t('run')}
                    </Button>
                </Dialog.Footer>
            </Dialog>
        </div>
    );
}

function Shown({ result, several }: { result: Result; several: boolean }) {
    const { t, many, locale } = useWords();
    const { columns, rows } = result;
    return (
        <section className='dbplus-answer dbplus-rise'>
            {several && (
                <bdi className='dbplus-code dbplus-answer-text' dir='ltr'>
                    {result.text}
                </bdi>
            )}
            <p className='dbplus-answer-sum'>
                {columns?.length ? many(result.more ? 'rows_more' : 'rows_got', rows!.length) : typeof result.changed === 'number' ? many('rows_changed', result.changed) : t('done')}
                <span className='dbplus-size'>{t('took', { ms: count(result.ms, locale) })}</span>
            </p>
            {!!columns?.length && !!rows?.length && (
                <div className='dbplus-grid' tabIndex={0} role='region' aria-label={result.text}>
                    <table>
                        <thead>
                            <tr>
                                {columns.map((column, at) => (
                                    <th key={at} scope='col' data-end={column.number || undefined}>
                                        <bdi>{column.name}</bdi>
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row, at) => (
                                <tr key={at}>
                                    {row.map((cell, place) => (
                                        <td key={place} data-label={columns[place].name} data-end={columns[place].number || undefined}>
                                            <span className='dbplus-value'>
                                                <Value cell={cell} />
                                            </span>
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
