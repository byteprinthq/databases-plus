import { Badge, http, PanelLink, Spinner, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { address, toPage, type Base, type Structure as Answer } from './api';
import { Problem } from './Page';
import { useWords } from './words';

export default function Structure({ base, table }: { base: Base; table: string }) {
    const { uuid, identifier } = useCurrentServerRequired().attributes;
    const { t } = useWords();
    const { data, error, isPending, refetch } = useQuery({
        queryKey: ['dbplus', uuid, base.id, 'structure', table],
        queryFn: async () => (await http.get<Answer>(`${address(uuid, base.id)}/structure`, { params: { table } })).data,
        retry: false,
    });
    if (isPending) {
        return (
            <div className='dbplus-loading'>
                <Spinner />
            </div>
        );
    }
    if (!data) return <Problem error={error} base={base} again={() => void refetch()} />;
    return (
        <div className='dbplus-structure'>
            <ul className='dbplus-columns'>
                {data.columns.map((column) => (
                    <li key={column.name}>
                        <bdi className='dbplus-column-name'>{column.name}</bdi>
                        <bdi className='dbplus-code dbplus-column-type'>{column.type}</bdi>
                        <span className='dbplus-column-marks'>
                            {data.key.includes(column.name) && <Badge>{t('key')}</Badge>}
                            {column.counts && <span>{t('counts')}</span>}
                            {column.made && <span>{t('made')}</span>}
                            <span>{t(column.null ? 'can_null' : 'never_null')}</span>
                            {column.default !== null && column.default !== 'NULL' && (
                                <span>
                                    {t('default', { value: '' })} <bdi className='dbplus-code'>{column.default === '' ? "''" : column.default}</bdi>
                                </span>
                            )}
                            {column.comment && <span>{column.comment}</span>}
                        </span>
                    </li>
                ))}
            </ul>
            {data.indexes.length > 0 && (
                <section>
                    <h3 className='dbplus-heading-small'>{t('indexes')}</h3>
                    <ul className='dbplus-plain-list'>
                        {data.indexes.map((one) => (
                            <li key={one.name}>
                                <bdi className='dbplus-column-name'>{one.name}</bdi> <bdi className='dbplus-code'>{one.columns.join(', ')}</bdi> {one.unique && <span className='dbplus-size'>{t('unique')}</span>}
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            {data.links.length > 0 && (
                <section>
                    <h3 className='dbplus-heading-small'>{t('links')}</h3>
                    <ul className='dbplus-plain-list'>
                        {data.links.map((one) => (
                            <li key={one.name}>
                                <bdi className='dbplus-code'>{one.columns.join(', ')}</bdi> {t('points_to')}{' '}
                                <PanelLink className='dbplus-quiet' destination={toPage(identifier, { db: base.id, tab: 'tables', table: one.table, look: 'structure' })}>
                                    <bdi>
                                        {one.table} ({one.others.join(', ')})
                                    </bdi>
                                </PanelLink>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            <section>
                <h3 className='dbplus-heading-small'>{t('made_with')}</h3>
                <pre className='dbplus-made' dir='ltr' tabIndex={0}>
                    {data.made}
                </pre>
            </section>
        </div>
    );
}
