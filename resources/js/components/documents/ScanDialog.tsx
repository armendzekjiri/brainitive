import { ChangeEvent, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, Camera, ImagePlus, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { toastErrors, toastFlash } from './shared';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    workspace: { slug: string };
    /** Where the scan goes: a collection's uuid, or null for the inbox. */
    collection: string | null;
    targetName: string;
    maxPages: number;
}

interface ScannedPage {
    id: string;
    blob: Blob;
    url: string;
}

/** Longest side of a stored page: enough for A4 at about 200 dpi, small enough to upload from a phone. */
const MAX_SIDE = 2200;
const QUALITY = 0.82;

/**
 * Turn a photo into a JPEG page: upright (the camera's rotation applied), at most MAX_SIDE pixels.
 * Works for whatever the browser can show (HEIC only in Safari); otherwise it rejects.
 */
async function toPage(file: File): Promise<Blob> {
    const source = await loadImage(file);
    const scale = Math.min(1, MAX_SIDE / Math.max(source.width, source.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(source.width * scale));
    canvas.height = Math.max(1, Math.round(source.height * scale));
    const context = canvas.getContext('2d');
    if (!context) throw new Error('no canvas');
    // paper is white: a transparent PNG must not turn black in the JPEG
    context.fillStyle = '#ffffff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(source.image, 0, 0, canvas.width, canvas.height);
    source.release();

    return new Promise((resolve, reject) => canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('no blob'))), 'image/jpeg', QUALITY));
}

async function loadImage(file: File): Promise<{ image: CanvasImageSource; width: number; height: number; release: () => void }> {
    if ('createImageBitmap' in window) {
        try {
            const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
            return { image: bitmap, width: bitmap.width, height: bitmap.height, release: () => bitmap.close() };
        } catch {
            // fall through to <img>, which reads a few more formats in some browsers
        }
    }
    const url = URL.createObjectURL(file);
    try {
        const image = await new Promise<HTMLImageElement>((resolve, reject) => {
            const element = new Image();
            element.onload = () => resolve(element);
            element.onerror = () => reject(new Error('unreadable'));
            element.src = url;
        });
        return { image, width: image.naturalWidth, height: image.naturalHeight, release: () => URL.revokeObjectURL(url) };
    } catch (error) {
        URL.revokeObjectURL(url);
        throw error;
    }
}

/**
 * "Scan pages" (v1.56.0): photograph the pages one by one (a phone opens its camera), put them in order, and
 * save them as one PDF document. The pictures are shrunk here; the server only wraps them into the PDF.
 */
export function ScanDialog({ open, onOpenChange, workspace, collection, targetName, maxPages }: Props) {
    const [pages, setPages] = useState<ScannedPage[]>([]);
    const [title, setTitle] = useState('');
    const [reading, setReading] = useState(false);
    const [saving, setSaving] = useState(false);
    const camera = useRef<HTMLInputElement>(null);
    const picker = useRef<HTMLInputElement>(null);
    const latest = useRef<ScannedPage[]>([]);
    latest.current = pages;
    const isOpen = useRef(open);
    isOpen.current = open;
    const nextId = useRef(0);

    // a closed dialog forgets its pages; the previews are released
    useEffect(() => {
        if (open) return;
        latest.current.forEach((page) => URL.revokeObjectURL(page.url));
        setPages([]);
        setTitle('');
    }, [open]);
    useEffect(() => () => latest.current.forEach((page) => URL.revokeObjectURL(page.url)), []);

    const add = async (event: ChangeEvent<HTMLInputElement>) => {
        const files = Array.from(event.target.files ?? []);
        event.target.value = '';
        if (files.length === 0) return;
        const room = maxPages - latest.current.length;
        if (files.length > room) toast.error(`A scan can have ${maxPages} pages.`);

        setReading(true);
        const added: ScannedPage[] = [];
        let unreadable = 0;
        for (const file of files.slice(0, Math.max(0, room))) {
            try {
                const blob = await toPage(file);
                // a counter, not crypto.randomUUID(): that only exists on https, and a phone on the LAN often uses http
                added.push({ id: `page-${++nextId.current}`, blob, url: URL.createObjectURL(blob) });
            } catch {
                unreadable++;
            }
        }
        setReading(false);
        if (!isOpen.current) {
            // closed while the pictures were prepared: they must not show up in the next scan
            added.forEach((page) => URL.revokeObjectURL(page.url));
            return;
        }
        if (unreadable > 0) toast.error(unreadable === 1 ? 'One picture could not be read.' : `${unreadable} pictures could not be read.`);
        if (added.length > 0) setPages((current) => [...current, ...added]);
    };

    const move = (index: number, by: -1 | 1) => setPages((current) => {
        const next = [...current];
        const target = index + by;
        if (target < 0 || target >= next.length) return current;
        [next[index], next[target]] = [next[target], next[index]];
        return next;
    });

    const remove = (id: string) => setPages((current) => current.filter((page) => {
        if (page.id === id) URL.revokeObjectURL(page.url);
        return page.id !== id;
    }));

    const save = () => {
        if (pages.length === 0 || saving) return;
        setSaving(true);
        router.post(route('documents.scan', workspace.slug), {
            pages: pages.map((page, index) => new File([page.blob], `page-${index + 1}.jpg`, { type: 'image/jpeg' })),
            count: pages.length,
            title: title.trim(),
            collection,
        }, {
            forceFormData: true,
            onSuccess: (page) => { toastFlash(page, 'Scan saved'); onOpenChange(false); },
            onError: (errors) => toastErrors(errors, 'The scan could not be saved.'),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={(next) => { if (!saving) onOpenChange(next); }}>
            <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Scan pages</DialogTitle>
                    <DialogDescription>Take a picture of each page. They are saved together as one PDF in {targetName}.</DialogDescription>
                </DialogHeader>

                {/* capture: a phone opens its back camera; a computer shows its file dialog */}
                <input ref={camera} type="file" accept="image/*" capture="environment" className="hidden" onChange={add} data-testid="scan-camera" />
                <input ref={picker} type="file" accept="image/*" multiple className="hidden" onChange={add} data-testid="scan-pictures" />

                <div className="flex flex-wrap gap-2">
                    <Button type="button" variant="outline" className="gap-1.5" onClick={() => camera.current?.click()} disabled={reading || pages.length >= maxPages}>
                        <Camera className="size-4" />
                        Take a picture
                    </Button>
                    <Button type="button" variant="outline" className="gap-1.5" onClick={() => picker.current?.click()} disabled={reading || pages.length >= maxPages}>
                        <ImagePlus className="size-4" />
                        Choose pictures
                    </Button>
                    {reading && <span className="self-center text-sm text-muted-foreground" role="status">Preparing…</span>}
                </div>

                {pages.length === 0 ? (
                    <p className="rounded-lg border border-dashed border-border px-4 py-10 text-center text-sm text-muted-foreground">
                        No pages yet. Lay the paper flat, with good light, and fill the picture with it.
                    </p>
                ) : (
                    <ol className="grid grid-cols-2 gap-3 sm:grid-cols-3" aria-label="Scanned pages">
                        {pages.map((page, index) => (
                            <li key={page.id} className="rounded-lg border border-border p-2">
                                <img src={page.url} alt={`Page ${index + 1}`} className="aspect-[3/4] w-full rounded bg-muted object-contain" />
                                <div className="mt-2 flex items-center justify-between">
                                    <span className="text-xs font-medium text-muted-foreground">Page {index + 1}</span>
                                    <span className="flex">
                                        <Button type="button" variant="ghost" size="icon" className="size-7" aria-label={`Move page ${index + 1} earlier`} disabled={index === 0} onClick={() => move(index, -1)}><ArrowLeft className="size-3.5" /></Button>
                                        <Button type="button" variant="ghost" size="icon" className="size-7" aria-label={`Move page ${index + 1} later`} disabled={index === pages.length - 1} onClick={() => move(index, 1)}><ArrowRight className="size-3.5" /></Button>
                                        <Button type="button" variant="ghost" size="icon" className="size-7 text-destructive" aria-label={`Remove page ${index + 1}`} onClick={() => remove(page.id)}><Trash2 className="size-3.5" /></Button>
                                    </span>
                                </div>
                            </li>
                        ))}
                    </ol>
                )}

                <div className="space-y-1.5">
                    <Label htmlFor="scan-title">Title <span className="font-normal text-muted-foreground">(optional)</span></Label>
                    <Input id="scan-title" value={title} onChange={(e) => setTitle(e.target.value)} placeholder="Rental contract" maxLength={250} />
                </div>

                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={() => onOpenChange(false)} disabled={saving}>Cancel</Button>
                    <Button type="button" onClick={save} disabled={pages.length === 0 || saving || reading}>
                        {saving ? 'Saving…' : pages.length > 1 ? `Save ${pages.length} pages` : 'Save scan'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
