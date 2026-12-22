import { useEffect, useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Check, Download, ExternalLink, Lock, RefreshCw, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import AppLayout from '@/Layouts/AppLayout';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import {
    AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { TagPicker } from '@/components/documents/TagPicker';
import { FileGlyph, TEXT_STATUS_LABELS, formatMoment, formatSize, toastErrors, toastFlash, usePendingReload } from '@/components/documents/shared';
import type { ArchiveDocumentDetail, DocumentCollectionVisibility, DocumentTagSummary, PageProps } from '@/types';

interface Props extends PageProps {
    workspace: { id: number; name: string; slug: string };
    document: ArchiveDocumentDetail;
    /** Collections the reader may move it to. */
    collections: { uuid: string; name: string; color: string | null; visibility: DocumentCollectionVisibility }[];
    tags: DocumentTagSummary[];
    can: { update: boolean; delete: boolean; toInbox: boolean };
}

const INBOX = 'inbox';
const SAVE = { preserveScroll: true, preserveState: true } as const;

/** One document of the archive (v1.56.0): the file next to what is known about it. Fields save as they change. */
export default function DocumentsShow({ workspace, document: doc, collections, tags, can }: Props) {
    const [title, setTitle] = useState(doc.title);
    const [sender, setSender] = useState(doc.sender ?? '');
    const [notes, setNotes] = useState(doc.notes ?? '');
    const [deleting, setDeleting] = useState(false);

    const [saved, setSaved] = useState(false);
    const savedTimer = useRef<number>();

    // Another document, or a value the server changed. One effect per field: the answer to saving one field
    // must never reset another field that is being typed in.
    useEffect(() => setTitle(doc.title), [doc.uuid, doc.title]);
    useEffect(() => setSender(doc.sender ?? ''), [doc.uuid, doc.sender]);
    useEffect(() => setNotes(doc.notes ?? ''), [doc.uuid, doc.notes]);
    useEffect(() => () => window.clearTimeout(savedTimer.current), []);

    // While the text is still being read, look again every few seconds.
    usePendingReload(doc.text_status === 'pending', ['document']);

    const save = (changes: Record<string, string | string[] | null>, done?: string) =>
        router.put(route('documents.update', [workspace.slug, doc.uuid]), changes, {
            ...SAVE,
            onSuccess: () => {
                if (done) toast.success(done);
                // fields save when you leave them: say so, quietly
                setSaved(true);
                window.clearTimeout(savedTimer.current);
                savedTimer.current = window.setTimeout(() => setSaved(false), 2500);
            },
            onError: (errors) => toastErrors(errors, 'That could not be saved.'),
        });

    const saveTitle = () => {
        const next = title.trim();
        if (next === '') {
            setTitle(doc.title);
            return;
        }
        if (next !== doc.title) save({ title: next });
    };

    const back = route('documents.index', { workspace: workspace.slug, in: doc.collection?.uuid ?? INBOX });
    const pdf = doc.mime_type === 'application/pdf';
    // false only where the browser says it has no inline PDF viewer (most phones); unknown counts as yes
    const inlinePdf = typeof navigator === 'undefined' || (navigator as Navigator & { pdfViewerEnabled?: boolean }).pdfViewerEnabled !== false;
    const place = doc.collection?.uuid ?? INBOX;
    // the inbox is only offered where it is (or may become) this reader's own
    const places = [...(doc.collection === null || can.toInbox ? [{ uuid: INBOX, name: 'Inbox (private)' }] : []), ...collections];
    if (doc.collection && !places.some((p) => p.uuid === doc.collection!.uuid)) {
        places.push({ uuid: doc.collection.uuid, name: doc.collection.name });
    }

    return (
        <AppLayout>
            <Head title={doc.title} />
            <div className="min-h-full bg-card px-6 pb-16 pt-8 md:px-10 xl:px-14">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Link href={back} className="inline-flex items-center gap-1.5 text-sm text-muted-foreground hover:text-foreground">
                        <ArrowLeft className="size-4" />
                        {doc.collection ? doc.collection.name : 'Inbox'}
                    </Link>
                    <div className="flex items-center gap-2">
                        <span role="status" className="flex items-center gap-1 text-sm text-muted-foreground">
                            {saved && <><Check className="size-3.5" />Saved</>}
                        </span>
                        {/* a phone's browser often shows only the first page inside the page: this opens the whole file */}
                        <Button asChild size="sm" variant="outline" className="h-8 gap-1.5">
                            <a href={doc.file_url} target="_blank" rel="noopener noreferrer"><ExternalLink className="size-3.5" />Open</a>
                        </Button>
                        <Button asChild size="sm" variant="outline" className="h-8 gap-1.5">
                            <a href={doc.download_url}><Download className="size-3.5" />Download</a>
                        </Button>
                        {can.delete && (
                            <Button size="sm" variant="ghost" className="h-8 gap-1.5 text-destructive hover:text-destructive" onClick={() => setDeleting(true)}>
                                <Trash2 className="size-3.5" />
                                Delete
                            </Button>
                        )}
                    </div>
                </div>

                <div className="mt-6 grid gap-8 xl:grid-cols-[minmax(0,1fr)_360px]">
                    <div className="min-w-0">
                        {pdf && inlinePdf ? (
                            <iframe src={doc.file_url} title={`Preview of ${doc.title}`} className="h-[78vh] min-h-[480px] w-full rounded-lg border border-border bg-muted" />
                        ) : pdf ? (
                            // phones and some browsers have no built-in PDF view inside a page: open it on its own
                            <div className="flex min-h-[320px] flex-col items-center justify-center gap-3 rounded-lg border border-border bg-muted/40 px-6 py-12 text-center">
                                <FileGlyph document={doc} className="size-12" />
                                <p className="text-sm text-muted-foreground">This browser cannot show a PDF inside the page.</p>
                                <Button asChild size="sm" className="h-8 gap-1.5">
                                    <a href={doc.file_url} target="_blank" rel="noopener noreferrer"><ExternalLink className="size-3.5" />Open the PDF</a>
                                </Button>
                            </div>
                        ) : (
                            <div className="flex justify-center rounded-lg border border-border bg-muted/40 p-3">
                                <img src={doc.file_url} alt={`Preview of ${doc.title}`} className="max-h-[78vh] max-w-full rounded object-contain" />
                            </div>
                        )}
                    </div>

                    <aside aria-label="Details" className="min-w-0 space-y-5">
                        <div className="flex items-start gap-3">
                            <FileGlyph document={doc} className="mt-6" />
                            <div className="min-w-0 flex-1 space-y-1.5">
                                <Label htmlFor="document-title">Title</Label>
                                <Input
                                    id="document-title" value={title} maxLength={250} disabled={!can.update}
                                    onChange={(e) => setTitle(e.target.value)} onBlur={saveTitle}
                                    onKeyDown={(e) => { if (e.key === 'Enter') e.currentTarget.blur(); }}
                                />
                            </div>
                        </div>

                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1.5">
                                <Label htmlFor="document-date">Date on the document</Label>
                                <Input
                                    id="document-date" type="date" defaultValue={doc.document_date ?? ''} key={doc.document_date ?? 'none'} disabled={!can.update}
                                    // a half-typed date reads as empty: that must not erase the stored one
                                    onBlur={(e) => { if (e.target.validity.valid && e.target.value !== (doc.document_date ?? '')) save({ document_date: e.target.value || null }); }}
                                    onKeyDown={(e) => { if (e.key === 'Enter') e.currentTarget.blur(); }}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="document-sender">From</Label>
                                <Input
                                    id="document-sender" value={sender} maxLength={160} placeholder="Who sent it" disabled={!can.update}
                                    onChange={(e) => setSender(e.target.value)}
                                    onBlur={() => { if (sender.trim() !== (doc.sender ?? '')) save({ sender: sender.trim() || null }); }}
                                    onKeyDown={(e) => { if (e.key === 'Enter') e.currentTarget.blur(); }}
                                />
                            </div>
                        </div>

                        <div className="space-y-1.5">
                            <Label>Collection</Label>
                            <Select
                                value={place}
                                disabled={!can.update}
                                onValueChange={(value) => { if (value !== place) save({ collection: value === INBOX ? null : value }, 'Moved'); }}
                            >
                                <SelectTrigger aria-label="Collection"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    {places.map((p) => <SelectItem key={p.uuid} value={p.uuid}>{p.name}</SelectItem>)}
                                </SelectContent>
                            </Select>
                            {doc.collection === null && (
                                <p className="flex items-center gap-1.5 text-[13px] text-muted-foreground"><Lock className="size-3" />In your inbox only you can see it.</p>
                            )}
                        </div>

                        <div className="space-y-1.5">
                            <Label>Tags</Label>
                            <TagPicker value={doc.tags} known={tags} onChange={(names) => save({ tags: names })} disabled={!can.update} />
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="document-notes">Notes</Label>
                            <Textarea
                                id="document-notes" rows={3} value={notes} maxLength={10000} disabled={!can.update}
                                onChange={(e) => setNotes(e.target.value)}
                                onBlur={() => { if (notes.trim() !== (doc.notes ?? '')) save({ notes: notes.trim() || null }); }}
                            />
                        </div>

                        <dl className="space-y-1.5 border-t border-border pt-4 text-[13px]">
                            <Fact label="File">{doc.original_filename}</Fact>
                            <Fact label="Size">{formatSize(doc.size)}{doc.page_count ? ` · ${doc.page_count} ${doc.page_count === 1 ? 'page' : 'pages'}` : ''}</Fact>
                            <Fact label="Added">{formatMoment(doc.created_at)}{doc.creator ? ` by ${doc.creator.name}` : ''}</Fact>
                            <Fact label="Text">
                                <span role="status">{TEXT_STATUS_LABELS[doc.text_status]}{doc.text_status === 'ready' && doc.text_source === 'ocr' ? ' from the picture (OCR)' : ''}</span>
                            </Fact>
                        </dl>

                        {can.update && doc.text_status !== 'pending' && (
                            <Button
                                size="sm" variant="outline" className="h-8 gap-1.5"
                                onClick={() => router.post(route('documents.reread', [workspace.slug, doc.uuid]), {}, { ...SAVE, onSuccess: (page) => toastFlash(page), onError: () => toast.error('That did not work.') })}
                            >
                                <RefreshCw className="size-3.5" />
                                Read the text again
                            </Button>
                        )}

                        {doc.text !== '' && (
                            <details className="rounded-lg border border-border">
                                <summary className="cursor-pointer select-none px-3 py-2 text-sm font-medium">Text in this document</summary>
                                <pre className="max-h-96 overflow-auto whitespace-pre-wrap break-words border-t border-border px-3 py-2 font-sans text-[13px] leading-relaxed text-foreground/90">{doc.text}{doc.text_truncated ? '\n…' : ''}</pre>
                            </details>
                        )}
                    </aside>
                </div>
            </div>

            <AlertDialog open={deleting} onOpenChange={setDeleting}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete “{doc.title}”?</AlertDialogTitle>
                        <AlertDialogDescription>The document and its file are removed for good. It cannot be undone.</AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction
                            className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
                            onClick={() => router.delete(route('documents.destroy', [workspace.slug, doc.uuid]), { onSuccess: (page) => toastFlash(page, 'Document deleted'), onError: () => toast.error('The document could not be deleted.') })}
                        >
                            Delete document
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}

function Fact({ label, children }: { label: string; children: React.ReactNode }) {
    return (
        <div className="flex gap-3">
            <dt className="w-14 shrink-0 text-muted-foreground">{label}</dt>
            <dd className="min-w-0 break-words text-foreground/90">{children}</dd>
        </div>
    );
}
