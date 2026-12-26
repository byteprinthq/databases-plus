import { ButtonStyle, Input, Label, NewButton, PanelLink, queryClient, Select, toast, useCurrentServerRequired, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import Access from './Access';
import { address, SORTS, toPage, useAbout, type Base, type Sort } from './api';
import Box from './Box';
import { Entry } from './Entry';
import { useSend } from './send';
import Sure from './Sure';
import { count, listed, useWords } from './words';
import { make } from './mark';

/**
 * Above the panel's own list, which holds MySQL only: the way to our page, the databases of the other kinds and those another server of the
 * owner shares. Where other kinds can be made there is one button for all of them, and the panel's own steps aside (see styles.css).
 */
export default function Kinds() {
    const { uuid, identifier } = useCurrentServerRequired().attributes;
    const { t, dir, locale } = useWords();
    const lists = useServerPermission('database.read');
    const { data } = useAbout(uuid);
    const [makes, setMakes] = useState(false);
    const [asks, setAsks] = useState<{ what: 'access' | 'renew' | 'remove'; base: Base } | null>(null);
    const { waits, problem, setProblem, send } = useSend();
    if (!lists || !data || !t('entry')) return null;
    const all = data.databases.filter((one) => one.kind !== 'mysql' || !one.home);
    const kinds: Sort[] = data.panel ? ['mysql', ...data.kinds] : data.kinds;
    const making = kinds.length > 0 && (data.kinds.length > 0 || all.length > 0);
    const enters = data.databases.length > 0 && (data.parts.see || data.parts.import);
    if (!all.length && !making && !enters) return null;

    const close = () => {
        setAsks(null);
        setProblem(null);
    };
    const again = () => queryClient.invalidateQueries({ queryKey: ['dbplus', uuid] });
    const full = data.used >= data.limit;
    const shared = all.some((one) => one.kind === 'mysql');
    return (
        <section dir={dir} className='page-width dbplus-entry dbplus-kinds'>
            {enters && <Entry server={identifier} />}
            {making && (
                <div className='dbplus-kinds-head'>
                    <p>
                        {t('kinds_used', { used: count(data.used, locale), limit: count(data.limit, locale) })} {full && t('kinds_full')}
                    </p>
                    <NewButton ref={make} type='button' className='dbplus-act dbplus-make' disabled={full} onClick={() => setMakes(true)}>
                        {t('make')}
                    </NewButton>
                </div>
            )}
            {all.length > 0 && <h2 className='dbplus-heading'>{shared ? t('kinds_title') : listed([...new Set(all.map((one) => SORTS[one.kind]))], locale)}</h2>}
            {all.length > 0 && (
                <ul className='dbplus-kinds-list'>
                    {all.map((base) => (
                        <li key={base.id}>
                            <div className='dbplus-kinds-name'>
                                <bdi dir='ltr'>{base.name}</bdi>
                                <span className='dbplus-size'>{base.home ? SORTS[base.kind] : `${SORTS[base.kind]}, ${t('from_other')}`}</span>
                            </div>
                            <div className='dbplus-kinds-acts'>
                                <button type='button' className='dbplus-quiet' onClick={() => setAsks({ what: 'access', base })}>
                                    {t('access')}
                                </button>
                                {base.home && data.may.renew && (
                                    <button type='button' className='dbplus-quiet' onClick={() => setAsks({ what: 'renew', base })}>
                                        {t('rotated_password')}
                                    </button>
                                )}
                                {base.home && data.may.remove && (
                                    <button type='button' className='dbplus-quiet dbplus-bad' onClick={() => setAsks({ what: 'remove', base })}>
                                        {t('delete')}
                                    </button>
                                )}
                                {(data.parts.see || data.parts.import) && (
                                    <ButtonStyle as={PanelLink} destination={toPage(identifier, { db: base.id })} color='grey' isSecondary className='dbplus-act'>
                                        {t('look_into')}
                                    </ButtonStyle>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {makes && <Make kinds={kinds} onClose={() => setMakes(false)} onMade={(id) => (setMakes(false), void again(), setAsks({ what: 'access', base: { id, name: '', kind: 'mysql', home: true, on: true } }))} />}
            {asks?.what === 'access' && <Access base={asks.base.id} onClose={close} />}
            {asks?.what === 'renew' && (
                <Box
                    title={t('rotate_sure')}
                    action={t('rotate')}
                    waits={waits}
                    problem={problem}
                    onClose={close}
                    onSend={async () => {
                        if (await send('post', `${address(uuid, asks.base.id)}/password`)) {
                            toast.success(t('rotated'));
                            void again();
                            setAsks({ what: 'access', base: asks.base });
                        }
                    }}
                >
                    <p>{t('rotate_text', { name: asks.base.name })}</p>
                </Box>
            )}
            {asks?.what === 'remove' && (
                <Sure
                    title={t('gone_sure', { name: asks.base.name })}
                    text={problem?.text ?? t('gone_text')}
                    name={asks.base.name}
                    action={t('delete')}
                    waits={waits}
                    onClose={close}
                    onSure={async (name) => {
                        if (await send('delete', address(uuid, asks.base.id), { name })) {
                            close();
                            toast.success(t('gone_done'));
                            void again();
                        }
                    }}
                />
            )}
            {all.length > 0 && data.databases.length > all.length && <h2 className='dbplus-heading dbplus-kinds-panel'>{t('kinds_panel')}</h2>}
        </section>
    );
}

function Make({ kinds, onClose, onMade }: { kinds: Sort[]; onClose: () => void; onMade: (id: string) => void }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t } = useWords();
    const [kind, setKind] = useState<Sort>(kinds[0]);
    const [name, setName] = useState('');
    const [from, setFrom] = useState('');
    const { waits, problem, send } = useSend();
    const good = /^[a-z0-9][a-z0-9_-]{2,39}$/i.test(name) && (kind !== 'mysql' || /^[\w\-/.%:]*$/.test(from));
    return (
        <Box
            title={t('make')}
            action={t('make')}
            off={!good}
            waits={waits}
            held={name !== ''}
            problem={problem}
            onClose={onClose}
            onSend={async () => {
                if (kind === 'mysql') {
                    // The panel's own way, so that everything the panel and others hang on it happens as always.
                    const made = await send<{ attributes: { id: string } }>('post', `/api/client/servers/${uuid}/databases`, { database: name, remote: from || '%' });
                    if (!made) return;
                    void queryClient.invalidateQueries({ predicate: ({ queryKey }) => (queryKey[0] as { _id?: string } | undefined)?._id === 'clientListServerDatabases' });
                    return onMade(made.attributes.id);
                }
                const made = await send<{ id: string }>('post', `${address(uuid)}/make`, { kind, name });
                if (made) onMade(made.id);
            }}
        >
            <div>
                <Label htmlFor='dbplus-kind'>{t('kind')}</Label>
                <Select id='dbplus-kind' value={kind} options={kinds.map((value) => ({ value, label: SORTS[value] }))} onChange={(value) => setKind(value as Sort)} />
                <p className='dbplus-help dbplus-below'>{t(`kind_${kind}`)}</p>
            </div>
            <div>
                <Label htmlFor='dbplus-new'>{t('name')}</Label>
                <Input id='dbplus-new' dir='ltr' autoFocus autoComplete='off' autoCapitalize='off' spellCheck={false} maxLength={40} value={name} onChange={(event) => setName(event.target.value)} />
                <p className='dbplus-help dbplus-below'>{t('name_text')}</p>
            </div>
            {kind === 'mysql' && (
                <div>
                    <Label htmlFor='dbplus-remote'>{t('remote')}</Label>
                    <Input id='dbplus-remote' dir='ltr' autoComplete='off' spellCheck={false} maxLength={191} value={from} onChange={(event) => setFrom(event.target.value)} />
                    <p className='dbplus-help dbplus-below'>{t('remote_text')}</p>
                </div>
            )}
        </Box>
    );
}
