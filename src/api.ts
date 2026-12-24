import { http, httpErrorToHuman, queryClient, type PanelDestination } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

export type Part = 'see' | 'change' | 'sql' | 'import' | 'export' | 'copy' | 'empty' | 'open';
export type Tab = 'tables' | 'sql' | 'files' | 'more';
export interface Base {
    id: string;
    name: string;
    /** Whether the owner left the extension on for its host. */
    on: boolean;
}
export interface About {
    databases: Base[];
    parts: Record<Part, boolean>;
    /** Whether the person may set a new password for a database. */
    rotate: boolean;
    /** For administrators, as long as phpMyAdmin is not set up. */
    setup: boolean;
    limits: { seconds: number; rows: number; import: number; hours: number; part: number };
}
export interface TableInfo {
    name: string;
    view: boolean;
    type: string;
    engine: string | null;
    rows: number | null;
    size: number | null;
    collation: string | null;
    comment: string;
}
export type Kind = 'text' | 'number' | 'binary' | 'bits' | 'shape' | 'date' | 'choice' | 'choices' | 'json';
export interface Column {
    name: string;
    type: string;
    kind: Kind;
    null: boolean;
    default: string | null;
    extra: string;
    /** Worked out by the database from other columns. */
    made: boolean;
    counts: boolean;
    comment: string;
    collation: string | null;
}
/** NULL, a text, the beginning of a long text with its length, or the first bytes of a binary value in hex with their number. */
export type Cell = null | string | [string, number] | { x: string; n: number };
export interface Rows {
    columns: Column[];
    key: string[];
    view: boolean;
    rows: { cells: Cell[]; key: string[] | null }[];
    more: boolean;
    total: number;
    /** There are more than were counted. */
    beyond: boolean;
}
export interface Row {
    columns: (Column & { long: boolean; size: number })[];
    values: Record<string, null | string | { x: string; n: number }>;
    mark: string;
}
/** What takes a change back, exactly. Without `key` the row was deleted. */
export interface Undo {
    key?: (string | null)[];
    values: Record<string, null | string | { x: string }>;
    mark?: string;
    was: string;
}
export interface Structure {
    name: string;
    view: boolean;
    columns: Column[];
    key: string[];
    indexes: { name: string; unique: boolean; type: string; columns: string[] }[];
    links: { name: string; columns: string[]; table: string; others: string[] }[];
    made: string;
}
export interface Result {
    verb: string;
    text: string;
    ms: number;
    columns?: { name: string; number: boolean }[];
    rows?: Cell[][];
    more?: boolean;
    changed?: number | null;
}
export interface Question {
    verb: string;
    what: string | null;
    whole: boolean;
}
export interface Task {
    id: string;
    kind: 'import' | 'export' | 'copy' | 'empty';
    status: 'waiting' | 'running' | 'stopping' | 'done' | 'failed' | 'stopped';
    name: string;
    done: number;
    total: number;
    by: string | null;
    at: string;
    trouble: string | null;
    /** What the database itself said. */
    details: string | null;
    may: boolean;
    step: string | null;
    ran: number;
    skipped: number;
    left: string[];
    size: number | null;
}

export const address = (uuid: string, base?: string) => `/api/client/servers/${uuid}/extensions/databases-plus${base ? `/${base}` : ''}`;

export const useAbout = (uuid: string) =>
    useQuery({ queryKey: ['dbplus', uuid, 'about'], queryFn: async () => (await http.get<About>(address(uuid))).data, staleTime: 30_000 });

export const useTables = (uuid: string, base: string, on = true) =>
    useQuery({
        queryKey: ['dbplus', uuid, base, 'tables'],
        queryFn: async () => (await http.get<{ tables: TableInfo[]; maria: boolean; version: string }>(`${address(uuid, base)}/tables`)).data,
        staleTime: 15_000,
        retry: false,
        enabled: on,
    });

export const busy = (task: Task) => task.status === 'waiting' || task.status === 'running' || task.status === 'stopping';

export const useTasks = (uuid: string, base: string, on: boolean) =>
    useQuery({
        queryKey: ['dbplus', uuid, base, 'tasks'],
        queryFn: async () => (await http.get<Task[]>(`${address(uuid, base)}/tasks`)).data,
        enabled: on,
        refetchInterval: (query) => (query.state.data?.some(busy) ? 1500 : false),
    });

/** After something changed: what is on the screen is asked for again. */
export const refresh = (uuid: string, base: string) => queryClient.invalidateQueries({ queryKey: ['dbplus', uuid, base] });

export interface Refusal {
    text: string;
    /** What the database itself said. */
    details?: string;
    /** The column it is about, and our word for the mistake. */
    field?: string;
    why?: string;
    /** The database no longer accepts the password the panel has. */
    locked?: boolean;
}
export function refusal(error: unknown): Refusal {
    const data = (error as { response?: { data?: { details?: string; field?: string; why?: string; locked_out?: boolean } } } | null)?.response?.data;
    return { text: why(error), details: data?.details, field: data?.field, why: data?.why, locked: data?.locked_out };
}

/** Laravel puts a plain refusal in `message`, the panel in `errors`; both are for people. */
export function why(error: unknown): string {
    const message = (error as { response?: { data?: { message?: unknown } } } | null)?.response?.data?.message;
    return typeof message === 'string' && message ? message : httpErrorToHuman(error);
}

export const toPage = (id: string, search: { db?: string; tab?: Tab; table?: string; look?: string } = {}): PanelDestination => ({
    extension: 'databases-plus',
    screen: 'main',
    params: { id },
    search,
});
