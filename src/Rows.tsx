import { Button, http, Input, Select, Spinner, useCurrentServerRequired } from '@pterodactyl/sdk';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { ChevronDown, ChevronLeft, ChevronRight, ChevronUp } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { address, refusal, type Base, type Rows as Answer } from './api';
import { Problem } from './Page';
import Refused from './Refused';
import RowForm from './RowForm';
import Value from './Value';
import { count, useWords } from './words';

const ways = ['has', 'is', 'starts', 'more', 'less', 'null', 'filled'] as const;
type Way = (typeof ways)[number];
interface Search {
    column: string;
    how: Way;
    value: string;
}
const nothing: Search = { column: '', how: 'has', value: '' };
/** "All columns" in the list of columns. A column cannot have this name, because names of columns do not end with a space. */
const ALL = ' ';

export default function Rows({ base, table, changes }: { base: Base; table: string; changes: boolean }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, locale } = useWords();
    const [page, setPage] = useState(1);
    const [per, setPer] = useState(25);
    const [sort, setSort] = useState<{ by: string; down: boolean } | null>(null);
    const [typed, setTyped] = useState(nothing);
    const [search, setSearch] = useState(nothing);
    const [open, setOpen] = useState<{ key: string[] | null } | null>(null);
    const { data, error, isPending, isPlaceholderData, isFetching, refetch } = useQuery({
        queryKey: ['dbplus', uuid, base.id, 'rows', table, page, per, sort, search],
        queryFn: async ({ signal }) =>
            (
                await http.get<Answer>(`${address(uuid, base.id)}/rows`, {
                    signal,
                    params: { table, page, per, sort: sort?.by, down: sort?.down ? 1 : 0, column: search.column || undefined, how: search.how, value: search.value || undefined },
                })
            ).data,
        placeholderData: keepPreviousData,
        retry: false,
    });

    const look = (next: Search) => {
        setTyped(next);
        setSearch(next);
        setPage(1);
    };
    const submit = (event: FormEvent) => {
        event.preventDefault();
        look(typed);
    };
    const order = (by: string) => {
        setSort((now) => (now?.by !== by ? { by, down: false } : now.down ? null : { by, down: true }));
        setPage(1);
    };
    const searched = search !== nothing && (search.value !== '' || search.how === 'null' || search.how === 'filled');

    if (isPending) {
        return (
            <div className='dbplus-loading'>
                <Spinner />
            </div>
        );
    }
    const keyed = !!data?.key.length;
    const first = (page - 1) * per + 1;
    return (
        <>
            <form className='dbplus-search' onSubmit={submit}>
                <Input className='dbplus-search-text' type='search' aria-label={t('search')} placeholder={t('search')} maxLength={500} autoCapitalize='off' autoComplete='off' spellCheck={false} disabled={typed.how === 'null' || typed.how === 'filled'} value={typed.value} onChange={(event) => (event.target.value === '' && searched ? look(nothing) : setTyped({ ...typed, value: event.target.value }))} />
                <div className='dbplus-search-column' role='group' aria-label={t('in_column')}>
                    <Select
                        value={typed.column || ALL}
                        options={[{ value: ALL, label: t('all_columns') }, ...(data?.columns ?? []).map((one) => ({ value: one.name, label: one.name }))]}
                        onChange={(value) => setTyped({ ...typed, column: value === ALL ? '' : String(value), how: value === ALL ? 'has' : typed.how })}
                    />
                </div>
                {typed.column && (
                    <div className='dbplus-search-how dbplus-rise' role='group' aria-label={t('how')}>
                        <Select value={typed.how} options={ways.map((value) => ({ value, label: t(`how_${value}`) }))} onChange={(value) => setTyped({ ...typed, how: value as Way, value: value === 'null' || value === 'filled' ? '' : typed.value })} />
                    </div>
                )}
                <Button type='submit' color='grey' isSecondary>
                    {t('search')}
                </Button>
                {changes && data && !data.view && (
                    <Button type='button' className='dbplus-add' onClick={() => setOpen({ key: null })}>
                        {t('add_row')}
                    </Button>
                )}
            </form>
            {error && !data ? (
                <Problem error={error} base={base} again={() => void refetch()} />
            ) : (
                data && (
                    <>
                        {error && (
                            <Refused error={refusal(error)} base={base} />
                        )}
                        {changes && !data.view && !keyed && <p className='dbplus-help'>{t('no_key')}</p>}
                        {data.rows.length ? (
                            <div className='dbplus-grid' data-waits={isPlaceholderData || undefined} aria-busy={isFetching} tabIndex={0} role='region' aria-label={table}>
                                <table>
                                    <thead>
                                        <tr>
                                            {data.columns.map((column) => (
                                                <th key={column.name} scope='col' aria-sort={sort?.by === column.name ? (sort.down ? 'descending' : 'ascending') : 'none'} data-end={column.kind === 'number' || undefined}>
                                                    <button type='button' title={column.type} onClick={() => order(column.name)}>
                                                        <bdi>{column.name}</bdi>
                                                        {sort?.by === column.name && (sort.down ? <ChevronDown className='dbplus:size-4' aria-hidden /> : <ChevronUp className='dbplus:size-4' aria-hidden />)}
                                                    </button>
                                                </th>
                                            ))}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.rows.map((row, at) => (
                                            <tr key={row.key ? JSON.stringify(row.key) : at} data-opens={keyed || undefined} onClick={() => row.key && !getSelection()?.toString() && setOpen({ key: row.key })}>
                                                {row.cells.map((cell, place) => (
                                                    <td key={data.columns[place].name} data-label={data.columns[place].name} data-end={data.columns[place].kind === 'number' || undefined}>
                                                        {place === 0 && row.key ? (
                                                            <button type='button' className='dbplus-row-open' aria-label={t('open_row', { key: row.key.join(', ') })} onClick={(event) => (event.stopPropagation(), setOpen({ key: row.key }))}>
                                                                <Value cell={cell} />
                                                            </button>
                                                        ) : (
                                                            <span className='dbplus-value'>
                                                                <Value cell={cell} />
                                                            </span>
                                                        )}
                                                    </td>
                                                ))}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        ) : (
                            <p className='dbplus-pick'>{t(searched ? 'none_found' : 'no_rows')}</p>
                        )}
                        {(data.rows.length > 0 || page > 1) && (
                            <footer className='dbplus-pages'>
                                <span className='dbplus-pages-sum'>{t(data.beyond ? 'pages_beyond' : 'pages', { from: count(data.rows.length ? first : 0, locale), to: count(data.rows.length ? first + data.rows.length - 1 : 0, locale), total: count(data.total, locale) })}</span>
                                <div className='dbplus-per' role='group' aria-label={t('per_page')}>
                                    <Select
                                        value={per}
                                        options={[25, 50, 100].map((value) => ({ value, label: t('per', { count: value }) }))}
                                        onChange={(value) => {
                                            setPer(Number(value));
                                            setPage(1);
                                        }}
                                    />
                                </div>
                                <button type='button' className='dbplus-plain' aria-label={t('before')} disabled={page === 1} onClick={() => setPage(page - 1)}>
                                    <ChevronLeft className='dbplus:size-5 dbplus:rtl:rotate-180' aria-hidden />
                                </button>
                                <button type='button' className='dbplus-plain' aria-label={t('next')} disabled={!data.more} onClick={() => setPage(page + 1)}>
                                    <ChevronRight className='dbplus:size-5 dbplus:rtl:rotate-180' aria-hidden />
                                </button>
                            </footer>
                        )}
                    </>
                )
            )}
            {open && data && <RowForm base={base} table={table} columns={data.columns} names={data.key} rowKey={open.key} changes={changes && !data.view} onClose={() => setOpen(null)} />}
        </>
    );
}
