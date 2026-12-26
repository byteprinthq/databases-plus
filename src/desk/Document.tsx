import { bytesToString, Input, Select, TextArea, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { X } from 'lucide-react';
import { useState } from 'react';
import { address, refresh, refusal, useOf, type Base } from '../api';
import Box from '../Box';
import Refused from '../Refused';
import { useSend } from '../send';
import { side, useWords } from '../words';
import { Loading } from './Documents';

export interface Field {
    name: string;
    kind: 'null' | 'text' | 'bool' | 'int' | 'long' | 'double' | 'decimal' | 'oid' | 'date' | 'json';
    value: string;
}
interface Whole {
    long: boolean;
    size: number;
    text: string;
    fields: Field[];
    mark: string;
    strange: boolean;
}
const KINDS: Field['kind'][] = ['text', 'int', 'long', 'double', 'decimal', 'bool', 'date', 'oid', 'json', 'null'];
const EMPTY: Whole = { long: false, size: 0, text: '{\n    \n}', fields: [{ name: '', kind: 'text', value: '' }], mark: '', strange: false };

/** One document, as a form or as JSON. What is saved is what stands in the one that is open. */
export default function Document({ base, collection, id, changes, onClose }: { base: Base; collection: string; id: string | null; changes: boolean; onClose: () => void }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t } = useWords();
    const { data: found, error } = useOf<Whole>(uuid, base.id, 'document', { collection, id: id ?? '' }, { on: id !== null, fresh: true });
    const data = id === null ? EMPTY : found;
    const [json, setJson] = useState(false);
    const [fields, setFields] = useState<Field[] | null>(null);
    const [text, setText] = useState<string | null>(null);
    const [gone, setGone] = useState(false);
    const { waits, problem, setProblem, send } = useSend();
    const place = `${address(uuid, base.id)}/document`;
    const now = fields ?? data?.fields ?? [];
    const writes = changes && !!data && !data.long && !data.strange;
    const held = json ? text !== null : fields !== null;
    const put = (at: number, next: Partial<Field>) => setFields(now.map((one, n) => (n === at ? { ...one, ...next } : one)));
    const over = (word: string) => {
        toast.success(t(word));
        void refresh(uuid, base.id);
        onClose();
    };
    const save = async () => {
        const body = { collection, ...(json ? { text: text ?? data!.text } : { fields: now }) };
        if (await send(id === null ? 'post' : 'patch', place, id === null ? body : { ...body, id, mark: data!.mark })) over(id === null ? 'document_added' : 'document_saved');
    };
    if (gone) {
        return (
            <Box title={t('delete_document')} action={t('delete')} red waits={waits} problem={problem} onClose={() => (setProblem(null), setGone(false))} onSend={async () => (await send('delete', place, { collection, id, mark: data!.mark })) && over('gone_done')}>
                <p>{t('delete_document_text')}</p>
                <bdi className='dbplus-code' dir='ltr'>
                    {id}
                </bdi>
            </Box>
        );
    }
    return (
        <Box
            title={t(id === null ? 'new_document' : 'document')}
            action={writes ? t(id === null ? 'add' : 'save') : undefined}
            off={!held}
            waits={waits}
            held={held}
            problem={problem}
            onClose={onClose}
            onSend={() => void save()}
            aside={
                writes && id !== null ? (
                    <button type='button' className='dbplus-quiet dbplus-bad dbplus-aside' onClick={() => (setProblem(null), setGone(true))}>
                        {t('delete')}
                    </button>
                ) : undefined
            }
        >
            {error ? (
                <Refused error={refusal(error)} />
            ) : !data ? (
                <Loading />
            ) : (
                <>
                    {!data.long && (
                        <div className='dbplus-looks dbplus-looks-first'>
                            {([false, true] as const).map((one) => (
                                <button key={String(one)} type='button' className='dbplus-look' data-now={json === one || undefined} disabled={held && json !== one} title={held && json !== one ? t('save_first') : undefined} onClick={() => setJson(one)}>
                                    {t(one ? 'as_json' : 'as_form')}
                                </button>
                            ))}
                        </div>
                    )}
                    {data.long && <p className='dbplus-help'>{t('document_long', { size: bytesToString(data.size) })}</p>}
                    {data.strange && <p className='dbplus-help'>{t('document_strange')}</p>}
                    {json || data.long ? (
                        <TextArea className='dbplus-editor' dir='ltr' rows={16} aria-label='JSON' spellCheck={false} autoCapitalize='off' readOnly={!writes} value={text ?? data.text} onChange={(event) => setText(event.target.value)} />
                    ) : (
                        <div className='dbplus-fields'>
                            {now.map((field, at) => {
                                const fixed = !writes || (field.name === '_id' && id !== null);
                                return (
                                    <div key={at} className='dbplus-pairing' data-tall={field.kind === 'json' || field.value.length > 80 || undefined}>
                                        <Input dir='ltr' aria-label={t('field')} placeholder={t('field')} readOnly={fixed} value={field.name} spellCheck={false} autoCapitalize='off' onChange={(event) => put(at, { name: event.target.value })} />
                                        <Select aria-label={t('kind')} value={field.kind} disabled={fixed} options={KINDS.map((value) => ({ value, label: t(`value_${value}`) }))} onChange={(kind) => put(at, { kind: kind as Field['kind'], value: kind === 'bool' ? 'true' : kind === 'null' ? '' : field.value })} />
                                        <div className='dbplus-pair-value'>
                                            {field.kind === 'null' ? (
                                                <span className='dbplus-null'>null</span>
                                            ) : field.kind === 'bool' ? (
                                                <Select aria-label={t('value')} value={field.value} disabled={fixed} options={['true', 'false'].map((value) => ({ value, label: value }))} onChange={(value) => put(at, { value: String(value) })} />
                                            ) : field.kind === 'json' || field.kind === 'text' ? (
                                                <TextArea aria-label={t('value')} className={field.kind === 'json' ? 'dbplus-editor' : undefined} dir={field.kind === 'json' ? 'ltr' : side(field.value)} rows={Math.min(10, Math.max(1, field.value.split('\n').length, Math.ceil(field.value.length / 60)))} readOnly={fixed} value={field.value} onChange={(event) => put(at, { value: event.target.value })} />
                                            ) : (
                                                <Input aria-label={t('value')} dir='ltr' readOnly={fixed} value={field.value} placeholder={field.kind === 'date' ? '2026-12-25T18:30:00Z' : undefined} onChange={(event) => put(at, { value: event.target.value })} />
                                            )}
                                        </div>
                                        {!fixed ? (
                                            <button type='button' className='dbplus-plain dbplus-pair-take' aria-label={t('take_field', { name: field.name })} onClick={() => setFields(now.filter((_, n) => n !== at))}>
                                                <X className='dbplus:size-4' aria-hidden />
                                            </button>
                                        ) : (
                                            <span />
                                        )}
                                    </div>
                                );
                            })}
                            {writes && (
                                <button type='button' className='dbplus-quiet' onClick={() => setFields([...now, { name: '', kind: 'text', value: '' }])}>
                                    {t('add_field')}
                                </button>
                            )}
                        </div>
                    )}
                </>
            )}
        </Box>
    );
}
