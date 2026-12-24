import { bytesToString, Empty, EmptyDescription, EmptyHeader, EmptyTitle, Input, PanelLink, Spinner, useCurrentServerRequired } from '@pterodactyl/sdk';
import { ArrowLeft, ArrowRight } from 'lucide-react';
import { useState } from 'react';
import { toPage, useTables, type Base, type Part, type TableInfo } from './api';
import { Problem } from './Page';
import Rows from './Rows';
import Structure from './Structure';
import { listed, useWords } from './words';

/** The tables on one side, the open one beside it. On a phone it is one or the other. */
export default function Tables({ base, parts, open, look }: { base: Base; parts: Record<Part, boolean>; open: string; look: 'rows' | 'structure' }) {
    const { uuid, identifier } = useCurrentServerRequired().attributes;
    const { t, many, locale } = useWords();
    const { data, error, isPending, refetch } = useTables(uuid, base.id);
    const [filter, setFilter] = useState('');

    if (isPending) {
        return (
            <div className='dbplus-loading'>
                <Spinner />
            </div>
        );
    }
    if (!data) return <Problem error={error} base={base} again={() => void refetch()} />;
    if (!data.tables.length) {
        return (
            <Empty className='dbplus-nothing'>
                <EmptyHeader>
                    <EmptyTitle>{t('no_tables_title')}</EmptyTitle>
                    <EmptyDescription className='dbplus-nothing-text'>{t(parts.import ? 'no_tables_import' : 'no_tables_text')}</EmptyDescription>
                </EmptyHeader>
            </Empty>
        );
    }
    const told = ({ rows, engine }: TableInfo) => {
        // Only these engines count. All others guess, so more than two digits would look exact without being it.
        if (/^(?:MyISAM|Aria|MEMORY)$/i.test(engine ?? '')) return many('rows_count', rows!);
        const step = 10 ** Math.max(0, String(rows).length - 2);
        return many('rows_about', Math.round(rows! / step) * step);
    };
    const found = data.tables.filter((one) => one.name.toLowerCase().includes(filter.trim().toLowerCase()));
    const size = data.tables.reduce((sum, one) => sum + (one.size ?? 0), 0);
    const table = data.tables.find((one) => one.name === open);
    return (
        <div className='dbplus-split' data-open={table ? true : undefined}>
            <section className='dbplus-list' aria-label={t('tab_tables')}>
                {data.tables.length > 8 && <Input className='dbplus-find' type='search' aria-label={t('find_table')} placeholder={t('find_table')} value={filter} onChange={(event) => setFilter(event.target.value)} />}
                <ul>
                    {found.map((one) => (
                        <li key={one.name}>
                            <PanelLink destination={toPage(identifier, { db: base.id, tab: 'tables', table: one.name })} className='dbplus-table' includeSearch data-now={one === table || undefined} title={one.comment || undefined}>
                                <bdi className='dbplus-table-name'>{one.name}</bdi>
                                <span className='dbplus-table-about'>{one.view ? t('view') : listed([one.rows === null ? '' : told(one), one.size === null ? '' : bytesToString(one.size)].filter(Boolean), locale)}</span>
                            </PanelLink>
                        </li>
                    ))}
                </ul>
                {!found.length && <p className='dbplus-help'>{t('none_found')}</p>}
                <p className='dbplus-sum'>
                    {many('tables_sum', data.tables.length, { size: bytesToString(size) })}
                    <br />
                    <bdi>
                        {data.maria ? 'MariaDB' : 'MySQL'} {data.version}
                    </bdi>
                </p>
            </section>
            <section className='dbplus-shown' aria-label={table?.name}>
                {table ? (
                    <>
                        <header className='dbplus-shown-head'>
                            <PanelLink destination={toPage(identifier, { db: base.id, tab: 'tables' })} className='dbplus-back' aria-label={t('back')}>
                                <ArrowLeft className='dbplus:size-5 dbplus:rtl:hidden' aria-hidden />
                                <ArrowRight className='dbplus:hidden dbplus:size-5 dbplus:rtl:block' aria-hidden />
                            </PanelLink>
                            <h2 className='dbplus-heading'>
                                <bdi>{table.name}</bdi>
                            </h2>
                            <nav className='dbplus-looks' aria-label={table.name}>
                                {(['rows', 'structure'] as const).map((one) => (
                                    <PanelLink key={one} destination={toPage(identifier, { db: base.id, tab: 'tables', table: table.name, look: one })} className='dbplus-look' includeSearch data-now={one === look || undefined}>
                                        {t(`look_${one}`)}
                                    </PanelLink>
                                ))}
                            </nav>
                        </header>
                        {look === 'rows' ? <Rows key={table.name} base={base} table={table.name} changes={parts.change} /> : <Structure key={table.name} base={base} table={table.name} />}
                    </>
                ) : (
                    <p className='dbplus-pick'>{t('pick_table')}</p>
                )}
            </section>
        </div>
    );
}
