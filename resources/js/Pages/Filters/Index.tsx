import { FormEvent, useEffect, useRef, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { ListFilter, Lock, Play, Save, Trash2, Users } from 'lucide-react';
import { toast } from 'sonner';
import AppLayout from '@/Layouts/AppLayout';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import {
    AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { FilterBuilder } from '@/components/filters/FilterBuilder';
import { IssueTable } from '@/components/filters/IssueTable';
import { QueryInput } from '@/components/filters/QueryInput';
import { tint } from '@/components/tone';
import { printQuery } from '@/lib/filters/print';
import { cn } from '@/lib/utils';
import type { FilterBuilderState, FilterLanguage, IssueRow, PageProps, SavedFilterSummary } from '@/types';

interface Props extends PageProps {
    workspace: { id: number; name: string; slug: string };
    /** The query as it was asked (the URL's, the saved filter's or a starter's). */
    query: string;
    page: number;
    perPage: number;
    error: { message: string; position: number } | null;
    result: { rows: IssueRow[]; total: number; warnings: string[]; canonical: string; simple: FilterBuilderState | null };
    active: SavedFilterSummary | null;
    starter: string | null;
    saved: SavedFilterSummary[];
    starters: { key: string; name: string; query: string }[];
    language: FilterLanguage;
    options: Record<string, string[]>;
}

const FILTERS_COLOR = '#7C3AED';
const RAIL_ROW = 'flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-sm transition-colors';
const RAIL_LABEL = 'mb-1 px-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground';
type Mode = 'basic' | 'text';

/**
 * Filters (v1.56.0): search the issues of the workspace — with rows of conditions or with a query in the
 * filter language, two views of the same thing — and keep a search as a saved filter.
 */
export default function FiltersIndex({ workspace, query, page, perPage, error, result, active, starter, saved, starters, language, options }: Props) {
    const [text, setText] = useState(query);
    const [mode, setMode] = useState<Mode>(result.simple && !error ? 'basic' : 'text');
    const [builder, setBuilder] = useState<FilterBuilderState>(result.simple ?? { match: 'all', clauses: [], order: [] });
    const [saving, setSaving] = useState<'new' | 'update' | null>(null);
    const [deleting, setDeleting] = useState(false);
    /** The query this page last asked for: an answer to it must not reset what was typed since. */
    const asked = useRef(query);
    const timer = useRef<number>();
    /** While the rows are being edited they are the truth: the server's reading of an earlier state must not overwrite them. */
    const fromBuilder = useRef(false);

    const url = (q: string, pageNumber = 1) => route('filters.index', {
        workspace: workspace.slug,
        ...(active ? { filter: active.uuid } : {}),
        ...(starter && !active ? { starter } : {}),
        q,
        ...(pageNumber > 1 ? { page: pageNumber } : {}),
    });

    const run = (q: string) => {
        window.clearTimeout(timer.current);
        asked.current = q.trim(); // the server answers with the trimmed text
        router.get(url(q), {}, { preserveState: true, preserveScroll: true, replace: true });
    };

    // Another filter was opened (a rail link, a save): take its query. Our own answers leave the editors alone.
    useEffect(() => {
        if (query === asked.current) return;
        asked.current = query;
        fromBuilder.current = false;
        setText(query);
    }, [query]);
    // The server's reading of the query feeds the builder (when the builder can show it at all).
    useEffect(() => {
        if (fromBuilder.current) return;
        if (result.simple) setBuilder(result.simple);
        else if (!error) setMode('text');
        // the rows change when the server has read another query
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [result.canonical, error?.message]);
    useEffect(() => () => window.clearTimeout(timer.current), []);
    // a click that leaves this view (a rail link, the sidebar) wins over a search still waiting in the timer
    useEffect(() => router.on('start', () => window.clearTimeout(timer.current)), []);

    const onBuilderChange = (next: FilterBuilderState) => {
        fromBuilder.current = true;
        setBuilder(next);
        const q = printQuery(next, language);
        setText(q);
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => run(q), 400);
    };

    const runText = () => {
        fromBuilder.current = false;
        run(text);
    };

    const changed = active !== null && text.trim() !== active.query.trim();
    const pages = Math.max(1, Math.ceil(result.total / perPage));
    const title = active?.name ?? starters.find((s) => s.key === starter)?.name ?? 'Search issues';

    const destroy = () => {
        if (!active) return;
        router.delete(route('filters.destroy', [workspace.slug, active.uuid]), {
            onSuccess: () => toast.success('Filter deleted'),
            onError: () => toast.error('The filter could not be deleted.'),
            onFinish: () => setDeleting(false),
        });
    };

    const mine = saved.filter((f) => f.mine);
    const shared = saved.filter((f) => !f.mine);

    return (
        <AppLayout>
            <Head title="Filters" />
            <div className="min-h-full bg-card px-6 pb-16 pt-10 md:px-10 xl:px-14">
                <div className="flex min-w-0 items-start gap-4">
                    <span className="flex size-12 shrink-0 items-center justify-center rounded-xl" style={{ background: tint(FILTERS_COLOR, 16), color: FILTERS_COLOR }} aria-hidden="true">
                        <ListFilter className="size-6" />
                    </span>
                    <div className="min-w-0">
                        <h1 className="text-[28px] font-semibold leading-tight tracking-tight">Filters</h1>
                        <p className="mt-1 text-sm text-muted-foreground">Search the issues of every project you can open, and keep a search to show it on your dashboard.</p>
                    </div>
                </div>

                <div className="mt-8 grid gap-x-10 gap-y-8 lg:grid-cols-[230px_minmax(0,1fr)]">
                    <nav aria-label="Filters" className="space-y-6">
                        <div>
                            <h2 className={RAIL_LABEL}>Ready-made</h2>
                            <ul className="space-y-0.5">
                                {starters.map((s) => (
                                    <li key={s.key}>
                                        <RailLink href={route('filters.index', { workspace: workspace.slug, starter: s.key })} current={!active && starter === s.key}>{s.name}</RailLink>
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <div>
                            <h2 className={RAIL_LABEL}>My filters</h2>
                            {mine.length === 0
                                ? <p className="px-2 py-1 text-sm text-muted-foreground">None yet. Search, then “Save as”.</p>
                                : <ul className="space-y-0.5" aria-label="My filters">{mine.map((f) => <li key={f.uuid}><SavedLink filter={f} workspace={workspace} current={active?.uuid === f.uuid} /></li>)}</ul>}
                        </div>
                        {shared.length > 0 && (
                            <div>
                                <h2 className={RAIL_LABEL}>Shared with the workspace</h2>
                                <ul className="space-y-0.5" aria-label="Shared filters">{shared.map((f) => <li key={f.uuid}><SavedLink filter={f} workspace={workspace} current={active?.uuid === f.uuid} /></li>)}</ul>
                            </div>
                        )}
                    </nav>

                    <section aria-label={title} className="min-w-0">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div className="min-w-0">
                                <h2 className="truncate text-lg font-semibold tracking-tight">{title}{changed && <span className="ml-2 text-sm font-normal text-muted-foreground">(changed)</span>}</h2>
                                {active && (
                                    <p className="mt-0.5 flex items-center gap-1.5 text-sm text-muted-foreground">
                                        {active.visibility === 'workspace' ? <><Users className="size-3.5" />Shared with {workspace.name}{!active.mine && active.owner ? ` · by ${active.owner.name}` : ''}</> : <><Lock className="size-3.5" />Only you</>}
                                    </p>
                                )}
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <div role="tablist" aria-label="How to edit" className="flex rounded-md border border-border p-0.5 text-sm">
                                    {(['basic', 'text'] as Mode[]).map((m) => (
                                        <button
                                            key={m} type="button" role="tab" aria-selected={mode === m}
                                            // the rows show the query as it was last run: not available for one that cannot be
                                            // shown as rows, has a mistake, or was typed and not run yet
                                            disabled={m === 'basic' && (result.simple === null || error !== null || text.trim() !== query.trim())}
                                            title={m === 'basic' && result.simple === null ? 'This query uses brackets or NOT: edit it as text.' : m === 'basic' && text.trim() !== query.trim() ? 'Run the query first.' : undefined}
                                            onClick={() => setMode(m)}
                                            className={cn('rounded px-2.5 py-1 font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-50', mode === m ? 'bg-muted text-foreground' : 'text-muted-foreground hover:text-foreground')}
                                        >
                                            {m === 'basic' ? 'Basic' : 'Query'}
                                        </button>
                                    ))}
                                </div>
                                {active?.can.update && changed && !error && (
                                    <Button size="sm" variant="outline" className="h-8 gap-1.5" onClick={() => setSaving('update')}><Save className="size-3.5" />Save</Button>
                                )}
                                <Button size="sm" variant="outline" className="h-8 gap-1.5" disabled={error !== null} onClick={() => setSaving('new')}><Save className="size-3.5" />Save as</Button>
                                {active?.can.update && (
                                    <Button size="icon" variant="ghost" className="size-8 text-muted-foreground hover:text-destructive" aria-label="Delete this filter" onClick={() => setDeleting(true)}><Trash2 className="size-4" /></Button>
                                )}
                            </div>
                        </div>

                        <div className="mt-4 rounded-lg border border-border p-3">
                            {mode === 'basic' ? (
                                <FilterBuilder state={builder} onChange={onBuilderChange} language={language} options={options} />
                            ) : (
                                <div className="flex items-start gap-2">
                                    <div className="min-w-0 flex-1">
                                        <QueryInput value={text} onChange={setText} onRun={runText} language={language} options={options} invalid={error !== null} />
                                    </div>
                                    <Button size="sm" className="h-9 gap-1.5" onClick={runText}><Play className="size-3.5" />Search</Button>
                                </div>
                            )}
                            {mode === 'basic' && text !== '' && (
                                <p className="mt-3 truncate border-t border-border pt-2 font-mono text-xs text-muted-foreground" title={text}>{text}</p>
                            )}
                        </div>

                        {error && (
                            <div role="alert" className="mt-3 rounded-lg border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm">
                                <p className="font-medium text-destructive">{error.message}</p>
                                {/* the position counts characters (an emoji is one), so the text is cut by characters too */}
                                <p className="mt-1 overflow-x-auto whitespace-pre font-mono text-xs text-muted-foreground">
                                    {Array.from(query).slice(0, error.position).join('')}
                                    <mark className="rounded bg-destructive/20 px-0.5 text-foreground">{Array.from(query)[error.position] ?? '␣'}</mark>
                                    {Array.from(query).slice(error.position + 1).join('')}
                                </p>
                            </div>
                        )}
                        {result.warnings.length > 0 && (
                            <ul role="status" className="mt-3 space-y-0.5 rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm text-muted-foreground">
                                {result.warnings.map((warning) => <li key={warning}>{warning}</li>)}
                            </ul>
                        )}

                        {!error && (
                            <>
                                <p className="mt-5 text-sm text-muted-foreground" role="status">
                                    {result.total === 0 ? 'No issues match.' : result.total === 1 ? '1 issue' : `${result.total.toLocaleString()} issues`}
                                    {pages > 1 && ` · page ${page} of ${pages}`}
                                </p>
                                {result.rows.length > 0 && <div className="mt-1"><IssueTable rows={result.rows} /></div>}
                                {pages > 1 && (
                                    <div className="mt-6 flex justify-between">
                                        {page > 1 ? <Link href={url(query, page - 1)} preserveState className="text-sm font-medium text-foreground/70 hover:text-foreground">← Previous</Link> : <span />}
                                        {page < pages ? <Link href={url(query, page + 1)} preserveState className="text-sm font-medium text-foreground/70 hover:text-foreground">Next →</Link> : <span />}
                                    </div>
                                )}
                            </>
                        )}
                    </section>
                </div>
            </div>

            <SaveDialog mode={saving} onClose={() => setSaving(null)} workspace={workspace} active={active} query={text} />

            <AlertDialog open={deleting} onOpenChange={setDeleting}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete “{active?.name}”?</AlertDialogTitle>
                        <AlertDialogDescription>
                            Dashboard widgets that show this filter will ask for another one.{active?.visibility === 'workspace' ? ' It is shared: it disappears for everyone.' : ''}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction onClick={destroy} className="bg-destructive text-destructive-foreground hover:bg-destructive/90">Delete filter</AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}

function RailLink({ href, current, children }: { href: string; current: boolean; children: React.ReactNode }) {
    return (
        <Link href={href} aria-current={current ? 'page' : undefined} className={cn(RAIL_ROW, current ? 'bg-muted font-medium text-foreground' : 'text-foreground/80 hover:bg-muted/60 hover:text-foreground')}>
            {children}
        </Link>
    );
}

function SavedLink({ filter, workspace, current }: { filter: SavedFilterSummary; workspace: { slug: string }; current: boolean }) {
    return (
        <RailLink href={route('filters.index', { workspace: workspace.slug, filter: filter.uuid })} current={current}>
            <span className="truncate">{filter.name}</span>
            {filter.visibility === 'workspace' && <Users className="ml-auto size-3 shrink-0 text-muted-foreground" aria-label="Shared" />}
        </RailLink>
    );
}

function SaveDialog({ mode, onClose, workspace, active, query }: { mode: 'new' | 'update' | null; onClose: () => void; workspace: { slug: string; name: string }; active: SavedFilterSummary | null; query: string }) {
    const form = useForm<{ name: string; query: string; visibility: 'private' | 'workspace' }>({ name: '', query: '', visibility: 'private' });

    useEffect(() => {
        if (mode === null) return;
        form.clearErrors();
        form.setData({ name: mode === 'update' && active ? active.name : '', query, visibility: mode === 'update' && active ? active.visibility : 'private' });
        // only when the dialog opens
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [mode]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { onSuccess: () => { toast.success('Filter saved'); onClose(); } };
        if (mode === 'update' && active) form.put(route('filters.update', [workspace.slug, active.uuid]), options);
        else form.post(route('filters.store', workspace.slug), options);
    };

    return (
        <Dialog open={mode !== null} onOpenChange={(open) => { if (!open) onClose(); }}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={submit} className="space-y-5">
                    <DialogHeader>
                        <DialogTitle>{mode === 'update' ? 'Save filter' : 'Save as a new filter'}</DialogTitle>
                        <DialogDescription>A saved filter keeps the question, not the answer: it always shows what matches now.</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1.5">
                        <Label htmlFor="filter-name">Name</Label>
                        <Input id="filter-name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} placeholder="My open bugs" maxLength={120} autoFocus required />
                        {form.errors.name && <p className="text-sm text-destructive">{form.errors.name}</p>}
                        {form.errors.query && <p className="text-sm text-destructive">{form.errors.query}</p>}
                    </div>
                    <fieldset className="space-y-2">
                        <legend className="text-sm font-medium">Who can use it</legend>
                        {([['private', 'Only me', 'Nobody else sees this filter.'], ['workspace', `Everyone in ${workspace.name}`, 'Each person gets the issues they themselves may open.']] as const).map(([value, title, hint]) => (
                            <label key={value} className={cn('flex cursor-pointer items-start gap-3 rounded-lg border p-3 transition-colors', form.data.visibility === value ? 'border-foreground/60 bg-muted/50' : 'border-border hover:bg-muted/40')}>
                                <input type="radio" name="visibility" value={value} checked={form.data.visibility === value} onChange={() => form.setData('visibility', value)} className="mt-1" />
                                <span><span className="block text-sm font-medium">{title}</span><span className="block text-sm text-muted-foreground">{hint}</span></span>
                            </label>
                        ))}
                    </fieldset>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>Cancel</Button>
                        <Button type="submit" disabled={form.processing || form.data.name.trim() === ''}>Save filter</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
