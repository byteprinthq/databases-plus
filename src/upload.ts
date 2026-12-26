import { http } from '@pterodactyl/sdk';

interface Refusal {
    response?: { status: number; data?: { at?: number } };
}

/** Sends a file in parts. When the network stumbles, the server says how much it has, and it goes on from there. */
export async function upload(place: string, file: File, size: number, onPart: (sent: number) => void, signal: AbortSignal, into?: string): Promise<string> {
    const { data } = await http.post<{ id: string }>(`${place}/import`, { name: file.name, size: file.size, into }, { signal });
    let at = 0;
    for (let failed = 0; at < file.size; ) {
        try {
            const answer = await http.put<{ at: number }>(`${place}/tasks/${data.id}/part`, file.slice(at, at + size), { params: { at }, headers: { 'Content-Type': 'application/octet-stream' }, signal });
            at = answer.data.at;
            failed = 0;
        } catch (error) {
            const response = (error as Refusal).response;
            if (response?.status === 409 && typeof response.data?.at === 'number' && failed < 5) {
                at = response.data.at;
            } else if (signal.aborted || ++failed > 4 || (response && response.status < 500 && response.status !== 429)) {
                if (signal.aborted) void http.delete(`${place}/tasks/${data.id}`).catch(() => {});
                throw error;
            }
            failed++;
            await new Promise((go) => setTimeout(go, 1000 * failed));
        }
        onPart(at);
    }
    await http.post(`${place}/tasks/${data.id}/start`, undefined, { signal });
    return data.id;
}
