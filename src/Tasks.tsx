import { bytesToString, Button, ButtonStyle, http, ProgressBar, queryClient, toast } from '@pterodactyl/sdk';
import { X } from 'lucide-react';
import { useState } from 'react';
import { address, why, type Task } from './api';
import { Details } from './Refused';
import { count, listed, useWords, when } from './words';

const useDrop = (task: Task, uuid: string, base: string) => {
    const [busy, setBusy] = useState(false);
    return {
        busy,
        drop: async () => {
            setBusy(true);
            try {
                await http.delete(`${address(uuid, base)}/tasks/${task.id}`);
                await queryClient.invalidateQueries({ queryKey: ['dbplus', uuid, base, 'tasks'] });
            } catch (error) {
                toast.error(why(error));
            }
            setBusy(false);
        },
    };
};

/** What is running, with how far it is. */
export function Going({ task, uuid, base }: { task: Task; uuid: string; base: string }) {
    const { t } = useWords();
    const { busy, drop } = useDrop(task, uuid, base);
    const part = task.total > 0 && task.status !== 'waiting' ? Math.min(100, Math.floor((task.done / task.total) * 100)) : null;
    const text = task.status === 'stopping' ? 'stopping' : task.status === 'waiting' ? 'waiting' : `going_${task.kind}`;
    return (
        <section className='dbplus-going dbplus-rise' role='status'>
            <div className='dbplus-going-line'>
                <p>
                    {t(text, { name: task.name })} {part !== null && <span className='dbplus-percent'>{part} %</span>}
                </p>
                {task.may && task.status !== 'stopping' && (
                    <Button color='grey' isSecondary disabled={busy} onClick={() => void drop()}>
                        {t('stop')}
                    </Button>
                )}
            </div>
            <ProgressBar value={part ?? 0} tone='accent' label={t(text, { name: task.name })} />
        </section>
    );
}

/** Work on copies is told where the copies are. One that was made stands there itself. */
export const ofCopies = (task: Task) => task.kind === 'save' || task.kind === 'back';

/** What is over: the files to download, and how the rest ended. */
export function Over({ tasks, uuid, base, hours }: { tasks: Task[]; uuid: string; base: string; hours?: number }) {
    const { t } = useWords();
    if (!tasks.length) return null;
    return (
        <section className='dbplus-over'>
            <h2 className='dbplus-heading'>{t('over')}</h2>
            {hours !== undefined && <p className='dbplus-help'>{t('over_text', { hours })}</p>}
            <ul>
                {tasks.map((task) => (
                    <Line key={task.id} task={task} uuid={uuid} base={base} />
                ))}
            </ul>
        </section>
    );
}

function Line({ task, uuid, base }: { task: Task; uuid: string; base: string }) {
    const { t, many, locale } = useWords();
    const { busy, drop } = useDrop(task, uuid, base);
    return (
        <li className='dbplus-line' data-status={task.status}>
            <span className='dbplus-dot' aria-hidden />
            <div className='dbplus-line-text'>
                <p>{t(`${task.status}_${task.kind}`, { name: task.name })}</p>
                <p className='dbplus-help'>
                    {listed([when(task.at, locale), task.by, task.size === null ? null : bytesToString(task.size), task.kind !== 'export' && task.ran > 0 ? many('ran', task.ran) : null].filter((one): one is string => !!one), locale)}
                </p>
                {task.trouble && <p className='dbplus-line-trouble'>{task.trouble}</p>}
                {task.details && <Details text={task.details} />}
                {task.skipped > 0 && task.kind === 'import' && <p className='dbplus-help'>{t('skipped', { count: count(task.skipped, locale) })}</p>}
                {task.left.length > 0 && <p className='dbplus-help'>{t('left', { names: listed(task.left, locale) })}</p>}
            </div>
            {task.size !== null && task.may && (
                <ButtonStyle as='a' href={`${address(uuid, base)}/tasks/${task.id}/file`} download color='grey' isSecondary className='dbplus-download'>
                    {t('download')}
                </ButtonStyle>
            )}
            {task.may && (
                <button type='button' className='dbplus-plain' aria-label={t('remove', { name: task.name })} disabled={busy} onClick={() => void drop()}>
                    <X className='dbplus:size-4' aria-hidden />
                </button>
            )}
        </li>
    );
}
