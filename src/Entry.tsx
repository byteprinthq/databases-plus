import { ButtonStyle, PanelLink, useCurrentServerRequired, useServerPermission } from '@pterodactyl/sdk';
import { toPage, useAbout } from './api';
import { useWords } from './words';

/** The way in from the panel's own list of databases. */
export function Entry() {
    const { uuid, identifier } = useCurrentServerRequired().attributes;
    const { t, dir } = useWords();
    const lists = useServerPermission('database.read');
    const { data } = useAbout(uuid);
    if (!t('entry') || !lists || !data?.databases.length || !(data.parts.see || data.parts.import)) return null;
    return (
        <div dir={dir} className='page-width dbplus-entry'>
            <p>{t('entry')}</p>
            <ButtonStyle as={PanelLink} destination={toPage(identifier)} isSecondary className='dbplus-entry-open'>
                {t('entry_open')}
            </ButtonStyle>
        </div>
    );
}
