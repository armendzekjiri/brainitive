import React, { createContext, useContext, useMemo, useState, type FormEvent } from 'react';
import { router } from '@inertiajs/react';
import { toast } from 'sonner';
import { ExternalLink, Files, Link2, Loader2, MoreHorizontal, PanelTopOpen, Pencil, Pin, PinOff, Settings, Trash2 } from 'lucide-react';
import type { PageProps, SidebarPinType, Workspace } from '@/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { ContextMenu, ContextMenuContent, ContextMenuItem, ContextMenuSeparator, ContextMenuTrigger } from '@/components/ui/context-menu';
import { isPinned, togglePin, useSidebarPreferences } from '@/lib/sidebarPreferences';
import type { SidebarProject } from '@/components/sidebar/pins';

/*
 * The menu of a board / list / plan / helpdesk / lead-form row in the sidebar (GitHub #155, second
 * part): on the row's ⋯ and on right-click, like the page rows' menu (PageItemMenu.tsx).
 *
 * Open, Open in new tab, Copy link and Pin are for everyone who sees the row. Rename…, Settings
 * (boards, helpdesks) and Duplicate (plans: the only kind with a duplicate endpoint) are for people
 * who may edit the project's content (`can_edit_content`); Delete is for project admins
 * (`can_delete_content`). Both flags come with the sidebar payload (HandleInertiaRequests) and
 * mirror the five policies; the server checks again on every request.
 */

export type ContentKind = 'board' | 'list' | 'plan' | 'helpdesk' | 'lead_form';

export interface ContentRef {
    kind: ContentKind;
    id: number;
}

interface ContentItem extends ContentRef {
    name: string;
    slug: string;
}

const KINDS: Record<ContentKind, {
    label: string;
    show: string;
    update: string;
    updateMethod: 'put' | 'patch';
    destroy: string;
    settings?: string;
    duplicate?: string;
    /** what goes with it when it is deleted */
    loss: string;
}> = {
    board: { label: 'board', show: 'boards.show', update: 'boards.update', updateMethod: 'put', destroy: 'boards.destroy', settings: 'boards.edit', loss: 'Its columns and all of its issues are deleted with it.' },
    list: { label: 'list', show: 'task-lists.show', update: 'task-lists.update', updateMethod: 'put', destroy: 'task-lists.destroy', loss: 'All of its tasks are deleted with it.' },
    plan: { label: 'plan', show: 'plans.show', update: 'plans.update', updateMethod: 'patch', destroy: 'plans.destroy', duplicate: 'plans.duplicate', loss: 'Its bars, milestones and links are deleted with it.' },
    helpdesk: { label: 'helpdesk', show: 'helpdesks.show', update: 'helpdesks.update', updateMethod: 'put', destroy: 'helpdesks.destroy', settings: 'helpdesks.edit', loss: 'Its tickets are deleted with it, and its public form and widget stop working.' },
    lead_form: { label: 'lead form', show: 'lead-forms.show', update: 'lead-forms.update', updateMethod: 'put', destroy: 'lead-forms.destroy', loss: 'Its public form stops working. Leads already on the board stay.' },
};

interface ContentItemMenuValue {
    canEdit: boolean;
    canDelete: boolean;
    projectId: number;
    find: (ref: ContentRef) => ContentItem | null;
    url: (item: ContentItem, name?: 'show' | 'settings') => string;
    openRename: (item: ContentItem) => void;
    duplicate: (item: ContentItem) => void;
    openDelete: (item: ContentItem) => void;
}

const ContentItemMenuContext = createContext<ContentItemMenuValue | null>(null);

class RequestFailed extends Error {
    constructor(public status: number, public data: { message?: string; errors?: Record<string, string[]> } | null) {
        super('request failed');
    }
}

/**
 * Rename / delete through the kinds' normal endpoints. They answer with a redirect (they are the
 * settings pages' form endpoints); a browser would follow it with the same PUT / DELETE and get a
 * 405, so the redirect is not followed: reaching it means the change is saved. Errors (403, 422)
 * come back as JSON.
 */
async function send(method: 'PUT' | 'PATCH' | 'DELETE', url: string, body?: Record<string, unknown>): Promise<void> {
    const token = decodeURIComponent(document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
    const response = await fetch(url, {
        method,
        redirect: 'manual',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': token },
        body: body ? JSON.stringify(body) : undefined,
    });
    if (response.type === 'opaqueredirect' || response.ok) return;
    throw new RequestFailed(response.status, await response.json().catch(() => null));
}

function firstError(error: unknown, fallback: string): string {
    if (!(error instanceof RequestFailed)) return fallback;
    if (error.status === 403) return 'You can\'t change this item.';
    return (error.data?.errors ? Object.values(error.data.errors)[0]?.[0] : undefined) ?? error.data?.message ?? fallback;
}

/** Is the browser on this item (or a page below it)? Deleting / renaming it then needs a navigation. */
function isOpen(url: string): boolean {
    const target = new URL(url, window.location.origin).pathname.replace(/\/+$/, '');
    const current = window.location.pathname.replace(/\/+$/, '');
    return current === target || current.startsWith(`${target}/`);
}

/**
 * State of one project's content row menus: the context value and the dialogs (rename, delete
 * confirmation) to mount once.
 */
export function useContentItemMenuState(workspace: Workspace, project: SidebarProject) {
    const [renaming, setRenaming] = useState<ContentItem | null>(null);
    const [name, setName] = useState('');
    const [renameError, setRenameError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState<ContentItem | null>(null);

    const value = useMemo<ContentItemMenuValue>(() => {
        const sources: Record<ContentKind, { id: number; name: string; slug: string }[]> = {
            board: project.boards ?? [],
            list: project.task_lists ?? [],
            plan: project.plans ?? [],
            helpdesk: project.helpdesks ?? [],
            lead_form: project.lead_forms ?? [],
        };
        const url: ContentItemMenuValue['url'] = (item, which = 'show') =>
            route(which === 'settings' ? KINDS[item.kind].settings! : KINDS[item.kind].show, [workspace.slug, project.slug, item.slug]);
        return {
            canEdit: !!project.can_edit_content,
            canDelete: !!project.can_delete_content,
            projectId: project.id,
            find: (ref) => {
                const found = sources[ref.kind].find((entry) => entry.id === ref.id);
                return found ? { kind: ref.kind, id: found.id, name: found.name, slug: found.slug } : null;
            },
            url,
            openRename: (item) => { setRenaming(item); setName(item.name); setRenameError(null); },
            duplicate: (item) => {
                const kind = KINDS[item.kind];
                if (!kind.duplicate) return;
                // like the plan page's own "Duplicate": the copy opens
                router.post(route(kind.duplicate, [workspace.slug, project.slug, item.slug]), {}, {
                    onError: () => toast.error(`Could not duplicate the ${kind.label}.`),
                });
            },
            openDelete: (item) => setDeleting(item),
        };
    }, [workspace.slug, project]);

    const submitRename = async (e: FormEvent) => {
        e.preventDefault();
        if (!renaming || saving) return;
        const next = name.trim();
        if (next === '' || next === renaming.name) { setRenaming(null); return; }
        const kind = KINDS[renaming.kind];
        const wasOpen = isOpen(value.url(renaming));
        setSaving(true);
        try {
            await send(kind.updateMethod === 'patch' ? 'PATCH' : 'PUT', route(kind.update, [workspace.slug, project.slug, renaming.slug]), { name: next });
            toast.success(`Renamed to “${next}”`);
            const renamed = renaming;
            setRenaming(null);
            // a list's address follows its name: when it is the open page, go to the new address
            router.reload({
                only: ['currentWorkspace'],
                onSuccess: (page) => {
                    if (!wasOpen || renamed.kind !== 'list') return;
                    const fresh = (page.props as unknown as PageProps).currentWorkspace?.projects
                        ?.find((p) => p.id === project.id)?.task_lists?.find((l) => l.id === renamed.id);
                    if (fresh && fresh.slug !== renamed.slug) router.visit(route(kind.show, [workspace.slug, project.slug, fresh.slug]));
                    else router.reload();
                },
            });
            if (wasOpen && renamed.kind !== 'list') router.reload();
        } catch (error) {
            setRenameError(firstError(error, `Could not rename the ${kind.label}.`));
        } finally {
            setSaving(false);
        }
    };

    const confirmDelete = async () => {
        if (!deleting) return;
        const item = deleting;
        const kind = KINDS[item.kind];
        const wasOpen = isOpen(value.url(item));
        setDeleting(null);
        try {
            await send('DELETE', route(kind.destroy, [workspace.slug, project.slug, item.slug]));
            toast.success(`Deleted “${item.name}”`);
            // the open item is gone: go to the project; otherwise stay and refresh the sidebar
            if (wasOpen) router.visit(route('projects.show', [workspace.slug, project.slug]));
            else router.reload({ only: ['currentWorkspace'] });
        } catch (error) {
            toast.error(firstError(error, `Could not delete the ${kind.label}.`));
        }
    };

    const dialogs = (
        <>
            <Dialog open={!!renaming} onOpenChange={(open) => { if (!open) setRenaming(null); }}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Rename {renaming ? KINDS[renaming.kind].label : 'item'}</DialogTitle>
                        <DialogDescription>
                            {renaming?.kind === 'list' ? 'The list’s address changes with its name; old links to it stop working.' : 'Links to it keep working.'}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submitRename}>
                        <div className="space-y-2 py-4">
                            <Label htmlFor="content-rename-name">Name</Label>
                            <Input id="content-rename-name" value={name} onChange={(e) => setName(e.target.value)} maxLength={255} required autoFocus />
                            {renameError && <p className="text-sm text-destructive">{renameError}</p>}
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setRenaming(null)}>Cancel</Button>
                            <Button type="submit" disabled={saving}>
                                {saving && <Loader2 className="mr-2 size-4 animate-spin" />}
                                Rename
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <AlertDialog open={!!deleting} onOpenChange={(open) => { if (!open) setDeleting(null); }}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete this {deleting ? KINDS[deleting.kind].label : 'item'}?</AlertDialogTitle>
                        <AlertDialogDescription>
                            “{deleting?.name}” is deleted for everyone. {deleting ? KINDS[deleting.kind].loss : ''} This cannot be undone.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction onClick={() => void confirmDelete()} className="bg-destructive text-destructive-foreground hover:bg-destructive/90">
                            Delete
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );

    return { value, dialogs, Provider: ContentItemMenuContext.Provider };
}

interface Action {
    key: string;
    label: string;
    icon: React.ComponentType<{ className?: string }>;
    onSelect: () => void;
    destructive?: boolean;
    /** a separator goes above this entry */
    group?: boolean;
}

const PIN_TYPES: Record<ContentKind, SidebarPinType> = { board: 'board', list: 'list', plan: 'plan', helpdesk: 'helpdesk', lead_form: 'lead_form' };

/** The item behind a row and the entries the user may use on it, in menu order. */
function useActions(ref: ContentRef): { item: ContentItem | null; actions: Action[] } {
    const menu = useContext(ContentItemMenuContext);
    const prefs = useSidebarPreferences();
    const item = menu?.find(ref) ?? null;
    if (!menu || !item) return { item: null, actions: [] };

    const url = menu.url(item);
    const pinned = isPinned(prefs, menu.projectId, PIN_TYPES[item.kind], item.id);
    const actions: Action[] = [
        { key: 'open', label: 'Open', icon: PanelTopOpen, onSelect: () => router.visit(url) },
        { key: 'open-tab', label: 'Open in new tab', icon: ExternalLink, onSelect: () => { window.open(url, '_blank', 'noopener'); } },
        {
            key: 'copy-link',
            label: 'Copy link',
            icon: Link2,
            onSelect: () => {
                navigator.clipboard.writeText(url).then(() => toast.success('Link copied')).catch(() => toast.error('Could not copy the link'));
            },
        },
        {
            key: 'pin',
            label: pinned ? 'Unpin from sidebar' : 'Pin to sidebar',
            icon: pinned ? PinOff : Pin,
            onSelect: () => togglePin(menu.projectId, { type: PIN_TYPES[item.kind], id: item.id }),
        },
    ];
    if (menu.canEdit) {
        actions.push({ key: 'rename', label: 'Rename…', icon: Pencil, onSelect: () => menu.openRename(item), group: true });
        if (KINDS[item.kind].duplicate) actions.push({ key: 'duplicate', label: 'Duplicate', icon: Files, onSelect: () => menu.duplicate(item) });
        if (KINDS[item.kind].settings) actions.push({ key: 'settings', label: 'Settings', icon: Settings, onSelect: () => router.visit(menu.url(item, 'settings')) });
    }
    if (menu.canDelete) {
        actions.push({ key: 'delete', label: 'Delete', icon: Trash2, onSelect: () => menu.openDelete(item), destructive: true, group: true });
    }
    return { item, actions };
}

/** "⋯" on a sidebar board / list / plan / helpdesk / lead-form row. */
export function ContentRowMenu({ item: ref }: { item: ContentRef }) {
    const { item, actions } = useActions(ref);
    if (!item) return null;
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="ghost"
                    size="icon"
                    className="size-6 shrink-0 opacity-0 hover:bg-foreground/10 hover:text-foreground group-hover/row:opacity-100 focus-visible:opacity-100 data-[state=open]:opacity-100 [@media(hover:none)]:opacity-60"
                    aria-label={`More actions for ${item.name}`}
                    onClick={(e) => e.stopPropagation()}
                >
                    <MoreHorizontal className="size-3.5" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="w-48" onClick={(e) => e.stopPropagation()}>
                {actions.map(({ key, label, icon: Icon, onSelect, destructive, group }, index) => (
                    <React.Fragment key={key}>
                        {group && index > 0 && <DropdownMenuSeparator />}
                        <DropdownMenuItem onSelect={onSelect} className={destructive ? 'text-destructive focus:text-destructive' : undefined}>
                            <Icon className="mr-2 size-4" />
                            {label}
                        </DropdownMenuItem>
                    </React.Fragment>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Right-click on the row opens the same menu as its ⋯ (not on touch screens, like the page rows). */
export function ContentRowContextMenu({ item: ref, children }: { item: ContentRef; children: React.ReactElement }) {
    const { item, actions } = useActions(ref);
    const coarsePointer = useMemo(() => typeof window !== 'undefined' && !!window.matchMedia?.('(pointer: coarse)').matches, []);
    if (!item) return children;
    return (
        <ContextMenu>
            <ContextMenuTrigger asChild disabled={coarsePointer}>{children}</ContextMenuTrigger>
            <ContextMenuContent className="w-48" aria-label={`Actions for ${item.name}`}>
                {actions.map(({ key, label, icon: Icon, onSelect, destructive, group }, index) => (
                    <React.Fragment key={key}>
                        {group && index > 0 && <ContextMenuSeparator />}
                        <ContextMenuItem onSelect={onSelect} className={destructive ? 'text-destructive focus:text-destructive' : undefined}>
                            <Icon className="mr-2 size-4" />
                            {label}
                        </ContextMenuItem>
                    </React.Fragment>
                ))}
            </ContextMenuContent>
        </ContextMenu>
    );
}
