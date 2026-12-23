import { useEffect, useMemo, useState } from 'react';
import { Search } from 'lucide-react';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import type { DashboardCatalogEntry } from '@/types';
import { widgetIcon } from './icons';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    catalog: DashboardCatalogEntry[];
    onAdd: (entry: DashboardCatalogEntry) => void;
}

/** The widget catalog (v1.56.0), grouped, with a search box. Choosing one adds it to the end of the dashboard. */
export function AddWidgetDialog({ open, onOpenChange, catalog, onAdd }: Props) {
    const [query, setQuery] = useState('');
    // every opening starts with the whole catalog, however the dialog was closed
    useEffect(() => { if (open) setQuery(''); }, [open]);
    const groups = useMemo(() => {
        const needle = query.trim().toLowerCase();
        const shown = catalog.filter((entry) => needle === '' || `${entry.title} ${entry.description} ${entry.group}`.toLowerCase().includes(needle));
        return shown.reduce<Record<string, DashboardCatalogEntry[]>>((all, entry) => ({ ...all, [entry.group]: [...(all[entry.group] ?? []), entry] }), {});
    }, [catalog, query]);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            {/* A fixed frame: the title and the search stay put, only the catalog scrolls. The height is set inline so
                the popup can never grow past the window, whatever the screen. */}
            <DialogContent className="flex flex-col gap-0 overflow-hidden p-0 sm:max-w-3xl" style={{ maxHeight: 'min(86vh, 760px)' }}>
                <div className="space-y-4 border-b border-border px-6 pb-4 pt-6">
                    <DialogHeader>
                        <DialogTitle>Add a widget</DialogTitle>
                        <DialogDescription>Pick what you want to see. You can change its settings and size afterwards.</DialogDescription>
                    </DialogHeader>
                    <div className="relative">
                        <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input type="search" aria-label="Search widgets" placeholder="Search widgets…" className="pl-8" value={query} onChange={(e) => setQuery(e.target.value)} />
                    </div>
                </div>
                <div className="min-h-0 flex-1 space-y-5 overflow-y-auto px-6 py-4">
                    {Object.keys(groups).length === 0 && <p className="py-6 text-center text-sm text-muted-foreground">No widget matches.</p>}
                    {Object.entries(groups).map(([group, entries]) => (
                        <section key={group} aria-label={group}>
                            <h3 className="mb-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{group}</h3>
                            <ul className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                {entries.map((entry) => {
                                    const Icon = widgetIcon(entry.icon);
                                    return (
                                        <li key={entry.type}>
                                            <button
                                                type="button"
                                                onClick={() => onAdd(entry)}
                                                className="flex h-full w-full items-start gap-3 rounded-lg border border-border p-3 text-left transition-colors hover:border-foreground/30 hover:bg-muted/40"
                                            >
                                                <span className="flex size-8 shrink-0 items-center justify-center rounded-md bg-muted text-foreground/80"><Icon className="size-4" /></span>
                                                <span className="min-w-0">
                                                    <span className="block text-sm font-medium">{entry.title}</span>
                                                    <span className="block text-[13px] leading-snug text-muted-foreground">{entry.description}</span>
                                                </span>
                                            </button>
                                        </li>
                                    );
                                })}
                            </ul>
                        </section>
                    ))}
                </div>
            </DialogContent>
        </Dialog>
    );
}
