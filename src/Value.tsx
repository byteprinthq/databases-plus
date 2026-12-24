import { bytesToString } from '@pterodactyl/sdk';
import type { Cell } from './api';
import { side, useWords } from './words';

/** One value, always as text. What is not there, empty or not readable says so. */
export default function Value({ cell }: { cell: Cell }) {
    const { t, many } = useWords();
    if (cell === null) return <span className='dbplus-null'>NULL</span>;
    if (cell === '') return <span className='dbplus-null'>{t('empty_text')}</span>;
    if (typeof cell === 'string') return <bdi dir={side(cell)}>{cell}</bdi>;
    if (Array.isArray(cell)) {
        return (
            <>
                <bdi dir={side(cell[0])}>{cell[0]}…</bdi> <span className='dbplus-size'>{many('letters', cell[1])}</span>
            </>
        );
    }
    return cell.n === 0 ? (
        <span className='dbplus-null'>{t('empty_text')}</span>
    ) : (
        <>
            <bdi className='dbplus-code'>
                {cell.x}
                {cell.n * 2 > cell.x.length && '…'}
            </bdi>{' '}
            <bdi className='dbplus-size'>{bytesToString(cell.n)}</bdi>
        </>
    );
}
