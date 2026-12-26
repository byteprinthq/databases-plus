import { bytesToString, Checkbox, Input, Spinner, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useState, type PointerEvent } from 'react';
import { Texts, type Text } from './Access';
import { address, refresh, refusal, useOf, type About, type Base } from './api';
import Box from './Box';
import Refused from './Refused';
import { useSend } from './send';
import { count, listed, useWords, when } from './words';

type Figure = 'size' | 'things' | 'connections';
interface Figures {
    now: Record<Figure, number | null>;
    days: ({ at: string } & Record<Figure, number | null>)[];
}
interface Person {
    id: string;
    from: string;
    program: string;
    state: 'busy' | 'idle' | 'open';
    since: number | null;
    what: string;
    reads: boolean;
    ends: boolean;
}

/** How large it is, who is connected, who may only read, and which other servers use it. */
export default function State({ base, about }: { base: Base; about: About }) {
    return (
        <div className='dbplus-state'>
            {about.parts.see && <Numbers base={base} />}
            {about.parts.see && <People base={base} ends={about.parts.end} />}
            <div className='dbplus-both'>
                <Readers base={base} changes={base.home && about.may.renew && about.may.secret} drops={base.home && about.may.renew} />
                {about.parts.share && base.home && <Shares base={base} />}
            </div>
        </div>
    );
}

function Numbers({ base }: { base: Base }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, locale } = useWords();
    const { data, error } = useOf<Figures>(uuid, base.id, 'figures');
    if (error) return <Refused error={refusal(error)} base={base} />;
    if (!data) return <Wait />;
    const things = { mongo: 'documents_now', redis: 'keys_now' }[base.kind as string] ?? 'rows_now';
    const plain = (value: number) => count(value, locale);
    return (
        <div className='dbplus-numbers'>
            {([['size', 'size_now', (value: number) => bytesToString(value)], ['things', things, plain], ['connections', base.kind === 'mongo' ? 'connections_busy' : 'connections_now', plain]] as const).map(([key, word, say]) => (
                <section key={key} className='dbplus-box dbplus-number'>
                    <h2>{t(word)}</h2>
                    <p dir='ltr'>{data.now[key] === null ? t('not_known') : say(data.now[key]!)}</p>
                    <Line label={t(word)} days={data.days.map((one) => [Date.parse(one.at), one[key]])} say={say} />
                </section>
            ))}
        </div>
    );
}

const WIDE = 300;
const HIGH = 72;

/** Thirty days from left to right in every language. A gap in the measuring stays a gap. */
function Line({ label, days, say }: { label: string; days: [number, number | null][]; say: (value: number) => string }) {
    const { t, locale } = useWords();
    const [at, setAt] = useState<number | null>(null);
    const there = days.filter((one): one is [number, number] => one[1] !== null);
    if (there.length < 2) return <p className='dbplus-help'>{t('measured_soon')}</p>;
    const [from, to] = [there[0][0], there[there.length - 1][0]];
    const most = Math.max(...there.map((one) => one[1]), 1);
    const x = (time: number) => ((time - from) / Math.max(1, to - from)) * WIDE;
    const y = (value: number) => HIGH - 3 - (value / most) * (HIGH - 8);
    let path = '';
    let before = 0;
    for (const [time, value] of there) {
        path += `${path && time - before < 3 * 3_600_000 ? 'L' : 'M'}${x(time).toFixed(1)} ${y(value).toFixed(1)}`;
        before = time;
    }
    const near = (event: PointerEvent<SVGSVGElement>) => {
        const wanted = from + (event.nativeEvent.offsetX / event.currentTarget.clientWidth) * (to - from);
        let best = 0;
        there.forEach((one, n) => Math.abs(one[0] - wanted) < Math.abs(there[best][0] - wanted) && (best = n));
        setAt(best);
    };
    const shown = at === null ? null : there[at];
    const day = new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', ...(shown ? { hour: '2-digit', minute: '2-digit' } : {}) });
    return (
        <figure className='dbplus-chart' dir='ltr'>
            <svg viewBox={`0 0 ${WIDE} ${HIGH}`} preserveAspectRatio='none' role='img' aria-label={t('chart', { name: label, least: say(Math.min(...there.map((one) => one[1]))), most: say(most) })} onPointerMove={near} onPointerLeave={() => setAt(null)}>
                <line x1='0' x2={WIDE} y1={HIGH - 1} y2={HIGH - 1} />
                <path d={path} vectorEffect='non-scaling-stroke' />
                {shown && <line className='dbplus-chart-at' x1={x(shown[0])} x2={x(shown[0])} y1='0' y2={HIGH} vectorEffect='non-scaling-stroke' />}
            </svg>
            <figcaption>{shown ? <span>{`${day.format(shown[0])}: ${say(shown[1])}`}</span> : <><span>{day.format(from)}</span><span>{day.format(to)}</span></>}</figcaption>
        </figure>
    );
}

const Wait = () => (
    <div className='dbplus-loading'>
        <Spinner />
    </div>
);

function People({ base, ends }: { base: Base; ends: boolean }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, locale } = useWords();
    const { data, error } = useOf<Person[]>(uuid, base.id, 'people', {}, { every: 15_000 });
    const [asks, setAsks] = useState<Person | null>(null);
    const { waits, problem, setProblem, send } = useSend();
    const close = () => (setProblem(null), setAsks(null));
    return (
        <section className='dbplus-box'>
            <h2 className='dbplus-heading'>{t('people')}</h2>
            {base.kind === 'mongo' && <p className='dbplus-help'>{t('people_mongo')}</p>}
            {error ? (
                <Refused error={refusal(error)} base={base} />
            ) : !data ? (
                <Wait />
            ) : !data.length ? (
                <p className='dbplus-help'>{t(base.kind === 'mongo' ? 'people_rest' : 'people_none')}</p>
            ) : (
                <ul>
                    {data.map((one) => (
                        <li key={one.id} className='dbplus-line' data-status={one.state === 'busy' ? 'done' : undefined}>
                            <span className='dbplus-dot' aria-hidden />
                            <div className='dbplus-line-text'>
                                <p>
                                    <bdi dir='ltr'>{one.from || t('not_known')}</bdi> {one.program && <bdi className='dbplus-size'>{one.program}</bdi>}
                                </p>
                                <p className='dbplus-help'>{listed([t(`people_${one.state}`), one.since === null ? '' : t('people_since', { count: count(one.since, locale) }), one.reads ? t('only_reads') : ''].filter(Boolean), locale)}</p>
                                {one.what && (
                                    <bdi className='dbplus-code' dir='ltr'>
                                        {one.what}
                                    </bdi>
                                )}
                            </div>
                            {ends && one.ends && (
                                <button type='button' className='dbplus-quiet' onClick={() => setAsks(one)}>
                                    {t(base.kind === 'mongo' ? 'end_work' : 'end')}
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {asks && (
                <Box title={t(base.kind === 'mongo' ? 'end_work' : 'end')} action={t(base.kind === 'mongo' ? 'end_work' : 'end')} waits={waits} problem={problem} onClose={close} onSend={async () => (await send('delete', `${address(uuid, base.id)}/people`, { id: asks.id })) && (toast.success(t('ended')), close(), void refresh(uuid, base.id))}>
                    <p>{t(base.kind === 'mongo' ? 'end_work_text' : 'end_text', { from: asks.from })}</p>
                </Box>
            )}
        </section>
    );
}

interface Reader {
    id: number;
    user: string;
    at: string;
    password: string | null;
    texts: Text[];
}

function Readers({ base, changes, drops }: { base: Base; changes: boolean; drops: boolean }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, locale } = useWords();
    const { data, error } = useOf<Reader[]>(uuid, base.id, 'readers');
    const [asks, setAsks] = useState<{ what: 'add' | 'renew' | 'drop' | 'show'; one?: Reader } | null>(null);
    const { waits, problem, setProblem, send } = useSend();
    const place = `${address(uuid, base.id)}/readers`;
    const close = () => (setProblem(null), setAsks(null));
    const done = (word: string) => (toast.success(t(word)), close(), void refresh(uuid, base.id));
    return (
        <section className='dbplus-box'>
            <h2 className='dbplus-heading'>{t('readers')}</h2>
            <p className='dbplus-help'>{t('readers_text')}</p>
            {error && <Refused error={refusal(error)} />}
            {!!data?.length && (
                <ul>
                    {data.map((one) => (
                        <li key={one.id} className='dbplus-line'>
                            <div className='dbplus-line-text'>
                                <bdi dir='ltr'>{one.user}</bdi>
                                <p className='dbplus-help'>{when(one.at, locale)}</p>
                            </div>
                            <div className='dbplus-kinds-acts'>
                                {one.password !== null && (
                                    <button type='button' className='dbplus-quiet' onClick={() => setAsks({ what: 'show', one })}>
                                        {t('access')}
                                    </button>
                                )}
                                {changes && (
                                    <button type='button' className='dbplus-quiet' onClick={() => setAsks({ what: 'renew', one })}>
                                        {t('rotated_password')}
                                    </button>
                                )}
                                {drops && (
                                    <button type='button' className='dbplus-quiet dbplus-bad' onClick={() => setAsks({ what: 'drop', one })}>
                                        {t('delete')}
                                    </button>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {changes && (
                <div className='dbplus-foot'>
                    <button type='button' className='dbplus-quiet' onClick={() => setAsks({ what: 'add' })}>
                        {t('reader_add')}
                    </button>
                </div>
            )}
            {asks?.what === 'show' && (
                <Box title={asks.one!.user} onClose={close}>
                    <Texts texts={asks.one!.texts} password={asks.one!.password} />
                </Box>
            )}
            {asks?.what === 'add' && (
                <Box title={t('reader_add')} action={t('add')} waits={waits} problem={problem} onClose={close} onSend={async () => (await send('post', place)) && done('reader_added')}>
                    <p>{t('reader_add_text', { name: base.name })}</p>
                </Box>
            )}
            {asks?.what === 'renew' && (
                <Box title={t('rotate_sure')} action={t('rotate')} waits={waits} problem={problem} onClose={close} onSend={async () => (await send('post', `${place}/${asks.one!.id}`)) && done('rotated')}>
                    <p>{t('reader_renew_text', { name: asks.one!.user })}</p>
                </Box>
            )}
            {asks?.what === 'drop' && (
                <Box title={t('reader_drop')} action={t('delete')} red waits={waits} problem={problem} onClose={close} onSend={async () => (await send('delete', `${place}/${asks.one!.id}`)) && done('gone_done')}>
                    <p>{t('reader_drop_text', { name: asks.one!.user })}</p>
                </Box>
            )}
        </section>
    );
}

function Shares({ base }: { base: Base }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t } = useWords();
    const { data, error } = useOf<{ id: string; name: string; on: boolean }[]>(uuid, base.id, 'shares');
    const [find, setFind] = useState('');
    const { waits, send } = useSend(true);
    return (
        <section className='dbplus-box'>
            <h2 className='dbplus-heading'>{t('shares')}</h2>
            <p className='dbplus-help'>{t('shares_text')}</p>
            {error && <Refused error={refusal(error)} />}
            {data && !data.length && <p className='dbplus-help'>{t('shares_none')}</p>}
            {(data?.length ?? 0) > 8 && <Input aria-label={t('find_server')} placeholder={t('find_server')} value={find} onChange={(event) => setFind(event.target.value)} />}
            {!!data?.length && (
                <div className='dbplus-picks'>
                    {data
                        .filter((one) => one.name.toLowerCase().includes(find.trim().toLowerCase()))
                        .slice(0, 100)
                        .map((one) => (
                            <label key={one.id} className='dbplus-check'>
                                <Checkbox checked={one.on} disabled={waits} onChange={async (on) => (await send('post', `${address(uuid, base.id)}/shares`, { server: one.id, on })) && void refresh(uuid, base.id)} />
                                <bdi>{one.name}</bdi>
                            </label>
                        ))}
                </div>
            )}
        </section>
    );
}
