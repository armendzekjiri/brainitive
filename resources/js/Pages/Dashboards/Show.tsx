import { CSSProperties, DragEvent, KeyboardEvent, PointerEvent as ReactPointerEvent, useCallback, useEffect, useRef, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import { ArrowLeft, ArrowRight, Check, GripVertical, LayoutDashboard, MoreHorizontal, Pencil, Plus, RefreshCw, Settings2, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import AppLayout from '@/Layouts/AppLayout';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuRadioGroup, DropdownMenuRadioItem, DropdownMenuSeparator, DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { AddWidgetDialog } from '@/components/dashboard/AddWidgetDialog';
import { HEIGHT_LABELS, WIDTHS, WidgetSettingsDialog, type DashboardChoices } from '@/components/dashboard/WidgetSettingsDialog';
import { widgetIcon } from '@/components/dashboard/icons';
import { WidgetBody, WidgetSkeleton } from '@/components/dashboard/renderers';
import { tint } from '@/components/tone';
import { cn } from '@/lib/utils';
import type { DashboardCatalogEntry, DashboardPayload, DashboardSettingValue, DashboardWidget, DashboardWidgetHeight, PageProps } from '@/types';

interface Props extends PageProps {
    workspace: { id: number; name: string; slug: string };
    widgets: DashboardWidget[];
    catalog: DashboardCatalogEntry[];
    columns: { min: number; max: number };
    choices: DashboardChoices;
    maxWidgets: number;
}

const DASHBOARD_COLOR = '#0E83DC';

/**
 * A widget's own width (`--cols` of the 12 columns) counts on wide screens. On a phone everything is full
 * width; on a tablet at most two sit side by side.
 */
const span = (cols: number) => cn('col-span-12 xl:[grid-column:span_var(--cols)_/_span_var(--cols)]', cols <= 6 ? 'md:col-span-6' : 'md:col-span-12');

/** Fixed heights: the content scrolls inside, so widgets in a row can line up. */
const HEIGHTS: Record<DashboardWidgetHeight, string> = { auto: 'flex-1', sm: 'h-44 flex-none overflow-y-auto', md: 'h-72 flex-none overflow-y-auto', lg: 'h-[28rem] flex-none overflow-y-auto' };

const newId = () => `w${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;

/** A widget's settings as its catalog entry starts them. */
function defaultSettings(entry: DashboardCatalogEntry): Record<string, DashboardSettingValue> {
    return Object.fromEntries(entry.settings.map((field) => [field.name, field.type === 'number' || field.type === 'select' ? field.default ?? null : field.type === 'text' || field.type === 'textarea' ? '' : null]));
}

/** Must something be chosen before this widget can show anything? Then its settings open right after adding it. */
const needsSetup = (entry: DashboardCatalogEntry) => entry.settings.some((field) => (['filter', 'board'].includes(field.type) && !field.optional) || field.type === 'textarea');

/**
 * The dashboard (v1.56.0): a person's own page of widgets in a workspace. The layout (order, widths, settings)
 * is saved as a whole; every widget loads its own data, so one slow widget never blocks the page.
 */
export default function DashboardsShow({ workspace, widgets: initial, catalog, columns, choices, maxWidgets }: Props) {
    const [widgets, setWidgets] = useState(initial);
    /** Edit mode: only then can widgets be added, moved, resized, set up and removed. */
    const [arranging, setArranging] = useState(false);
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState<DashboardWidget | null>(null);
    /** Bumped per widget to load its data again (refresh, changed settings). */
    const [versions, setVersions] = useState<Record<string, number>>({});
    const [dragging, setDragging] = useState<string | null>(null);
    const grid = useRef<HTMLUListElement>(null);
    /** The layout as the user left it. Changed together with the state, so the next change builds on this one. */
    const latest = useRef(widgets);
    /** Saves run one after another: each sends the layout as it is when its turn comes. */
    const queue = useRef<Promise<unknown>>(Promise.resolve());
    /** Widgets the server does not know yet: they load their data once their first save went through. */
    const [unsaved, setUnsaved] = useState<Set<string>>(new Set());
    const lastOver = useRef<string | null>(null);

    const entryOf = useCallback((type: string) => catalog.find((entry) => entry.type === type) ?? null, [catalog]);
    const reload = (ids: string[]) => setVersions((current) => ({ ...current, ...Object.fromEntries(ids.map((id) => [id, (current[id] ?? 0) + 1])) }));
    const show = (next: DashboardWidget[]) => {
        latest.current = next;
        setWidgets(next);
    };

    /**
     * Show a new layout at once and save it. Saves are queued, never in parallel: two answers can then not
     * arrive in the wrong order, and a save always carries everything changed until its turn. Resolves to
     * whether the layout is saved. `reloadIds`: widgets whose data must be loaded again afterwards.
     */
    const commit = (next: DashboardWidget[], reloadIds: string[] = []): Promise<boolean> => {
        show(next);
        const run = async () => {
            const sent = latest.current;
            try {
                const response = await axios.put<{ widgets: DashboardWidget[] }>(route('dashboard.update', workspace.slug), { widgets: sent });
                // nothing changed meanwhile: take the server's reading of it (it may have cleaned a setting)
                if (latest.current === sent) show(response.data.widgets);
                // the browser's history keeps the page as it was loaded: without this, Back shows the old layout
                // and the next change would save it over the new one
                router.replaceProp('widgets', response.data.widgets);
                setUnsaved((current) => (current.size === 0 ? current : new Set([...current].filter((id) => !sent.some((w) => w.id === id)))));
                reload(reloadIds);
                return true;
            } catch {
                toast.error('The dashboard could not be saved. Check your connection and change it again.');
                return false;
            }
        };
        const result = queue.current.then(run);
        queue.current = result;
        return result;
    };

    const add = async (entry: DashboardCatalogEntry) => {
        if (latest.current.length >= maxWidgets) {
            toast.error(`A dashboard holds up to ${maxWidgets} widgets.`);
            return;
        }
        const widget: DashboardWidget = { id: newId(), type: entry.type, cols: entry.cols, height: 'auto', title: null, settings: defaultSettings(entry) };
        setAdding(false);
        setUnsaved((current) => new Set(current).add(widget.id));
        const saved = await commit([...latest.current, widget]);
        if (saved && needsSetup(entry) && latest.current.some((w) => w.id === widget.id)) setEditing(widget);
    };

    const move = (id: string, by: -1 | 1) => {
        const index = latest.current.findIndex((w) => w.id === id);
        const target = index + by;
        if (index < 0 || target < 0 || target >= latest.current.length) return;
        const next = [...latest.current];
        [next[index], next[target]] = [next[target], next[index]];
        void commit(next);
    };

    // Drag and drop (the browser's own, as on the boards): the dragged widget takes the place of the one it is over.
    const onDragOver = (event: DragEvent, overId: string) => {
        if (!arranging || !dragging) return;
        event.preventDefault(); // every widget is a place to drop, the dragged one's own included
        if (overId === dragging) {
            lastOver.current = null;
            return;
        }
        // one swap per widget entered: a larger widget still under the pointer after the swap must not swap back
        if (overId === lastOver.current) return;
        const from = latest.current.findIndex((w) => w.id === dragging);
        const to = latest.current.findIndex((w) => w.id === overId);
        if (from < 0 || to < 0) return;
        lastOver.current = overId;
        const next = [...latest.current];
        next.splice(to, 0, ...next.splice(from, 1));
        show(next);
    };
    const orderBefore = useRef<string>('');
    const onDragEnd = () => {
        if (!dragging) return;
        setDragging(null);
        lastOver.current = null;
        if (latest.current.map((w) => w.id).join() !== orderBefore.current) void commit(latest.current);
    };

    const clamp = (cols: number) => Math.max(columns.min, Math.min(columns.max, cols));
    const patch = (id: string, change: Partial<DashboardWidget>) => latest.current.map((w) => (w.id === id ? { ...w, ...change } : w));
    /** Dragging a widget's right edge: its width follows the pointer, in whole columns; saved when let go. */
    const resizeTo = (id: string, clientX: number, left: number) => {
        if (!grid.current) return;
        const gap = parseFloat(getComputedStyle(grid.current).columnGap) || 0;
        const unit = (grid.current.clientWidth + gap) / columns.max;
        const cols = clamp(Math.round((clientX - left + gap) / unit));
        if (latest.current.find((w) => w.id === id)?.cols !== cols) show(patch(id, { cols }));
    };
    const colsBefore = useRef(0);

    return (
        <AppLayout>
            <Head title="Dashboard" />
            <div className="min-h-full bg-card px-6 pb-16 pt-10 md:px-10 xl:px-14">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex min-w-0 items-start gap-4">
                        <span className="flex size-12 shrink-0 items-center justify-center rounded-xl" style={{ background: tint(DASHBOARD_COLOR, 16), color: DASHBOARD_COLOR }} aria-hidden="true">
                            <LayoutDashboard className="size-6" />
                        </span>
                        <div className="min-w-0">
                            <h1 className="text-[28px] font-semibold leading-tight tracking-tight">Dashboard</h1>
                            <p className="mt-1 text-sm text-muted-foreground">Your own view of {workspace.name}. Add what you want to see, drag it where you want it.</p>
                        </div>
                    </div>
                    {arranging ? (
                        <div className="flex gap-2">
                            <Button size="sm" variant="outline" className="h-8 gap-1.5" onClick={() => setAdding(true)}>
                                <Plus className="size-3.5" />
                                Add widget
                            </Button>
                            <Button size="sm" className="h-8 gap-1.5" onClick={() => setArranging(false)}>
                                <Check className="size-3.5" />
                                Done
                            </Button>
                        </div>
                    ) : (
                        <Button size="sm" variant="outline" className="h-8 gap-1.5" onClick={() => setArranging(true)}>
                            <Pencil className="size-3.5" />
                            Edit dashboard
                        </Button>
                    )}
                </div>

                {arranging && (
                    <p className="mt-6 rounded-lg border border-dashed border-primary/40 bg-primary/5 px-4 py-2.5 text-sm text-foreground/80" role="status">
                        You are editing your dashboard: drag a widget by its title to move it, drag its right edge to resize it, and use <span aria-hidden="true">⋯</span><span className="sr-only">its menu</span> for settings, height and removing. Changes are saved as you make them.
                    </p>
                )}

                {widgets.length === 0 ? (
                    <div className="mt-10 rounded-lg border border-dashed border-border px-6 py-16 text-center">
                        <p className="text-base font-medium">Your dashboard is empty</p>
                        <p className="mt-1 text-sm text-muted-foreground">Add widgets for your work, your sprints, your filters and your inboxes.</p>
                        <Button size="sm" className="mt-4 h-8 gap-1.5" onClick={() => { setArranging(true); setAdding(true); }}><Plus className="size-3.5" />Add widget</Button>
                    </div>
                ) : (
                    <ul ref={grid} className="mt-8 grid grid-cols-12 gap-4" aria-label="Widgets">
                        {widgets.map((widget, index) => {
                            const entry = entryOf(widget.type);
                            if (!entry) return null;
                            return (
                                <li
                                    key={widget.id}
                                    style={{ '--cols': widget.cols } as CSSProperties}
                                    className={cn(span(widget.cols), 'min-w-0', dragging === widget.id && 'opacity-50')}
                                    onDragOver={(event) => onDragOver(event, widget.id)}
                                    onDrop={(event) => { event.preventDefault(); onDragEnd(); }}
                                >
                                    <WidgetFrame
                                        workspace={workspace}
                                        widget={widget}
                                        entry={entry}
                                        version={versions[widget.id] ?? 0}
                                        arranging={arranging}
                                        first={index === 0}
                                        last={index === widgets.length - 1}
                                        ready={!unsaved.has(widget.id)}
                                        onDragStart={() => { orderBefore.current = latest.current.map((w) => w.id).join(); lastOver.current = null; setDragging(widget.id); }}
                                        onDragEnd={onDragEnd}
                                        onRefresh={() => reload([widget.id])}
                                        onSettings={() => setEditing(widget)}
                                        onMove={(by) => move(widget.id, by)}
                                        columns={columns}
                                        onWidth={(cols) => { if (clamp(cols) !== widget.cols) void commit(patch(widget.id, { cols: clamp(cols) })); }}
                                        onHeight={(height) => void commit(patch(widget.id, { height }))}
                                        onResizeStart={() => { colsBefore.current = widget.cols; }}
                                        onResizing={(clientX, left) => resizeTo(widget.id, clientX, left)}
                                        onResized={() => { if (latest.current.find((w) => w.id === widget.id)?.cols !== colsBefore.current) void commit(latest.current); }}
                                        onRemove={() => void commit(latest.current.filter((w) => w.id !== widget.id))}
                                    />
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>

            <AddWidgetDialog open={adding} onOpenChange={setAdding} catalog={catalog} onAdd={(entry) => void add(entry)} />
            <WidgetSettingsDialog
                widget={editing}
                entry={editing ? entryOf(editing.type) : null}
                choices={choices}
                onClose={() => setEditing(null)}
                onSave={async (changed) => {
                    // the dialog stays open until the save went through: a failed save must not lose what was typed
                    const saved = await commit(latest.current.map((w) => (w.id === changed.id ? changed : w)), [changed.id]);
                    if (saved) setEditing(null);
                    return saved;
                }}
            />
        </AppLayout>
    );
}

interface FrameProps {
    workspace: { slug: string };
    widget: DashboardWidget;
    entry: DashboardCatalogEntry;
    version: number;
    /** False for a widget the server does not know yet: its data cannot be asked for. */
    ready: boolean;
    /** Edit mode: the drag handle, the resize edge and the full menu are only there then. */
    arranging: boolean;
    first: boolean;
    last: boolean;
    onDragStart: () => void;
    onDragEnd: () => void;
    onRefresh: () => void;
    onSettings: () => void;
    onMove: (by: -1 | 1) => void;
    columns: { min: number; max: number };
    onWidth: (cols: number) => void;
    onHeight: (height: DashboardWidgetHeight) => void;
    /** The right edge is being dragged: the pointer's x and the widget's left edge. */
    onResizeStart: () => void;
    onResizing: (clientX: number, left: number) => void;
    onResized: () => void;
    onRemove: () => void;
}

function WidgetFrame({ workspace, widget, entry, version, ready, arranging, first, last, columns, onDragStart, onDragEnd, onRefresh, onSettings, onMove, onWidth, onHeight, onResizeStart, onResizing, onResized, onRemove }: FrameProps) {
    const [payload, setPayload] = useState<DashboardPayload | null>(null);
    const [loading, setLoading] = useState(true);
    const Icon = widgetIcon(entry.icon);
    // "Issues by …" names what it counts by once that is chosen
    const groupBy = entry.type === 'filter_chart' ? entry.settings.find((field) => field.name === 'group')?.options?.[String(widget.settings.group ?? '')] : undefined;
    const title = widget.title ?? (groupBy ? `Issues by ${groupBy.toLowerCase()}` : entry.title);

    useEffect(() => {
        if (!ready) return;
        let alive = true;
        setLoading(true);
        axios.get<DashboardPayload>(route('dashboard.widgets.data', [workspace.slug, widget.id]))
            .then((response) => { if (alive) setPayload(response.data); })
            .catch(() => { if (alive) setPayload({ kind: 'error', message: 'This widget could not be loaded.' }); })
            .finally(() => { if (alive) setLoading(false); });
        return () => { alive = false; };
    }, [workspace.slug, widget.id, version, ready]);

    const total = payload?.kind === 'list' && typeof payload.total === 'number' ? payload.total : null;

    const frame = useRef<HTMLElement>(null);
    const onEdgeDown = (event: ReactPointerEvent<HTMLDivElement>) => {
        if (!frame.current) return;
        event.preventDefault();
        const left = frame.current.getBoundingClientRect().left;
        onResizeStart();
        const move = (e: PointerEvent) => onResizing(e.clientX, left);
        const up = () => {
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', up);
            window.removeEventListener('pointercancel', up);
            document.body.style.removeProperty('cursor');
            document.body.style.removeProperty('user-select');
            onResized();
        };
        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';
        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', up);
        // a touch the browser takes over (scroll, gesture) ends the resize too
        window.addEventListener('pointercancel', up);
    };
    const onEdgeKey = (event: KeyboardEvent<HTMLDivElement>) => {
        const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;
        if (step === 0) return;
        event.preventDefault();
        onWidth(widget.cols + step);
    };

    return (
        <article ref={frame} aria-label={title} aria-busy={loading} className={cn('group/widget relative flex h-full flex-col rounded-lg border bg-card', arranging ? 'border-dashed border-primary/50' : 'border-border')}>
            {/* in edit mode the whole title bar is the handle: drag it onto another widget's place */}
            <header
                draggable={arranging}
                onDragStart={arranging ? (event) => { event.dataTransfer.effectAllowed = 'move'; event.dataTransfer.setData('text/plain', widget.id); onDragStart(); } : undefined}
                onDragEnd={arranging ? onDragEnd : undefined}
                title={arranging ? 'Drag to move' : undefined}
                className={cn('flex items-center gap-2 border-b border-border/70 px-3 py-2', arranging && 'cursor-grab active:cursor-grabbing')}
            >
                {arranging && <GripVertical className="-ml-1 size-4 shrink-0 text-muted-foreground" aria-hidden="true" />}
                <Icon className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                <h2 className="min-w-0 flex-1 truncate text-sm font-semibold">{title}</h2>
                {total !== null && <span className="shrink-0 rounded-full bg-muted px-2 py-0.5 text-xs font-medium tabular-nums text-muted-foreground">{total}</span>}
                {!arranging && (
                    <Button size="icon" variant="ghost" className="-mr-1 size-7 text-muted-foreground opacity-0 focus-visible:opacity-100 group-hover/widget:opacity-100 [@media(hover:none)]:opacity-70" aria-label={`Refresh “${title}”`} onClick={onRefresh}>
                        <RefreshCw className={cn('size-3.5', loading && 'animate-spin')} />
                    </Button>
                )}
                {arranging && <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button size="icon" variant="ghost" className="-mr-1 size-7 text-muted-foreground" aria-label={`${title}: more`}><MoreHorizontal className="size-4" /></Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" className="w-52">
                        <DropdownMenuItem onSelect={onSettings}><Settings2 className="mr-2 size-4" />Settings</DropdownMenuItem>
                        <DropdownMenuItem onSelect={onRefresh}><RefreshCw className="mr-2 size-4" />Refresh</DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem disabled={first} onSelect={() => onMove(-1)}><ArrowLeft className="mr-2 size-4" />Move earlier</DropdownMenuItem>
                        <DropdownMenuItem disabled={last} onSelect={() => onMove(1)}><ArrowRight className="mr-2 size-4" />Move later</DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuLabel className="text-xs font-medium text-muted-foreground">Width</DropdownMenuLabel>
                        <DropdownMenuRadioGroup value={String(widget.cols)} onValueChange={(cols) => onWidth(Number(cols))}>
                            {WIDTHS.map((width) => <DropdownMenuRadioItem key={width.cols} value={String(width.cols)}>{width.label}</DropdownMenuRadioItem>)}
                        </DropdownMenuRadioGroup>
                        <DropdownMenuSeparator />
                        <DropdownMenuLabel className="text-xs font-medium text-muted-foreground">Height</DropdownMenuLabel>
                        <DropdownMenuRadioGroup value={widget.height} onValueChange={(height) => onHeight(height as DashboardWidgetHeight)}>
                            {(Object.keys(HEIGHT_LABELS) as DashboardWidgetHeight[]).map((height) => <DropdownMenuRadioItem key={height} value={height}>{HEIGHT_LABELS[height]}</DropdownMenuRadioItem>)}
                        </DropdownMenuRadioGroup>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem onSelect={onRemove} className="text-destructive focus:text-destructive"><Trash2 className="mr-2 size-4" />Remove</DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>}
            </header>
            {/* a fixed height is the body's own height (not a flex basis, which a column's content overrules) */}
            <div className={cn('min-w-0 px-3 py-2.5', HEIGHTS[widget.height])}>
                {payload === null ? <WidgetSkeleton /> : <WidgetBody payload={payload} onSetup={onSettings} fill={widget.height !== 'auto'} />}
            </div>
            {/* the right edge (edit mode): drag it (or use the arrow keys) to make the widget wider or narrower. Wide
                screens only: below that every widget takes its row anyway */}
            {arranging && <div
                role="separator"
                aria-orientation="vertical"
                aria-label={`Width of “${title}”: ${widget.cols} of ${columns.max} columns`}
                aria-valuenow={widget.cols}
                aria-valuemin={columns.min}
                aria-valuemax={columns.max}
                tabIndex={0}
                title="Drag to resize"
                onPointerDown={onEdgeDown}
                onKeyDown={onEdgeKey}
                className="absolute -right-2 bottom-3 top-3 z-10 hidden w-3 cursor-col-resize touch-none items-center justify-center rounded outline-none focus-visible:[&>span]:bg-primary focus-visible:[&>span]:opacity-100 xl:flex"
            >
                <span className="h-10 w-1 rounded-full bg-primary/60" />
            </div>}
        </article>
    );
}
