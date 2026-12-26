import { Alert, bytesToString, Button, Checkbox, http, Input, Label, ProgressBar, queryClient, Select, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useEffect, useRef, useState, type DragEvent } from 'react';
import { address, busy, useOf, useTables, why, type About, type Base, type Task } from './api';
import Fetch from './Fetch';
import { ofCopies, Over } from './Tasks';
import { look, LOOKED, type Seen } from './scan';
import { upload } from './upload';
import { count, listed, useWords } from './words';

export default function Files({ base, about, tasks }: { base: Base; about: About; tasks: Task[] }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const working = tasks.some(busy);
    return (
        <div className='dbplus-both'>
            {about.parts.import && <Import base={base} limits={about.limits} sees={about.parts.see} working={working} />}
            {about.parts.export && <Export base={base} working={working} />}
            {about.parts.fetch && (base.kind === 'mysql' || base.kind === 'postgres') && <Fetch base={base} about={about} working={working} />}
            <Over tasks={tasks.filter((task) => !busy(task) && !ofCopies(task))} uuid={uuid} base={base.id} hours={about.limits.hours} />
        </div>
    );
}

const ENDS = { mysql: /\.(sql|gz)$/i, postgres: /\.(sql|gz)$/i, mongo: /\.(archive|jsonl?|ndjson|gz)$/i, redis: /\.(redis|txt|gz)$/i };

function Import({ base, limits, sees, working }: { base: Base; limits: About['limits']; sees: boolean; working: boolean }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t } = useWords();
    const [file, setFile] = useState<File | null>(null);
    const [sent, setSent] = useState<number | null>(null);
    const [over, setOver] = useState(false);
    const [problem, setProblem] = useState('');
    const field = useRef<HTMLInputElement>(null);
    const stop = useRef<AbortController | null>(null);
    const going = sent !== null;
    const sql = base.kind === 'mysql' || base.kind === 'postgres';
    // A file of single documents needs to know where they go.
    const lines = base.kind === 'mongo' && !!file && /\.(jsonl?|ndjson)(\.gz)?$/i.test(file.name);
    const [into, setInto] = useState('');
    const { data } = useTables(uuid, base.id, sees && sql);
    const tables = sees ? data?.tables.map((one) => one.name) : [];
    const [found, setFound] = useState<Seen | null | undefined>();
    useEffect(() => {
        if (!file || problem || !sql) return;
        const control = new AbortController();
        setFound(undefined);
        void look(file, control.signal).then((seen) => control.signal.aborted || setFound(seen));
        return () => control.abort();
    }, [file, problem, sql]);

    // A browser asks before it closes the page while a file is on its way. Leaving this tab of ours ends the upload.
    useEffect(() => {
        if (!going) return;
        const warn = (event: BeforeUnloadEvent) => event.preventDefault();
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [going]);
    useEffect(() => () => stop.current?.abort(), []);

    const take = (next: File | null | undefined) => {
        if (!next || going) return;
        setProblem(!ENDS[base.kind].test(next.name) ? t('wrong_file') : next.size > limits.import ? t('file_too_big', { size: bytesToString(limits.import) }) : next.size === 0 ? t('empty_file') : '');
        setFile(next);
        setInto(next.name.replace(/\..*$/, ''));
    };
    const drop = (event: DragEvent) => {
        event.preventDefault();
        setOver(false);
        take(event.dataTransfer.files[0]);
    };
    const go = async () => {
        if (!file) return;
        const control = (stop.current = new AbortController());
        setSent(0);
        setProblem('');
        try {
            await upload(address(uuid, base.id), file, limits.part, setSent, control.signal, lines ? into.trim() : undefined);
            setFile(null);
            if (field.current) field.current.value = '';
            await queryClient.invalidateQueries({ queryKey: ['dbplus', uuid, base.id, 'tasks'] });
        } catch (error) {
            if (!control.signal.aborted) setProblem(why(error));
        }
        setSent(null);
    };

    return (
        <section className='dbplus-box dbplus-import'>
            <h2 className='dbplus-heading'>{t('import')}</h2>
            <p className='dbplus-help'>{t(sql ? 'import_text' : `import_${base.kind}`, { size: bytesToString(limits.import) })}</p>
            <label className='dbplus-drop' data-over={over || undefined} onDragOver={(event) => (event.preventDefault(), setOver(true))} onDragLeave={() => setOver(false)} onDrop={drop}>
                <input ref={field} type='file' className='dbplus:sr-only' accept={sql ? '.sql,.gz' : base.kind === 'mongo' ? '.archive,.json,.jsonl,.ndjson,.gz' : '.redis,.txt,.gz'} disabled={going} onChange={(event) => take(event.target.files?.[0])} />
                {file ? (
                    <>
                        <bdi className='dbplus-drop-name'>{file.name}</bdi>
                        <bdi className='dbplus-size' dir='ltr'>
                            {bytesToString(file.size)}
                        </bdi>
                    </>
                ) : (
                    <span>{t('choose_file')}</span>
                )}
            </label>
            {problem && (
                <div role='alert'>
                    <Alert type='danger'>{problem}</Alert>
                </div>
            )}
            {lines && !problem && (
                <div>
                    <Label htmlFor='dbplus-into'>{t('into_collection')}</Label>
                    <Input id='dbplus-into' dir='ltr' spellCheck={false} autoCapitalize='off' disabled={going} value={into} onChange={(event) => setInto(event.target.value)} />
                </div>
            )}
            {file && !problem && !going && sql && <Finds found={found} tables={tables} />}
            {going && file && <ProgressBar value={Math.floor((sent / file.size) * 100)} tone='accent' label={t('sending')} />}
            <div className='dbplus-foot'>
                {going ? (
                    <Button type='button' color='grey' isSecondary onClick={() => stop.current?.abort()}>
                        {t('stop')}
                    </Button>
                ) : (
                    <Button type='button' disabled={!file || !!problem || working} onClick={() => void go()}>
                        {t('import')}
                    </Button>
                )}
                {going && <span className='dbplus-help'>{t('sending')}</span>}
            </div>
        </section>
    );
}

const NAMED = 8;
/** What the chosen file does to the tables that are here already, said before it begins. */
function Finds({ found, tables }: { found: Seen | null | undefined; tables: string[] | undefined }) {
    const { t, locale } = useWords();
    if (found === undefined || !tables) return <p className='dbplus-help'>{t('file_looking')}</p>;
    const here = (names?: Set<string>) => tables.filter((name) => names?.has(name));
    const stops = here(found?.builds);
    const replaces = here(found?.replaces);
    const deletes = here(found?.deletes).filter((name) => !replaces.includes(name));
    const adds = here(found?.writes).filter((name) => ![...stops, ...replaces, ...deletes].includes(name));
    const names = (all: string[]) => listed([...all.slice(0, NAMED), ...(all.length > NAMED ? [t('and_more', { count: count(all.length - NAMED, locale) })] : [])], locale);
    const some = stops.length + replaces.length + deletes.length + adds.length > 0;
    const blind = !found || found.hidden || !tables.length || !(found.builds.size + found.replaces.size + found.deletes.size + found.writes.size);
    return (
        <div className='dbplus-finds dbplus-rise' role='status'>
            {stops.length > 0 && <p data-weight>{t('file_stops', { names: names(stops) })}</p>}
            {replaces.length > 0 && <p data-weight>{t('file_replaces', { names: names(replaces) })}</p>}
            {deletes.length > 0 && <p data-weight>{t('file_deletes', { names: names(deletes) })}</p>}
            {adds.length > 0 && <p>{t('file_adds', { names: names(adds) })}</p>}
            {blind ? <p>{t('file_unknown')}</p> : !some && <p>{t('file_new')}</p>}
            {found?.part && <p>{t('file_part', { size: bytesToString(LOOKED) })}</p>}
        </div>
    );
}

function Export({ base, working }: { base: Base; working: boolean }) {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t } = useWords();
    const sql = base.kind === 'mysql' || base.kind === 'postgres';
    const { data } = useTables(uuid, base.id, sql);
    const { data: mongo } = useOf<{ collections: { name: string; view: boolean }[] }>(uuid, base.id, 'collections', {}, { on: base.kind === 'mongo' });
    const forms = { mysql: ['sql', 'csv'], postgres: ['sql', 'csv'], mongo: ['sql', 'json'], redis: ['sql'] } as const;
    const [form, setForm] = useState<'sql' | 'csv' | 'json'>('sql');
    const [what, setWhat] = useState<'both' | 'structure' | 'data'>('both');
    const [aim, setAim] = useState<'excel' | 'import'>('excel');
    const [gz, setGz] = useState(true);
    const [some, setSome] = useState(false);
    const [picked, setPicked] = useState<ReadonlySet<string>>(new Set());
    const [waits, setWaits] = useState(false);
    const names = (sql ? data?.tables.filter((one) => one.type !== 'SEQUENCE').map((one) => one.name) : mongo?.collections.map((one) => one.name)) ?? [];
    const chosen = names.filter((name) => picked.has(name));

    const go = async () => {
        setWaits(true);
        try {
            await http.post(`${address(uuid, base.id)}/export`, { tables: some ? chosen : null, form, what: form === 'sql' ? what : 'data', for: aim, gz });
            await queryClient.invalidateQueries({ queryKey: ['dbplus', uuid, base.id, 'tasks'] });
        } catch (error) {
            toast.error(why(error));
        }
        setWaits(false);
    };
    return (
        <section className='dbplus-box dbplus-export'>
            <h2 className='dbplus-heading'>{t('export')}</h2>
            <p className='dbplus-help'>{t(sql ? (form === 'sql' ? 'export_sql' : 'export_csv') : form === 'json' ? 'export_json' : `export_${base.kind}`)}</p>
            <div className='dbplus-choices'>
                <div>
                    <Label htmlFor='dbplus-form'>{t('format')}</Label>
                    <Select id='dbplus-form' value={form} options={forms[base.kind].map((value) => ({ value, label: value === 'sql' ? { mysql: 'SQL', postgres: 'SQL', mongo: 'mongodump', redis: 'redis-cli' }[base.kind] : value.toUpperCase() }))} onChange={(value) => setForm(value as typeof form)} />
                </div>
                {form === 'csv' && (
                    <div>
                        <Label htmlFor='dbplus-aim'>{t('purpose')}</Label>
                        <Select id='dbplus-aim' value={aim} options={(['excel', 'import'] as const).map((value) => ({ value, label: t(`for_${value}`) }))} onChange={(value) => setAim(value as typeof aim)} />
                    </div>
                )}
                {form === 'sql' && sql && (
                    <div>
                        <Label htmlFor='dbplus-what'>{t('what')}</Label>
                        <Select id='dbplus-what' value={what} options={(['both', 'structure', 'data'] as const).map((value) => ({ value, label: t(`what_${value}`) }))} onChange={(value) => setWhat(value as typeof what)} />
                    </div>
                )}
                {base.kind !== 'redis' && <div>
                    <Label htmlFor='dbplus-some'>{t(sql ? 'tab_tables' : 'tab_collections')}</Label>
                    <Select id='dbplus-some' value={some ? 'some' : 'all'} options={[{ value: 'all', label: t(sql ? 'all_tables' : 'all_collections') }, { value: 'some', label: t(sql ? 'some_tables' : 'some_collections') }]} onChange={(value) => setSome(value === 'some')} />
                </div>}
            </div>
            {form === 'csv' && <p className='dbplus-help'>{t(`for_${aim}_text`)}</p>}
            {some && (
                <ul className='dbplus-picks dbplus-rise' aria-label={t('some_tables')}>
                    {names.map((name) => (
                        <li key={name}>
                            <label className='dbplus-check'>
                                <Checkbox
                                    checked={picked.has(name)}
                                    onChange={(on) => {
                                        const next = new Set(picked);
                                        if (on) next.add(name);
                                        else next.delete(name);
                                        setPicked(next);
                                    }}
                                />
                                <bdi>{name}</bdi>
                            </label>
                        </li>
                    ))}
                </ul>
            )}
            <label className='dbplus-check'>
                <Checkbox checked={gz} onChange={setGz} />
                {t('pack')}
            </label>
            <div className='dbplus-foot'>
                <Button type='button' isLoading={waits} disabled={working || (base.kind !== 'redis' && !names.length) || (some && !chosen.length)} onClick={() => void go()}>
                    {t('export')}
                </Button>
            </div>
        </section>
    );
}
