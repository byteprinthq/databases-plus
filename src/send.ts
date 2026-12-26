import { http, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { refusal, why, type Refusal } from './api';

type Way = 'post' | 'put' | 'patch' | 'delete';

/** Sends one thing at a time. What goes wrong stands in `problem`, or in a message when nobody looks at that. */
export function useSend(loud = false) {
    const [waits, setWaits] = useState(false);
    const [problem, setProblem] = useState<Refusal | null>(null);
    const send = async <T = unknown>(way: Way, place: string, body?: object): Promise<T | null> => {
        setWaits(true);
        setProblem(null);
        try {
            const { data } = way === 'delete' ? await http.delete(place, { data: body }) : await http[way](place, body);
            return (data || {}) as T;
        } catch (error) {
            if (loud) toast.error(why(error));
            else setProblem(refusal(error));
            return null;
        } finally {
            setWaits(false);
        }
    };
    return { waits, problem, setProblem, send };
}
