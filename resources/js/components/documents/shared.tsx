import { KeyboardEvent, useEffect } from 'react';
import { router } from '@inertiajs/react';
import { FileText, Image as ImageIcon } from 'lucide-react';
import { toast } from 'sonner';
import { tint } from '@/components/tone';
import { cn } from '@/lib/utils';
import type { ArchiveDocument, DocumentTagSummary, DocumentTextStatus, PageProps } from '@/types';

/* Documents (v1.56.0): pieces the list and the document page share. This file is .tsx: Tailwind scans it. */

export const DOCUMENTS_COLOR = '#0891B2';

/** Offered for collections and tags. */
const COLOR_CHOICES = [
    { value: '#0E83DC', name: 'Blue' },
    { value: '#4F9A2E', name: 'Green' },
    { value: '#D97706', name: 'Orange' },
    { value: '#DB2777', name: 'Pink' },
    { value: '#7C3AED', name: 'Purple' },
    { value: '#0891B2', name: 'Teal' },
    { value: '#DC2626', name: 'Red' },
    { value: '#64748B', name: 'Grey' },
];
export const DOCUMENT_COLORS = COLOR_CHOICES.map((choice) => choice.value);

/**
 * What the collection dialogs (CollectionDialog, PeopleDialog) are about. Documents by default; Contracts
 * (v1.56.0) has the same collections with its own routes and words and passes its own.
 */
export interface CollectionKind {
    /** Ziggy route names: create / change a collection, invite a person, change their role, remove them. */
    routes: { store: string; update: string; invite: string; role: string; remove: string };
    /** What a collection holds, plural and lower case: "documents". */
    things: string;
    /** Placeholder of the name field. */
    example: string;
}

export const DOCUMENT_COLLECTIONS: CollectionKind = {
    routes: {
        store: 'documents.collections.store',
        update: 'documents.collections.update',
        invite: 'documents.collections.people.store',
        role: 'documents.collections.people.update',
        remove: 'documents.collections.people.destroy',
    },
    things: 'documents',
    example: 'Invoices 2026',
};

/**
 * While something is still being read, ask the server again every few seconds — but never during a
 * navigation (its answer would put the old list back), not in a hidden tab, and not for ever.
 */
export function usePendingReload(active: boolean, only: string[]): void {
    const key = only.join(',');
    useEffect(() => {
        if (!active) return;
        let navigating = false;
        let ticks = 0;
        let cancel: (() => void) | null = null;
        const offStart = router.on('start', (event) => {
            if (event.detail.visit.async) return;
            navigating = true;
            cancel?.();
        });
        const offFinish = router.on('finish', (event) => {
            if (!event.detail.visit.async) navigating = false;
        });
        const timer = window.setInterval(() => {
            if (navigating || document.hidden) return;
            if (++ticks > 75) { // five minutes: a queue that is not running will not answer later either
                window.clearInterval(timer);
                return;
            }
            router.reload({ only: key.split(','), onCancelToken: (token) => { cancel = token.cancel; }, onFinish: () => { cancel = null; } });
        }, 4000);
        return () => {
            window.clearInterval(timer);
            cancel?.();
            offStart();
            offFinish();
        };
    }, [active, key]);
}

/** What the server stores: PDFs and pictures (it checks the content again). */
export const DOCUMENT_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

export const DOCUMENT_ACCEPT = '.pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp';

export function formatSize(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(bytes < 10 * 1024 * 1024 ? 1 : 0)} MB`;
}

/** A Y-m-d day as the reader writes dates; built from its parts, so no time zone moves it. */
export function formatDay(day: string | null): string {
    if (!day) return '';
    const [y, m, d] = day.split('-').map(Number);
    return new Date(y, (m || 1) - 1, d || 1).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
}

export function formatMoment(iso: string): string {
    return new Date(iso).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
}

/** Show the server's success message of the visit that just finished. */
export function toastFlash(page: unknown, fallback?: string): void {
    const message = (page as { props: PageProps }).props.flash?.success ?? fallback;
    if (message) toast.success(message);
}

/** The first validation message of a failed visit. */
export function toastErrors(errors: Record<string, string>, fallback: string): void {
    toast.error(Object.values(errors)[0] ?? fallback);
}

export const TEXT_STATUS_LABELS: Record<DocumentTextStatus, string> = {
    pending: 'Reading the text…',
    ready: 'Text read',
    empty: 'No text found on it',
    unavailable: 'Text not read (not set up on this server)',
    failed: 'The text could not be read',
};

export function FileGlyph({ document, className }: { document: Pick<ArchiveDocument, 'mime_type'>; className?: string }) {
    const pdf = document.mime_type === 'application/pdf';
    const color = pdf ? '#DC2626' : '#7C3AED';
    const Icon = pdf ? FileText : ImageIcon;
    return (
        <span className={cn('flex size-9 shrink-0 items-center justify-center rounded-lg', className)} style={{ background: tint(color, 12), color }} aria-hidden="true">
            <Icon className="size-[18px]" />
        </span>
    );
}

export function TagChip({ tag, onRemove, className }: { tag: Pick<DocumentTagSummary, 'name' | 'color'>; onRemove?: () => void; className?: string }) {
    return (
        <span
            className={cn('inline-flex max-w-[14rem] items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium', className)}
            style={{ background: tint(tag.color, 14), color: `color-mix(in srgb, ${tag.color} 72%, hsl(var(--foreground)))` }}
        >
            <span className="truncate">{tag.name}</span>
            {onRemove && (
                <button type="button" onClick={onRemove} aria-label={`Remove tag ${tag.name}`} className="-mr-0.5 rounded-full px-0.5 leading-none opacity-70 hover:opacity-100">
                    ×
                </button>
            )}
        </span>
    );
}

/** A radio group of colours: one tab stop, arrow keys move the choice. */
export function ColorSwatches({ value, onChange, label }: { value: string; onChange: (color: string) => void; label: string }) {
    const current = Math.max(0, COLOR_CHOICES.findIndex((choice) => choice.value.toLowerCase() === value.toLowerCase()));

    const onKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        const step = event.key === 'ArrowRight' || event.key === 'ArrowDown' ? 1 : event.key === 'ArrowLeft' || event.key === 'ArrowUp' ? -1 : 0;
        if (step === 0) return;
        event.preventDefault();
        const next = (current + step + COLOR_CHOICES.length) % COLOR_CHOICES.length;
        onChange(COLOR_CHOICES[next].value);
        (event.currentTarget.children[next] as HTMLElement | undefined)?.focus();
    };

    return (
        <div role="radiogroup" aria-label={label} className="flex flex-wrap gap-2" onKeyDown={onKeyDown}>
            {COLOR_CHOICES.map((choice, index) => (
                <button
                    key={choice.value}
                    type="button"
                    role="radio"
                    aria-checked={index === current}
                    aria-label={choice.name}
                    title={choice.name}
                    tabIndex={index === current ? 0 : -1}
                    onClick={() => onChange(choice.value)}
                    className={cn('size-6 rounded-full ring-offset-2 ring-offset-background transition', index === current ? 'ring-2 ring-foreground' : 'hover:ring-2 hover:ring-border')}
                    style={{ background: choice.value }}
                />
            ))}
        </div>
    );
}
