import './styles.css';
import { definePterodactylExtension, useCurrentServerRequired } from '@pterodactyl/sdk';
import { Entry } from './Entry';
import { useHasDatabases } from './any';
import { useOpen } from './plans';

/** Not on the panel's page of databases where the extension is closed for the server. */
function Way() {
    return useOpen('databases-plus', useCurrentServerRequired()) ? <Entry /> : null;
}

export default definePterodactylExtension({
    setup({ screens, slots }) {
        screens.register('main', () => import('./Page'), {
            // Both hooks are called first: a hook may not be skipped.
            visible: function useHere({ server }) {
                const open = useOpen('databases-plus', server);
                const any = useHasDatabases(server);
                return open && any;
            },
        });
        slots.register('server.databases.before', Way);
    },
});
