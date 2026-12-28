import './styles.css';
import { definePterodactylExtension, useCurrentServerRequired } from '@pterodactyl/sdk';
import Kinds from './Kinds';
import { useHasDatabases } from './any';
import { useOpen } from './plans';
import { named } from './named';

/** On the panel's page of databases, above its own list. Not where the extension is closed for the server. */
function Way() {
    return useOpen('databases-plus', useCurrentServerRequired()) ? <Kinds /> : null;
}

export default definePterodactylExtension({
    setup({ screens, slots }) {
        screens.register('main', named(() => import('./Page')), {
            // Both hooks are called first: a hook may not be skipped.
            visible: function useHere({ server }) {
                const open = useOpen('databases-plus', server);
                const any = useHasDatabases(server);
                return open && any;
            },
        });
        screens.register('admin', named(() => import('./admin/Hosts')));
        slots.register('server.databases.before', Way);
    },
});
