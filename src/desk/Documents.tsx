import { bytesToString, Button, Input, PanelLink, Spinner, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { ArrowLeft, ChevronLeft, ChevronRight, Plus } from 'lucide-react';
import { useState } from 'react';
import { address, refresh, refusal, toPage, useOf, type About, type Base } from '../api';
import Box from '../Box';
import Refused from '../Refused';
import { useSend } from '../send';
import Sure from '../Sure';
import { count, side, useWords } from '../words';
import Document, { type Field } from './Document';

export interface Collection {
    name: string;
    view: boolean;
    type: string;
    rows: number | null;
    size: number | null;
    indexes: number | null;
}
export interface Line {
    id: string | null;
    fields: Field[];
    count: number;
    size: number;
}
interface Found {
    rows: Line[];
    more: boolean;
    total: number | null;
    beyond: boolean;
}
export const useCollections = (uuid: string, base: string) => useOf<{ collections: Collection[] }>(uuid, base, 'collections');

export default function Documents({ base, parts, open }: { base: Base; parts: About['parts']; open: string }) {
    const { uuid, identifier } = useCurrentServerRequired().attributes;
    const { t, many, locale } = useWords();
    const { data, error, isPending } = useCollections(uuid, base.id);
    const [find, setFind] = useState('');
    const [asks, setAsks] = useState<'new' | 'drop' | null>(null);
    const [name, setName] = useState('');
    const { waits, problem, setProblem, send } = useSend();
    if (isPending) return <Loading />;
    if (error) return <Refused error={refusal(error)} base={base} />;
    const all = data!.collections;
    const shown = all.filter((one) => one.name.toLowerCase().includes(find.trim().toLowerCase()));
    const now = all.find((one) => one.name === open);
    const place = `${address(uuid, base.id)}/collections`;
    const done = () => {
        setAsks(null);
        setName('');
        setProblem(null);
        void refresh(uuid, base.id);
    };
    return (
        <div className='dbplus-split' data-open={now ? '' : undefined}>
            <div className='dbplus-list'>
                {all.length > 8 && <Input aria-label={t('find_collection')} placeholder={t('find_collection')} value={find} onChange={(event) => setFind(event.target.value)} />}
                {!all.length && <p className='dbplus-pick'>{t('no_collections')}</p>}
                <ul>
                    {shown.map((one) => (
                        <li key={one.name}>
                            <PanelLink destination={toPage(identifier, { db: base.id, tab: 'tables', table: one.name })} className='dbplus-table' includeSearch data-now={one.name === open || undefined}>
                                <bdi className='dbplus-table-name'>{one.name}</bdi>
                                <span className='dbplus-table-about'>{one.view ? t('view') : one.rows === null ? '' : `${many('documents', one.rows)}, ${bytesToString(one.size ?? 0)}`}</span>
                            </PanelLink>
                        </li>
                    ))}
                </ul>
                {parts.change && (
                    <button type='button' className='dbplus-quiet' onClick={() => setAsks('new')}>
                        {t('new_collection')}
                    </button>
                )}
            </div>
            <div className='dbplus-shown'>
                {now ? <Inside key={now.name} base={base} about={now} changes={parts.change && !now.view} drops={parts.empty} onDrop={() => setAsks('drop')} /> : all.length > 0 && <p className='dbplus-pick'>{t('pick_collection')}</p>}
            </div>
            {asks === 'new' && (
                <Box title={t('new_collection')} action={t('add')} off={!name.trim()} waits={waits} held={name !== ''} problem={problem} onClose={done} onSend={async () => (await send('post', place, { collection: name.trim() })) && done()}>
                    <Input dir='ltr' autoFocus aria-label={t('name')} placeholder={t('name')} maxLength={120} spellCheck={false} autoCapitalize='off' value={name} onChange={(event) => setName(event.target.value)} />
                </Box>
            )}
            {asks === 'drop' && now && (
                <Sure title={t('drop_collection', { name: now.name })} text={problem?.text ?? t('drop_collection_text', { count: count(now.rows ?? 0, locale) })} name={now.name} action={t('delete')} waits={waits} onClose={done} onSure={async (typed) => (await send('delete', place, { collection: now.name, name: typed })) && (toast.success(t('gone_done')), done())} />
            )}
        </div>
    );
}

export const Loading = () => (
    <div className='dbplus-loading'>
        <Spinner />
    </div>
);

function Inside({ base, about, changes, drops, onDrop }: { base: Base; about: Collection; changes: boolean; drops: boolean; onDrop: () => void }) {
    const { uuid, identifier } = useCurrentServerRequired().attributes;
    const { t, locale } = useWords();
    const [typed, setTyped] = useState({ filter: '', sort: '' });
    const [asked, setAsked] = useState(typed);
    const [page, setPage] = useState(1);
    const [open, setOpen] = useState<{ id: string | null } | null>(null);
    const [look, setLook] = useState(false);
    const per = 25;
    const { data, error, isFetching } = useOf<Found>(uuid, base.id, 'documents', { collection: about.name, filter: asked.filter || undefined, sort: asked.sort || undefined, page, per });
    const { data: indexes } = useOf<{ name: string; keys: string; unique: boolean; expires: number | null }[]>(uuid, base.id, 'indexes', { collection: about.name }, { on: look });
    const first = (page - 1) * per + 1;
    return (
        <>
            <header className='dbplus-shown-head'>
                <PanelLink destination={toPage(identifier, { db: base.id, tab: 'tables' })} className='dbplus-back' aria-label={t('back_collections')}>
                    <ArrowLeft className='dbplus:size-5 dbplus:rtl:rotate-180' aria-hidden />
                </PanelLink>
                <h2 className='dbplus-heading'>
                    <bdi>{about.name}</bdi>
                </h2>
                <div className='dbplus-looks'>
                    {!about.view && (
                        <button type='button' className='dbplus-look' data-now={look || undefined} onClick={() => setLook(!look)}>
                            {t('indexes')}
                        </button>
                    )}
                    {drops && (
                        <button type='button' className='dbplus-look dbplus-bad' onClick={onDrop}>
                            {t('delete')}
                        </button>
                    )}
                </div>
            </header>
            {look && indexes && (
                <ul className='dbplus-plain-list dbplus-rise'>
                    {indexes.map((one) => (
                        <li key={one.name}>
                            <bdi className='dbplus-code'>{one.keys}</bdi>
                            <span className='dbplus-size'>{[one.name, one.unique && t('unique'), one.expires !== null && t('expires', { count: count(one.expires, locale) })].filter(Boolean).join(', ')}</span>
                        </li>
                    ))}
                </ul>
            )}
            <form
                className='dbplus-search'
                onSubmit={(event) => {
                    event.preventDefault();
                    setPage(1);
                    setAsked(typed);
                }}
            >
                <Input className='dbplus-search-text dbplus-mono' dir='ltr' aria-label={t('filter')} placeholder='{"level": {"$gte": 10}}' spellCheck={false} autoCapitalize='off' value={typed.filter} onChange={(event) => setTyped({ ...typed, filter: event.target.value })} />
                <Input className='dbplus-search-sort dbplus-mono' dir='ltr' aria-label={t('sort')} placeholder='{"level": -1}' spellCheck={false} autoCapitalize='off' value={typed.sort} onChange={(event) => setTyped({ ...typed, sort: event.target.value })} />
                <Button type='submit' color='grey' isSecondary>
                    {t('search')}
                </Button>
                {changes && (
                    <Button type='button' onClick={() => setOpen({ id: null })}>
                        <Plus className='dbplus:size-4' aria-hidden />
                        {t('new_document')}
                    </Button>
                )}
            </form>
            {error ? (
                <Refused error={refusal(error)} base={base} />
            ) : !data ? (
                <Loading />
            ) : (
                <>
                    {data.rows.length ? <Lines rows={data.rows} waits={isFetching} onOpen={(id) => setOpen({ id })} /> : <p className='dbplus-pick'>{t(asked.filter ? 'none_found' : 'no_documents')}</p>}
                    {(data.rows.length > 0 || page > 1) && (
                        <footer className='dbplus-pages'>
                            <span className='dbplus-pages-sum'>
                                {t(data.total === null || data.beyond ? 'pages_beyond' : 'pages', { from: count(data.rows.length ? first : 0, locale), to: count(first + data.rows.length - 1, locale), total: count(data.total ?? first + data.rows.length - 1, locale) })}
                            </span>
                            <button type='button' className='dbplus-plain' aria-label={t('before')} disabled={page === 1} onClick={() => setPage(page - 1)}>
                                <ChevronLeft className='dbplus:size-5 dbplus:rtl:rotate-180' aria-hidden />
                            </button>
                            <button type='button' className='dbplus-plain' aria-label={t('next')} disabled={!data.more} onClick={() => setPage(page + 1)}>
                                <ChevronRight className='dbplus:size-5 dbplus:rtl:rotate-180' aria-hidden />
                            </button>
                        </footer>
                    )}
                </>
            )}
            {open && <Document base={base} collection={about.name} id={open.id} changes={changes} onClose={() => setOpen(null)} />}
        </>
    );
}

/** Documents have no columns in common, so each shows its own first fields. */
export function Lines({ rows, waits, onOpen }: { rows: Line[]; waits?: boolean; onOpen?: (id: string) => void }) {
    const { t, many } = useWords();
    return (
        <ul className='dbplus-documents' data-waits={waits || undefined}>
            {rows.map((row, at) => {
                const inside = (
                    <>
                        {row.fields.map((field) => (
                            <span key={field.name} className='dbplus-pair'>
                                <bdi className='dbplus-pair-name'>{field.name}</bdi>
                                {field.kind === 'null' ? <span className='dbplus-null'>null</span> : field.value === '' ? <span className='dbplus-null'>{t('empty_text')}</span> : <bdi dir={side(field.value)}>{field.value}</bdi>}
                            </span>
                        ))}
                        {row.count > row.fields.length && <span className='dbplus-size'>{many('more_fields', row.count - row.fields.length)}</span>}
                    </>
                );
                return (
                    <li key={row.id ?? at}>
                        {onOpen && row.id !== null ? (
                            <button type='button' onClick={() => onOpen(row.id!)}>
                                {inside}
                            </button>
                        ) : (
                            <div>{inside}</div>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}
