import { Checkbox, Input, Label, Select, TextArea, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { ADMIN, SORTS } from '../api';
import Box from '../Box';
import { useSend } from '../send';
import { useWords } from '../words';
import type { All, Host, Own } from './Hosts';

const text = (value: string | number | null | undefined) => (value === null || value === undefined ? '' : String(value));

export default function Form({ all, host, onClose, onDone }: { all: All; host: Host | null; onClose: () => void; onDone: () => void }) {
    const { t } = useWords();
    const [kind, setKind] = useState<Own>(host?.kind ?? 'postgres');
    const [form, setForm] = useState({
        name: text(host?.name), host: text(host?.host), port: text(host?.port), username: text(host?.username), password: '', start: text(host?.start), tls: host?.tls ?? 'off', ca: text(host?.ca),
        node: text(host?.node), most: text(host?.most || ''), connections: text(host?.connections ?? 20), shown_host: text(host?.shown_host), shown_port: text(host?.shown_port), enabled: host?.enabled ?? true, scripts: host?.scripts ?? false,
    });
    const [held, setHeld] = useState(false);
    const { waits, problem, send } = useSend();
    const put = (next: Partial<typeof form>) => (setForm({ ...form, ...next }), setHeld(true));
    const number = (value: string) => (value.trim() === '' ? null : Number(value));
    const field = (key: 'name' | 'host' | 'port' | 'username' | 'password' | 'start' | 'most' | 'connections' | 'shown_host' | 'shown_port', word: string, more: { help?: string; hint?: string; number?: boolean; ltr?: boolean } = {}) => (
        <div>
            <Label htmlFor={`dbplus-${key}`}>{t(word)}</Label>
            <Input id={`dbplus-${key}`} dir={more.ltr === false ? undefined : 'ltr'} type={key === 'password' ? 'password' : 'text'} autoComplete={key === 'password' ? 'new-password' : 'off'} data-1p-ignore inputMode={more.number ? 'numeric' : undefined} spellCheck={false} autoCapitalize='off' placeholder={more.hint} value={form[key]} onChange={(event) => put({ [key]: event.target.value })} />
            {more.help && <p className='dbplus-help dbplus-below'>{t(more.help)}</p>}
        </div>
    );
    return (
        <Box
            title={t(host ? 'host_change' : 'host_add')}
            action={t('save_check')}
            off={!form.name.trim() || !form.host.trim() || (!host && !form.password)}
            waits={waits}
            held={held}
            problem={problem}
            onClose={onClose}
            onSend={async () => {
                const body = {
                    ...(host ? {} : { kind }), ...form, host: form.host.trim(), username: form.username.trim() || null, password: form.password || null, start: form.start.trim() || null, ca: form.ca.trim() || null, port: number(form.port) ?? all.ports[kind],
                    node: number(form.node), most: number(form.most) ?? 0, connections: number(form.connections) ?? 20, shown_host: form.shown_host.trim() || null, shown_port: number(form.shown_port), scripts: kind === 'redis' && form.scripts,
                };
                const saved = await send<Host>(host ? 'patch' : 'post', host ? `${ADMIN}/hosts/${host.id}` : `${ADMIN}/hosts`, body);
                if (!saved) return;
                if (saved.checked?.good) toast.success(t('check_good'));
                else toast.error(t('saved_but'));
                onDone();
            }}
        >
            <div className='dbplus-choices'>
                {!host && (
                    <div>
                        <Label htmlFor='dbplus-kind'>{t('kind')}</Label>
                        <Select id='dbplus-kind' value={kind} options={(['postgres', 'mongo', 'redis'] as const).map((value) => ({ value, label: value === 'redis' ? 'Redis, Valkey' : SORTS[value] }))} onChange={(value) => (setKind(value as Own), setHeld(true))} />
                    </div>
                )}
                {field('name', 'name', { ltr: false })}
                {field('host', 'rotated_host', { hint: 'db.example.com' })}
                {field('port', 'port', { hint: String(all.ports[kind]), number: true })}
                {field('username', 'admin_user', { hint: { postgres: 'postgres', mongo: 'admin', redis: 'default' }[kind] })}
                {field('password', 'password', host ? { help: 'password_stays' } : {})}
            </div>
            {!host && <p className='dbplus-help'>{t(`needs_${kind}`)}</p>}
            <div className='dbplus-choices'>
                <div>
                    <Label htmlFor='dbplus-tls'>{t('tls')}</Label>
                    <Select id='dbplus-tls' value={form.tls} options={(['off', 'on', 'strict'] as const).map((value) => ({ value, label: t(`tls_${value}`) }))} onChange={(value) => put({ tls: value as Host['tls'] })} />
                </div>
                <div>
                    <Label htmlFor='dbplus-node'>{t('for_node')}</Label>
                    <Select id='dbplus-node' value={form.node} options={[{ value: '', label: t('all_nodes') }, ...all.nodes.map((one) => ({ value: String(one.id), label: one.name }))]} onChange={(value) => put({ node: String(value) })} />
                </div>
                {field('most', 'host_most', { help: 'host_most_text', number: true })}
                {field('connections', 'host_connections', { number: true })}
                {kind !== 'redis' && field('start', 'host_start', { hint: kind === 'postgres' ? 'postgres' : 'admin', help: `start_${kind}` })}
            </div>
            {form.tls === 'strict' && (
                <div>
                    <Label htmlFor='dbplus-ca'>{t('ca')}</Label>
                    <TextArea id='dbplus-ca' className='dbplus-editor' dir='ltr' rows={4} spellCheck={false} placeholder='-----BEGIN CERTIFICATE-----' value={form.ca} onChange={(event) => put({ ca: event.target.value })} />
                    <p className='dbplus-help dbplus-below'>{t('ca_text')}</p>
                </div>
            )}
            <div className='dbplus-choices'>
                {field('shown_host', 'shown_host')}
                {field('shown_port', 'shown_port', { number: true })}
            </div>
            <p className='dbplus-help'>{t('shown_text')}</p>
            {kind === 'redis' && (
                <label className='dbplus-check'>
                    <Checkbox checked={form.scripts} onChange={(scripts) => put({ scripts })} />
                    {t('scripts')}
                </label>
            )}
            <label className='dbplus-check'>
                <Checkbox checked={form.enabled} onChange={(enabled) => put({ enabled })} />
                {t('host_on')}
            </label>
        </Box>
    );
}
