import { FormEvent, useEffect, useRef, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Archive, ArchiveRestore, ArrowRight, ExternalLink, Lightbulb, Link2, Lock, MessageSquareQuote, Pencil, Search, Shapes, Sparkles, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import AppLayout from '@/Layouts/AppLayout';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import {
    AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { ConvertCaptureDialog } from '@/components/captures/ConvertCaptureDialog';
import { DetailRow, LINE_FIELD, QUIET_FIELD, openQuickCapture } from '@/components/captures/QuickCaptureDialog';
import { CAPTURE_TYPES, captureTypeLabel, capturedAgo } from '@/lib/captures';
import { cn } from '@/lib/utils';
import { tint } from '@/components/tone';
import type { Capture, CaptureState, CaptureType, PageProps } from '@/types';

interface Props extends PageProps {
    captures: Capture[];
    state: CaptureState;
    search: string;
    counts: Record<CaptureState, number>;
    pagination: { next: string | null; prev: string | null };
}

const STATES: { key: CaptureState; label: string }[] = [
    { key: 'inbox', label: 'Inbox' },
    { key: 'processed', label: 'Processed' },
    { key: 'archived', label: 'Archived' },
];

/** The colour of what a capture is meant to become; grey while that is still open. */
const TYPE_COLORS: Record<CaptureType, string> = { issue: '#0E83DC', task: '#4F9A2E', page: '#D97706', bookmark: '#DB2777', snippet: '#7C3AED' };
const UNSORTED = '#64748B';
const CAPTURE_COLOR = '#D97706';

const ACTION_OPTIONS = { preserveScroll: true, preserveState: true } as const;

/** Quick capture (BRAI-70): the private capture inbox. */
export default function CapturesIndex({ captures, state, search, counts, pagination }: Props) {
    const [query, setQuery] = useState(search);
    const [converting, setConverting] = useState<Capture | null>(null);
    const [editing, setEditing] = useState<Capture | null>(null);
    const [deleting, setDeleting] = useState<Capture | null>(null);
    const firstRender = useRef(true);

    // Debounced search, kept in the URL.
    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        const timer = window.setTimeout(() => {
            router.get(route('captures.index'), { state, ...(query.trim() ? { q: query.trim() } : {}) }, { preserveState: true, preserveScroll: true, replace: true });
        }, 300);
        return () => window.clearTimeout(timer);
        // only the typed query triggers a search; the state tab is a link
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [query]);

    const act = (name: 'captures.archive' | 'captures.restore', capture: Capture, done: string) =>
        router.post(route(name, capture.id), {}, {
            ...ACTION_OPTIONS,
            onSuccess: () => toast.success(done),
            onError: () => toast.error('Could not update the capture.'),
        });

    const destroy = () => {
        if (!deleting) return;
        router.delete(route('captures.destroy', deleting.id), {
            ...ACTION_OPTIONS,
            onSuccess: () => toast.success('Capture deleted'),
            onError: () => toast.error('Could not delete the capture.'),
            onFinish: () => setDeleting(null),
        });
    };

    return (
        <AppLayout>
            <Head title="Captures" />
            {/* A plain white page across the full width (no colour in the backgrounds here); captures are note cards, as many per row as fit */}
            <div className="min-h-full bg-card px-6 pb-16 pt-10 md:px-10 xl:px-14">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex min-w-0 items-start gap-4">
                        <span className="flex size-12 shrink-0 items-center justify-center rounded-xl" style={{ background: tint(CAPTURE_COLOR, 18), color: CAPTURE_COLOR }} aria-hidden="true">
                            <Lightbulb className="size-6" />
                        </span>
                        <div className="min-w-0">
                            <h1 className="text-[28px] font-semibold leading-tight tracking-tight">Captures</h1>
                            <p className="mt-1 flex flex-wrap items-center gap-1.5 text-sm text-muted-foreground">
                                <Lock className="h-3.5 w-3.5" />
                                Your private inbox — only you can see it. Press
                                <kbd className="rounded border bg-card px-1 font-mono text-[11px]">C</kbd>
                                anywhere to capture.
                            </p>
                        </div>
                    </div>
                    <Button size="sm" className="h-8 gap-1.5" onClick={openQuickCapture}>
                        <Lightbulb className="size-3.5" />
                        New capture
                    </Button>
                </div>

                <div className="mt-8 flex flex-col-reverse gap-3 border-b border-border sm:flex-row sm:items-end sm:justify-between">
                    <nav aria-label="Capture lists" className="flex gap-6">
                        {STATES.map((s) => (
                            <Link
                                key={s.key}
                                href={route('captures.index', { state: s.key, ...(search ? { q: search } : {}) })}
                                preserveScroll
                                aria-current={state === s.key ? 'page' : undefined}
                                className={cn(
                                    '-mb-px flex items-center gap-1.5 border-b-2 pb-2.5 pt-1 text-sm font-medium transition-colors',
                                    state === s.key ? 'border-foreground text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {s.label}
                                <span className="text-xs tabular-nums text-muted-foreground">{counts[s.key]}</span>
                            </Link>
                        ))}
                    </nav>
                    <div className="relative sm:mb-2 sm:w-72">
                        <Search className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            type="search"
                            aria-label="Search captures"
                            placeholder="Search captures…"
                            className="h-8 bg-card pl-8"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                        />
                    </div>
                </div>

                {captures.length === 0 ? (
                    <EmptyState state={state} searching={search !== ''} />
                ) : (
                    <ul className="mt-6 grid gap-4 [grid-template-columns:repeat(auto-fill,minmax(min(100%,340px),1fr))]">
                        {captures.map((capture) => (
                            <CaptureRow
                                key={capture.id}
                                capture={capture}
                                onConvert={() => setConverting(capture)}
                                onEdit={() => setEditing(capture)}
                                onArchive={() => act('captures.archive', capture, 'Capture archived')}
                                onRestore={() => act('captures.restore', capture, 'Capture restored')}
                                onDelete={() => setDeleting(capture)}
                            />
                        ))}
                    </ul>
                )}

                {(pagination.prev || pagination.next) && (
                    <div className="mt-8 flex justify-between">
                        {pagination.prev ? <Link href={pagination.prev} className="text-sm font-medium text-foreground/70 hover:text-foreground">← Newer</Link> : <span />}
                        {pagination.next ? <Link href={pagination.next} className="text-sm font-medium text-foreground/70 hover:text-foreground">Older →</Link> : <span />}
                    </div>
                )}
            </div>

            <ConvertCaptureDialog
                capture={converting}
                open={converting !== null}
                onOpenChange={(open) => { if (!open) setConverting(null); }}
                onConverted={() => router.reload({ only: ['captures', 'counts', 'captureInboxCount'] })}
            />
            <EditCaptureDialog capture={editing} onClose={() => setEditing(null)} />
            <AlertDialog open={deleting !== null} onOpenChange={(open) => { if (!open) setDeleting(null); }}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete this capture?</AlertDialogTitle>
                        <AlertDialogDescription>It is removed for good. Content you already created from it stays.</AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction onClick={destroy} className="bg-destructive text-destructive-foreground hover:bg-destructive/90">Delete</AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}

function CaptureRow({ capture, onConvert, onEdit, onArchive, onRestore, onDelete }: {
    capture: Capture;
    onConvert: () => void;
    onEdit: () => void;
    onArchive: () => void;
    onRestore: () => void;
    onDelete: () => void;
}) {
    const firstLine = capture.text.split('\n')[0].slice(0, 80);
    const color = capture.intended_type ? TYPE_COLORS[capture.intended_type] : UNSORTED;
    const iconButton = 'size-8 text-muted-foreground hover:bg-muted hover:text-foreground';

    return (
        <li className="min-w-0">
            {/* a plain note card; only its type label carries the colour of what it is meant to become */}
            <article
                aria-label={`Capture: ${firstLine}`}
                className="flex h-full flex-col rounded-lg border border-border bg-card p-4 transition-colors hover:border-foreground/25"
            >
                <p className="line-clamp-6 whitespace-pre-wrap break-words text-[15px] leading-relaxed text-foreground">{capture.text}</p>
                {capture.url && (
                    <a
                        href={capture.url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="mt-2 inline-flex max-w-full items-center gap-1 text-sm text-primary hover:underline"
                    >
                        <ExternalLink className="h-3.5 w-3.5 shrink-0" />
                        <span className="truncate">{capture.url}</span>
                    </a>
                )}

                {capture.target && (
                    <div className="mt-3 flex items-center gap-2 rounded-md bg-green-500/10 px-2.5 py-1.5 text-sm text-green-800 dark:text-green-200">
                        <ArrowRight className="h-4 w-4 shrink-0" />
                        {capture.target.available && capture.target.url ? (
                            <a href={capture.target.url} className="min-w-0 truncate font-medium hover:underline">
                                {captureTypeLabel(capture.target.type)}: {capture.target.title}
                            </a>
                        ) : (
                            <span className="min-w-0 truncate">
                                {captureTypeLabel(capture.target.type)}: {capture.target.title || 'created content'} (no longer available)
                            </span>
                        )}
                        <span className="hidden min-w-0 truncate text-xs opacity-70 2xl:inline">{capture.target.breadcrumb}</span>
                    </div>
                )}

                <div className="mt-auto flex flex-wrap items-center gap-x-2 gap-y-1 pt-4 text-xs text-muted-foreground">
                    {capture.intended_type && (
                        <span className="rounded-full px-2 py-0.5 font-medium" style={{ background: tint(color, 14), color }}>{captureTypeLabel(capture.intended_type)}</span>
                    )}
                    {capture.source && <span className="max-w-[14rem] truncate">from {capture.source}</span>}
                    <time dateTime={capture.captured_at ?? undefined} title={capture.captured_at ? new Date(capture.captured_at).toLocaleString() : undefined}>
                        {capturedAgo(capture.captured_at)}
                    </time>
                </div>

                <div className="-mx-1 -mb-1 mt-2 flex items-center gap-0.5">
                    {capture.state === 'inbox' && (
                        <Button size="sm" variant="outline" className="ml-1 mr-auto h-8 gap-1.5" onClick={onConvert}>
                            <Sparkles className="size-3.5" />
                            Organize
                        </Button>
                    )}
                    <span className="ml-auto" />
                    <Button size="icon" variant="ghost" className={iconButton} onClick={onEdit} aria-label="Edit capture" title="Edit">
                        <Pencil className="h-4 w-4" />
                    </Button>
                    {capture.state === 'archived' ? (
                        <>
                            <Button size="icon" variant="ghost" className={iconButton} onClick={onRestore} aria-label="Restore" title="Restore">
                                <ArchiveRestore className="h-4 w-4" />
                            </Button>
                            <Button size="icon" variant="ghost" onClick={onDelete} aria-label="Delete capture" title="Delete" className="size-8 text-destructive hover:bg-destructive/10 hover:text-destructive">
                                <Trash2 className="h-4 w-4" />
                            </Button>
                        </>
                    ) : (
                        <Button size="icon" variant="ghost" className={iconButton} onClick={onArchive} aria-label="Archive" title="Archive">
                            <Archive className="h-4 w-4" />
                        </Button>
                    )}
                </div>
            </article>
        </li>
    );
}

type EditForm = { text: string; url: string; intended_type: CaptureType | ''; source: string };

function EditCaptureDialog({ capture, onClose }: { capture: Capture | null; onClose: () => void }) {
    const form = useForm<EditForm>({ text: '', url: '', intended_type: '', source: '' });

    useEffect(() => {
        if (!capture) return;
        form.setData({ text: capture.text, url: capture.url ?? '', intended_type: capture.intended_type ?? '', source: capture.source ?? '' });
        form.clearErrors();
        // reset only when another capture is opened
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [capture]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!capture) return;
        form.patch(route('captures.update', capture.id), {
            ...ACTION_OPTIONS,
            onSuccess: () => { toast.success('Capture updated'); onClose(); },
            onError: () => toast.error('Could not save the capture.'),
        });
    };

    return (
        <Dialog open={capture !== null} onOpenChange={(open) => { if (!open) onClose(); }}>
            {/* same look as Quick capture: light fill + bottom line on every field */}
            <DialogContent className="gap-0 overflow-hidden p-0 sm:max-w-xl">
                <DialogHeader className="space-y-1 px-6 pb-1 pt-5 text-left">
                    <DialogTitle className="text-base">Edit capture</DialogTitle>
                    <DialogDescription className="text-[13px]">Changes only this capture, never content created from it.</DialogDescription>
                </DialogHeader>
                <form onSubmit={submit}>
                    <div className="px-6 pb-3 pt-3">
                        <Label htmlFor="edit-capture-text" className="mb-1.5 block text-[13px] font-medium">Idea</Label>
                        <Textarea
                            id="edit-capture-text"
                            rows={6}
                            value={form.data.text}
                            onChange={(e) => form.setData('text', e.target.value)}
                            className={`min-h-[160px] px-3 py-2.5 text-[15px] leading-relaxed md:text-[15px] ${LINE_FIELD}`}
                        />
                        {form.errors.text && <p className="mt-1 text-sm text-destructive">{form.errors.text}</p>}
                    </div>
                    <div className="space-y-2 px-6 pb-5 pt-1">
                        <DetailRow icon={<Link2 />} label="Link" htmlFor="edit-capture-url" error={form.errors.url}>
                            <Input id="edit-capture-url" type="url" value={form.data.url} onChange={(e) => form.setData('url', e.target.value)} placeholder="https://…" className={QUIET_FIELD} />
                        </DetailRow>
                        <DetailRow icon={<Shapes />} label="Organize as" htmlFor="edit-capture-type">
                            <Select value={form.data.intended_type || 'none'} onValueChange={(v) => form.setData('intended_type', v === 'none' ? '' : (v as CaptureType))}>
                                <SelectTrigger id="edit-capture-type" aria-label="Organize as" className={QUIET_FIELD}><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">Not sure yet</SelectItem>
                                    {CAPTURE_TYPES.map((t) => <SelectItem key={t.value} value={t.value}>{t.label}</SelectItem>)}
                                </SelectContent>
                            </Select>
                        </DetailRow>
                        <DetailRow icon={<MessageSquareQuote />} label="Source" htmlFor="edit-capture-source" error={form.errors.source}>
                            <Input id="edit-capture-source" value={form.data.source} onChange={(e) => form.setData('source', e.target.value)} placeholder="e.g. Call with Ana, a Slack thread" className={QUIET_FIELD} />
                        </DetailRow>
                    </div>
                    <DialogFooter className="items-center gap-2 border-t border-border/70 bg-muted/30 px-6 py-3 sm:space-x-0">
                        <Button type="button" variant="ghost" size="sm" className="h-8" onClick={onClose}>Cancel</Button>
                        <Button type="submit" size="sm" className="h-8" disabled={form.processing}>Save</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function EmptyState({ state, searching }: { state: CaptureState; searching: boolean }) {
    const text = searching
        ? 'No captures match your search.'
        : state === 'inbox'
            ? 'Your inbox is empty. Capture an idea with the button above, the Capture button in the top bar, or press C.'
            : state === 'processed'
                ? 'Nothing organized yet. Captures you turn into content show up here with a link.'
                : 'No archived captures.';

    return (
        <div className="flex flex-col items-center gap-3 py-20 text-center">
            <span className="flex size-12 items-center justify-center rounded-xl" style={{ background: tint(CAPTURE_COLOR, 14), color: CAPTURE_COLOR }} aria-hidden="true">
                <Lightbulb className="size-6" />
            </span>
            <p className="max-w-sm text-sm text-muted-foreground">{text}</p>
        </div>
    );
}
