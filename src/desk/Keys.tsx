import { bytesToString, Button, Checkbox, Input, Select, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useEffect, useState } from 'react';
import { http } from '@pterodactyl/sdk';
import { address, refusal, type About, type Base, type Refusal } from '../api';
import Box from '../Box';
import Refused from '../Refused';
import { useSend } from '../send';
import { count, useWords } from '../words';
import { Loading } from './Documents';
import Key, { New } from './Key';

export const TYPES = ['string', 'hash', 'list', 'set', 'zset', 'stream'] as const;
export interface KeyLine {
    id: string;
    name: string;
    type: string;
    /** Milliseconds it still has, null when it stays. */
    left: number | null;
    size: number | null;
}

/** "3 h", "12 min": how long something still has. */
export function remains(ms: number, locale: string): string {
    const [unit, size] = ([['day', 86_400_000], ['hour', 3_600_000], ['minute', 60_000]] as const).find(([, size]) => ms >= size) ?? (['second', 1000] as const);
    return new Intl.NumberFormat(locale, { style: 'unit', unit, unitDisplay: 'short', maximumFractionDigits: 0 }).format(Math.max(1, Math.floor(ms / size)));
}

export default function Keys({ base, parts }: { base: Base; parts: About['parts'] }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, locale } = useWords();
    const [typed, setTyped] = useState('');
    const [asked, setAsked] = useState({ find: '', type: '', turn: 0 });
    const [keys, setKeys] = useState<KeyLine[] | null>(null);
    const [at, setAt] = useState<string | null>(null);
    const [error, setError] = useState<Refusal | null>(null);
    const [busy, setBusy] = useState(false);
    const [picked, setPicked] = useState<ReadonlySet<string>>(new Set());
    const [open, setOpen] = useState<string | null>(null);
    const [asks, setAsks] = useState<'new' | 'drop' | null>(null);
    const { waits, problem, setProblem, send } = useSend();

    // The host walks through its keys piece by piece, so more is asked for until something is there.
    const more = async (from: string, before: KeyLine[], stop?: AbortSignal) => {
        setBusy(true);
        try {
            const { data } = await http.get<{ keys: KeyLine[]; at: string | null }>(`${address(uuid, base.id)}/keys`, { params: { find: asked.find || undefined, type: asked.type || undefined, at: from }, signal: stop });
            const known = new Set(before.map((one) => one.id));
            setKeys([...before, ...data.keys.filter((one) => !known.has(one.id))]);
            setAt(data.at);
        } catch (error) {
            if (stop?.aborted) return;
            setError(refusal(error));
        }
        setBusy(false);
    };
    useEffect(() => {
        const stop = new AbortController();
        setError(null);
        setPicked(new Set());
        void more('0', [], stop.signal);
        return () => stop.abort();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [asked, uuid, base.id]);
    const again = () => setAsked({ ...asked, turn: asked.turn + 1 });

    return (
        <div className='dbplus-shown'>
            <form
                className='dbplus-search'
                onSubmit={(event) => {
                    event.preventDefault();
                    setAsked({ ...asked, find: typed, turn: asked.turn + 1 });
                }}
            >
                <Input className='dbplus-search-text' dir='ltr' aria-label={t('find_key')} placeholder={t('find_key')} spellCheck={false} autoCapitalize='off' value={typed} onChange={(event) => setTyped(event.target.value)} />
                <div className='dbplus-search-how'>
                    <Select aria-label={t('kind')} value={asked.type} options={[{ value: '', label: t('all_types') }, ...TYPES.map((value) => ({ value, label: t(`type_${value}`) }))]} onChange={(type) => setAsked({ ...asked, type: String(type) })} />
                </div>
                <Button type='submit' color='grey' isSecondary>
                    {t('search')}
                </Button>
                {parts.change && (
                    <Button type='button' onClick={() => setAsks('new')}>
                        {t('new_key')}
                    </Button>
                )}
            </form>
            {error ? (
                <Refused error={error} base={base} />
            ) : !keys ? (
                <Loading />
            ) : keys.length ? (
                <ul className='dbplus-keys' data-waits={busy || undefined}>
                    {keys.map((one) => (
                        <li key={one.id}>
                            {parts.change && (
                                <Checkbox
                                    aria-label={t('pick', { name: one.name })}
                                    checked={picked.has(one.id)}
                                    onChange={(on) => {
                                        const next = new Set(picked);
                                        if (on) next.add(one.id);
                                        else next.delete(one.id);
                                        setPicked(next);
                                    }}
                                />
                            )}
                            <button type='button' onClick={() => setOpen(one.id)}>
                                <bdi className='dbplus-keys-name' dir='ltr'>
                                    {one.name || t('empty_text')}
                                </bdi>
                                <span className='dbplus-size'>{(TYPES as readonly string[]).includes(one.type) ? t(`type_${one.type}`) : one.type}</span>
                                <span className='dbplus-size'>{one.left === null ? t('stays') : remains(one.left, locale)}</span>
                                <bdi className='dbplus-size' dir='ltr'>
                                    {one.size === null ? '' : bytesToString(one.size)}
                                </bdi>
                            </button>
                        </li>
                    ))}
                </ul>
            ) : (
                !busy && <p className='dbplus-pick'>{t(at ? 'none_yet' : asked.find || asked.type ? 'none_found' : 'no_keys')}</p>
            )}
            <div className='dbplus-pages'>
                {at && (
                    <Button type='button' color='grey' isSecondary isLoading={busy} onClick={() => void more(at, keys ?? [])}>
                        {t('look_on')}
                    </Button>
                )}
                {picked.size > 0 && (
                    <Button type='button' color='red' isSecondary onClick={() => setAsks('drop')}>
                        {t('drop_keys', { count: count(picked.size, locale) })}
                    </Button>
                )}
            </div>
            {open !== null && <Key base={base} id={open} changes={parts.change} onChanged={again} onClose={() => setOpen(null)} />}
            {asks === 'new' && <New base={base} onClose={() => setAsks(null)} onMade={(id) => (setAsks(null), again(), setOpen(id))} />}
            {asks === 'drop' && (
                <Box
                    title={t('drop_keys_sure')}
                    action={t('delete')}
                    red
                    waits={waits}
                    problem={problem}
                    onClose={() => (setProblem(null), setAsks(null))}
                    onSend={async () => {
                        if (await send('delete', `${address(uuid, base.id)}/keys`, { keys: [...picked] })) {
                            toast.success(t('gone_done'));
                            setAsks(null);
                            again();
                        }
                    }}
                >
                    <p>{t('drop_keys_text', { count: count(picked.size, locale) })}</p>
                </Box>
            )}
        </div>
    );
}
