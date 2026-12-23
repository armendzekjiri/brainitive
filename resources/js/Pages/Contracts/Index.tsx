import { type ReactNode, useEffect, useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Ban, ChevronDown, ExternalLink, FileCheck2, FileSignature, Files, Lock, MoreHorizontal, Pencil, Plus, Search, Trash2, Undo2, UserPlus, Users, X } from 'lucide-react';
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
    CONTRACTS_COLOR, CONTRACT_COLLECTIONS, COLLECTION_SUGGESTIONS, CONTRACT_CYCLES, CategoryGlyph, NextStepChip, categoryIcon, costLabel, formatMoney,
} from '@/components/contracts/shared';
import { CollectionDialog } from '@/components/documents/CollectionDialog';
import { PeopleDialog } from '@/components/documents/PeopleDialog';
import { toastErrors, toastFlash } from '@/components/documents/shared';
import { tint } from '@/components/tone';
import { cn } from '@/lib/utils';
import type { ContractCategory, ContractCollectionSummary, ContractCostTotal, ContractSummary, DocumentCollectionPerson, PageProps } from '@/types';

interface Props extends PageProps {
    workspace: { id: number; name: string; slug: string };
    /** `in`: "personal", a collection's uuid, or "" for everything. */
    filters: { in: string; category: string; q: string };
    /** The reader's calendar day (Y-m-d). */
    today: string;
    contracts: ContractSummary[];
    /** There are more than the list shows. */
    truncated: boolean;
    /** The contract a link (reminder, search) asked for: shown in the dialog. */
    opened: ContractSummary | null;
    collections: ContractCollectionSummary[];
    categories: ContractCategory[];
    currencies: string[];
    counts: { personal: number; all: number };
    /** About the open place, whatever the list is filtered by. */
    summary: { running: number; totals: ContractCostTotal[]; upcoming: ContractSummary[]; upcoming_count: number; days: number };
    people: DocumentCollectionPerson[] | null;
    members: { id: number; name: string; email: string }[] | null;
    can: { create: boolean; add: boolean };
    defaultCurrency: string;
    documentChoices?: { uuid: string; title: string }[];
}

const RAIL_ROW = 'flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-sm transition-colors';
const RAIL_LABEL = 'px-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground';

/** Contracts (v1.56.0): what the workspace's contracts and subscriptions cost, and when they renew or end. */
export default function ContractsIndex({ workspace, filters, today, contracts, truncated, opened, collections, categories, currencies, counts, summary, people, members, can, defaultCurrency, documentChoices }: Props) {
    const active = collections.find((c) => c.uuid === filters.in) ?? null;
    const manages = active?.access === 'manager';

    const [query, setQuery] = useState(filters.q);
    /** Below the `lg` breakpoint collections and categories are folded away, so the contracts come first. */
    const [railOpen, setRailOpen] = useState(false);
    const [dialog, setDialog] = useState<{ open: boolean; contract: ContractSummary | null }>({ open: opened !== null, contract: opened });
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
            ...(next.category ? { category: next.category } : {}),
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
        // only the typed query triggers a search; places and categories are links
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [query]);
    // Take the server's `q` only when it is not the answer to our own search (a redirect that drops it, say):
    // otherwise the answer to "het" would overwrite the "hetzner" typed meanwhile.
    useEffect(() => {
        if (filters.q === sentQuery.current) return;
        sentQuery.current = filters.q;
        setQuery(filters.q);
    }, [filters.q]);

    // A link to one contract (a reminder, a search result) opens it.
    useEffect(() => {
        if (opened) setDialog({ open: true, contract: opened });
        // only when another contract is asked for, not on every refresh of the same one
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [opened?.uuid]);

    const closeDialog = (open: boolean) => {
        setDialog((current) => ({ ...current, open }));
        // the address still names the contract: go back to the list it is in
        if (!open && opened) router.get(link(), {}, { preserveState: true, preserveScroll: true, replace: true });
    };

    const categoryOf = (contract: ContractSummary) => categories.find((c) => c.key === contract.category);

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
            onSuccess: (page) => toastFlash(page, 'Contract deleted'),
            onError: () => toast.error('The contract could not be deleted.'),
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
        router.post(route('contracts.collections.store', workspace.slug), { name: suggestion.name, visibility: suggestion.visibility, color: suggestion.color }, {
            onSuccess: (page) => toastFlash(page, 'Collection created'),
            onError: (errors) => toastErrors(errors, 'The collection could not be created.'),
        });
    };

    const heading = filters.in === 'personal' ? 'Personal' : active ? active.name : 'All contracts';
    const activeCategory = categories.find((category) => category.key === filters.category) ?? null;
    const filtered = filters.q !== '' || filters.category !== '';
    const usedCategories = categories.filter((category) => category.contracts_count > 0 || category.key === filters.category);
    const firstTotal = summary.totals[0] ?? null;

    return (
        <AppLayout>
            <Head title="Contracts" />
            <div className="min-h-full bg-card px-6 pb-16 pt-10 md:px-10 xl:px-14">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex min-w-0 items-start gap-4">
                        <span className="flex size-12 shrink-0 items-center justify-center rounded-xl" style={{ background: tint(CONTRACTS_COLOR, 16), color: CONTRACTS_COLOR }} aria-hidden="true">
                            <FileSignature className="size-6" />
                        </span>
                        <div className="min-w-0">
                            <h1 className="text-[28px] font-semibold leading-tight tracking-tight">Contracts</h1>
                            <p className="mt-1 text-sm text-muted-foreground">Subscriptions and contracts in one place: what they cost, when they renew, and by when to cancel.</p>
                        </div>
                    </div>
                    {can.add && (
                        <Button size="sm" className="h-8 gap-1.5" onClick={() => setDialog({ open: true, contract: null })}>
                            <Plus className="size-3.5" />
                            New contract
                        </Button>
                    )}
                </div>

                <section aria-label={`Overview of ${heading}`} className="mt-8 grid gap-3 md:grid-cols-3">
                    <SummaryTile label="Per month">
                        <CostFigure totals={summary.totals} pick={(total) => total.monthly} />
                        <p className="mt-1 text-[13px] text-muted-foreground">
                            {firstTotal ? `${summary.running} running in ${heading}` : summary.running > 0 ? `${summary.running} running, none with a recurring cost` : 'No running contracts yet'}
                        </p>
                    </SummaryTile>
                    <SummaryTile label="Per year">
                        <CostFigure totals={summary.totals} pick={(total) => total.yearly} />
                        <p className="mt-1 text-[13px] text-muted-foreground">{summary.totals.length > 1 ? 'Per currency, never converted' : 'One-time payments are not counted'}</p>
                    </SummaryTile>
                    <SummaryTile label="Next to act on">
                        {summary.upcoming.length === 0 ? (
                            <p className="mt-1 text-sm text-muted-foreground">Nothing in the next {summary.days} days.</p>
                        ) : (
                            <ul className="mt-1 space-y-1" aria-label="Next to act on">
                                {summary.upcoming.slice(0, 3).map((contract) => (
                                    <li key={contract.uuid}>
                                        <button type="button" onClick={() => setDialog({ open: true, contract })} className="-mx-1.5 flex w-[calc(100%+0.75rem)] items-center justify-between gap-2 rounded-md px-1.5 py-1 text-left text-sm hover:bg-muted/60">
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
                    <nav aria-label="Places and categories" className="space-y-6">
                        <ul className="space-y-0.5">
                            <li>
                                <RailLink href={link({ in: '' })} current={filters.in === ''} count={counts.all}>
                                    <Files className="size-4 shrink-0 text-muted-foreground" />
                                    <span className="truncate">All contracts</span>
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
                            Collections and categories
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
                                <p className="px-2 py-1 text-sm text-muted-foreground">{can.create ? 'None yet. A collection decides who sees its contracts.' : 'None yet.'}</p>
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

                        {usedCategories.length > 0 && (
                            <div className={cn(!railOpen && 'hidden lg:block')}>
                                <h2 className={cn(RAIL_LABEL, 'mb-1')}>Categories</h2>
                                <ul className="space-y-0.5" aria-label="Categories">
                                    {usedCategories.map((category) => {
                                        const Icon = categoryIcon(category);
                                        return (
                                            <li key={category.key}>
                                                <RailLink href={link({ category: filters.category === category.key ? '' : category.key })} current={filters.category === category.key} filter count={category.contracts_count}>
                                                    <Icon className="size-4 shrink-0" style={{ color: category.color }} />
                                                    <span className="truncate">{category.label}</span>
                                                </RailLink>
                                            </li>
                                        );
                                    })}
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
                                    {filters.in === 'personal' && <><Lock className="size-3.5" />Only you can see your personal contracts. Put one into a collection to share it.</>}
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
                                    <Input type="search" aria-label="Search contracts" placeholder="Search name, provider, number…" className="h-8 bg-card pl-8" value={query} onChange={(e) => setQuery(e.target.value)} />
                                </div>
                            </div>
                        </div>

                        {activeCategory && (
                            <p className="mt-3 flex items-center gap-2 text-sm text-muted-foreground">
                                Only
                                <span className="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium" style={{ background: tint(activeCategory.color, 14), color: `color-mix(in srgb, ${activeCategory.color} 72%, hsl(var(--foreground)))` }}>{activeCategory.label}</span>
                                <Link href={link({ category: '' })} aria-label="Clear the category filter" className="rounded p-0.5 hover:bg-muted hover:text-foreground"><X className="size-3.5" /></Link>
                            </p>
                        )}

                        {contracts.length === 0 ? (
                            <div className="mt-6 rounded-lg border border-dashed border-border px-6 py-12 text-center">
                                <span className="mx-auto flex size-12 items-center justify-center rounded-full" style={{ background: tint(CONTRACTS_COLOR, 14), color: CONTRACTS_COLOR }} aria-hidden="true">
                                    <FileSignature className="size-6" />
                                </span>
                                <p className="mt-4 text-base font-medium">{filtered ? 'Nothing matches' : filters.in === 'personal' ? 'No personal contracts yet' : 'No contracts here yet'}</p>
                                <p className="mx-auto mt-1 max-w-md text-sm text-muted-foreground">
                                    {filtered
                                        ? 'Try other words or clear the filter.'
                                        : can.add
                                            ? 'Add a domain, a hosting plan, an insurance or a streaming subscription. You see what it costs per month and get a reminder before it renews.'
                                            : 'Nothing has been added that you can open.'}
                                </p>
                                {!filtered && can.add && (
                                    <Button size="sm" className="mt-5 h-8 gap-1.5" onClick={() => setDialog({ open: true, contract: null })}>
                                        <Plus className="size-3.5" />
                                        Add the first contract
                                    </Button>
                                )}
                                {!filtered && can.create && collections.length === 0 && (
                                    <div className="mx-auto mt-8 max-w-xl border-t border-border pt-6 text-left">
                                        <p className="text-sm font-medium">Or start with a collection</p>
                                        <p className="mt-0.5 text-sm text-muted-foreground">Without one a contract is personal: only you see it. One click makes a collection:</p>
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
                            <ul className="mt-2" aria-label="Contracts">
                                {contracts.map((contract) => {
                                    const cost = costLabel(contract);
                                    const cycle = CONTRACT_CYCLES.find((c) => c.value === contract.cycle_months);
                                    const ended = contract.status === 'ended';
                                    return (
                                        <li key={contract.uuid} className="-mx-3 flex items-center gap-1 rounded-lg px-3 transition-colors hover:bg-muted/60">
                                            <button
                                                type="button"
                                                onClick={() => setDialog({ open: true, contract })}
                                                className={cn('flex min-w-0 flex-1 items-center gap-3 py-2.5 text-left', ended && 'opacity-60')}
                                            >
                                                <CategoryGlyph category={categoryOf(contract)} />
                                                <span className="min-w-0 flex-1">
                                                    <span className="flex items-center gap-2">
                                                        <span className="truncate text-[15px] font-medium text-foreground">{contract.name}</span>
                                                        {contract.document && <FileCheck2 className="size-3.5 shrink-0 text-muted-foreground" aria-label="Has a scanned contract" />}
                                                    </span>
                                                    <span className="mt-0.5 flex flex-wrap items-center gap-x-1.5 text-[13px] text-muted-foreground">
                                                        <span className="truncate">{contract.provider ?? categoryOf(contract)?.label ?? 'Contract'}</span>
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
                                                {/* one chip: beside the cost on wide screens, above it on a phone */}
                                                <span className="flex shrink-0 flex-col items-end gap-1 sm:flex-row sm:items-center sm:gap-4">
                                                    <NextStepChip contract={contract} today={today} />
                                                    <span className="text-right sm:w-32">
                                                        <span className="block text-sm font-medium tabular-nums text-foreground">{cost ?? <span className="font-normal text-muted-foreground">No cost given</span>}</span>
                                                        {contract.yearly_cost !== null && cycle && cycle.value !== 12 && (
                                                            <span className="block text-xs tabular-nums text-muted-foreground">{formatMoney(contract.yearly_cost, contract.currency)} / year</span>
                                                        )}
                                                    </span>
                                                </span>
                                            </button>
                                            {contract.url && (
                                                <a href={contract.url} target="_blank" rel="noopener noreferrer" aria-label={`Open the portal of ${contract.name}`} title="Open the portal" className="rounded p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground">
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
                                                        <DropdownMenuItem onSelect={() => setDialog({ open: true, contract })}><Pencil className="mr-2 size-4" />Edit</DropdownMenuItem>
                                                        {contract.cancelled_at === null && !ended && (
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
                            <p className="mt-6 text-sm text-muted-foreground" role="note">Only the first {contracts.length} contracts are listed. Open a collection or search to see the others.</p>
                        )}
                    </section>
                </div>
            </div>

            <ContractDialog
                open={dialog.open}
                onOpenChange={closeDialog}
                workspace={workspace}
                contract={dialog.contract}
                collections={collections}
                categories={categories}
                currencies={currencies}
                defaultCurrency={defaultCurrency}
                defaultCollection={active && can.add ? active.uuid : null}
                canPersonal={can.create}
                today={today}
                documentChoices={documentChoices}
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
                            The contract is removed from this list for everyone who can see it. It cannot be undone. If it only ended, mark it as cancelled instead to keep it.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction onClick={deleteContract} className="bg-destructive text-destructive-foreground hover:bg-destructive/90">Delete contract</AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <AlertDialog open={deletingCollection} onOpenChange={setDeletingCollection}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete “{active?.name}”?</AlertDialogTitle>
                        <AlertDialogDescription>
                            {active && active.contracts_count > 0
                                ? `This also deletes the ${active.contracts_count} ${active.contracts_count === 1 ? 'contract' : 'contracts'} in it. It cannot be undone.`
                                : 'The collection is empty. It cannot be undone.'}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <AlertDialogAction onClick={deleteCollection} className="bg-destructive text-destructive-foreground hover:bg-destructive/90">
                            {active && active.contracts_count > 0 ? 'Delete collection and contracts' : 'Delete collection'}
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

/** A total per currency: the currency most contracts are in large, the others below it. Never added up. */
function CostFigure({ totals, pick }: { totals: ContractCostTotal[]; pick: (total: ContractCostTotal) => number }) {
    if (totals.length === 0) return <p className="mt-1 text-2xl font-semibold tabular-nums tracking-tight text-muted-foreground">–</p>;
    const [first, ...others] = totals;
    return (
        <>
            <p className="mt-1 text-2xl font-semibold tabular-nums tracking-tight">{formatMoney(pick(first), first.currency)}</p>
            {others.map((total) => (
                <p key={total.currency} className="text-sm font-medium tabular-nums text-foreground/80">+ {formatMoney(pick(total), total.currency)}</p>
            ))}
        </>
    );
}

/** A row of the rail. A place (all, personal, a collection) is the current page; a category is a filter that is on. */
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
