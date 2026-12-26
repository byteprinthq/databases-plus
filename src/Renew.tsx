import { Button, CopyOnClick, Dialog, http, Input, Label, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { createContext, useState } from 'react';
import { refresh, why, type Base } from './api';
import { useWords } from './words';
import { mark } from './mark';

/** What the panel answers. The password is only in it for people who may see passwords. */
interface Answer {
    attributes: { host: { address: string; port: number }; name: string; username: string; relationships?: { password?: { attributes?: { password?: string } | null } } };
}

/** Asks for a new password for a database. The page answers it, so that the new one stays when what asked is gone. */
export const Renewal = createContext<(base: Base) => void>(() => {});

/** First the question, then the new password and where it has to go. */
export default function Renew({ base, onClose }: { base: Base; onClose: () => void }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, dir } = useWords();
    const [waits, setWaits] = useState(false);
    const [fresh, setFresh] = useState<Answer['attributes'] | null>(null);
    const password = fresh?.relationships?.password?.attributes?.password;
    const rotate = async () => {
        setWaits(true);
        try {
            const { data } = await http.post<Answer>(`/api/client/servers/${uuid}/databases/${base.id}/rotate-password`);
            setFresh(data.attributes);
            void refresh(uuid, base.id);
        } catch (error) {
            toast.error(why(error));
        }
        setWaits(false);
    };
    return (
        <Dialog open onClose={waits ? () => {} : onClose} title={t(fresh ? 'rotated' : 'rotate_sure')}>
            <div ref={mark} dir={dir} className='dbplus-dialog'>
                {!fresh ? (
                    <p>{t('rotate_text', { name: base.name })}</p>
                ) : (
                    <div className='dbplus-form' role='status'>
                        <p>{t('rotated_text')}</p>
                        {password ? (
                            <div>
                                <Label htmlFor='dbplus-password'>{t('rotated_password')}</Label>
                                <div className='dbplus-password'>
                                    <Input id='dbplus-password' dir='ltr' data-code readOnly autoFocus value={password} onFocus={(event) => event.target.select()} />
                                    <CopyOnClick text={password}>
                                        <Button type='button' className='dbplus-act'>
                                            {t('copy_it')}
                                        </Button>
                                    </CopyOnClick>
                                </div>
                            </div>
                        ) : (
                            <p>{t('rotated_unseen')}</p>
                        )}
                        <dl className='dbplus-place'>
                            <dt>{t('rotated_name')}</dt>
                            <dd dir='ltr'>{fresh.name}</dd>
                            <dt>{t('rotated_user')}</dt>
                            <dd dir='ltr'>{fresh.username}</dd>
                            <dt>{t('rotated_host')}</dt>
                            <dd dir='ltr'>{`${fresh.host.address}:${fresh.host.port}`}</dd>
                        </dl>
                    </div>
                )}
            </div>
            <Dialog.Footer>
                <Button className='dbplus-act' type='button' color='grey' isSecondary disabled={waits} onClick={onClose}>
                    {t(fresh ? 'close' : 'cancel')}
                </Button>
                {!fresh && (
                    <Button className='dbplus-act' type='button' isLoading={waits} onClick={() => void rotate()}>
                        {t('rotate')}
                    </Button>
                )}
            </Dialog.Footer>
        </Dialog>
    );
}
