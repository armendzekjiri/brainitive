import { type ReactNode, useEffect, useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Ban, ChevronDown, ExternalLink, FileCheck2, FileSignature, Files, Lock, MoreHorizontal, Pencil, Plus, Search, ShieldCheck, Trash2, Undo2, UserPlus, Users, X } from 'lucide-react';
import { toast } from 'sonner';
import AppLayout from '@/Layouts/AppLayout';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { ContractDialog } from '@/components/contracts/ContractDialog';
import {
    CONTRACTS_COLOR, CONTRACT_COLLECTIONS, COLLECTION_SUGGESTIONS, CONTRACT_CYCLES, KINDS, KindGlyph, NextStepChip, costLabel, formatMoney,
} from '@/components/contracts/shared';
import { CollectionDialog } from '@/components/documents/CollectionDialog';
import { PeopleDialog } from '@/components/documents/PeopleDialog';
import { toastErrors, toastFlash } from '@/components/documents/shared';
import { tint } from '@/components/tone';
import { cn } from '@/lib/utils';
import type { ContractCollectionSummary, ContractCostTotal, ContractKind, ContractReminderUnit, ContractSummary, DocumentCollectionPerson, PageProps } from '@/types';

interface Props extends PageProps {
    workspace: { id: number; name: string; slug: string };
    /** `in`: "personal", a collection's uuid, or "" for everything. `kind`: "contract", "warranty", or "" for both. */
    filters: { in: string; kind: ContractKind | ''; q: string };
    /** The reader's calendar day (Y-m-d). */
    today: string;
    contracts: ContractSummary[];
    /** There are more than the list shows. */
    truncated: boolean;
    /** The contract a link (reminder, search) asked for: shown in the dialog. */
    opened: ContractSummary | null;
    collections: ContractCollectionSummary[];
    currencies: string[];
    /** `kinds`: of the open place, what the kind filter would show. */
    counts: { personal: number; all: number; kinds: Record<ContractKind, number> };
    /** About the open place, whatever the list is filtered by. `running` = contracts, `warranties` = still valid. */
    summary: {
        running: number; warranties: number; totals: ContractCostTotal[]; ending: { contracts: number; warranties: number };
        upcoming: ContractSummary[]; upcoming_count: number; days: number;
    };
    people: DocumentCollectionPerson[] | null;
    members: { id: number; name: string; email: string }[] | null;
    can: { create: boolean; add: boolean };
    defaultCurrency: string;
    reminderDefaults: { reminder_amount: number; reminder_unit: ContractReminderUnit; reminder_repeat_days: number; reminder_times: number };
    documentChoices?: { uuid: string; title: string }[];
}

const RAIL_ROW = 'flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-sm transition-colors';
const RAIL_LABEL = 'px-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground';

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

/** Contracts & warranties (v1.56.0): what is running in the workspace, when it renews or ends, and what to act on next. */
export default function ContractsIndex({ workspace, filters, today, contracts, truncated, opened, collections, currencies, counts, summary, people, members, can, defaultCurrency, reminderDefaults, documentChoices }: Props) {
    const active = collections.find((c) => c.uuid === filters.in) ?? null;
    const manages = active?.access === 'manager';

    const [query, setQuery] = useState(filters.q);
    // the documents for the dialog's picker come once, on request; every later visit answers without them
    const choices = useRef(documentChoices);
    if (documentChoices !== undefined) choices.current = documentChoices;
    const [creating, setCreating] = useState(false);
    /** Below the `lg` breakpoint collections and the kind filter are folded away, so the list comes first. */
    const [railOpen, setRailOpen] = useState(false);
    /** The open entry is named by its uuid and read from the page's props, so the dialog follows what the server answers (reminders stopped, …); `snapshot` is what it was when it is no longer listed. */
    const [dialog, setDialog] = useState<{ open: boolean; kind: ContractKind; snapshot: ContractSummary | null }>({ open: opened !== null, kind: opened?.kind ?? 'contract', snapshot: opened });
    const add = (kind: ContractKind) => setDialog({ open: true, kind, snapshot: null });
    const show = (contract: ContractSummary) => setDialog({ open: true, kind: contract.kind, snapshot: contract });
    const openUuid = dialog.snapshot?.uuid;
    const dialogContract = openUuid === undefined ? null
        : contracts.find((c) => c.uuid === openUuid) ?? (opened?.uuid === openUuid ? opened : null) ?? summary.upcoming.find((c) => c.uuid === openUuid) ?? dialog.snapshot;
    const [collectionDialog, setCollectionDialog] = useState<{ open: boolean; edit: ContractCollectionSummary | null }>({ open: false, edit: null });
    const [sharing, setSharing] = useState(false);
    const [deletingCollection, setDeletingCollection] = useState(false);
    const [deleting, setDeleting] = useState<ContractSummary | null>(null);
    const firstRender = useRef(true);
    /** The query this page last asked for, to tell its own answers from someone else's change of `q`. */
    const sentQuery = useRef(filters.q);

    const link = (changes: Partial<Props['filters']> = {}) => {
        const next = { ...filters, ...changes };
        return route('contracts.index', {
            workspace: workspace.slug,
            ...(next.in ? { in: next.in } : {}),
            ...(next.kind ? { kind: next.kind } : {}),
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
        // only the typed query triggers a search; places and kinds are links
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [query]);
    // Take the server's `q` only when it is not the answer to our own search (a redirect that drops it, say):
    // otherwise the answer to "het" would overwrite the "hetzner" typed meanwhile.
    useEffect(() => {
        if (filters.q === sentQuery.current) return;
        sentQuery.current = filters.q;
        setQuery(filters.q);
    }, [filters.q]);

    // A link to one entry (a reminder, a search result) opens it.
    useEffect(() => {
        if (opened) show(opened);
        // only when another contract is asked for, not on every refresh of the same one
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [opened?.uuid]);

    const closeDialog = (open: boolean) => {
        setDialog((current) => ({ ...current, open }));
        // the address still names the contract: go back to the list it is in
        if (!open && opened) router.get(link(), {}, { preserveState: true, preserveScroll: true, replace: true });
    };

    const setCancelled = (contract: ContractSummary, cancelled: boolean) => {
        router.put(route('contracts.update', [workspace.slug, contract.uuid]), { cancelled_at: cancelled ? today : null }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => toast.success(cancelled ? `“${contract.name}” marked as cancelled` : `“${contract.name}” is running again`),
            onError: (errors) => toastErrors(errors, 'The contract could not be changed.'),
        });
    };

    const deleteContract = () => {
        if (!deleting) return;
        router.delete(route('contracts.destroy', [workspace.slug, deleting.uuid]), {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, 'Deleted'),
            onError: () => toast.error('It could not be deleted.'),
            onFinish: () => setDeleting(null),
        });
    };

    const deleteCollection = () => {
        if (!active) return;
        router.delete(route('contracts.collections.destroy', [workspace.slug, active.uuid]), {
            onSuccess: (page) => toastFlash(page, 'Collection deleted'),
            onError: () => toast.error('The collection could not be deleted.'),
            onFinish: () => setDeletingCollection(false),
        });
    };

    const createSuggested = (suggestion: (typeof COLLECTION_SUGGESTIONS)[number]) => {
        if (creating) return; // a double click would make the collection twice
        router.post(route('contracts.collections.store', workspace.slug), { name: suggestion.name, visibility: suggestion.visibility, color: suggestion.color }, {
            onStart: () => setCreating(true),
            onFinish: () => setCreating(false),
            onSuccess: (page) => toastFlash(page, 'Collection created'),
            onError: (errors) => toastErrors(errors, 'The collection could not be created.'),
        });
    };

    const heading = filters.in === 'personal' ? 'Personal' : active ? active.name : 'Everything';
    const filtered = filters.q !== '' || filters.kind !== '';
    const firstTotal = summary.totals[0] ?? null;
    const endingSoon = summary.ending.contracts + summary.ending.warranties;
    const kindRows: { kind: ContractKind | ''; label: string; count: number }[] = [
        { kind: '', label: 'All', count: counts.kinds.contract + counts.kinds.warranty },
        { kind: 'contract', label: KINDS.contract.plural, count: counts.kinds.contract },
        { kind: 'warranty', label: KINDS.warranty.plural, count: counts.kinds.warranty },
    ];

    return (
        <AppLayout>
            <Head title="Contracts & warranties" />
            <div className="min-h-full bg-card px-6 pb-16 pt-10 md:px-10 xl:px-14">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex min-w-0 items-start gap-4">
                        <span className="flex size-12 shrink-0 items-center justify-center rounded-xl" style={{ background: tint(CONTRACTS_COLOR, 16), color: CONTRACTS_COLOR }} aria-hidden="true">
                            <FileSignature className="size-6" />
                        </span>
                        <div className="min-w-0">
                            <h1 className="text-[28px] font-semibold leading-tight tracking-tight">Contracts &amp; warranties</h1>
                            <p className="mt-1 text-sm text-muted-foreground">What is running, when it renews or ends, and a reminder before you have to act.</p>
                        </div>
                    </div>
                    {can.add && (
                        <div className="flex gap-2">
                            <Button size="sm" variant="outline" className="h-8 gap-1.5" onClick={() => add('warranty')}>
                                <ShieldCheck className="size-3.5" />
                                New warranty
                            </Button>
                            <Button size="sm" className="h-8 gap-1.5" onClick={() => add('contract')}>
                                <Plus className="size-3.5" />
                                New contract
                            </Button>
                        </div>
                    )}
                </div>

                <section aria-label={`Overview of ${heading}`} className="mt-8 grid gap-3 md:grid-cols-3">
                    <SummaryTile label="Running">
                        <p className="mt-1 text-2xl font-semibold tabular-nums tracking-tight">{summary.running + summary.warranties}</p>
                        <p className="mt-0.5 text-sm text-foreground/80">{plural(summary.running, 'contract', 'contracts')} running · {plural(summary.warranties, 'warranty', 'warranties')} valid</p>
                        {firstTotal && (
                            <p className="mt-1 text-[13px] tabular-nums text-muted-foreground">
                                {summary.totals.map((total) => `${formatMoney(total.monthly, total.currency)} per month, ${formatMoney(total.yearly, total.currency)} per year`).join(' · ')}
                            </p>
                        )}
                    </SummaryTile>
                    <SummaryTile label={`Ending in the next ${summary.days} days`}>
                        <p className="mt-1 text-2xl font-semibold tabular-nums tracking-tight">{endingSoon}</p>
                        <p className="mt-0.5 text-sm text-foreground/80">
                            {endingSoon === 0 ? 'Nothing stops running soon.' : `${plural(summary.ending.contracts, 'contract', 'contracts')} · ${plural(summary.ending.warranties, 'warranty', 'warranties')}`}
                        </p>
                        <p className="mt-1 text-[13px] text-muted-foreground">Contracts that renew by themselves are not counted.</p>
                    </SummaryTile>
                    <SummaryTile label="Next to act on">
                        {summary.upcoming.length === 0 ? (
                            <p className="mt-1 text-sm text-muted-foreground">Nothing in the next {summary.days} days.</p>
                        ) : (
                            <ul className="mt-1 space-y-1" aria-label="Next to act on">
                                {summary.upcoming.slice(0, 3).map((contract) => (
                                    <li key={contract.uuid}>
                                        <button type="button" onClick={() => show(contract)} className="-mx-1.5 flex w-[calc(100%+0.75rem)] items-center justify-between gap-2 rounded-md px-1.5 py-1 text-left text-sm hover:bg-muted/60">
                                            <span className="truncate font-medium">{contract.name}</span>
                                            <NextStepChip contract={contract} today={today} />
                                        </button>
                                    </li>
                                ))}
                                {summary.upcoming_count > 3 && <li className="text-[13px] text-muted-foreground">and {summary.upcoming_count - 3} more in the next {summary.days} days</li>}
                            </ul>
                        )}
                    </SummaryTile>
                </section>

                <div className="mt-8 grid gap-x-10 gap-y-8 lg:grid-cols-[230px_minmax(0,1fr)]">
                    <nav aria-label="Places and kinds" className="space-y-6">
                        <ul className="space-y-0.5">
                            <li>
                                <RailLink href={link({ in: '' })} current={filters.in === ''} count={counts.all}>
                                    <Files className="size-4 shrink-0 text-muted-foreground" />
                                    <span className="truncate">Everything</span>
                                </RailLink>
                            </li>
                            <li>
                                <RailLink href={link({ in: 'personal' })} current={filters.in === 'personal'} count={counts.personal}>
                                    <Lock className="size-4 shrink-0 text-muted-foreground" />
                                    <span className="truncate">Personal</span>
                                </RailLink>
                            </li>
                        </ul>

                        <button
                            type="button"
                            aria-expanded={railOpen}
                            onClick={() => setRailOpen((open) => !open)}
                            className="flex w-full items-center justify-between rounded-md border border-border px-3 py-2 text-sm font-medium lg:hidden"
                        >
                            Collections and kinds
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
                                <p className="px-2 py-1 text-sm text-muted-foreground">{can.create ? 'None yet. A collection decides who sees what is in it.' : 'None yet.'}</p>
                            ) : (
                                <ul className="space-y-0.5" aria-label="Collections">
                                    {collections.map((collection) => (
                                        <li key={collection.uuid}>
                                            <RailLink href={link({ in: collection.uuid })} current={filters.in === collection.uuid} count={collection.contracts_count}>
                                                <span className="size-2.5 shrink-0 rounded-full" style={{ background: collection.color ?? '#64748B' }} aria-hidden="true" />
                                                <span className="truncate">{collection.name}</span>
                                                {collection.visibility === 'private' && <Lock className="size-3 shrink-0 text-muted-foreground" aria-label="Private" />}
                                            </RailLink>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>

                        <div className={cn(!railOpen && 'hidden lg:block')}>
                            <h2 className={cn(RAIL_LABEL, 'mb-1')}>Show</h2>
                            <ul className="space-y-0.5" aria-label="Kinds">
                                {kindRows.map((row) => {
                                    const Icon = row.kind === '' ? Files : KINDS[row.kind].Icon;
                                    return (
                                        <li key={row.label}>
                                            <RailLink href={link({ kind: row.kind })} current={filters.kind === row.kind} filter count={row.count}>
                                                <Icon className="size-4 shrink-0 text-muted-foreground" />
                                                <span className="truncate">{row.label}</span>
                                            </RailLink>
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    </nav>

                    <section aria-label={heading} className="min-w-0">
                        <div className="flex flex-wrap items-end justify-between gap-3 border-b border-border pb-3">
                            <div className="min-w-0">
                                <h2 className="flex items-center gap-2 text-lg font-semibold tracking-tight">
                                    {active && <span className="size-3 shrink-0 rounded-full" style={{ background: active.color ?? '#64748B' }} aria-hidden="true" />}
                                    <span className="truncate">{heading}</span>
                                </h2>
                                <p className="mt-0.5 flex flex-wrap items-center gap-1.5 text-sm text-muted-foreground">
                                    {filters.in === 'personal' && <><Lock className="size-3.5" />Only you can see what is personal. Put an entry into a collection to share it.</>}
                                    {active && (active.visibility === 'private'
                                        ? <><Lock className="size-3.5" />Private{active.creator ? ` · by ${active.creator.name}` : ''}</>
                                        : <><Users className="size-3.5" />Everyone in {workspace.name}</>)}
                                    {active?.description && <span className="basis-full">{active.description}</span>}
                                    {filters.in === '' && 'Everything you can open, what needs a decision first.'}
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
                                    <Input type="search" aria-label="Search contracts and warranties" placeholder="Search name, provider, number…" className="h-8 bg-card pl-8" value={query} onChange={(e) => setQuery(e.target.value)} />
                                </div>
                            </div>
                        </div>

                        {filters.kind !== '' && (
                            <p className="mt-3 flex items-center gap-2 text-sm text-muted-foreground">
                                Only
                                <span className="inline-flex items-center rounded-full bg-muted px-2 py-0.5 text-xs font-medium text-foreground">{KINDS[filters.kind].plural}</span>
                                <Link href={link({ kind: '' })} aria-label="Show contracts and warranties" className="rounded p-0.5 hover:bg-muted hover:text-foreground"><X className="size-3.5" /></Link>
                            </p>
                        )}

                        {contracts.length === 0 ? (
                            <div className="mt-6 rounded-lg border border-dashed border-border px-6 py-12 text-center">
                                <span className="mx-auto flex size-12 items-center justify-center rounded-full" style={{ background: tint(CONTRACTS_COLOR, 14), color: CONTRACTS_COLOR }} aria-hidden="true">
                                    <FileSignature className="size-6" />
                                </span>
                                <p className="mt-4 text-base font-medium">{filtered ? 'Nothing matches' : filters.in === 'personal' ? 'Nothing personal yet' : 'Nothing here yet'}</p>
                                <p className="mx-auto mt-1 max-w-md text-sm text-muted-foreground">
                                    {filtered
                                        ? 'Try other words or clear the filter.'
                                        : can.add
                                            ? 'Add a contract or subscription (a domain, hosting, an insurance, Spotify) or the warranty of something you bought. You see what is running and get reminded before it ends.'
                                            : 'Nothing has been added that you can open.'}
                                </p>
                                {!filtered && can.add && (
                                    <div className="mt-5 flex flex-wrap justify-center gap-2">
                                        <Button size="sm" className="h-8 gap-1.5" onClick={() => add('contract')}>
                                            <Plus className="size-3.5" />
                                            Add a contract
                                        </Button>
                                        <Button size="sm" variant="outline" className="h-8 gap-1.5" onClick={() => add('warranty')}>
                                            <ShieldCheck className="size-3.5" />
                                            Add a warranty
                                        </Button>
                                    </div>
                                )}
                                {!filtered && can.create && collections.length === 0 && (
                                    <div className="mx-auto mt-8 max-w-xl border-t border-border pt-6 text-left">
                                        <p className="text-sm font-medium">Or start with a collection</p>
                                        <p className="mt-0.5 text-sm text-muted-foreground">Without one an entry is personal: only you see it. One click makes a collection:</p>
                                        <div className="mt-3 grid gap-2 sm:grid-cols-2">
                                            {COLLECTION_SUGGESTIONS.map((suggestion) => (
                                                <button
                                                    key={suggestion.name}
                                                    type="button"
                                                    onClick={() => createSuggested(suggestion)}
                                                    className="flex items-start gap-3 rounded-lg border border-border p-3 text-left transition-colors hover:bg-muted/50"
                                                >
                                                    <span className="mt-1 size-2.5 shrink-0 rounded-full" style={{ background: suggestion.color }} aria-hidden="true" />
                                                    <span className="min-w-0">
                                                        <span className="flex items-center gap-1.5 text-sm font-medium">
                                                            {suggestion.name}
                                                            {suggestion.visibility === 'private' ? <Lock className="size-3 text-muted-foreground" aria-hidden="true" /> : <Users className="size-3 text-muted-foreground" aria-hidden="true" />}
                                                        </span>
                                                        <span className="mt-0.5 block text-[13px] text-muted-foreground">{suggestion.text}</span>
                                                    </span>
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </div>
                        ) : (
                            <ul className="mt-2" aria-label="Contracts and warranties">
                                {contracts.map((contract) => {
                                    const cost = costLabel(contract);
                                    const cycle = CONTRACT_CYCLES.find((c) => c.value === contract.cycle_months);
                                    const ended = contract.status === 'ended';
                                    return (
                                        <li key={contract.uuid} className="-mx-3 flex items-center gap-1 rounded-lg px-3 transition-colors hover:bg-muted/60">
                                            <button
                                                type="button"
                                                onClick={() => show(contract)}
                                                className={cn('flex min-w-0 flex-1 items-center gap-3 py-2.5 text-left', ended && 'opacity-60')}
                                            >
                                                <KindGlyph kind={contract.kind} color={contract.collection?.color} />
                                                <span className="min-w-0 flex-1">
                                                    <span className="flex items-center gap-2">
                                                        <span className="truncate text-[15px] font-medium text-foreground">{contract.name}</span>
                                                        {contract.document && <FileCheck2 className="size-3.5 shrink-0 text-muted-foreground" aria-label={contract.kind === 'warranty' ? 'Has a receipt' : 'Has a scanned contract'} />}
                                                    </span>
                                                    {/* on a phone the chip sits under the name: beside it, it would leave the name a few letters */}
                                                    <NextStepChip contract={contract} today={today} className="mt-1 sm:hidden" />
                                                    <span className="mt-0.5 flex flex-wrap items-center gap-x-1.5 text-[13px] text-muted-foreground">
                                                        <span className="truncate">{contract.provider ?? KINDS[contract.kind].label}</span>
                                                        {filters.in === '' && (
                                                            <>
                                                                <span aria-hidden="true">·</span>
                                                                <span className="inline-flex items-center gap-1 truncate">
                                                                    {contract.collection ? contract.collection.name : <><Lock className="size-3" />Personal</>}
                                                                </span>
                                                            </>
                                                        )}
                                                    </span>
                                                </span>
                                                <span className="flex shrink-0 items-center gap-4">
                                                    <NextStepChip contract={contract} today={today} className="hidden sm:inline-flex" />
                                                    <span className="text-right sm:w-32">
                                                        <span className="block text-sm font-medium tabular-nums text-foreground">{cost ?? <span className="font-normal text-muted-foreground">{contract.kind === 'warranty' ? 'No price given' : 'No cost given'}</span>}</span>
                                                        {contract.yearly_cost !== null && cycle && cycle.value !== 12 && (
                                                            <span className="block text-xs tabular-nums text-muted-foreground">{formatMoney(contract.yearly_cost, contract.currency)} / year</span>
                                                        )}
                                                    </span>
                                                </span>
                                            </button>
                                            {contract.url && (
                                                <a href={contract.url} target="_blank" rel="noopener noreferrer" aria-label={`Open the link of ${contract.name}`} title="Open the link" className="rounded p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground">
                                                    <ExternalLink className="size-4" />
                                                </a>
                                            )}
                                            {contract.can.update && (
                                                <DropdownMenu>
                                                    <DropdownMenuTrigger asChild>
                                                        <button type="button" aria-label={`${contract.name}: more`} className="rounded p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground">
                                                            <MoreHorizontal className="size-4" />
                                                        </button>
                                                    </DropdownMenuTrigger>
                                                    <DropdownMenuContent align="end">
                                                        <DropdownMenuItem onSelect={() => show(contract)}><Pencil className="mr-2 size-4" />Edit</DropdownMenuItem>
                                                        {contract.kind === 'contract' && contract.cancelled_at === null && !ended && (
                                                            <DropdownMenuItem onSelect={() => setCancelled(contract, true)}><Ban className="mr-2 size-4" />Mark as cancelled</DropdownMenuItem>
                                                        )}
                                                        {contract.cancelled_at !== null && (
                                                            <DropdownMenuItem onSelect={() => setCancelled(contract, false)}><Undo2 className="mr-2 size-4" />Not cancelled after all</DropdownMenuItem>
                                                        )}
                                                        <DropdownMenuItem onSelect={() => setDeleting(contract)} className="text-destructive focus:text-destructive"><Trash2 className="mr-2 size-4" />Delete</DropdownMenuItem>
                                                    </DropdownMenuContent>
                                                </DropdownMenu>
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>
                        )}

                        {truncated && (
                            <p className="mt-6 text-sm text-muted-foreground" role="note">Only the first {contracts.length} entries are listed. Open a collection or search to see the others.</p>
                        )}
                    </section>
                </div>
            </div>

            <ContractDialog
                open={dialog.open}
                onOpenChange={closeDialog}
                workspace={workspace}
                contract={dialogContract}
                kind={dialog.kind}
                collections={collections}
                currencies={currencies}
                defaultCurrency={defaultCurrency}
                reminderDefaults={reminderDefaults}
                defaultCollection={active && can.add ? active.uuid : null}
                canPersonal={can.create}
                today={today}
                documentChoices={choices.current}
            />
            <CollectionDialog open={collectionDialog.open} onOpenChange={(open) => setCollectionDialog((current) => ({ ...current, open }))} workspace={workspace} collection={collectionDialog.edit} kind={CONTRACT_COLLECTIONS} />
            {active && manages && people && members && (
                <PeopleDialog open={sharing} onOpenChange={setSharing} workspace={workspace} collection={active} people={people} members={members} kind={CONTRACT_COLLECTIONS} />
            )}

            <AlertDialog open={deleting !== null} onOpenChange={(open) => { if (!open) setDeleting(null); }}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete “{deleting?.name}”?</AlertDialogTitle>
                        <AlertDialogDescription>
                            {deleting?.kind === 'warranty'
                                ? 'The warranty is removed for everyone who can see it. It cannot be undone. An expired warranty can simply stay: it sinks to the bottom of the list.'
                                : 'The contract is removed for everyone who can see it. It cannot be undone. If it only ended, mark it as cancelled instead to keep it.'}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction onClick={deleteContract} className="bg-destructive text-destructive-foreground hover:bg-destructive/90">{deleting?.kind === 'warranty' ? 'Delete warranty' : 'Delete contract'}</AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <AlertDialog open={deletingCollection} onOpenChange={setDeletingCollection}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete “{active?.name}”?</AlertDialogTitle>
                        <AlertDialogDescription>
                            {active && active.contracts_count > 0
                                ? `This also deletes the ${active.contracts_count} ${active.contracts_count === 1 ? 'entry' : 'entries'} in it. It cannot be undone.`
                                : 'The collection is empty. It cannot be undone.'}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction onClick={deleteCollection} className="bg-destructive text-destructive-foreground hover:bg-destructive/90">
                            {active && active.contracts_count > 0 ? 'Delete collection and what is in it' : 'Delete collection'}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}

/** One figure of the overview, in the module's colour. */
function SummaryTile({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="rounded-xl border px-4 py-3.5" style={{ background: tint(CONTRACTS_COLOR, 5), borderColor: tint(CONTRACTS_COLOR, 18) }}>
            <h2 className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">{label}</h2>
            {children}
        </div>
    );
}

/** A row of the rail. A place (everything, personal, a collection) is the current page; a kind is a filter that is on. */
function RailLink({ href, current, filter = false, count, children }: { href: string; current: boolean; filter?: boolean; count: number; children: ReactNode }) {
    return (
        <Link
            href={href}
            aria-current={current ? (filter ? 'true' : 'page') : undefined}
            className={cn(RAIL_ROW, current ? 'bg-muted font-medium text-foreground' : 'text-foreground/80 hover:bg-muted/60 hover:text-foreground')}
        >
            {children}
            <span className="ml-auto shrink-0 pl-1 text-xs tabular-nums text-muted-foreground">{count}</span>
        </Link>
    );
}
