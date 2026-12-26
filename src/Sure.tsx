import { Button, Dialog, Input, Label } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useWords } from './words';
import { mark } from './mark';

/** The question before something final. With a name it has to be typed. */
export default function Sure({ title, text, name, action, waits, red, onClose, onSure }: { title: string; text: string; name: string | null; action: string; waits: boolean; red?: boolean; onClose: () => void; onSure: (typed: string | null) => void }) {
    const { t, dir } = useWords();
    const [typed, setTyped] = useState('');
    return (
        <Dialog open onClose={waits ? () => {} : onClose} title={title}>
            <div ref={mark} dir={dir} className='dbplus-dialog'>
                <form
                    id='dbplus-sure'
                    className='dbplus-form'
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!waits && (name === null || typed === name)) onSure(name === null ? null : typed);
                    }}
                >
                    <p>{text}</p>
                    {name !== null && (
                        <div>
                            <Label htmlFor='dbplus-name'>{t('type_name', { name })}</Label>
                            <Input id='dbplus-name' dir='ltr' autoFocus autoComplete='off' autoCapitalize='off' spellCheck={false} value={typed} onChange={(event) => setTyped(event.target.value)} />
                        </div>
                    )}
                </form>
            </div>
            <Dialog.Footer>
                <Button className='dbplus-act' type='button' color='grey' isSecondary disabled={waits} onClick={onClose}>
                    {t('cancel')}
                </Button>
                <Button className='dbplus-act' type='submit' form='dbplus-sure' color={name === null && !red ? 'primary' : 'red'} isLoading={waits} disabled={name !== null && typed !== name}>
                    {action}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}
