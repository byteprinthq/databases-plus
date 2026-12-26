import { CopyOnClick, Spinner, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useState } from 'react';
import { refusal, useOf, type Sort } from './api';
import Box from './Box';
import Refused from './Refused';
import { useWords } from './words';

export interface Text {
    key: 'command' | 'url' | 'jdbc' | 'env';
    text: string;
    hidden: string;
}
interface Way {
    host: string;
    port: number;
    tls: boolean;
    name: string;
    user: string;
    kind: Sort;
    password: string | null;
    prefix: string | null;
    texts: Text[];
}

/** How a program gets in, ready to copy. The password only shows when it is asked for; what is copied always has it. */
export function Texts({ texts, password }: { texts: Text[]; password: string | null }) {
    const { t } = useWords();
    const [open, setOpen] = useState(false);
    if (password === null) return <p className='dbplus-help'>{t('rotated_unseen')}</p>;
    const lines = [{ key: 'password', text: password, hidden: '••••••••••••' }, ...texts];
    return (
        <div className='dbplus-ways'>
            {lines.map((one) => (
                <div key={one.key}>
                    <span className='dbplus-ways-name'>{t(`way_${one.key}`)}</span>
                    <div className='dbplus-ways-text'>
                        <code dir='ltr'>{open ? one.text : one.hidden}</code>
                        <CopyOnClick text={one.text}>
                            <button type='button' className='dbplus-quiet' aria-label={t('copy_what', { name: t(`way_${one.key}`) })}>
                                {t('copy_it')}
                            </button>
                        </CopyOnClick>
                    </div>
                </div>
            ))}
            <button type='button' className='dbplus-quiet' aria-pressed={open} onClick={() => setOpen(!open)}>
                {t(open ? 'hide_password' : 'show_password')}
            </button>
        </div>
    );
}

export default function Access({ base, onClose }: { base: string; onClose: () => void }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t } = useWords();
    const { data, error } = useOf<Way>(uuid, base, 'access', {}, { fresh: true });
    return (
        <Box title={t('access')} onClose={onClose}>
            {error ? (
                <Refused error={refusal(error)} />
            ) : !data ? (
                <div className='dbplus-loading'>
                    <Spinner />
                </div>
            ) : (
                <>
                    <dl className='dbplus-place'>
                        <dt>{t('rotated_host')}</dt>
                        <dd dir='ltr'>{`${data.host}:${data.port}`}</dd>
                        <dt>{t('rotated_name')}</dt>
                        <dd dir='ltr'>{data.kind === 'redis' ? '0' : data.name}</dd>
                        <dt>{t('rotated_user')}</dt>
                        <dd dir='ltr'>{data.user}</dd>
                        {data.prefix && (
                            <>
                                <dt>{t('prefix')}</dt>
                                <dd dir='ltr'>{data.prefix}</dd>
                            </>
                        )}
                    </dl>
                    {data.prefix && <p className='dbplus-help'>{t('prefix_text', { prefix: data.prefix })}</p>}
                    <Texts texts={data.texts} password={data.password} />
                </>
            )}
        </Box>
    );
}
