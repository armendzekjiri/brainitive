import { FormEvent, useEffect } from 'react';
import { useForm } from '@inertiajs/react';
import { Lock, Users } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';
import type { DocumentCollectionSummary, DocumentCollectionVisibility } from '@/types';
import { type CollectionKind, ColorSwatches, DOCUMENT_COLLECTIONS, DOCUMENT_COLORS, toastFlash } from './shared';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    workspace: { slug: string; name: string };
    /** Edit this one; without it a new collection is created. */
    collection?: Pick<DocumentCollectionSummary, 'uuid' | 'name' | 'description' | 'color' | 'visibility'> | null;
    /** Whose collections these are (routes and words); documents unless said otherwise. */
    kind?: CollectionKind;
}

/** Create or edit a collection (of documents, or of what `kind` says): its name, colour and who sees it. */
export function CollectionDialog({ open, onOpenChange, workspace, collection, kind = DOCUMENT_COLLECTIONS }: Props) {
    const form = useForm<{ name: string; description: string; color: string; visibility: DocumentCollectionVisibility }>({
        name: '', description: '', color: DOCUMENT_COLORS[0], visibility: 'private',
    });

    useEffect(() => {
        if (!open) return;
        form.clearErrors();
        form.setData({
            name: collection?.name ?? '',
            description: collection?.description ?? '',
            color: collection?.color ?? DOCUMENT_COLORS[0],
            visibility: collection?.visibility ?? 'private',
        });
        // only when the dialog opens (or for another collection)
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, collection?.uuid]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: (page: unknown) => { toastFlash(page); onOpenChange(false); } };
        if (collection) {
            form.put(route(kind.routes.update, [workspace.slug, collection.uuid]), options);
        } else {
            form.post(route(kind.routes.store, workspace.slug), options);
        }
    };

    const choices: { value: DocumentCollectionVisibility; title: string; text: string; Icon: typeof Lock }[] = [
        { value: 'private', title: 'Private', text: 'Only you and the people you invite. Workspace admins can also open it.', Icon: Lock },
        { value: 'workspace', title: `Everyone in ${workspace.name}`, text: `Every member can read it; editors can add ${kind.things}.`, Icon: Users },
    ];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={submit} className="space-y-5">
                    <DialogHeader>
                        <DialogTitle>{collection ? 'Edit collection' : 'New collection'}</DialogTitle>
                        <DialogDescription>A collection holds {kind.things} that belong together and decides who can see them.</DialogDescription>
                    </DialogHeader>

                    <div className="space-y-1.5">
                        <Label htmlFor="collection-name">Name</Label>
                        <Input id="collection-name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} placeholder={kind.example} maxLength={120} autoFocus required />
                        {form.errors.name && <p className="text-sm text-destructive">{form.errors.name}</p>}
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="collection-description">Description <span className="font-normal text-muted-foreground">(optional)</span></Label>
                        <Textarea id="collection-description" rows={2} value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} maxLength={1000} />
                    </div>

                    <div className="space-y-1.5">
                        <Label>Colour</Label>
                        <ColorSwatches value={form.data.color} onChange={(color) => form.setData('color', color)} label="Collection colour" />
                    </div>

                    <fieldset className="space-y-2">
                        <legend className="text-sm font-medium">Who can see it</legend>
                        {choices.map(({ value, title, text, Icon }) => (
                            <label
                                key={value}
                                className={cn(
                                    'flex cursor-pointer items-start gap-3 rounded-lg border p-3 transition-colors',
                                    form.data.visibility === value ? 'border-foreground/60 bg-muted/50' : 'border-border hover:bg-muted/40',
                                )}
                            >
                                <input type="radio" name="visibility" value={value} checked={form.data.visibility === value} onChange={() => form.setData('visibility', value)} className="mt-1" />
                                <span className="min-w-0">
                                    <span className="flex items-center gap-1.5 text-sm font-medium"><Icon className="size-3.5" />{title}</span>
                                    <span className="mt-0.5 block text-sm text-muted-foreground">{text}</span>
                                </span>
                            </label>
                        ))}
                        {form.errors.visibility && <p className="text-sm text-destructive">{form.errors.visibility}</p>}
                    </fieldset>

                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>Cancel</Button>
                        <Button type="submit" disabled={form.processing || form.data.name.trim() === ''}>{collection ? 'Save' : 'Create collection'}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
