import { FormEvent, KeyboardEvent as ReactKeyboardEvent, ReactNode, useEffect, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Lightbulb, Link2, Loader2, MessageSquareQuote, Shapes } from 'lucide-react';
import { toast } from 'sonner';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { CAPTURE_TYPES, isCaptureShortcut } from '@/lib/captures';
import { captureOffline } from '@/lib/offline/actions';
import { getOfflineState } from '@/lib/offline/store';
import type { CaptureType } from '@/types';

const OPEN_EVENT = 'quick-capture:open';

/** Open the global capture dialog from anywhere (top bar, command palette, mobile button). */
export function openQuickCapture(): void {
    window.dispatchEvent(new CustomEvent(OPEN_EVENT));
}

type FormData = { text: string; url: string; intended_type: CaptureType | ''; source: string };

/**
 * Quick capture (BRAI-70): jot an idea down without choosing a project. Mounted once in
 * AppLayout; opens on `openQuickCapture()` and on the "C" shortcut (never while typing).
 * Everything lands in the user's private inbox (`/captures`).
 */
export function QuickCaptureDialog() {
    const [open, setOpen] = useState(false);
    const form = useForm<FormData>({ text: '', url: '', intended_type: '', source: '' });

    useEffect(() => {
        const onOpen = () => setOpen(true);
        const onKeyDown = (e: KeyboardEvent) => {
            if (!isCaptureShortcut(e)) return;
            e.preventDefault();
            setOpen(true);
        };
        window.addEventListener(OPEN_EVENT, onOpen);
        window.addEventListener('keydown', onKeyDown);
        return () => {
            window.removeEventListener(OPEN_EVENT, onOpen);
            window.removeEventListener('keydown', onKeyDown);
        };
    }, []);

    const close = (next: boolean) => {
        setOpen(next);
        if (!next) form.clearErrors();
    };

    const submit = (e?: FormEvent) => {
        e?.preventDefault();
        if (form.processing) return;
        // Offline mode (BRAI-82): no connection → saved on this device, synced later.
        if (!navigator.onLine && getOfflineState().userId) {
            void captureOffline(form.data).then((saved) => {
                if (!saved) return; // captureOffline already said why
                form.reset();
                setOpen(false);
                toast.success('Saved on this device — it syncs when you’re back online');
            });
            return;
        }
        form.post(route('captures.store'), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                form.reset();
                setOpen(false);
                toast.success('Saved to your captures', {
                    action: { label: 'Open', onClick: () => router.visit(route('captures.index')) },
                });
            },
            onError: () => toast.error('Could not save the capture.'),
        });
    };

    const onTextKeyDown = (e: ReactKeyboardEvent<HTMLTextAreaElement>) => {
        if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) {
            e.preventDefault();
            submit();
        }
    };

    return (
        <Dialog open={open} onOpenChange={close}>
            {/* A white dialog; fields are a light fill with a bottom line (LINE_FIELD), so it is clear where to type */}
            <DialogContent className="gap-0 overflow-hidden p-0 sm:max-w-xl">
                <DialogHeader className="space-y-1 px-6 pb-1 pt-5 text-left">
                    <DialogTitle className="flex items-center gap-2 text-base">
                        <Lightbulb className="size-[18px] text-amber-500" />
                        Quick capture
                    </DialogTitle>
                    <DialogDescription className="text-[13px]">
                        Saved to your private captures. Only you can see them; organize them into a board card, task, page, bookmark or
                        snippet later.
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit}>
                    <div className="px-6 pb-3 pt-3">
                        <Label htmlFor="quick-capture-text" className="mb-1.5 block text-[13px] font-medium">Idea</Label>
                        <Textarea
                            id="quick-capture-text"
                            autoFocus
                            rows={5}
                            value={form.data.text}
                            onChange={(e) => form.setData('text', e.target.value)}
                            onKeyDown={onTextKeyDown}
                            placeholder="What's on your mind?"
                            className={`min-h-[140px] px-3 py-2.5 text-[15px] leading-relaxed md:text-[15px] ${LINE_FIELD}`}
                        />
                        <p className="mt-1.5 text-xs text-muted-foreground">Markdown and ``` code blocks are kept.</p>
                        {form.errors.text && <p className="mt-1 text-sm text-destructive">{form.errors.text}</p>}
                    </div>

                    <div className="space-y-2 px-6 pb-5 pt-1">
                        <DetailRow icon={<Link2 />} label="Link (optional)" htmlFor="quick-capture-url" error={form.errors.url}>
                            <Input
                                id="quick-capture-url"
                                type="url"
                                inputMode="url"
                                value={form.data.url}
                                onChange={(e) => form.setData('url', e.target.value)}
                                placeholder="https://…"
                                className={QUIET_FIELD}
                            />
                        </DetailRow>
                        <DetailRow icon={<Shapes />} label="Organize as" htmlFor="quick-capture-type">
                            <Select
                                value={form.data.intended_type || 'none'}
                                onValueChange={(v) => form.setData('intended_type', v === 'none' ? '' : (v as CaptureType))}
                            >
                                <SelectTrigger id="quick-capture-type" aria-label="Organize as" className={QUIET_FIELD}>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">Not sure yet</SelectItem>
                                    {CAPTURE_TYPES.map((t) => (
                                        <SelectItem key={t.value} value={t.value}>{t.label}</SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </DetailRow>
                        <DetailRow icon={<MessageSquareQuote />} label="Source (optional)" htmlFor="quick-capture-source" error={form.errors.source}>
                            <Input
                                id="quick-capture-source"
                                value={form.data.source}
                                onChange={(e) => form.setData('source', e.target.value)}
                                placeholder="e.g. Call with Ana, a Slack thread"
                                className={QUIET_FIELD}
                            />
                        </DetailRow>
                    </div>

                    <DialogFooter className="items-center gap-2 border-t border-border/70 bg-muted/30 px-6 py-3 sm:space-x-0">
                        <span className="mr-auto hidden text-xs text-muted-foreground sm:inline">⌘/Ctrl + Enter to save</span>
                        <Button type="button" variant="ghost" size="sm" className="h-8" onClick={() => close(false)}>Cancel</Button>
                        <Button type="submit" size="sm" className="h-8" disabled={form.processing || form.data.text.trim() === ''}>
                            {form.processing && <Loader2 className="h-4 w-4 animate-spin" />}
                            Save capture
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * The capture dialogs' field look: no box, a light fill with a line along the bottom that turns
 * blue while you type. The fill is what shows where you can type; the line is the only border.
 */
export const LINE_FIELD =
    'rounded-b-none rounded-t-md border-0 border-b border-foreground/25 bg-muted/60 shadow-none transition-colors hover:bg-muted '
    + 'focus:border-primary focus:shadow-[inset_0_-1px_0_0_hsl(var(--primary))] focus-visible:border-primary focus-visible:shadow-[inset_0_-1px_0_0_hsl(var(--primary))] '
    + 'data-[state=open]:border-primary';
/** A one-line detail field in that look. */
export const QUIET_FIELD = `h-9 px-2.5 ${LINE_FIELD}`;

/** One detail of a capture: icon and label on the left, its field on the right (also the edit dialog on /captures). */
export function DetailRow({ icon, label, htmlFor, error, children }: { icon: ReactNode; label: string; htmlFor: string; error?: string; children: ReactNode }) {
    return (
        <div>
            <div className="grid grid-cols-[minmax(0,10rem)_minmax(0,1fr)] items-center gap-2">
                <Label htmlFor={htmlFor} className="flex items-center gap-2 text-[13px] font-medium text-foreground/80 [&>svg]:size-4 [&>svg]:shrink-0 [&>svg]:text-muted-foreground">
                    {icon}
                    {label}
                </Label>
                {children}
            </div>
            {error && <p className="mt-1 text-sm text-destructive">{error}</p>}
        </div>
    );
}

/** Round "capture" button for small screens (the top-bar button is hidden there). */
export function QuickCaptureFab() {
    return (
        <button
            type="button"
            onClick={openQuickCapture}
            aria-label="Quick capture"
            title="Quick capture"
            className="fixed bottom-[calc(5rem+env(safe-area-inset-bottom))] right-[max(1rem,env(safe-area-inset-right))] z-40 flex h-12 w-12 items-center justify-center rounded-full bg-primary text-primary-foreground shadow-lg shadow-primary/30 transition hover:bg-primary/90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 md:hidden"
        >
            <Lightbulb className="h-6 w-6" />
        </button>
    );
}
