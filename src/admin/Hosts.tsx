import { bytesToString, Button, http, Input, PageContentBlock, PageHeading, queryClient, Spinner, toast } from '@pterodactyl/sdk';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useState } from 'react';
import { ADMIN, refusal, SORTS } from '../api';
import Box from '../Box';
import Refused from '../Refused';
import { useSend } from '../send';
import Sure from '../Sure';
import { count, listed, useWords, when } from '../words';
import Form from './Form';

interface Checked {
    good: boolean;
    version: string | null;
    steps: { step: string; good: boolean; why?: string; details?: string }[];
    notes: string[];
    at: string;
}
export type Own = 'postgres' | 'mongo' | 'redis';
export interface Host {
    id: number;
    kind: Own;
    name: string;
    host: string;
    port: number;
    username: string | null;
    start: string | null;
    tls: 'off' | 'on' | 'strict';
    ca: string | null;
    node: number | null;
    most: number | null;
    connections: number;
    scripts: boolean;
    shown_host: string | null;
    shown_port: number | null;
    enabled: boolean;
    checked: Checked | null;
    count: number;
    leaving: number;
}
/** What the panel has forgotten and one of its own hosts still has. */
interface Left {
    id: number;
    name: string;
    host: string;
}
export interface All {
    hosts: Host[];
    left: Left[];
    nodes: { id: number; name: string }[];
    ports: Record<Own, number>;
    on: Record<Own, boolean>;
}
const again = () => queryClient.invalidateQueries({ queryKey: ['dbplus', 'admin'] });

/** The hosts of the kinds the panel does not know itself. */
export default function Hosts() {
    const { t, dir, locale } = useWords();
    const { data, error } = useQuery({ queryKey: ['dbplus', 'admin'], queryFn: async () => (await http.get<All>(`${ADMIN}/hosts`)).data, staleTime: 15_000 });
    const [asks, setAsks] = useState<{ what: 'form' | 'gone' | 'bases'; host: Host | null } | null>(null);
    const [checks, setChecks] = useState<number | null>(null);
    const { waits, problem, setProblem, send } = useSend();
    const close = () => (setProblem(null), setAsks(null));
    if (!data || !t('admin_title')) {
        return (
            <PageContentBlock title='Databases'>
                {error ? <Refused error={refusal(error)} /> : <Spinner size='large' centered />}
            </PageContentBlock>
        );
    }
    const off = (Object.keys(data.on) as Own[]).filter((kind) => !data.on[kind] && data.hosts.some((one) => one.kind === kind));
    return (
        <PageContentBlock title={t('admin_title')}>
            <div dir={dir} className='dbplus-root dbplus-page'>
                <PageHeading title={t('admin_title')} description={t('admin_text')} actions={<Button onClick={() => setAsks({ what: 'form', host: null })}>{t('host_add')}</Button>} />
                {off.length > 0 && <p className='dbplus-help'>{t('kinds_off', { kinds: listed(off.map((kind) => SORTS[kind]), locale) })}</p>}
                {data.left.length > 0 && <Still left={data.left} />}
                {!data.hosts.length && <p className='dbplus-pick'>{t('hosts_none')}</p>}
                <ul className='dbplus-hosts'>
                    {data.hosts.map((host) => (
                        <li key={host.id} className='dbplus-box'>
                            <div className='dbplus-kinds-head'>
                                <div>
                                    <h2 className='dbplus-heading'>
                                        <bdi>{host.name}</bdi>
                                    </h2>
                                    <p className='dbplus-help'>
                                        {listed([host.checked?.version || SORTS[host.kind], host.node === null ? t('all_nodes') : (data.nodes.find((one) => one.id === host.node)?.name ?? ''), host.enabled ? '' : t('host_closed')].filter(Boolean), locale)}
                                    </p>
                                </div>
                                <p className='dbplus-host-sum'>{host.most ? t('bases_of', { count: count(host.count, locale), most: count(host.most, locale) }) : t('bases_count', { count: count(host.count, locale) })}</p>
                            </div>
                            <bdi className='dbplus-code' dir='ltr'>{`${host.host}:${host.port}`}</bdi>
                            <Checks host={host} />
                            {host.leaving > 0 && <p className='dbplus-line-trouble'>{t('leaving', { count: count(host.leaving, locale) })}</p>}
                            <div className='dbplus-kinds-acts'>
                                <Button
                                    type='button'
                                    color='grey'
                                    isSecondary
                                    isLoading={checks === host.id}
                                    disabled={checks !== null}
                                    onClick={async () => {
                                        setChecks(host.id);
                                        await http.post(`${ADMIN}/hosts/${host.id}/check`).catch((error) => toast.error(refusal(error).text));
                                        setChecks(null);
                                        void again();
                                    }}
                                >
                                    {t('check')}
                                </Button>
                                <button type='button' className='dbplus-quiet' onClick={() => setAsks({ what: 'bases', host })}>
                                    {t('databases')}
                                </button>
                                <button type='button' className='dbplus-quiet' onClick={() => setAsks({ what: 'form', host })}>
                                    {t('change')}
                                </button>
                                <button type='button' className='dbplus-quiet dbplus-bad' onClick={() => setAsks({ what: 'gone', host })}>
                                    {t('delete')}
                                </button>
                            </div>
                        </li>
                    ))}
                </ul>
            </div>
            {asks?.what === 'form' && <Form all={data} host={asks.host} onClose={close} onDone={() => (close(), void again())} />}
            {asks?.what === 'bases' && <Bases host={asks.host!} onClose={close} />}
            {asks?.what === 'gone' && (
                <Box title={t('host_gone')} action={asks.host!.count ? undefined : t('delete')} red waits={waits} problem={problem} onClose={close} onSend={async () => (await send('delete', `${ADMIN}/hosts/${asks.host!.id}`)) && (close(), void again())}>
                    <p>{t(asks.host!.count ? 'host_gone_used' : 'host_gone_text', { name: asks.host!.name })}</p>
                </Box>
            )}
        </PageContentBlock>
    );
}

function Still({ left }: { left: Left[] }) {
    const { t } = useWords();
    const [asks, setAsks] = useState<{ one: Left; forget: boolean } | null>(null);
    const { waits, problem, setProblem, send } = useSend();
    const close = () => (setProblem(null), setAsks(null));
    return (
        <section className='dbplus-box dbplus-still'>
            <h2 className='dbplus-heading'>{t('left_title')}</h2>
            <p className='dbplus-help'>{t('left_text')}</p>
            <ul className='dbplus-bases'>
                {left.map((one) => (
                    <li key={one.id} className='dbplus-line'>
                        <div className='dbplus-line-text'>
                            <bdi dir='ltr'>{one.name}</bdi>
                            <p className='dbplus-help'>
                                <bdi>{one.host}</bdi>
                            </p>
                        </div>
                        <div className='dbplus-kinds-acts'>
                            <button type='button' className='dbplus-quiet' onClick={() => setAsks({ one, forget: true })}>
                                {t('forget_do')}
                            </button>
                            <button type='button' className='dbplus-quiet dbplus-bad' onClick={() => setAsks({ one, forget: false })}>
                                {t('delete')}
                            </button>
                        </div>
                    </li>
                ))}
            </ul>
            {asks && (
                <Sure
                    title={t(asks.forget ? 'forget_sure' : 'gone_sure', { name: asks.one.name })}
                    text={problem?.text ?? t(asks.forget ? 'forget_text' : 'gone_text')}
                    name={asks.one.name}
                    action={t(asks.forget ? 'forget_do' : 'delete')}
                    waits={waits}
                    onClose={close}
                    onSure={async (name) => {
                        if (await send('delete', `${ADMIN}/left/${asks.one.id}`, { name, forget: asks.forget })) {
                            close();
                            toast.success(t('gone_done'));
                            void again();
                        }
                    }}
                />
            )}
        </section>
    );
}

/** What the last try said: the first thing that is wrong, or that all is well. */
export function Checks({ host }: { host: Host }) {
    const { t, locale } = useWords();
    if (!host.checked) return <p className='dbplus-help'>{t('never_checked')}</p>;
    const bad = host.checked.steps.find((one) => !one.good);
    return (
        <div className='dbplus-line dbplus-checked' data-status={bad ? 'failed' : 'done'}>
            <span className='dbplus-dot' aria-hidden />
            <div className='dbplus-line-text'>
                <p>{bad ? t(`check_${bad.step}`) : t('check_good')}</p>
                {bad?.why && <p className='dbplus-line-trouble'>{bad.why}</p>}
                {bad?.details && (
                    <bdi className='dbplus-code' dir='ltr'>
                        {bad.details}
                    </bdi>
                )}
                {host.checked.notes.map((one) => {
                    const [word, name] = one.split(/:(.*)/s);
                    return (
                        <p key={one} className='dbplus-help'>
                            {t(`note_${word}`, { name: name ?? '' })}
                        </p>
                    );
                })}
                <p className='dbplus-help'>{when(host.checked.at, locale)}</p>
            </div>
        </div>
    );
}

interface Line {
    id: string;
    name: string;
    user: string;
    server: { id: string; name: string } | null;
    made: string | null;
    leaving: boolean;
    size: number | null;
    things: number | null;
    connections: number | null;
}

/** Everything made on one host, also what waits to be removed. */
function Bases({ host, onClose }: { host: Host; onClose: () => void }) {
    const { t, locale } = useWords();
    const [find, setFind] = useState('');
    const [page, setPage] = useState(1);
    const [asks, setAsks] = useState<{ one: Line; forget: boolean } | null>(null);
    const { waits, problem, setProblem, send } = useSend();
    const { data, error } = useQuery({ queryKey: ['dbplus', 'admin', host.id, find, page], queryFn: async () => (await http.get<{ total: number; pages: number; bases: Line[] }>(`${ADMIN}/hosts/${host.id}/bases`, { params: { find: find || undefined, page } })).data, placeholderData: keepPreviousData });
    if (asks) {
        const close = () => (setProblem(null), setAsks(null));
        return (
            <Sure
                title={t(asks.forget ? 'forget_sure' : 'gone_sure', { name: asks.one.name })}
                text={problem?.text ?? t(asks.forget ? 'forget_text' : 'gone_text')}
                name={asks.one.name}
                action={t(asks.forget ? 'forget_do' : 'delete')}
                waits={waits}
                onClose={close}
                onSure={async (name) => {
                    if (await send('delete', `${ADMIN}/hosts/${host.id}/bases/${asks.one.id}`, { name, forget: asks.forget })) {
                        close();
                        toast.success(t('gone_done'));
                        void again();
                    }
                }}
            />
        );
    }
    return (
        <Box title={host.name} onClose={onClose}>
            <Input
                aria-label={t('find_base')}
                placeholder={t('find_base')}
                value={find}
                onChange={(event) => {
                    setFind(event.target.value);
                    setPage(1);
                }}
            />
            {error && <Refused error={refusal(error)} />}
            {data && !data.bases.length && <p className='dbplus-help'>{t(find ? 'none_found' : 'bases_none')}</p>}
            <ul className='dbplus-bases'>
                {data?.bases.map((one) => (
                    <li key={one.id} className='dbplus-line'>
                        <div className='dbplus-line-text'>
                            <bdi dir='ltr'>{one.name}</bdi>
                            <p className='dbplus-help'>{listed([one.server?.name ?? t('no_server'), one.size === null ? '' : bytesToString(one.size), one.leaving ? t('leaves') : ''].filter(Boolean), locale)}</p>
                        </div>
                        <div className='dbplus-kinds-acts'>
                            {one.leaving && (
                                <button type='button' className='dbplus-quiet' onClick={() => setAsks({ one, forget: true })}>
                                    {t('forget_do')}
                                </button>
                            )}
                            <button type='button' className='dbplus-quiet dbplus-bad' onClick={() => setAsks({ one, forget: false })}>
                                {t('delete')}
                            </button>
                        </div>
                    </li>
                ))}
            </ul>
            {data && data.pages > 1 && (
                <div className='dbplus-pages'>
                    <button type='button' className='dbplus-plain' aria-label={t('before')} disabled={page === 1} onClick={() => setPage(page - 1)}>
                        <ChevronLeft className='dbplus:size-5 dbplus:rtl:rotate-180' aria-hidden />
                    </button>
                    <span>{t('page_of', { page: count(page, locale), pages: count(data.pages, locale) })}</span>
                    <button type='button' className='dbplus-plain' aria-label={t('next')} disabled={page >= data.pages} onClick={() => setPage(page + 1)}>
                        <ChevronRight className='dbplus:size-5 dbplus:rtl:rotate-180' aria-hidden />
                    </button>
                </div>
            )}
        </Box>
    );
}
