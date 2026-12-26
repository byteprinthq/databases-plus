import { Button, Dialog } from '@pterodactyl/sdk';
import type { ReactNode } from 'react';
import type { Refusal } from './api';
import Refused from './Refused';
import { useWords } from './words';
import { mark } from './mark';

interface Props {
    title: string;
    /** Without one there is only a way out. */
    action?: string;
    red?: boolean;
    off?: boolean;
    waits?: boolean;
    /** Something was typed: a press beside the dialog does not throw it away. */
    held?: boolean;
    problem?: Refusal | null;
    /** What stands on the other side of the buttons. */
    aside?: ReactNode;
    onClose: () => void;
    onSend?: () => void;
    children: ReactNode;
}

/** Every dialog of ours: a heading, what it is about, and the two buttons. */
export default function Box({ title, action, red, off, waits = false, held, problem, aside, onClose, onSend, children }: Props) {
    const { t, dir } = useWords();
    return (
        <Dialog open onClose={waits ? () => {} : onClose} preventExternalClose={held || waits} title={title}>
            <div ref={mark} dir={dir} className='dbplus-dialog'>
                <form
                    id='dbplus-box'
                    className='dbplus-form'
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!waits && !off) onSend?.();
                    }}
                >
                    {problem && <Refused error={problem} />}
                    {children}
                </form>
            </div>
            <Dialog.Footer>
                {aside}
                <Button className='dbplus-act' type='button' color='grey' isSecondary disabled={waits} onClick={onClose}>
                    {t(action ? 'cancel' : 'close')}
                </Button>
                {action && (
                    <Button className='dbplus-act' type='submit' form='dbplus-box' color={red ? 'red' : 'primary'} isLoading={waits} disabled={off}>
                        {action}
                    </Button>
                )}
            </Dialog.Footer>
        </Dialog>
    );
}
