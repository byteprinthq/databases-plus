import { Button, ButtonStyle, Checkbox, http, Label, PanelLink, queryClient, Select, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useState } from 'react';
import { address, why, type About, type Base } from './api';
import Sure from './Sure';
import { useWords } from './words';

export default function More({ base, about, working }: { base: Base; about: About; working: boolean }) {
    return (
        <div className='dbplus-both'>
            {about.parts.copy && <Copy base={base} about={about} working={working} />}
            {about.parts.empty && <Emptying base={base} working={working} />}
        </div>
    );
}

/** Sends the wish and says what went wrong. True when it began. */
const useBegin = (base: Base) => {
    const { uuid } = useCurrentServerRequired().attributes;
    const [waits, setWaits] = useState(false);
    const begin = async (what: string, body: object) => {
        setWaits(true);
        try {
            await http.post(`${address(uuid, base.id)}/${what}`, body);
            await queryClient.invalidateQueries({ queryKey: ['dbplus', uuid, base.id, 'tasks'] });
            return true;
        } catch (error) {
            toast.error(why(error));
            return false;
        } finally {
            setWaits(false);
        }
    };
    return { waits, begin };
};

function Copy({ base, about, working }: { base: Base; about: About; working: boolean }) {
    const { identifier } = useCurrentServerRequired().attributes;
    const { t } = useWords();
    const others = about.databases.filter((one) => one.on && one.id !== base.id && one.kind === base.kind);
    const [to, setTo] = useState('');
    const [first, setFirst] = useState(false);
    const [asks, setAsks] = useState(false);
    const { waits, begin } = useBegin(base);
    const target = others.find((one) => one.id === to) ?? others[0];
    const go = async (name: string | null) => {
        if (await begin('copy', { to: target.id, first_empty: first, name })) setAsks(false);
    };
    return (
        <section className='dbplus-box dbplus-copy'>
            <h2 className='dbplus-heading'>{t('copy')}</h2>
            <p className='dbplus-help'>{t(target ? 'copy_text' : 'copy_none')}</p>
            {target ? (
                <>
                    <div>
                        <Label htmlFor='dbplus-to'>{t('copy_to')}</Label>
                        <Select id='dbplus-to' value={target.id} options={others.map((one) => ({ value: one.id, label: one.name }))} onChange={(value) => setTo(String(value))} />
                    </div>
                    {about.parts.empty && (
                        <label className='dbplus-check'>
                            <Checkbox checked={first} onChange={setFirst} />
                            {t('copy_first')}
                        </label>
                    )}
                    <div className='dbplus-foot'>
                        <Button type='button' disabled={working} isLoading={waits && !asks} onClick={() => setAsks(true)}>
                            {t('copy')}
                        </Button>
                    </div>
                    {asks && <Sure title={t('copy_sure', { name: target.name })} text={t(first ? 'copy_sure_empty' : 'copy_sure_text', { from: base.name, to: target.name })} name={first ? target.name : null} action={t('copy')} waits={waits} onClose={() => setAsks(false)} onSure={(name) => void go(name)} />}
                </>
            ) : (
                <div className='dbplus-foot'>
                    <ButtonStyle as={PanelLink} destination={{ to: '/server/$id/databases', params: { id: identifier } }} isSecondary>
                        {t('none_go')}
                    </ButtonStyle>
                </div>
            )}
        </section>
    );
}

function Emptying({ base, working }: { base: Base; working: boolean }) {
    const { t } = useWords();
    const [asks, setAsks] = useState(false);
    const { waits, begin } = useBegin(base);
    return (
        <section className='dbplus-box dbplus-emptying'>
            <h2 className='dbplus-heading'>{t('empty')}</h2>
            <p className='dbplus-help'>{t('empty_text_long')}</p>
            <div className='dbplus-foot'>
                <Button type='button' color='red' isSecondary disabled={working} onClick={() => setAsks(true)}>
                    {t('empty')}
                </Button>
            </div>
            {asks && <Sure title={t('empty_sure', { name: base.name })} text={t('empty_sure_text')} name={base.name} action={t('empty')} waits={waits} onClose={() => setAsks(false)} onSure={(name) => void begin('empty', { name }).then((began) => began && setAsks(false))} />}
        </section>
    );
}
