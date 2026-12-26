import { Checkbox, Input, Label, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useState } from 'react';
import { address, refresh, useOf, type Base } from './api';
import Box from './Box';
import { useSend } from './send';
import { listed, useWords } from './words';

interface Kept {
    id: number;
    name: string;
    shared: boolean;
    mine: boolean;
    by: string;
    text: string;
}

/** What people keep under a name: their own, and what others of this server share. */
export default function Queries({ base, text, onTake }: { base: Base; text: string; onTake: (text: string) => void }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, locale } = useWords();
    const { data } = useOf<Kept[]>(uuid, base.id, 'queries');
    const [asks, setAsks] = useState<{ what: 'keep' | 'drop'; one: Kept | null } | null>(null);
    const [name, setName] = useState('');
    const [shared, setShared] = useState(false);
    const { waits, problem, setProblem, send } = useSend();
    const place = `${address(uuid, base.id)}/queries`;
    const done = () => {
        setProblem(null);
        setAsks(null);
        void refresh(uuid, base.id);
    };
    const keep = (one: Kept | null) => {
        setName(one?.name ?? '');
        setShared(one?.shared ?? false);
        setAsks({ what: 'keep', one });
    };
    return (
        <section className='dbplus-past dbplus-kept'>
            <div className='dbplus-past-head'>
                <h2 className='dbplus-heading'>{t('kept')}</h2>
                <button type='button' className='dbplus-quiet' disabled={!text.trim()} onClick={() => keep(null)}>
                    {t('keep_this')}
                </button>
            </div>
            {data && !data.length && <p className='dbplus-help'>{t('kept_none')}</p>}
            <ul>
                {data?.map((one) => (
                    <li key={one.id} className='dbplus-kept-one'>
                        <button type='button' className='dbplus-again' title={t('use_again')} onClick={() => onTake(one.text)}>
                            <span>{one.name}</span>
                            <span className='dbplus-size'>{one.mine ? (one.shared ? t('kept_shared') : t('kept_mine')) : listed([t('kept_by', { name: one.by })], locale)}</span>
                        </button>
                        {one.mine && (
                            <button type='button' className='dbplus-quiet' onClick={() => keep(one)}>
                                {t('change')}
                            </button>
                        )}
                        {one.mine && (
                            <button type='button' className='dbplus-quiet dbplus-bad' onClick={() => setAsks({ what: 'drop', one })}>
                                {t('delete')}
                            </button>
                        )}
                    </li>
                ))}
            </ul>
            {asks?.what === 'keep' && (
                <Box title={t(asks.one ? 'kept_change' : 'keep_this')} action={t('save')} off={!name.trim()} waits={waits} held={name !== (asks.one?.name ?? '')} problem={problem} onClose={done} onSend={async () => (await send(asks.one ? 'put' : 'post', asks.one ? `${place}/${asks.one.id}` : place, { name, shared, text: asks.one ? text.trim() || asks.one.text : text })) && (toast.success(t('kept_done')), done())}>
                    <div>
                        <Label htmlFor='dbplus-keep'>{t('name')}</Label>
                        <Input id='dbplus-keep' autoFocus maxLength={100} value={name} onChange={(event) => setName(event.target.value)} />
                        {asks.one && <p className='dbplus-help dbplus-below'>{t('kept_change_text')}</p>}
                    </div>
                    <label className='dbplus-check'>
                        <Checkbox checked={shared} onChange={setShared} />
                        {t('kept_share')}
                    </label>
                </Box>
            )}
            {asks?.what === 'drop' && (
                <Box title={t('kept_drop')} action={t('delete')} red waits={waits} problem={problem} onClose={done} onSend={async () => (await send('delete', `${place}/${asks.one!.id}`)) && done()}>
                    <p>{t(asks.one!.shared ? 'kept_drop_shared' : 'kept_drop_text', { name: asks.one!.name })}</p>
                </Box>
            )}
        </section>
    );
}
