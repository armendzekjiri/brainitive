import { ChangeEvent, DragEvent, FormEvent, useEffect, useRef, useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Camera, ChevronDown, Files, Inbox, Lock, MoreHorizontal, Pencil, Plus, ScanText, Search, Trash2, Upload, UserPlus, Users, X } from 'lucide-react';
import { toast } from 'sonner';
import AppLayout from '@/Layouts/AppLayout';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import {
    AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { CollectionDialog } from '@/components/documents/CollectionDialog';
import { PeopleDialog } from '@/components/documents/PeopleDialog';
import { ScanDialog } from '@/components/documents/ScanDialog';
import {
    ColorSwatches, DOCUMENTS_COLOR, DOCUMENT_ACCEPT, DOCUMENT_TYPES, FileGlyph, TagChip, formatDay, formatMoment, formatSize, toastFlash, usePendingReload,
} from '@/components/documents/shared';
import { tint } from '@/components/tone';
import { cn } from '@/lib/utils';
import type { ArchiveDocument, DocumentCollectionPerson, DocumentCollectionSummary, DocumentTagSummary, PageProps } from '@/types';

interface Props extends PageProps {
    workspace: { id: number; name: string; slug: string };
    /** `in`: "inbox", a collection's uuid, or "" for everything. */
    filters: { in: string; tag: string; q: string };
    documents: ArchiveDocument[];
    pagination: { next: string | null; prev: string | null };
    collections: DocumentCollectionSummary[];
    tags: DocumentTagSummary[];
    counts: { inbox: number; all: number };
    people: DocumentCollectionPerson[] | null;
    members: { id: number; name: string; email: string }[] | null;
    can: { create: boolean; upload: boolean; manageTags: boolean };
    reading: { pdf: boolean; ocr: boolean; scanned_pdf: boolean };
    limits: { uploadKb: number; scanPages: number };
}

const MAX_FILES = 20;
const RAIL_ROW = 'flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-sm transition-colors';
const RAIL_LABEL = 'px-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground';

/** Documents (v1.56.0): the workspace's paperless archive — the inbox, collections, tags and the list. */
export default function DocumentsIndex({ workspace, filters, documents, pagination, collections, tags, counts, people, members, can, reading, limits }: Props) {
    const { canManageWorkspace = false } = usePage<PageProps>().props;
    const active = collections.find((c) => c.uuid === filters.in) ?? null;
    const manages = active?.access === 'manager';

    const [query, setQuery] = useState(filters.q);
    const [dragging, setDragging] = useState(false);
    /** "2 of 5" while files are being sent, one request each. */
    const [uploading, setUploading] = useState<string | null>(null);
    /** Below the `lg` breakpoint collections and tags are folded away, so the documents come first. */
    const [railOpen, setRailOpen] = useState(false);
    const [scanning, setScanning] = useState(false);
    const [collectionDialog, setCollectionDialog] = useState<{ open: boolean; edit: DocumentCollectionSummary | null }>({ open: false, edit: null });
    const [sharing, setSharing] = useState(false);
    const [deletingCollection, setDeletingCollection] = useState(false);
    const [editingTag, setEditingTag] = useState<DocumentTagSummary | null>(null);
    const [deletingTag, setDeletingTag] = useState<DocumentTagSummary | null>(null);
    const fileInput = useRef<HTMLInputElement>(null);
    const dragDepth = useRef(0);
    const firstRender = useRef(true);
    /** The query this page last asked for, to tell its own answers from someone else's change of `q`. */
    const sentQuery = useRef(filters.q);

    const link = (changes: Partial<Props['filters']>) => {
        const next = { ...filters, ...changes };
        return route('documents.index', {
            workspace: workspace.slug,
            ...(next.in ? { in: next.in } : {}),
            ...(next.tag ? { tag: next.tag } : {}),
            ...(next.q ? { q: next.q } : {}),
        });
    };

    // Debounced search, kept in the URL.
    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        const timer = window.setTimeout(() => {
            if (query.trim() === sentQuery.current) return;
            sentQuery.current = query.trim();
            router.get(link({ q: query.trim() }), {}, { preserveState: true, preserveScroll: true, replace: true });
        }, 300);
        return () => window.clearTimeout(timer);
        // only the typed query triggers a search; places and tags are links
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [query]);
    // Take the server's `q` only when it is not the answer to our own search (a redirect that drops it, say):
    // otherwise the answer to "inv" would overwrite the "invoice" typed meanwhile.
    useEffect(() => {
        if (filters.q === sentQuery.current) return;
        sentQuery.current = filters.q;
        setQuery(filters.q);
    }, [filters.q]);

    // While a document is still being read, look again every few seconds.
    usePendingReload(documents.some((d) => d.text_status === 'pending'), ['documents']);

    const targetName = active && can.upload ? `“${active.name}”` : 'your inbox';

    const upload = (list: FileList | File[] | null) => {
        const files = Array.from(list ?? []);
        if (files.length === 0 || uploading !== null) return;
        if (!can.upload) {
            toast.error('You cannot add documents here.');
            return;
        }
        if (files.length > MAX_FILES) {
            toast.error(`Add up to ${MAX_FILES} files at a time.`);
            return;
        }
        const wrongType = files.find((file) => file.type !== '' && !DOCUMENT_TYPES.includes(file.type));
        if (wrongType) {
            toast.error(`“${wrongType.name}” is not a PDF or a picture (JPEG, PNG, WebP).`);
            return;
        }
        const tooBig = files.find((file) => file.size > limits.uploadKb * 1024);
        if (tooBig) {
            toast.error(`“${tooBig.name}” is larger than ${formatSize(limits.uploadKb * 1024)}.`);
            return;
        }

        // One request per file: no request grows past the server's size limit, and one bad file does not stop the rest.
        const send = (file: File) => new Promise<{ ok: boolean; message: string | null }>((resolve) => {
            router.post(route('documents.store', workspace.slug), { files: [file], collection: active?.uuid ?? null }, {
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                onSuccess: (page) => resolve({ ok: true, message: (page.props as PageProps).flash?.success ?? null }),
                onError: (errors) => resolve({ ok: false, message: Object.values(errors)[0] ?? null }),
                onCancel: () => resolve({ ok: false, message: null }),
            });
        });
        void (async () => {
            let added = 0;
            let lastMessage: string | null = null;
            const failed: string[] = [];
            for (const [index, file] of files.entries()) {
                setUploading(files.length > 1 ? `${index + 1} of ${files.length}` : '');
                const result = await send(file);
                if (result.ok) {
                    added++;
                    lastMessage = result.message;
                } else {
                    failed.push(result.message ? `“${file.name}”: ${result.message}` : `“${file.name}” was not added.`);
                }
            }
            setUploading(null);
            if (added === 1) toast.success(lastMessage ?? 'Document added');
            else if (added > 1) toast.success(`${added} documents added`);
            failed.slice(0, 3).forEach((message) => toast.error(message));
        })();
    };

    const onPick = (event: ChangeEvent<HTMLInputElement>) => {
        upload(event.target.files);
        event.target.value = '';
    };

    const hasFiles = (event: DragEvent) => Array.from(event.dataTransfer?.types ?? []).includes('Files');
    const onDragEnter = (event: DragEvent) => {
        if (!hasFiles(event) || !can.upload) return;
        event.preventDefault();
        dragDepth.current += 1;
        setDragging(true);
    };
    const onDragLeave = (event: DragEvent) => {
        if (!hasFiles(event)) return;
        dragDepth.current = Math.max(0, dragDepth.current - 1);
        if (dragDepth.current === 0) setDragging(false);
    };
    const onDrop = (event: DragEvent) => {
        if (!hasFiles(event)) return;
        event.preventDefault();
        dragDepth.current = 0;
        setDragging(false);
        upload(event.dataTransfer.files);
    };

    const deleteCollection = () => {
        if (!active) return;
        router.delete(route('documents.collections.destroy', [workspace.slug, active.uuid]), {
            onSuccess: (page) => toastFlash(page, 'Collection deleted'),
            onError: () => toast.error('The collection could not be deleted.'),
            onFinish: () => setDeletingCollection(false),
        });
    };

    const deleteTag = () => {
        if (!deletingTag) return;
        const wasFilter = filters.tag === deletingTag.slug;
        router.delete(route('documents.tags.destroy', [workspace.slug, deletingTag.id]), {
            preserveScroll: true,
            onSuccess: (page) => {
                toastFlash(page, 'Tag deleted');
                if (wasFilter) router.get(link({ tag: '' }), {}, { replace: true });
            },
            onError: () => toast.error('The tag could not be deleted.'),
            onFinish: () => setDeletingTag(null),
        });
    };

    const heading = filters.in === 'inbox' ? 'Inbox' : active ? active.name : 'All documents';
    const activeTag = tags.find((tag) => tag.slug === filters.tag) ?? null;
    const filtered = filters.q !== '' || filters.tag !== '';

    return (
        <AppLayout>
            <Head title="Documents" />
            <div
                className="relative min-h-full bg-card px-6 pb-16 pt-10 md:px-10 xl:px-14"
                onDragEnter={onDragEnter}
                onDragOver={(event) => { if (hasFiles(event) && can.upload) event.preventDefault(); }}
                onDragLeave={onDragLeave}
                onDrop={onDrop}
            >
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex min-w-0 items-start gap-4">
                        <span className="flex size-12 shrink-0 items-center justify-center rounded-xl" style={{ background: tint(DOCUMENTS_COLOR, 16), color: DOCUMENTS_COLOR }} aria-hidden="true">
                            <ScanText className="size-6" />
                        </span>
                        <div className="min-w-0">
                            <h1 className="text-[28px] font-semibold leading-tight tracking-tight">Documents</h1>
                            <p className="mt-1 text-sm text-muted-foreground">Scan or upload paper and PDFs, sort them into collections, and find them by what they say.</p>
                        </div>
                    </div>
                    {can.upload && (
                        <div className="flex gap-2">
                            <input ref={fileInput} type="file" multiple accept={DOCUMENT_ACCEPT} className="hidden" onChange={onPick} data-testid="document-files" />
                            <Button size="sm" variant="outline" className="h-8 gap-1.5" onClick={() => setScanning(true)}>
                                <Camera className="size-3.5" />
                                Scan pages
                            </Button>
                            <Button size="sm" className="h-8 gap-1.5" onClick={() => fileInput.current?.click()} disabled={uploading !== null}>
                                <Upload className="size-3.5" />
                                {uploading !== null ? `Uploading ${uploading}`.trim() + '…' : 'Upload'}
                            </Button>
                        </div>
                    )}
                </div>

                {canManageWorkspace && !reading.pdf && !reading.ocr && (
                    <p className="mt-6 rounded-lg border border-border bg-muted/40 px-4 py-3 text-sm text-muted-foreground" role="note">
                        This server cannot read the text of documents yet, so they are found by title, sender and tags only.
                        Install <code className="font-mono text-[13px]">poppler-utils</code> and <code className="font-mono text-[13px]">tesseract-ocr</code> (the Docker image has them) to search inside them.
                    </p>
                )}

                <div className="mt-8 grid gap-x-10 gap-y-8 lg:grid-cols-[230px_minmax(0,1fr)]">
                    <nav aria-label="Places and tags" className="space-y-6">
                        <ul className="space-y-0.5">
                            <li>
                                <RailLink href={link({ in: 'inbox' })} current={filters.in === 'inbox'} count={counts.inbox}>
                                    <Inbox className="size-4 shrink-0 text-muted-foreground" />
                                    <span className="truncate">Inbox</span>
                                </RailLink>
                            </li>
                            <li>
                                <RailLink href={link({ in: '' })} current={filters.in === ''} count={counts.all}>
                                    <Files className="size-4 shrink-0 text-muted-foreground" />
                                    <span className="truncate">All documents</span>
                                </RailLink>
                            </li>
                        </ul>

                        <button
                            type="button"
                            aria-expanded={railOpen}
                            onClick={() => setRailOpen((open) => !open)}
                            className="flex w-full items-center justify-between rounded-md border border-border px-3 py-2 text-sm font-medium lg:hidden"
                        >
                            Collections and tags
                            <ChevronDown className={cn('size-4 text-muted-foreground transition-transform', railOpen && 'rotate-180')} />
                        </button>

                        <div className={cn(!railOpen && 'hidden lg:block')}>
                            <div className="mb-1 flex items-center justify-between">
                                <h2 className={RAIL_LABEL}>Collections</h2>
                                {can.create && (
                                    <button type="button" aria-label="New collection" onClick={() => setCollectionDialog({ open: true, edit: null })} className="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground">
                                        <Plus className="size-4" />
                                    </button>
                                )}
                            </div>
                            {collections.length === 0 ? (
                                <p className="px-2 py-1 text-sm text-muted-foreground">{can.create ? 'None yet. Make one for invoices, contracts, …' : 'None yet.'}</p>
                            ) : (
                                <ul className="space-y-0.5" aria-label="Collections">
                                    {collections.map((collection) => (
                                        <li key={collection.uuid}>
                                            <RailLink href={link({ in: collection.uuid })} current={filters.in === collection.uuid} count={collection.documents_count}>
                                                <span className="size-2.5 shrink-0 rounded-full" style={{ background: collection.color ?? '#64748B' }} aria-hidden="true" />
                                                <span className="truncate">{collection.name}</span>
                                                {collection.visibility === 'private' && <Lock className="size-3 shrink-0 text-muted-foreground" aria-label="Private" />}
                                            </RailLink>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>

                        {tags.length > 0 && (
                            <div className={cn(!railOpen && 'hidden lg:block')}>
                                <h2 className={cn(RAIL_LABEL, 'mb-1')}>Tags</h2>
                                <ul className="space-y-0.5" aria-label="Tags">
                                    {tags.map((tag) => (
                                        <li key={tag.id} className="group/tag relative">
                                            <RailLink href={link({ tag: filters.tag === tag.slug ? '' : tag.slug })} current={filters.tag === tag.slug} filter count={tag.documents_count ?? 0} countClassName={can.manageTags ? 'mr-6 lg:mr-0 lg:group-hover/tag:invisible lg:group-focus-within/tag:invisible' : undefined}>
                                                <span className="size-2.5 shrink-0 rounded-sm" style={{ background: tag.color }} aria-hidden="true" />
                                                <span className="truncate">{tag.name}</span>
                                            </RailLink>
                                            {can.manageTags && (
                                                <DropdownMenu>
                                                    <DropdownMenuTrigger asChild>
                                                        <button type="button" aria-label={`Tag ${tag.name}: more`} className="absolute right-1 top-1/2 -translate-y-1/2 rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:opacity-100 group-focus-within/tag:opacity-100 group-hover/tag:opacity-100 data-[state=open]:opacity-100 lg:opacity-0 [@media(hover:none)]:opacity-70">
                                                            <MoreHorizontal className="size-4" />
                                                        </button>
                                                    </DropdownMenuTrigger>
                                                    <DropdownMenuContent align="end">
                                                        <DropdownMenuItem onSelect={() => setEditingTag(tag)}><Pencil className="mr-2 size-4" />Rename</DropdownMenuItem>
                                                        <DropdownMenuItem onSelect={() => setDeletingTag(tag)} className="text-destructive focus:text-destructive"><Trash2 className="mr-2 size-4" />Delete</DropdownMenuItem>
                                                    </DropdownMenuContent>
                                                </DropdownMenu>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </nav>

                    <section aria-label={heading} className="min-w-0">
                        <div className="flex flex-wrap items-end justify-between gap-3 border-b border-border pb-3">
                            <div className="min-w-0">
                                <h2 className="flex items-center gap-2 text-lg font-semibold tracking-tight">
                                    {active && <span className="size-3 shrink-0 rounded-full" style={{ background: active.color ?? '#64748B' }} aria-hidden="true" />}
                                    <span className="truncate">{heading}</span>
                                </h2>
                                <p className="mt-0.5 flex flex-wrap items-center gap-1.5 text-sm text-muted-foreground">
                                    {filters.in === 'inbox' && <><Lock className="size-3.5" />Only you can see your inbox. File a document into a collection to share it.</>}
                                    {active && (active.visibility === 'private'
                                        ? <><Lock className="size-3.5" />Private{active.creator ? ` · by ${active.creator.name}` : ''}</>
                                        : <><Users className="size-3.5" />Everyone in {workspace.name}</>)}
                                    {active?.description && <span className="basis-full">{active.description}</span>}
                                    {filters.in === '' && 'Everything you can open, newest first.'}
                                </p>
                            </div>
                            <div className="flex items-center gap-2">
                                {manages && active && (
                                    <>
                                        <Button size="sm" variant="outline" className="h-8 gap-1.5" onClick={() => setSharing(true)}>
                                            <UserPlus className="size-3.5" />
                                            Share
                                        </Button>
                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <Button size="icon" variant="ghost" className="size-8" aria-label="Collection: more"><MoreHorizontal className="size-4" /></Button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="end">
                                                <DropdownMenuItem onSelect={() => setCollectionDialog({ open: true, edit: active })}><Pencil className="mr-2 size-4" />Edit collection</DropdownMenuItem>
                                                <DropdownMenuItem onSelect={() => setDeletingCollection(true)} className="text-destructive focus:text-destructive"><Trash2 className="mr-2 size-4" />Delete collection</DropdownMenuItem>
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    </>
                                )}
                                <div className="relative w-full sm:w-64">
                                    <Search className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                                    <Input type="search" aria-label="Search documents" placeholder="Search title, sender, text…" className="h-8 bg-card pl-8" value={query} onChange={(e) => setQuery(e.target.value)} />
                                </div>
                            </div>
                        </div>

                        {activeTag && (
                            <p className="mt-3 flex items-center gap-2 text-sm text-muted-foreground">
                                Tagged
                                <TagChip tag={activeTag} />
                                <Link href={link({ tag: '' })} aria-label="Clear the tag filter" className="rounded p-0.5 hover:bg-muted hover:text-foreground"><X className="size-3.5" /></Link>
                            </p>
                        )}

                        {documents.length === 0 ? (
                            <div className="mt-6 rounded-lg border border-dashed border-border px-6 py-14 text-center">
                                <span className="mx-auto flex size-12 items-center justify-center rounded-full" style={{ background: tint(DOCUMENTS_COLOR, 14), color: DOCUMENTS_COLOR }} aria-hidden="true">
                                    <ScanText className="size-6" />
                                </span>
                                <p className="mt-4 text-base font-medium">{filtered ? 'Nothing matches' : filters.in === 'inbox' ? 'Your inbox is empty' : 'No documents here yet'}</p>
                                <p className="mt-1 text-sm text-muted-foreground">
                                    {filtered ? 'Try other words or clear the filter.' : can.upload ? 'Drop PDFs or pictures here, upload them, or scan pages with your phone.' : 'Nothing has been added that you can open.'}
                                </p>
                            </div>
                        ) : (
                            <ul className="mt-2" aria-label="Documents">
                                {documents.map((doc) => (
                                    <li key={doc.uuid}>
                                        <Link
                                            href={route('documents.show', [workspace.slug, doc.uuid])}
                                            className="group -mx-3 flex items-center gap-3 rounded-lg px-3 py-2.5 transition-colors hover:bg-muted/60"
                                        >
                                            <FileGlyph document={doc} />
                                            <span className="min-w-0 flex-1">
                                                <span className="flex items-center gap-2">
                                                    <span className="truncate text-[15px] font-medium text-foreground">{doc.title}</span>
                                                    {doc.text_status === 'pending' && <span className="shrink-0 text-xs text-muted-foreground" role="status">Reading…</span>}
                                                </span>
                                                <span className="mt-0.5 flex flex-wrap items-center gap-x-1.5 text-[13px] text-muted-foreground">
                                                    {doc.sender && <span className="truncate">{doc.sender}</span>}
                                                    {doc.sender && <span aria-hidden="true">·</span>}
                                                    {filters.in === '' && (
                                                        <>
                                                            <span className="inline-flex items-center gap-1 truncate">
                                                                {doc.collection ? doc.collection.name : <><Lock className="size-3" />Inbox</>}
                                                            </span>
                                                            <span aria-hidden="true">·</span>
                                                        </>
                                                    )}
                                                    <span>{doc.document_date ? formatDay(doc.document_date) : `Added ${formatMoment(doc.created_at)}`}</span>
                                                </span>
                                            </span>
                                            {doc.tags.length > 0 && (
                                                <span className="hidden max-w-[40%] shrink-0 flex-wrap justify-end gap-1 md:flex">
                                                    {doc.tags.slice(0, 3).map((tag) => <TagChip key={tag.id} tag={tag} />)}
                                                    {doc.tags.length > 3 && <span className="text-xs text-muted-foreground">+{doc.tags.length - 3}</span>}
                                                </span>
                                            )}
                                            <span className="hidden w-20 shrink-0 text-right text-[13px] tabular-nums text-muted-foreground sm:block">
                                                {doc.page_count ? `${doc.page_count} ${doc.page_count === 1 ? 'page' : 'pages'}` : formatSize(doc.size)}
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}

                        {(pagination.prev || pagination.next) && (
                            <div className="mt-8 flex justify-between">
                                {pagination.prev ? <Link href={pagination.prev} className="text-sm font-medium text-foreground/70 hover:text-foreground">← Newer</Link> : <span />}
                                {pagination.next ? <Link href={pagination.next} className="text-sm font-medium text-foreground/70 hover:text-foreground">Older →</Link> : <span />}
                            </div>
                        )}
                    </section>
                </div>

                {dragging && (
                    <div className="pointer-events-none fixed inset-4 z-40 flex items-center justify-center rounded-xl border-2 border-dashed bg-card/90" style={{ borderColor: DOCUMENTS_COLOR }} role="status">
                        <p className="text-base font-medium">Drop to add to {targetName}</p>
                    </div>
                )}
            </div>

            <ScanDialog open={scanning} onOpenChange={setScanning} workspace={workspace} collection={active && can.upload ? active.uuid : null} targetName={targetName} maxPages={limits.scanPages} />
            <CollectionDialog open={collectionDialog.open} onOpenChange={(open) => setCollectionDialog((current) => ({ ...current, open }))} workspace={workspace} collection={collectionDialog.edit} />
            {active && manages && people && members && (
                <PeopleDialog open={sharing} onOpenChange={setSharing} workspace={workspace} collection={active} people={people} members={members} />
            )}
            <TagDialog tag={editingTag} workspace={workspace} onClose={() => setEditingTag(null)} filteredBy={filters.tag} toTag={(slug) => link({ tag: slug })} />

            <AlertDialog open={deletingCollection} onOpenChange={setDeletingCollection}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete “{active?.name}”?</AlertDialogTitle>
                        <AlertDialogDescription>
                            {active && active.documents_count > 0
                                ? `This also deletes the ${active.documents_count} ${active.documents_count === 1 ? 'document' : 'documents'} in it, with ${active.documents_count === 1 ? 'its file' : 'their files'}. It cannot be undone.`
                                : 'The collection is empty. It cannot be undone.'}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction onClick={deleteCollection} className="bg-destructive text-destructive-foreground hover:bg-destructive/90">
                            {active && active.documents_count > 0 ? 'Delete collection and documents' : 'Delete collection'}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <AlertDialog open={deletingTag !== null} onOpenChange={(open) => { if (!open) setDeletingTag(null); }}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete the tag “{deletingTag?.name}”?</AlertDialogTitle>
                        <AlertDialogDescription>It is taken off every document in the workspace. The documents stay.</AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction onClick={deleteTag} className="bg-destructive text-destructive-foreground hover:bg-destructive/90">Delete tag</AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}

/** A row of the rail. A place (inbox, collection) is the current page; a tag is a filter that is on. */
function RailLink({ href, current, filter = false, count, countClassName, children }: { href: string; current: boolean; filter?: boolean; count: number; countClassName?: string; children: React.ReactNode }) {
    return (
        <Link
            href={href}
            aria-current={current ? (filter ? 'true' : 'page') : undefined}
            className={cn(RAIL_ROW, current ? 'bg-muted font-medium text-foreground' : 'text-foreground/80 hover:bg-muted/60 hover:text-foreground')}
        >
            {children}
            <span className={cn('ml-auto shrink-0 pl-1 text-xs tabular-nums text-muted-foreground', countClassName)}>{count}</span>
        </Link>
    );
}

function TagDialog({ tag, workspace, onClose, filteredBy, toTag }: { tag: DocumentTagSummary | null; workspace: { slug: string }; onClose: () => void; filteredBy: string; toTag: (slug: string) => string }) {
    const form = useForm({ name: '', color: '#64748B' });

    useEffect(() => {
        if (!tag) return;
        form.clearErrors();
        form.setData({ name: tag.name, color: tag.color });
        // only when another tag is opened
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [tag?.id]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!tag) return;
        form.put(route('documents.tags.update', [workspace.slug, tag.id]), {
            preserveScroll: true,
            onSuccess: (page) => {
                toast.success('Tag saved');
                onClose();
                // a new name is a new address: keep filtering by the same tag
                const renamed = (page.props as unknown as Props).tags.find((t) => t.id === tag.id);
                if (filteredBy === tag.slug && renamed && renamed.slug !== tag.slug) router.get(toTag(renamed.slug), {}, { replace: true });
            },
        });
    };

    return (
        <Dialog open={tag !== null} onOpenChange={(open) => { if (!open) onClose(); }}>
            <DialogContent className="sm:max-w-sm">
                <form onSubmit={submit} className="space-y-5">
                    <DialogHeader><DialogTitle>Rename tag</DialogTitle></DialogHeader>
                    <div className="space-y-1.5">
                        <Label htmlFor="tag-name">Name</Label>
                        <Input id="tag-name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} maxLength={60} required autoFocus />
                        {form.errors.name && <p className="text-sm text-destructive">{form.errors.name}</p>}
                    </div>
                    <div className="space-y-1.5">
                        <Label>Colour</Label>
                        <ColorSwatches value={form.data.color} onChange={(color) => form.setData('color', color)} label="Tag colour" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>Cancel</Button>
                        <Button type="submit" disabled={form.processing || form.data.name.trim() === ''}>Save</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
