import { bytesToString, Button, Input, Label, Select, TextArea, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { X } from 'lucide-react';
import { useState } from 'react';
import { address, refusal, useOf, type Base } from '../api';
import Box from '../Box';
import Refused from '../Refused';
import { useSend } from '../send';
import { count, side, useWords } from '../words';
import { Loading } from './Documents';
import { remains, TYPES } from './Keys';

export interface Shown {
    text: string;
    hex: boolean;
    size: number;
    cut: boolean;
}
interface Item {
    place?: number;
    name: Shown | null;
    id: string | null;
    value: Shown;
    mark: string;
}
interface Whole {
    type: string;
    left: number | null;
    count: number | null;
    items: Item[];
    at: string | null;
    whole: (Shown & { mark: string }) | null;
    known: boolean;
}

export const code = (name: string) => {
    let bytes = '';
    for (const one of new TextEncoder().encode(name)) bytes += String.fromCharCode(one);
    return btoa(bytes).replaceAll('+', '-').replaceAll('/', '_').replace(/=+$/, '');
};
const plain = (id: string) => {
    try {
        return new TextDecoder().decode(Uint8Array.from(atob(id.replaceAll('-', '+').replaceAll('_', '/')), (one) => one.charCodeAt(0)));
    } catch {
        return id;
    }
};
const NAMED = ['hash', 'zset', 'stream'];

/** One key: its value by its type, how long it stays, its name. */
export default function Key({ base, id, changes, onChanged, onClose }: { base: Base; id: string; changes: boolean; onChanged: () => void; onClose: () => void }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, locale } = useWords();
    const [trail, setTrail] = useState<string[]>(['0']);
    const { data, error, refetch } = useOf<Whole>(uuid, base.id, 'key', { id, at: trail[trail.length - 1] }, { fresh: true });
    const [text, setText] = useState<string | null>(null);
    const [edits, setEdits] = useState<{ item: Item | null; name: string; value: string } | null>(null);
    const [asks, setAsks] = useState<'time' | 'rename' | 'drop' | null>(null);
    const [word, setWord] = useState('');
    const { waits, problem, setProblem, send } = useSend();
    const place = `${address(uuid, base.id)}/key`;
    const change = async (body: object) => {
        if (!(await send('post', place, { key: id, ...body }))) return false;
        setText(null);
        setEdits(null);
        setAsks(null);
        onChanged();
        void refetch();
        return true;
    };
    const back = () => (setProblem(null), setAsks(null), setEdits(null));

    if (asks === 'drop') {
        return (
            <Box title={t('delete_key')} action={t('delete')} red waits={waits} problem={problem} onClose={back} onSend={async () => (await send('delete', `${address(uuid, base.id)}/keys`, { keys: [id] })) && (toast.success(t('gone_done')), onChanged(), onClose())}>
                <p>{t('delete_key_text', { name: plain(id) })}</p>
            </Box>
        );
    }
    if (asks === 'time') {
        const seconds = Number(word);
        return (
            <Box title={t('time_to_live')} action={t('save')} off={word !== '' && !(Number.isInteger(seconds) && seconds > 0)} waits={waits} problem={problem} onClose={back} onSend={() => void change({ do: 'time', seconds: word === '' ? null : seconds })}>
                <div>
                    <Label htmlFor='dbplus-time'>{t('seconds_left')}</Label>
                    <Input id='dbplus-time' dir='ltr' inputMode='numeric' autoFocus value={word} onChange={(event) => setWord(event.target.value.trim())} />
                    <p className='dbplus-help dbplus-below'>{t('seconds_left_text')}</p>
                </div>
            </Box>
        );
    }
    if (asks === 'rename') {
        return (
            <Box title={t('rename')} action={t('rename')} off={!word || word === plain(id)} waits={waits} problem={problem} onClose={back} onSend={async () => (await change({ do: 'rename', to: word })) && onClose()}>
                <Input dir='ltr' autoFocus aria-label={t('name')} spellCheck={false} autoCapitalize='off' value={word} onChange={(event) => setWord(event.target.value)} />
            </Box>
        );
    }
    if (edits && data) {
        const named = NAMED.includes(data.type);
        const hex = edits.item?.value.hex ?? false;
        return (
            <Box
                title={t(edits.item ? 'edit_value' : 'add_value')}
                action={t('save')}
                off={named && !edits.name}
                waits={waits}
                held
                problem={problem}
                onClose={back}
                onSend={() => void change({ do: 'put', type: data.type, value: edits.value, hex, ...(edits.item ? { mark: edits.item.mark, ...(edits.item.id !== null ? { id: edits.item.id } : {}), ...(edits.item.place !== undefined ? { place: edits.item.place } : {}) } : named ? { name: edits.name } : {}) })}
            >
                {named && (
                    <div>
                        <Label htmlFor='dbplus-item'>{t(data.type === 'zset' ? 'member' : 'field')}</Label>
                        <Input id='dbplus-item' dir='ltr' readOnly={!!edits.item} autoFocus={!edits.item} spellCheck={false} autoCapitalize='off' value={edits.name} onChange={(event) => setEdits({ ...edits, name: event.target.value })} />
                    </div>
                )}
                <div>
                    <Label htmlFor='dbplus-value'>{t(data.type === 'zset' ? 'score' : 'value')}</Label>
                    <TextArea id='dbplus-value' dir={side(edits.value)} rows={data.type === 'zset' ? 1 : 5} value={edits.value} onChange={(event) => setEdits({ ...edits, value: event.target.value })} />
                    {hex && <p className='dbplus-help dbplus-below'>{t('in_hex')}</p>}
                </div>
            </Box>
        );
    }
    return (
        <Box
            title={plain(id) || t('empty_text')}
            action={changes && data?.whole && !data.whole.cut ? t('save') : undefined}
            off={text === null}
            held={text !== null}
            waits={waits}
            problem={problem}
            onClose={onClose}
            onSend={async () => (await change({ do: 'set', value: text ?? '', hex: data!.whole!.hex, mark: data!.whole!.mark })) && toast.success(t('value_saved'))}
        >
            {error ? (
                <Refused error={refusal(error)} />
            ) : !data ? (
                <Loading />
            ) : (
                <>
                    <div className='dbplus-key-about'>
                        <span>{data.known ? t(`type_${data.type}`) : data.type}</span>
                        <span>{data.left === null ? t('stays') : t('goes_in', { time: remains(data.left, locale) })}</span>
                        {data.count !== null && <span>{data.whole ? bytesToString(data.count) : t('entries', { count: count(data.count, locale) })}</span>}
                        {changes && (
                            <span className='dbplus-key-acts'>
                                <button type='button' className='dbplus-quiet' onClick={() => (setWord(data.left === null ? '' : String(Math.ceil(data.left / 1000))), setAsks('time'))}>
                                    {t('time_to_live')}
                                </button>
                                <button type='button' className='dbplus-quiet' onClick={() => (setWord(plain(id)), setAsks('rename'))}>
                                    {t('rename')}
                                </button>
                                <button type='button' className='dbplus-quiet dbplus-bad' onClick={() => setAsks('drop')}>
                                    {t('delete')}
                                </button>
                            </span>
                        )}
                    </div>
                    {data.whole ? (
                        <div>
                            <TextArea aria-label={t('value')} className='dbplus-editor' dir={side(data.whole.text)} rows={Math.min(16, Math.max(4, data.whole.text.split('\n').length + 1))} spellCheck={false} readOnly={!changes || data.whole.cut} value={text ?? data.whole.text} onChange={(event) => setText(event.target.value)} />
                            {data.whole.hex && <p className='dbplus-help dbplus-below'>{t('in_hex')}</p>}
                            {data.whole.cut && <p className='dbplus-help dbplus-below'>{t('too_long_here', { size: bytesToString(data.whole.size) })}</p>}
                        </div>
                    ) : data.known ? (
                        <>
                            <ul className='dbplus-items'>
                                {data.items.map((item, at) => {
                                    const opens = changes && !item.value.cut && data.type !== 'stream';
                                    const inside = (
                                        <>
                                            {(item.place !== undefined || (item.name && data.type !== 'set')) && <bdi className='dbplus-pair-name'>{item.place ?? item.name!.text}</bdi>}
                                            <bdi className={item.value.hex ? 'dbplus-code' : undefined} dir={side(item.value.text)}>
                                                {item.value.text === '' ? <span className='dbplus-null'>{t('empty_text')}</span> : item.value.text}
                                                {item.value.cut && '…'}
                                            </bdi>
                                        </>
                                    );
                                    return (
                                        <li key={`${item.id ?? ''}${item.place ?? at}`}>
                                            {opens ? (
                                                <button type='button' onClick={() => setEdits({ item, name: item.name?.text ?? '', value: item.value.text })}>
                                                    {inside}
                                                </button>
                                            ) : (
                                                <div>{inside}</div>
                                            )}
                                            {changes && (
                                                <button type='button' className='dbplus-plain' disabled={waits} aria-label={t('take_field', { name: item.name?.text ?? String(item.place) })} onClick={() => void change({ do: 'take', type: data.type, mark: item.mark, ...(item.id !== null ? { id: item.id } : {}), ...(item.place !== undefined ? { place: item.place } : {}) })}>
                                                    <X className='dbplus:size-4' aria-hidden />
                                                </button>
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>
                            <div className='dbplus-pages'>
                                {trail.length > 1 && (
                                    <Button type='button' color='grey' isSecondary onClick={() => setTrail(trail.slice(0, -1))}>
                                        {t('go_back')}
                                    </Button>
                                )}
                                {data.at && (
                                    <Button type='button' color='grey' isSecondary onClick={() => setTrail([...trail, data.at!])}>
                                        {t('go_on')}
                                    </Button>
                                )}
                                {changes && (
                                    <button type='button' className='dbplus-quiet' onClick={() => setEdits({ item: null, name: '', value: '' })}>
                                        {t('add_value')}
                                    </button>
                                )}
                            </div>
                        </>
                    ) : (
                        <p className='dbplus-help'>{t('type_unknown')}</p>
                    )}
                </>
            )}
        </Box>
    );
}

export function New({ base, onClose, onMade }: { base: Base; onClose: () => void; onMade: (id: string) => void }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t } = useWords();
    const [type, setType] = useState<string>('string');
    const [key, setKey] = useState('');
    const [name, setName] = useState('');
    const [value, setValue] = useState('');
    const { waits, problem, send } = useSend();
    const named = NAMED.includes(type);
    return (
        <Box title={t('new_key')} action={t('add')} off={!key || (named && !name)} waits={waits} held={!!(key || value)} problem={problem} onClose={onClose} onSend={async () => (await send('post', `${address(uuid, base.id)}/key`, { key: code(key), do: 'new', type, name, value })) && onMade(code(key))}>
            <div>
                <Label htmlFor='dbplus-key'>{t('name')}</Label>
                <Input id='dbplus-key' dir='ltr' autoFocus spellCheck={false} autoCapitalize='off' value={key} onChange={(event) => setKey(event.target.value)} />
                <p className='dbplus-help dbplus-below'>{t('new_key_text', { prefix: `${base.name}:` })}</p>
            </div>
            <div>
                <Label htmlFor='dbplus-type'>{t('kind')}</Label>
                <Select id='dbplus-type' value={type} options={TYPES.map((one) => ({ value: one, label: t(`type_${one}`) }))} onChange={(next) => setType(String(next))} />
            </div>
            {named && (
                <div>
                    <Label htmlFor='dbplus-item'>{t(type === 'zset' ? 'member' : 'field')}</Label>
                    <Input id='dbplus-item' dir='ltr' spellCheck={false} autoCapitalize='off' value={name} onChange={(event) => setName(event.target.value)} />
                </div>
            )}
            <div>
                <Label htmlFor='dbplus-value'>{t(type === 'zset' ? 'score' : 'value')}</Label>
                <TextArea id='dbplus-value' dir={side(value)} rows={type === 'zset' ? 1 : 4} value={value} onChange={(event) => setValue(event.target.value)} />
            </div>
        </Box>
    );
}
