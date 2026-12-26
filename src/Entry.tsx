import { ButtonStyle, PanelLink } from '@pterodactyl/sdk';
import { toPage } from './api';
import { useWords } from './words';

/** The way in from the panel's own list of databases. */
export function Entry({ server }: { server: string }) {
    const { t } = useWords();
    return (
        <div className='dbplus-entry-way'>
            <p>{t('entry')}</p>
            <ButtonStyle as={PanelLink} destination={toPage(server)} isSecondary className='dbplus-entry-open'>
                {t('entry_open')}
            </ButtonStyle>
        </div>
    );
}
