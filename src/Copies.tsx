import { bytesToString, Button, ButtonStyle, Checkbox, Input, Label, Select, Spinner, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useState } from 'react';
import { address, refresh, refusal, useOf, type About, type Base, type Task } from './api';
import Box from './Box';
import Refused from './Refused';
import { useSend } from './send';
import Sure from './Sure';
import { Over } from './Tasks';
import { count, listed, useWords, when } from './words';

type Every = 'six' | 'twelve' | 'day' | 'week' | 'month';
interface Copy {
    id: string;
    at: string;
    by: string | null;
    planned: boolean;
    before: boolean;
    locked: boolean;
    size: number;
    left: string[];
    file: string;
    there: boolean;
}
interface Plan {
    every: Every;
    hour: number;
    day: number;
    keep: number;
    next: string | null;
}
interface All {
    copies: Copy[];
    plan: Plan | null;
    most: number;
    room: number;
    used: number;
    zone: string;
}

/** Copies in the panel's own storage: by hand, by plan, brought back, locked, downloaded. */
export default function Copies({ base, about, working, over }: { base: Base; about: About; working: boolean; over: Task[] }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, locale } = useWords();
    const { data, error } = useOf<All>(uuid, base.id, 'copies');
    const [asks, setAsks] = useState<{ what: 'back' | 'drop' | 'plan'; one?: Copy } | null>(null);
    const { waits, problem, setProblem, send } = useSend();
    const quiet = useSend(true);
    const place = `${address(uuid, base.id)}/copies`;
    const close = () => (setProblem(null), setAsks(null));
    const again = () => void refresh(uuid, base.id);
    if (error) return <Refused error={refusal(error)} base={base} />;
    if (!data) {
        return (
            <div className='dbplus-loading'>
                <Spinner />
            </div>
        );
    }
    const { plan } = data;
    return (
        <div className='dbplus-both'>
            <section className='dbplus-box'>
                <h2 className='dbplus-heading'>{t('copies_new')}</h2>
                <p className='dbplus-help'>{t('copies_where')}</p>
                <p className='dbplus-help'>{t('copies_room', { count: count(data.copies.length, locale), most: count(data.most, locale), used: bytesToString(data.used), room: bytesToString(data.room) })}</p>
                <div className='dbplus-foot'>
                    <Button type='button' disabled={working || data.copies.length >= data.most} isLoading={quiet.waits} onClick={async () => (await quiet.send('post', place)) && again()}>
                        {t('copies_make')}
                    </Button>
                </div>
            </section>
            <section className='dbplus-box'>
                <h2 className='dbplus-heading'>{t('plan')}</h2>
                <p className='dbplus-help'>{plan ? listed([t(`every_${plan.every}`), t('plan_keep', { count: count(plan.keep, locale) }), plan.next ? t('plan_next', { time: new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(plan.next)) }) : ''].filter(Boolean), locale) : t('plan_none')}</p>
                <div className='dbplus-foot'>
                    <Button type='button' color='grey' isSecondary onClick={() => setAsks({ what: 'plan' })}>
                        {t(plan ? 'plan_change' : 'plan_make')}
                    </Button>
                </div>
            </section>
            <section className='dbplus-over'>
                <h2 className='dbplus-heading'>{t('copies')}</h2>
                {!data.copies.length && <p className='dbplus-help'>{t('copies_none')}</p>}
                <ul>
                    {data.copies.map((one) => (
                        <li key={one.id} className='dbplus-line' data-status={one.there ? 'done' : 'failed'}>
                            <span className='dbplus-dot' aria-hidden />
                            <div className='dbplus-line-text'>
                                <p>{new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(one.at))}</p>
                                <p className='dbplus-help'>{listed([when(one.at, locale), bytesToString(one.size), one.planned ? t('by_plan') : one.before ? t('by_back') : one.by, one.locked ? t('locked') : null].filter((word): word is string => !!word), locale)}</p>
                                {!one.there && <p className='dbplus-line-trouble'>{t('copy_lost')}</p>}
                                {one.left.length > 0 && <p className='dbplus-help'>{t('left', { names: listed(one.left, locale) })}</p>}
                            </div>
                            <div className='dbplus-kinds-acts'>
                                <button type='button' className='dbplus-quiet' disabled={quiet.waits} onClick={async () => (await quiet.send('patch', `${place}/${one.id}`, { locked: !one.locked })) && again()}>
                                    {t(one.locked ? 'unlock' : 'lock')}
                                </button>
                                {!one.locked && (
                                    <button type='button' className='dbplus-quiet dbplus-bad' disabled={working} onClick={() => setAsks({ what: 'drop', one })}>
                                        {t('delete')}
                                    </button>
                                )}
                                {one.there && about.parts.export && (
                                    <ButtonStyle as='a' href={`${place}/${one.id}/file`} download color='grey' isSecondary className='dbplus-download'>
                                        {t('download')}
                                    </ButtonStyle>
                                )}
                                {one.there && about.parts.back && (
                                    <Button type='button' color='grey' isSecondary disabled={working} onClick={() => setAsks({ what: 'back', one })}>
                                        {t('bring_back')}
                                    </Button>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            </section>
            <Over tasks={over} uuid={uuid} base={base.id} />
            {asks?.what === 'back' && <Sure title={t('bring_back_sure')} text={problem?.text ?? t('bring_back_text', { time: when(asks.one!.at, locale) })} name={base.name} action={t('bring_back')} waits={waits} onClose={close} onSure={async (name) => (await send('post', `${place}/${asks.one!.id}/back`, { name })) && (close(), again())} />}
            {asks?.what === 'drop' && (
                <Box title={t('copy_drop')} action={t('delete')} red waits={waits} problem={problem} onClose={close} onSend={async () => (await send('delete', `${place}/${asks.one!.id}`)) && (toast.success(t('gone_done')), close(), again())}>
                    <p>{t('copy_drop_text')}</p>
                </Box>
            )}
            {asks?.what === 'plan' && <Timing place={`${address(uuid, base.id)}/plan`} all={data} onClose={close} onDone={() => (close(), again())} />}
        </div>
    );
}

function Timing({ place, all, onClose, onDone }: { place: string; all: All; onClose: () => void; onDone: () => void }) {
    const { t, locale } = useWords();
    const [on, setOn] = useState(true);
    const [every, setEvery] = useState<Every>(all.plan?.every ?? 'day');
    const [hour, setHour] = useState(all.plan?.hour ?? 4);
    const [day, setDay] = useState(all.plan?.day ?? 1);
    const [keep, setKeep] = useState(String(all.plan?.keep ?? Math.min(7, all.most)));
    const { waits, problem, send } = useSend();
    const good = !on || (/^\d+$/.test(keep) && Number(keep) >= 1 && Number(keep) <= all.most);
    // The first of January 2024 was a Monday.
    const name = (at: number) => new Intl.DateTimeFormat(locale, { weekday: 'long', timeZone: 'UTC' }).format(Date.UTC(2024, 0, at));
    return (
        <Box title={t('plan')} action={t('save')} off={!good} waits={waits} problem={problem} onClose={onClose} onSend={async () => (await send('put', place, on ? { on, every, hour, day: every === 'week' ? Math.min(7, day) : day, keep: Number(keep) } : { on })) && onDone()}>
            <label className='dbplus-check'>
                <Checkbox checked={on} onChange={setOn} />
                {t('plan_on')}
            </label>
            {on && (
                <>
                    <div className='dbplus-choices'>
                        <div>
                            <Label htmlFor='dbplus-every'>{t('plan_every')}</Label>
                            <Select id='dbplus-every' value={every} options={(['six', 'twelve', 'day', 'week', 'month'] as const).map((value) => ({ value, label: t(`every_${value}`) }))} onChange={(value) => setEvery(value as Every)} />
                        </div>
                        {every === 'week' && (
                            <div>
                                <Label htmlFor='dbplus-day'>{t('plan_day')}</Label>
                                <Select id='dbplus-day' value={Math.min(7, day)} options={[1, 2, 3, 4, 5, 6, 7].map((value) => ({ value, label: name(value) }))} onChange={(value) => setDay(Number(value))} />
                            </div>
                        )}
                        {every === 'month' && (
                            <div>
                                <Label htmlFor='dbplus-day'>{t('plan_day')}</Label>
                                <Select id='dbplus-day' value={day} options={Array.from({ length: 31 }, (_, at) => ({ value: at + 1, label: count(at + 1, locale) }))} onChange={(value) => setDay(Number(value))} />
                            </div>
                        )}
                        <div>
                            <Label htmlFor='dbplus-hour'>{t(every === 'six' || every === 'twelve' ? 'plan_from' : 'plan_hour')}</Label>
                            <Select id='dbplus-hour' value={hour} options={Array.from({ length: 24 }, (_, at) => ({ value: at, label: `${String(at).padStart(2, '0')}:00` }))} onChange={(value) => setHour(Number(value))} />
                        </div>
                    </div>
                    <p className='dbplus-help'>{t('plan_zone', { zone: all.zone })}</p>
                    <div>
                        <Label htmlFor='dbplus-most'>{t('plan_most', { most: count(all.most, locale) })}</Label>
                        <Input id='dbplus-most' dir='ltr' inputMode='numeric' value={keep} onChange={(event) => setKeep(event.target.value.trim())} />
                        <p className='dbplus-help dbplus-below'>{t('plan_most_text')}</p>
                    </div>
                </>
            )}
        </Box>
    );
}
