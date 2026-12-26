import { bytesToString, Button, Checkbox, Input, Label, Select, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useState } from 'react';
import { address, refresh, type About, type Base } from './api';
import Refused from './Refused';
import { useSend } from './send';
import Sure from './Sure';
import { count, useWords } from './words';

interface Seen {
    version: string;
    tables: number;
    size: number;
}

/** Takes a database over from another host. First it is looked at, then it begins. */
export default function Fetch({ base, about, working }: { base: Base; about: About; working: boolean }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, locale } = useWords();
    const [from, setFrom] = useState({ host: '', port: base.kind === 'postgres' ? '5432' : '3306', database: '', username: '', password: '', tls: base.kind === 'postgres' ? 'on' : 'off' });
    const [fresh, setFresh] = useState(false);
    const [seen, setSeen] = useState<Seen | null>(null);
    const [asks, setAsks] = useState(false);
    const { waits, problem, setProblem, send } = useSend();
    const place = `${address(uuid, base.id)}/fetch`;
    const put = (key: keyof typeof from, value: string) => {
        setFrom({ ...from, [key]: value });
        setSeen(null);
        setProblem(null);
    };
    const body = { ...from, host: from.host.trim(), port: Number(from.port) };
    const field = (key: 'host' | 'port' | 'database' | 'username' | 'password', word: string) => (
        <div>
            <Label htmlFor={`dbplus-from-${key}`}>{t(word)}</Label>
            <Input id={`dbplus-from-${key}`} dir='ltr' type={key === 'password' ? 'password' : 'text'} autoComplete='off' data-1p-ignore spellCheck={false} autoCapitalize='off' value={from[key]} onChange={(event) => put(key, event.target.value)} />
        </div>
    );
    return (
        <section className='dbplus-box dbplus-fetch'>
            <h2 className='dbplus-heading'>{t('fetch')}</h2>
            <p className='dbplus-help'>{t('fetch_text')}</p>
            <form
                className='dbplus-form'
                onSubmit={async (event) => {
                    event.preventDefault();
                    if (seen) setAsks(true);
                    else setSeen(await send<Seen>('post', `${place}/check`, body));
                }}
            >
                <div className='dbplus-choices'>
                    {field('host', 'rotated_host')}
                    {field('port', 'port')}
                    {field('database', 'rotated_name')}
                    {field('username', 'rotated_user')}
                    {field('password', 'password')}
                    {base.kind === 'postgres' && (
                        <div>
                            <Label htmlFor='dbplus-from-tls'>{t('tls')}</Label>
                            <Select id='dbplus-from-tls' value={from.tls} options={(['off', 'on', 'strict'] as const).map((value) => ({ value, label: t(`tls_${value}`) }))} onChange={(value) => put('tls', String(value))} />
                        </div>
                    )}
                </div>
                {from.tls === 'off' && <p className='dbplus-help'>{t('fetch_plain')}</p>}
                {about.parts.empty && (
                    <label className='dbplus-check'>
                        <Checkbox checked={fresh} onChange={setFresh} />
                        {t('fetch_first')}
                    </label>
                )}
                {problem && !asks && <Refused error={problem} />}
                {seen && <p role='status'>{t('fetch_seen', { version: seen.version, tables: count(seen.tables, locale), size: bytesToString(seen.size) })}</p>}
                <div className='dbplus-foot'>
                    <Button type='submit' color={seen ? 'primary' : 'grey'} isSecondary={!seen} isLoading={waits && !asks} disabled={working || !from.host || !from.database || !from.username}>
                        {t(seen ? 'fetch_go' : 'fetch_check')}
                    </Button>
                </div>
            </form>
            {asks && (
                <Sure
                    title={t('fetch_sure')}
                    text={problem?.text ?? t(fresh ? 'fetch_sure_empty' : 'fetch_sure_text', { name: base.name })}
                    name={fresh ? base.name : null}
                    action={t('fetch_go')}
                    waits={waits}
                    onClose={() => (setProblem(null), setAsks(false))}
                    onSure={async (name) => {
                        if (await send('post', place, { ...body, fresh, name })) {
                            setAsks(false);
                            setSeen(null);
                            setFrom({ ...from, password: '' });
                            void refresh(uuid, base.id);
                        }
                    }}
                />
            )}
        </section>
    );
}
