import {
    Alert,
    Button,
    ButtonStyle,
    Card,
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyTitle,
    http,
    PageHeading,
    PanelLink,
    Select,
    ServerContentBlock,
    Spinner,
    toast,
    useCurrentServerRequired,
    usePanelLocation,
    usePanelNavigate,
} from '@pterodactyl/sdk';
import { useEffect, useRef, useState } from 'react';
import { address, busy, refresh, refusal, SORTS, toPage, useAbout, useTasks, why, type About, type Base, type Tab } from './api';
import Copies from './Copies';
import { Command, Pipeline } from './desk/Consoles';
import Documents from './desk/Documents';
import Keys from './desk/Keys';
import Files from './Files';
import More from './More';
import Refused from './Refused';
import Renew, { Renewal } from './Renew';
import Sql from './Sql';
import State from './State';
import Tables from './Tables';
import { Going, ofCopies } from './Tasks';
import { useWords } from './words';
import Credit from './Credit';

export default function Page() {
    const { uuid, identifier } = useCurrentServerRequired().attributes;
    const { t, dir } = useWords();
    const { data, error, isPending, refetch } = useAbout(uuid);
    // The address of the page holds what is open, so a link and the back button work.
    const search = usePanelLocation().search as Record<string, unknown>;
    const word = (key: string) => (typeof search[key] === 'string' || typeof search[key] === 'number' ? String(search[key]) : '');
    const go = usePanelNavigate();
    const [renews, setRenews] = useState<Base | null>(null);
    const base = data?.databases.find((one) => one.id === word('db')) ?? data?.databases.find((one) => one.on) ?? data?.databases[0];

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='dbplus-root'>
                <PageHeading title={t('title')} actions={t('open') && data && base?.on && base.kind === 'mysql' ? data.parts.open ? <Open uuid={uuid} base={base} /> : data.setup ? <Setup /> : undefined : undefined} />
                {!!data?.databases.length && (
                    <p className='dbplus-list-way'>
                        <PanelLink destination={{ to: '/server/$id/databases', params: { id: identifier } }}>{t('to_list')}</PanelLink>
                    </p>
                )}
                {isPending || !t('title') ? (
                    <div className='dbplus-loading'>
                        <Spinner />
                    </div>
                ) : !data ? (
                    <Problem error={error} again={() => void refetch()} />
                ) : !base ? (
                    <Empty className='dbplus-nothing'>
                        <EmptyHeader>
                            <EmptyTitle>{t('none_title')}</EmptyTitle>
                            <EmptyDescription className='dbplus-nothing-text'>{t('none_text')}</EmptyDescription>
                        </EmptyHeader>
                        <EmptyContent>
                            <ButtonStyle as={PanelLink} destination={{ to: '/server/$id/databases', params: { id: identifier } }}>
                                {t('none_go')}
                            </ButtonStyle>
                        </EmptyContent>
                    </Empty>
                ) : (
                    <div className='dbplus-page'>
                        {data.databases.length > 1 && (
                            <div className='dbplus-which'>
                                <label htmlFor='dbplus-base'>{t('database')}</label>
                                <div className='dbplus-which-one'>
                                    <Select id='dbplus-base' value={base.id} options={data.databases.map((one) => ({ value: one.id, label: data.databases.some((two) => two.kind !== 'mysql') ? `${one.name} (${SORTS[one.kind]})` : one.name }))} onChange={(db) => void go(toPage(identifier, { db: String(db), tab: (word('tab') || 'tables') as Tab }))} />
                                </div>
                            </div>
                        )}
                        {base.on ? (
                            <Renewal value={setRenews}>
                                <Inside key={base.id} about={data} base={base} tab={word('tab')} table={word('table')} look={word('look')} />
                            </Renewal>
                        ) : <Alert type='info'>{t('host_off')}</Alert>}
                    </div>
                )}
                {renews && <Renew base={renews} onClose={() => setRenews(null)} />}
            </div>
            <Credit />
        </ServerContentBlock>
    );
}

function Inside({ about, base, tab: wanted, table, look }: { about: About; base: Base; tab: string; table: string; look: string }) {
    const { uuid, identifier } = useCurrentServerRequired().attributes;
    const { t } = useWords();
    const { parts } = about;
    const open = (['tables', 'sql', 'files', 'copies', 'state', 'more'] as const).filter((tab) => ({ tables: parts.see, sql: parts.sql, files: parts.import || parts.export || parts.fetch, copies: parts.copies, state: true, more: parts.copy || parts.empty })[tab]);
    // Each kind has its own words for the same places.
    const word = (one: Tab) => ({ mongo: { tables: 'tab_collections', sql: 'tab_pipeline' }, redis: { tables: 'tab_keys', sql: 'tab_command' } } as Partial<Record<string, Partial<Record<Tab, string>>>>)[base.kind]?.[one] ?? `tab_${one}`;
    const tab = open.find((one) => one === wanted) ?? open[0];
    const { data: tasks } = useTasks(uuid, base.id, parts.see || parts.import);
    const going = tasks?.filter(busy) ?? [];

    // When something ends, the tables look different than before.
    const before = useRef(0);
    useEffect(() => {
        if (going.length < before.current) void refresh(uuid, base.id);
        before.current = going.length;
    }, [going.length, uuid, base.id]);

    if (!tab) return <Alert type='info'>{t('nothing_here')}</Alert>;
    return (
        <>
            {going.map((task) => (
                <Going key={task.id} task={task} uuid={uuid} base={base.id} />
            ))}
            {open.length > 1 && (
                <nav className='dbplus-tabs' aria-label={t('title')}>
                    {open.map((one) => (
                        <PanelLink key={one} destination={toPage(identifier, { db: base.id, tab: one })} className='dbplus-tab' includeSearch data-now={one === tab || undefined}>
                            {t(word(one))}
                        </PanelLink>
                    ))}
                </nav>
            )}
            <div key={tab} className={`dbplus-${tab} dbplus-rise`}>
                {tab === 'tables' && base.kind === 'mongo' && <Documents base={base} parts={parts} open={table} />}
                {tab === 'tables' && base.kind === 'redis' && <Keys base={base} parts={parts} />}
                {tab === 'tables' && (base.kind === 'mysql' || base.kind === 'postgres') && <Tables base={base} parts={parts} open={table} look={look === 'structure' ? 'structure' : 'rows'} />}
                {tab === 'sql' && base.kind === 'mongo' && <Pipeline base={base} limits={about.limits} />}
                {tab === 'sql' && base.kind === 'redis' && <Command base={base} />}
                {tab === 'sql' && (base.kind === 'mysql' || base.kind === 'postgres') && <Sql base={base} limits={about.limits} />}
                {tab === 'files' && <Files base={base} about={about} tasks={tasks ?? []} />}
                {tab === 'copies' && <Copies base={base} about={about} working={going.length > 0} over={(tasks ?? []).filter((task) => !busy(task) && ofCopies(task) && !(task.kind === 'save' && task.status === 'done'))} />}
                {tab === 'state' && <State base={base} about={about} />}
                {tab === 'more' && <More base={base} about={about} working={going.length > 0} />}
            </div>
        </>
    );
}

export function Problem({ error, base, again }: { error: unknown; base?: Base; again: () => void }) {
    const { t } = useWords();
    return (
        <Card className='dbplus-problem'>
            <div className='dbplus-problem-in'>
                <Refused error={refusal(error)} base={base} bare />
                <Button color='grey' isSecondary onClick={again}>
                    {t('again')}
                </Button>
            </div>
        </Card>
    );
}

/** Only administrators see it, as long as phpMyAdmin has no address here. */
function Setup() {
    const { t } = useWords();
    return (
        <PanelLink destination={{ to: '/panel/extensions' }} className='dbplus-quiet' title={t('pma_setup_text')}>
            {t('pma_setup')}
        </PanelLink>
    );
}

/**
 * Into phpMyAdmin with one press. The ticket goes in the body of a form, so it never stands in an address. The window is opened at
 * once, because browsers do not allow it after waiting for an answer.
 */
function Open({ uuid, base }: { uuid: string; base: Base }) {
    const { t } = useWords();
    const [waits, setWaits] = useState(false);
    const go = async () => {
        const name = `dbplus-${crypto.randomUUID()}`;
        const target = window.open('', name);
        if (!target) return void toast.error(t('open_blocked'));
        setWaits(true);
        try {
            const { data } = await http.post<{ address: string; ticket: string }>(`${address(uuid, base.id)}/open`);
            const form = document.createElement('form');
            Object.assign(form, { method: 'post', action: data.address, target: name, hidden: true });
            const field = document.createElement('input');
            Object.assign(field, { type: 'hidden', name: 'ticket', value: data.ticket });
            form.append(field);
            document.body.append(form);
            form.submit();
            form.remove();
            target.opener = null;
        } catch (error) {
            target.close();
            toast.error(why(error));
        } finally {
            setWaits(false);
        }
    };
    return (
        <Button color='grey' isSecondary className='dbplus-open' isLoading={waits} onClick={() => void go()}>
            {t('open')}
        </Button>
    );
}
