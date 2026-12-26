import { Button, Input, Label, Select, TextArea, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useState } from 'react';
import { address, refresh, type About, type Base } from '../api';
import Box from '../Box';
import Queries from '../Queries';
import Refused from '../Refused';
import { useSend } from '../send';
import { count, side, useWords } from '../words';
import { Lines, useCollections, type Line } from './Documents';
import type { Shown } from './Key';

const kept = (place: string, start: string) => {
    try {
        return sessionStorage.getItem(place) ?? start;
    } catch {
        return start;
    }
};
const keep = (place: string, text: string) => {
    try {
        sessionStorage.setItem(place, text.slice(0, 200_000));
    } catch {
        // Full or not allowed: then it is only kept while this is open.
    }
};

/** MongoDB: a pipeline that only reads. */
export function Pipeline({ base, limits }: { base: Base; limits: About['limits'] }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, many, locale } = useWords();
    const { data } = useCollections(uuid, base.id);
    const place = `dbplus:${base.id}`;
    const [text, setText] = useState(() => kept(place, ''));
    const [picked, setPicked] = useState('');
    const [answer, setAnswer] = useState<{ rows: Line[]; more: boolean } | null>(null);
    const { waits, problem, send } = useSend();
    const names = data?.collections.map((one) => one.name) ?? [];
    const collection = names.includes(picked) ? picked : (names[0] ?? '');
    const write = (next: string) => (setText(next), keep(place, next));
    return (
        <div className='dbplus-asking'>
            <form
                className='dbplus-write'
                onSubmit={async (event) => {
                    event.preventDefault();
                    setAnswer(await send<{ rows: Line[]; more: boolean }>('post', `${address(uuid, base.id)}/pipeline`, { collection, text }));
                }}
            >
                <div className='dbplus-which'>
                    <Label htmlFor='dbplus-in'>{t('collection')}</Label>
                    <div className='dbplus-which-one'>
                        <Select id='dbplus-in' value={collection} options={names.map((value) => ({ value, label: value }))} onChange={(value) => setPicked(String(value))} />
                    </div>
                </div>
                <TextArea className='dbplus-editor' dir='ltr' rows={7} aria-label={t('pipeline')} placeholder={'[{"$match": {"level": {"$gte": 10}}}, {"$group": {"_id": "$clan", "players": {"$sum": 1}}}]'} spellCheck={false} autoCapitalize='off' value={text} onChange={(event) => write(event.target.value)} />
                <div className='dbplus-write-foot'>
                    <p className='dbplus-help'>{t('pipeline_text', { rows: count(limits.rows, locale), seconds: limits.seconds })}</p>
                    <Button type='submit' isLoading={waits} disabled={!text.trim() || !collection}>
                        {t('run')}
                    </Button>
                </div>
            </form>
            <div className='dbplus-answers' aria-live='polite'>
                {problem && <Refused error={problem} open />}
                {answer && (
                    <section className='dbplus-answer dbplus-rise'>
                        <p className='dbplus-answer-sum'>{many(answer.more ? 'documents_more' : 'documents', answer.rows.length)}</p>
                        {answer.rows.length > 0 && <Lines rows={answer.rows} />}
                    </section>
                )}
            </div>
            <Queries base={base} text={text} onTake={write} />
        </div>
    );
}

type Told = null | number | Shown | { wrong: string } | { list: Told[]; cut?: number };
interface Done {
    answer: Told;
    ms: number;
    verb: string;
    wrote: boolean;
}

/** Redis: one command at a time. */
export function Command({ base }: { base: Base }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t } = useWords();
    const place = `dbplus:${base.id}`;
    const [text, setText] = useState(() => kept(place, ''));
    const [asks, setAsks] = useState<{ verb: string; what: string | null } | null>(null);
    const [past, setPast] = useState<(Done & { text: string; id: number })[]>([]);
    const { waits, problem, send } = useSend();
    const write = (next: string) => (setText(next), keep(place, next));
    const run = async (sure: boolean) => {
        const done = await send<Done | { ask: { verb: string; what: string | null } }>('post', `${address(uuid, base.id)}/command`, { text, sure });
        if (done && 'ask' in done) return setAsks(done.ask);
        setAsks(null);
        if (!done) return;
        setPast([{ ...done, text, id: Date.now() }, ...past].slice(0, 20));
        if (done.wrote) void refresh(uuid, base.id);
    };
    return (
        <div className='dbplus-asking'>
            <form className='dbplus-write' onSubmit={(event) => (event.preventDefault(), void run(false))}>
                <Input className='dbplus-mono' dir='ltr' aria-label={t('command')} placeholder='HGETALL player:1' spellCheck={false} autoCapitalize='off' autoComplete='off' value={text} onChange={(event) => write(event.target.value)} />
                <div className='dbplus-write-foot'>
                    <p className='dbplus-help'>{t('command_text', { prefix: `${base.name}:` })}</p>
                    <Button type='submit' isLoading={waits && !asks} disabled={!text.trim()}>
                        {t('run')}
                    </Button>
                </div>
            </form>
            <div className='dbplus-answers' aria-live='polite'>
                {problem && <Refused error={problem} open />}
                {past.map((one) => (
                    <section key={one.id} className='dbplus-answer dbplus-rise'>
                        <bdi className='dbplus-code dbplus-answer-text' dir='ltr'>
                            {one.text}
                        </bdi>
                        <div className='dbplus-told' dir='ltr'>
                            <Tell told={one.answer} />
                        </div>
                    </section>
                ))}
            </div>
            <Queries base={base} text={text} onTake={write} />
            {asks && (
                <Box title={t('sure_title')} action={t('run')} waits={waits} onClose={() => setAsks(null)} onSend={() => void run(true)}>
                    <bdi className='dbplus-code' dir='ltr'>
                        {asks.verb} {asks.what}
                    </bdi>
                    <p className='dbplus-help'>{t('sure_text')}</p>
                </Box>
            )}
        </div>
    );
}

function Tell({ told }: { told: Told }) {
    const { t, locale } = useWords();
    if (told === null) return <span className='dbplus-null'>nil</span>;
    if (typeof told === 'number') return <span>{told}</span>;
    if ('wrong' in told) return <span>{told.wrong}</span>;
    if ('list' in told) {
        return told.list.length ? (
            <ol>
                {told.list.map((one, at) => (
                    <li key={at}>
                        <Tell told={one} />
                    </li>
                ))}
                {told.cut && <li className='dbplus-size'>{t('of_all', { count: count(told.cut, locale) })}</li>}
            </ol>
        ) : (
            <span className='dbplus-null'>{t('empty_text')}</span>
        );
    }
    return told.text === '' ? (
        <span className='dbplus-null'>{t('empty_text')}</span>
    ) : (
        <bdi dir={side(told.text)}>
            {told.text}
            {told.cut && '…'}
        </bdi>
    );
}
