import { Alert, Button, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useContext } from 'react';
import { useAbout, type Base, type Refusal } from './api';
import { Renewal } from './Renew';
import { useWords } from './words';

/** What the database itself said, behind one press: it helps those who know SQL and nobody else. */
export function Details({ text, open }: { text: string; open?: boolean }) {
    const { t } = useWords();
    return (
        <details className='dbplus-details' open={open}>
            <summary>{t('details')}</summary>
            <p className='dbplus-code' dir='ltr'>
                {text}
            </p>
        </details>
    );
}

/** A sentence for what went wrong, and the way out when the database no longer lets the panel in. */
export default function Refused({ error, base, bare, open }: { error: Refusal; base?: Base; bare?: boolean; open?: boolean }) {
    const inside = (
        <>
            <p>{error.text}</p>
            {error.locked && base && <Locked base={base} />}
            {error.details && <Details text={error.details} open={open} />}
        </>
    );
    return (
        <div role='alert' className='dbplus-refused'>
            {bare ? inside : <Alert type='danger'>{<div className='dbplus-refused-in'>{inside}</div>}</Alert>}
        </div>
    );
}

function Locked({ base }: { base: Base }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t } = useWords();
    const { data } = useAbout(uuid);
    const renew = useContext(Renewal);
    if (!data?.rotate) return <p>{t('locked_out_ask')}</p>;
    return (
        <>
            <p>{t('locked_out')}</p>
            <Button type='button' color='grey' isSecondary className='dbplus-act' onClick={() => renew(base)}>
                {t('rotate')}
            </Button>
        </>
    );
}
