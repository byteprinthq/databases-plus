import { Button, bytesToString, Checkbox, Dialog, http, Input, Select, Spinner, TextArea, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { address, refresh, refusal, why, type Base, type Column, type Refusal, type Row, type Undo } from './api';
import Refused from './Refused';
import { asText, choices, fits, tall, toSend, type Draft } from './values';
import { side, useWords } from './words';
import { mark } from './mark';

type Step = 'form' | 'review' | 'delete';
/** How long "Undo" stands. */
const STANDS = 15_000;

/** One row: to read, to change, to delete, or a new one. Only what was changed is sent, and shown before. */
export default function RowForm({ base, table, columns, names, rowKey, changes, onClose }: { base: Base; table: string; columns: Column[]; names: string[]; rowKey: string[] | null; changes: boolean; onClose: () => void }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, dir } = useWords();
    const fresh = rowKey === null;
    const { data, error, isPending } = useQuery({
        queryKey: ['dbplus', uuid, base.id, 'row', table, rowKey],
        queryFn: async () => (await http.get<Row>(`${address(uuid, base.id)}/row`, { params: { table, key: JSON.stringify(rowKey) } })).data,
        enabled: !fresh,
        gcTime: 0,
        staleTime: Infinity,
        retry: false,
    });
    const [drafts, setDrafts] = useState<ReadonlyMap<string, Draft>>(new Map());
    const [busy, setBusy] = useState(false);
    const [step, setStep] = useState<Step>('form');
    const [problem, setProblem] = useState<Refusal | null>(null);
    const inside = useRef<HTMLDivElement>(null);
    const held = useCallback((part: HTMLDivElement | null) => {
        inside.current = part;
        return mark(part);
    }, []);
    const place = `${address(uuid, base.id)}/row`;

    const sends = [...drafts].map(([name, draft]) => ({ name, draft, sent: toSend(columns.find((one) => one.name === name)!, draft, data?.values[name]) }));
    // Typed and typed back again is no change.
    const changed = sends.filter(({ name, draft }) => {
        const now = data?.values[name];
        return fresh || draft.null !== (now === null) || (!draft.null && draft.text !== asText(now));
    });
    const marked = problem && column(problem, columns, names);

    // The next step begins at its top, and the keyboard stays inside the dialog although the pressed button is gone.
    const stepped = useRef(step);
    useEffect(() => {
        if (stepped.current !== step) inside.current?.focus({ preventScroll: false });
        stepped.current = step;
    }, [step]);
    useEffect(() => {
        if (marked && step === 'form') inside.current?.querySelector<HTMLElement>(`[data-column="${CSS.escape(marked)}"] :is(input, textarea, button)`)?.focus();
    }, [marked, problem, step]);

    const undo = async (back: Undo) => {
        try {
            await (back.key ? http.patch(place, { table, ...back }) : http.post(place, { table, values: back.values, was: back.was }));
            toast.success(t('undone'));
        } catch (error) {
            toast.error(why(error));
        }
        void refresh(uuid, base.id);
    };
    const work = async (send: () => Promise<{ data?: { undo?: Undo | null } }>, done: string) => {
        setBusy(true);
        setProblem(null);
        try {
            const back = (await send()).data?.undo;
            toast.success(t(done), back ? { duration: STANDS, action: { label: t('undo'), onClick: () => void undo(back) } } : undefined);
            onClose();
            void refresh(uuid, base.id);
        } catch (error) {
            setProblem(refusal(error));
            setStep('form');
            setBusy(false);
        }
    };
    const save = () => {
        const values = Object.fromEntries(changed.map(({ name, sent }) => [name, sent]));
        void work(() => (fresh ? http.post(place, { table, values }) : http.patch(place, { table, key: rowKey, values, mark: data!.mark })), fresh ? 'row_added' : 'row_saved');
    };
    const title = { form: fresh ? 'new_row' : changes ? 'edit_row' : 'one_row', review: 'review', delete: 'delete_row' }[step];

    return (
        <Dialog open onClose={busy ? () => {} : onClose} preventExternalClose={drafts.size > 0 || busy} title={t(title)}>
            <div dir={dir} className='dbplus-dialog' ref={held} tabIndex={-1}>
                {!fresh && isPending ? (
                    <div className='dbplus-loading'>
                        <Spinner />
                    </div>
                ) : error ? (
                    <Refused error={refusal(error)} base={base} />
                ) : step === 'delete' ? (
                    <p className='dbplus-ask'>{t('delete_row_text', { table, key: rowKey!.join(', ') })}</p>
                ) : step === 'review' ? (
                    <dl className='dbplus-review'>
                        {changed.map(({ name, draft }) => (
                            <div key={name}>
                                <dt className='dbplus-field-name'>
                                    <bdi>{name}</bdi>
                                </dt>
                                <dd>
                                    <span className='dbplus-help'>{t('old')}</span> <Said value={data!.values[name]} />
                                </dd>
                                <dd>
                                    <span className='dbplus-help'>{t('new')}</span> <Said value={draft.null ? null : draft.text} />
                                </dd>
                            </div>
                        ))}
                    </dl>
                ) : (
                    <form
                        id='dbplus-row'
                        className='dbplus-form'
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (busy) return;
                            if (fresh) save();
                            else if (changed.length) setStep('review');
                        }}
                    >
                        {problem && <Refused error={problem} base={base} />}
                        {(fresh ? columns : data!.columns).map((column) => (
                            <Field
                                key={column.name}
                                column={column}
                                fresh={fresh}
                                changes={changes}
                                names={!fresh && names.includes(column.name)}
                                problem={marked === column.name ? problem! : undefined}
                                value={data?.values[column.name]}
                                draft={drafts.get(column.name)}
                                onDraft={(draft) => {
                                    const next = new Map(drafts);
                                    if (draft) next.set(column.name, draft);
                                    else next.delete(column.name);
                                    setDrafts(next);
                                }}
                            />
                        ))}
                    </form>
                )}
            </div>
            <Dialog.Footer>
                {step !== 'form' ? (
                    <>
                        <Button className='dbplus-act' type='button' color='grey' isSecondary disabled={busy} onClick={() => setStep('form')}>
                            {t(step === 'review' ? 'go_back' : 'keep')}
                        </Button>
                        {step === 'review' ? (
                            <Button key='save' className='dbplus-act' type='button' isLoading={busy} onClick={save}>
                                {t('save')}
                            </Button>
                        ) : (
                            <Button key='delete' className='dbplus-act' type='button' color='red' isLoading={busy} onClick={() => void work(() => http.delete(place, { data: { table, key: rowKey, mark: data!.mark } }), 'row_deleted')}>
                                {t('delete')}
                            </Button>
                        )}
                    </>
                ) : (
                    <>
                        {changes && data && (
                            <Button type='button' color='red' isSecondary className='dbplus-act dbplus-delete' disabled={busy} onClick={() => setStep('delete')}>
                                {t('delete')}
                            </Button>
                        )}
                        <Button className='dbplus-act' type='button' color='grey' isSecondary disabled={busy} onClick={onClose}>
                            {t(changes ? 'cancel' : 'close')}
                        </Button>
                        {changes && (fresh || data) && (
                            <Button key='next' className='dbplus-act' type='submit' form='dbplus-row' isLoading={busy} disabled={!fresh && !changed.length}>
                                {t(fresh ? 'add' : 'save')}
                            </Button>
                        )}
                    </>
                )}
            </Dialog.Footer>
        </Dialog>
    );
}

/** The column a mistake is about. For a value that is there already the database names the index, which often has the name of its column. */
function column(problem: Refusal, columns: Column[], key: string[]): string | undefined {
    const index = problem.why === 'twice' ? /for key '(?:.*\.)?([^']+)'$/.exec(problem.details ?? '')?.[1] : undefined;
    const name = problem.field ?? (index === 'PRIMARY' ? key[0] : index);
    return columns.some((one) => one.name === name) ? name : undefined;
}

function Said({ value }: { value: Row['values'][string] | undefined }) {
    const { t } = useWords();
    const text = asText(value);
    return value === null ? <span className='dbplus-null'>NULL</span> : text === '' ? <span className='dbplus-null'>{t('empty_text')}</span> : <bdi className='dbplus-said' dir={side(text)}>{text}</bdi>;
}

function Field({ column, fresh, changes, names, problem, value, draft, onDraft }: { column: Column & { long?: boolean; size?: number }; fresh: boolean; changes: boolean; names: boolean; problem?: Refusal; value: Row['values'][string] | undefined; draft?: Draft; onDraft: (draft: Draft | null) => void }) {
    const { t, many } = useWords();
    const id = useId();
    // The key names the row, so it is only changed on purpose.
    const [freed, setFreed] = useState(false);
    const head = useRef<HTMLDivElement>(null);
    const locked = names && !freed;
    useEffect(() => {
        if (freed) head.current?.querySelector<HTMLElement>('input, textarea')?.focus();
    }, [freed]);
    const kept = !changes || column.made || column.kind === 'shape' || !!column.long;
    const isNull = draft ? draft.null : !fresh && value === null;
    const text = draft ? draft.text : asText(value);
    const fixed = kept || locked;
    const fit = problem ? fits(column) : null;
    const says = problem && (problem.why === 'empty_not_allowed' || problem.why === 'no_default' ? t('fits_needed') : problem.why === 'wrong_value' || problem.why === 'too_long' || problem.why === 'wrong_json' ? fit && (fit.count === undefined ? t(fit.word, fit.values) : many(fit.word, fit.count)) : null);
    const tied = { 'aria-invalid': problem ? true : undefined, 'aria-describedby': says ? `${id}-says` : undefined };
    const write = (text: string) => onDraft({ null: false, text });
    // What happens when nothing is written here.
    const hint = !fresh || draft ? undefined : column.counts ? t('by_itself') : column.default !== null && column.default !== 'NULL' ? t('default', { value: column.default.replace(/^'(.*)'$/s, '$1') }) : column.null ? 'NULL' : t('needed');
    const [high] = useState(() => tall(column, text));

    return (
        <div className='dbplus-field' data-column={column.name} data-wrong={problem ? true : undefined} ref={head}>
            <div className='dbplus-field-head'>
                <label htmlFor={id} className='dbplus-field-name'>
                    <bdi>{column.name}</bdi>
                </label>
                <bdi className='dbplus-field-type'>{column.type.length > 60 ? `${column.type.slice(0, 60)}…` : column.type}</bdi>
                {column.null && !fixed && (
                    <label className='dbplus-check dbplus-field-null'>
                        <Checkbox checked={isNull} onChange={(on) => (on ? onDraft({ null: true, text: '' }) : value === null || fresh ? onDraft(fresh ? null : { null: false, text: '' }) : onDraft(null))} />
                        NULL
                    </label>
                )}
            </div>
            {names && freed && (
                <p className='dbplus-help' role='status'>
                    {t('key_text')}
                </p>
            )}
            {column.comment && <p className='dbplus-help'>{column.comment}</p>}
            {fixed ? (
                <p className='dbplus-fixed' id={id}>
                    {column.made && fresh ? <span className='dbplus-null'>{t('by_itself')}</span> : isNull ? <span className='dbplus-null'>NULL</span> : text === '' ? <span className='dbplus-null'>{t('empty_text')}</span> : <bdi dir={side(text)}>{column.long ? `${text}…` : text}</bdi>}
                    {column.long && changes && <span className='dbplus-help'>{t('too_long_here', { size: bytesToString(column.size ?? 0) })}</span>}
                </p>
            ) : column.kind === 'choice' ? (
                <Select id={id} value={isNull ? null : draft || !fresh ? text : null} placeholder={isNull ? 'NULL' : hint} options={choices(column.type).map((one) => ({ value: one, label: one || t('empty_text') }))} onChange={(one) => write(String(one))} />
            ) : column.kind === 'choices' ? (
                <Select id={id} multiple value={isNull || !text ? [] : text.split(',')} placeholder={isNull ? 'NULL' : hint} options={choices(column.type).map((one) => ({ value: one, label: one }))} onChange={(some) => write(some.join(','))} />
            ) : high ? (
                <TextArea id={id} {...tied} rows={column.kind === 'json' || text.length > 200 ? 8 : 4} data-code={column.kind !== 'text' || undefined} dir={column.kind === 'text' ? side(text) : 'ltr'} placeholder={isNull ? 'NULL' : hint} spellCheck={false} value={isNull ? '' : text} onChange={(event) => write(event.target.value)} />
            ) : (
                <Input id={id} {...tied} dir={column.kind === 'text' ? side(text) : 'ltr'} data-code={column.kind === 'binary' || column.kind === 'bits' || undefined} inputMode={column.kind === 'number' ? 'decimal' : undefined} placeholder={isNull ? 'NULL' : (hint ?? (column.kind === 'date' ? '2026-12-31 18:30:00' : undefined))} autoCapitalize='off' autoComplete='off' spellCheck={false} value={isNull ? '' : text} onChange={(event) => write(event.target.value)} />
            )}
            {locked && !kept && (
                <button
                    type='button'
                    className='dbplus-quiet dbplus-free'
                    onClick={() => setFreed(true)}
                >
                    {t('change_key')}
                </button>
            )}
            {says && (
                <p id={`${id}-says`} className='dbplus-says'>
                    {says}
                </p>
            )}
            {!fixed && column.kind === 'binary' && <p className='dbplus-help'>{t('in_hex')}</p>}
        </div>
    );
}
