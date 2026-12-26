import { http } from '@pterodactyl/sdk';
import { useSuspenseQuery } from '@tanstack/react-query';
import { address } from './api';

type OfServer = { attributes: { uuid: string; feature_limits: { databases: number | null } } } | undefined;

/**
 * Whether this server has databases or may make one. A server with a limit of 0 and none there has nothing to work with,
 * so the page is not shown. Asked only in that case (an administrator can give such a server one).
 */
export function useHasDatabases(server: OfServer): boolean {
    const uuid = server?.attributes.uuid;
    const none = server?.attributes.feature_limits.databases === 0;
    const { data } = useSuspenseQuery({
        queryKey: ['dbplus-any', none ? uuid : ''],
        queryFn: async () => {
            try {
                return (await http.get<{ databases: unknown[] }>(address(uuid!))).data.databases.length > 0;
            } catch {
                return true;
            }
        },
        initialData: none ? undefined : true,
        staleTime: 60_000,
        retry: false,
    });

    return data;
}
