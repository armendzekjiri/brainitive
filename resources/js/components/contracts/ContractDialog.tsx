import { type FormEvent, type ReactNode, useEffect } from 'react';
import { router, useForm } from '@inertiajs/react';
import { ExternalLink, FileCheck2, Lock } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { formatDay, toastFlash } from '@/components/documents/shared';
import { cn } from '@/lib/utils';
import type { ContractCategory, ContractCollectionSummary, ContractSummary } from '@/types';
import { CONTRACT_CYCLES, CONTRACT_PRESETS, CategoryGlyph, NextStepChip, costLabel, formatMoney, suggestedTermEnd } from './shared';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    workspace: { slug: string; name: string };
    /** Edit (or, without the right to, read) this one; without it a new contract is added. */
    contract: ContractSummary | null;
    /** Every collection the reader sees; only the ones they may add to are offered. */
    collections: ContractCollectionSummary[];
    categories: ContractCategory[];
    currencies: string[];
    defaultCurrency: string;
    /** Where a new contract goes: a collection's uuid, or null for a personal one. */
    defaultCollection: string | null;
    /** May the reader keep personal contracts at all (workspace editors and admins)? */
    canPersonal: boolean;
    /** The reader's calendar day (Y-m-d), from the server. */
    today: string;
    /** Documents the reader may open, for "scanned contract"; loaded when the dialog opens. */
    documentChoices?: { uuid: string; title: string }[];
}

/* Radix selects have no empty value: these stand for "no collection", "paid once" and "no document". */
const PERSONAL = 'personal';
const ONCE = 'once';
const NO_DOCUMENT = 'none';

interface Fields {
    name: string;
    provider: string;
    category: string;
    collection: string;
    amount: string;
    currency: string;
    cycle_months: string;
    start_date: string;
    end_date: string;
    auto_renews: boolean;
    notice_days: string;
    reminder_days: string;
    cancelled: boolean;
    cancelled_at: string;
    reference: string;
    url: string;
    payment_method: string;
    notes: string;
    document: string;
}

const text = (value: string | number | null | undefined) => (value === null || value === undefined ? '' : String(value));

/** Add or change a contract. Someone who may only read it gets its details instead of the form. */
export function ContractDialog({ open, onOpenChange, workspace, contract, collections, categories, currencies, defaultCurrency, defaultCollection, canPersonal, today, documentChoices }: Props) {
    const readOnly = contract !== null && !contract.can.update;
    const blank = (): Fields => ({
        name: contract?.name ?? '',
        provider: text(contract?.provider),
        category: contract?.category ?? 'other',
        collection: contract ? (contract.collection?.uuid ?? PERSONAL) : (defaultCollection ?? PERSONAL),
        amount: text(contract?.amount),
        currency: contract?.currency ?? defaultCurrency,
        cycle_months: contract ? (contract.cycle_months === null ? ONCE : String(contract.cycle_months)) : '1',
        start_date: text(contract?.start_date),
        end_date: text(contract?.end_date),
        auto_renews: contract?.auto_renews ?? false,
        notice_days: text(contract?.notice_days),
        reminder_days: text(contract?.reminder_days),
        cancelled: contract ? contract.cancelled_at !== null : false,
        cancelled_at: text(contract?.cancelled_at),
        reference: text(contract?.reference),
        url: text(contract?.url),
        payment_method: text(contract?.payment_method),
        notes: text(contract?.notes),
        document: contract?.document?.uuid ?? NO_DOCUMENT,
    });
    const form = useForm<Fields>(blank());
    const { data, setData, errors } = form;

    useEffect(() => {
        if (!open) return;
        form.clearErrors();
        form.setData(blank());
        // the picker's documents are not part of the page: ask for them once the form is shown. Never across a
        // navigation (saving, closing a linked contract): a late answer would put the old page back.
        if (readOnly || documentChoices !== undefined) return;
        let cancel: (() => void) | null = null;
        const offStart = router.on('start', (event) => {
            if (!event.detail.visit.async) cancel?.();
        });
        router.reload({ only: ['documentChoices'], onCancelToken: (token) => { cancel = token.cancel; }, onFinish: () => { cancel = null; } });
        return () => {
            offStart();
            cancel?.();
        };
        // only when the dialog opens (or for another contract)
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, contract?.uuid]);

    // where it may live: collections the reader adds to; "personal" only for the one who added it
    const targets = collections.filter((c) => c.access !== 'viewer' || c.uuid === contract?.collection?.uuid);
    const offerPersonal = contract ? contract.can.personal : canPersonal;
    // a linked scan the reader may not open stays as it is unless they pick another one
    const keepsHiddenDocument = contract?.document_hidden === true && data.document === NO_DOCUMENT;
    const documents = [...(contract?.document ? [contract.document] : []), ...(documentChoices ?? []).filter((d) => d.uuid !== contract?.document?.uuid)];

    const suggestion = data.end_date === '' && data.start_date !== '' && data.cycle_months !== ONCE
        ? suggestedTermEnd(data.start_date, Number(data.cycle_months), today)
        : null;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const orNull = (value: string) => (value.trim() === '' ? null : value.trim());
        const number = (value: string) => (value.trim() === '' ? null : Number(value));
        form.transform((fields) => ({
            name: fields.name.trim(),
            provider: orNull(fields.provider),
            category: fields.category,
            collection: fields.collection === PERSONAL ? null : fields.collection,
            amount: orNull(fields.amount.replace(',', '.')),
            currency: fields.currency,
            cycle_months: fields.cycle_months === ONCE ? null : Number(fields.cycle_months),
            start_date: orNull(fields.start_date),
            end_date: orNull(fields.end_date),
            auto_renews: fields.auto_renews,
            notice_days: number(fields.notice_days),
            reminder_days: number(fields.reminder_days),
            cancelled_at: fields.cancelled ? (fields.cancelled_at || today) : null,
            reference: orNull(fields.reference),
            url: orNull(fields.url),
            payment_method: orNull(fields.payment_method),
            notes: orNull(fields.notes),
            ...(keepsHiddenDocument ? {} : { document: fields.document === NO_DOCUMENT ? null : fields.document }),
        }));
        const options = {
            preserveScroll: true,
            onSuccess: (page: unknown) => { toastFlash(page); onOpenChange(false); },
            onError: () => toast.error('Check the marked fields.'),
        };
        if (contract) {
            form.put(route('contracts.update', [workspace.slug, contract.uuid]), options);
        } else {
            form.post(route('contracts.store', workspace.slug), options);
        }
    };

    const error = (field: string) => {
        const message = (errors as Record<string, string | undefined>)[field];
        return message ? <p className="text-sm text-destructive">{message}</p> : null;
    };
    const optional = <span className="font-normal text-muted-foreground">(optional)</span>;

    if (readOnly && contract) {
        return (
            <Dialog open={open} onOpenChange={onOpenChange}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                    <ContractDetails contract={contract} category={categories.find((c) => c.key === contract.category)} today={today} />
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>Close</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        );
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <form onSubmit={submit} className="space-y-6" noValidate>
                    <DialogHeader>
                        <DialogTitle>{contract ? 'Edit contract' : 'New contract'}</DialogTitle>
                        <DialogDescription>What it is, what it costs, and when it renews or ends. Only the name is needed; add the rest when you know it.</DialogDescription>
                    </DialogHeader>

                    {!contract && (
                        <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label="Quick start">
                            <span className="mr-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Quick start</span>
                            {CONTRACT_PRESETS.map((preset) => {
                                const on = data.category === preset.category && data.cycle_months === String(preset.cycle);
                                return (
                                    <button
                                        key={preset.label}
                                        type="button"
                                        aria-pressed={on}
                                        onClick={() => setData((current) => ({ ...current, category: preset.category, cycle_months: String(preset.cycle) }))}
                                        className={cn('rounded-full border px-2.5 py-1 text-xs font-medium transition-colors', on ? 'border-foreground/60 bg-muted text-foreground' : 'border-border text-foreground/80 hover:bg-muted/60')}
                                    >
                                        {preset.label}
                                    </button>
                                );
                            })}
                        </div>
                    )}

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="contract-name">Name</Label>
                            <Input id="contract-name" value={data.name} onChange={(e) => setData('name', e.target.value)} placeholder="Cloud server, example.com, Spotify …" maxLength={160} autoFocus required />
                            {error('name')}
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="contract-provider">Provider {optional}</Label>
                            <Input id="contract-provider" value={data.provider} onChange={(e) => setData('provider', e.target.value)} placeholder="Who you pay" maxLength={160} />
                            {error('provider')}
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="contract-category">Category</Label>
                            <Select value={data.category} onValueChange={(value) => setData('category', value)}>
                                <SelectTrigger id="contract-category" aria-label="Category"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    {categories.map((category) => <SelectItem key={category.key} value={category.key}>{category.label}</SelectItem>)}
                                </SelectContent>
                            </Select>
                            {error('category')}
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="contract-collection">Collection</Label>
                            <Select value={data.collection} onValueChange={(value) => setData('collection', value)}>
                                <SelectTrigger id="contract-collection" aria-label="Collection"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    {(offerPersonal || data.collection === PERSONAL) && <SelectItem value={PERSONAL}>Personal (only you)</SelectItem>}
                                    {targets.map((collection) => <SelectItem key={collection.uuid} value={collection.uuid}>{collection.name}</SelectItem>)}
                                </SelectContent>
                            </Select>
                            {error('collection')}
                        </div>
                    </div>

                    <fieldset className="space-y-3">
                        <legend className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Cost</legend>
                        <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_8rem_minmax(0,1fr)]">
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-amount">Amount {optional}</Label>
                                <Input id="contract-amount" inputMode="decimal" value={data.amount} onChange={(e) => setData('amount', e.target.value)} placeholder="0.00" />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-currency">Currency</Label>
                                <Select value={data.currency} onValueChange={(value) => setData('currency', value)}>
                                    <SelectTrigger id="contract-currency" aria-label="Currency"><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        {currencies.map((currency) => <SelectItem key={currency} value={currency}>{currency}</SelectItem>)}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-cycle">Paid</Label>
                                <Select value={data.cycle_months} onValueChange={(value) => setData('cycle_months', value)}>
                                    <SelectTrigger id="contract-cycle" aria-label="Paid"><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        {CONTRACT_CYCLES.map((cycle) => <SelectItem key={cycle.value} value={String(cycle.value)}>{cycle.label}</SelectItem>)}
                                        <SelectItem value={ONCE}>Once</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>
                        {error('amount')}{error('currency')}{error('cycle_months')}
                    </fieldset>

                    <fieldset className="space-y-3">
                        <legend className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Term</legend>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-start">Started on {optional}</Label>
                                <Input id="contract-start" type="date" value={data.start_date} onChange={(e) => setData('start_date', e.target.value)} />
                                {error('start_date')}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-end">Current term ends on {optional}</Label>
                                <Input id="contract-end" type="date" value={data.end_date} onChange={(e) => setData('end_date', e.target.value)} aria-describedby="contract-end-hint" />
                                <p id="contract-end-hint" className="text-xs text-muted-foreground">
                                    The day it renews or expires.
                                    {suggestion && (
                                        <button type="button" onClick={() => setData('end_date', suggestion)} className="ml-1 font-medium text-foreground underline underline-offset-2">
                                            Use {formatDay(suggestion)}
                                        </button>
                                    )}
                                </p>
                                {error('end_date')}
                            </div>
                        </div>
                        <label className="flex items-start gap-2.5 text-sm">
                            <input type="checkbox" className="mt-0.5 rounded border-input" checked={data.auto_renews} onChange={(e) => setData('auto_renews', e.target.checked)} />
                            <span>
                                <span className="font-medium">Renews automatically</span>
                                <span className="block text-muted-foreground">On that day a new term starts, until it is cancelled.</span>
                            </span>
                        </label>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-notice">Notice period in days {optional}</Label>
                                <Input id="contract-notice" type="number" min={0} max={3650} inputMode="numeric" value={data.notice_days} onChange={(e) => setData('notice_days', e.target.value)} placeholder="e.g. 30" aria-describedby="contract-notice-hint" />
                                <p id="contract-notice-hint" className="text-xs text-muted-foreground">How long before the end it must be cancelled.</p>
                                {error('notice_days')}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-reminder">Remind me, days before {optional}</Label>
                                <Input id="contract-reminder" type="number" min={0} max={365} inputMode="numeric" value={data.reminder_days} onChange={(e) => setData('reminder_days', e.target.value)} placeholder="e.g. 14" aria-describedby="contract-reminder-hint" />
                                <p id="contract-reminder-hint" className="text-xs text-muted-foreground">
                                    {contract && !contract.can.personal && contract.creator
                                        ? `Before the last day to cancel. The reminder goes to ${contract.creator.name}, who added this contract.`
                                        : 'Before the last day to cancel. Needs the day the term ends.'}
                                </p>
                                {error('reminder_days')}
                            </div>
                        </div>
                        {contract && (
                            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                                <label className="flex items-center gap-2.5 text-sm">
                                    <input
                                        type="checkbox" className="rounded border-input" checked={data.cancelled}
                                        onChange={(e) => setData((current) => ({ ...current, cancelled: e.target.checked, cancelled_at: e.target.checked ? (current.cancelled_at || today) : '' }))}
                                    />
                                    <span className="font-medium">It has been cancelled</span>
                                </label>
                                {data.cancelled && (
                                    <span className="flex items-center gap-2">
                                        <Label htmlFor="contract-cancelled" className="font-normal text-muted-foreground">on</Label>
                                        <Input id="contract-cancelled" type="date" className="h-8 w-40" value={data.cancelled_at} onChange={(e) => setData('cancelled_at', e.target.value)} />
                                    </span>
                                )}
                                {error('cancelled_at')}
                            </div>
                        )}
                    </fieldset>

                    <fieldset className="space-y-3">
                        <legend className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Details</legend>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-reference">Customer or contract number {optional}</Label>
                                <Input id="contract-reference" value={data.reference} onChange={(e) => setData('reference', e.target.value)} maxLength={120} />
                                {error('reference')}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-payment">Paid with {optional}</Label>
                                <Input id="contract-payment" value={data.payment_method} onChange={(e) => setData('payment_method', e.target.value)} placeholder="Card ending 4242, SEPA, PayPal …" maxLength={80} />
                                {error('payment_method')}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-url">Link to the portal {optional}</Label>
                                <Input id="contract-url" type="url" inputMode="url" value={data.url} onChange={(e) => setData('url', e.target.value)} placeholder="https://" maxLength={2000} />
                                {error('url')}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-document">Scanned contract {optional}</Label>
                                <Select value={data.document} onValueChange={(value) => setData('document', value)}>
                                    <SelectTrigger id="contract-document" aria-label="Scanned contract"><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={NO_DOCUMENT}>{contract?.document_hidden ? 'Keep the linked document' : 'None'}</SelectItem>
                                        {documents.map((document) => <SelectItem key={document.uuid} value={document.uuid}>{document.title}</SelectItem>)}
                                    </SelectContent>
                                </Select>
                                <p className="text-xs text-muted-foreground">
                                    {contract?.document_hidden
                                        ? 'A document is linked that you cannot open. It stays linked unless you choose another one.'
                                        : 'A document from Documents. Only people who can open it there see the link.'}
                                </p>
                                {error('document')}
                            </div>
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="contract-notes">Notes {optional}</Label>
                            <Textarea id="contract-notes" rows={3} value={data.notes} onChange={(e) => setData('notes', e.target.value)} maxLength={5000} />
                            {error('notes')}
                        </div>
                    </fieldset>

                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={() => onOpenChange(false)}>Cancel</Button>
                        <Button type="submit" disabled={form.processing || data.name.trim() === ''}>{contract ? 'Save' : 'Add contract'}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** A contract for someone who may read it but not change it. */
function ContractDetails({ contract, category, today }: { contract: ContractSummary; category: ContractCategory | undefined; today: string }) {
    const cycle = CONTRACT_CYCLES.find((c) => c.value === contract.cycle_months);
    const rows: [string, ReactNode][] = [
        ['Category', category?.label ?? contract.category],
        ['Collection', contract.collection ? contract.collection.name : 'Personal'],
        ['Cost', costLabel(contract)],
        ['Per year', contract.yearly_cost !== null && cycle?.value !== 12 ? formatMoney(contract.yearly_cost, contract.currency) : null],
        ['Started on', contract.start_date ? formatDay(contract.start_date) : null],
        [contract.auto_renews && contract.status === 'active' ? 'Renews on' : 'Ends on', contract.end_date ? formatDay(contract.end_date) : null],
        ['Cancel by', contract.act_by && (contract.notice_days ?? 0) > 0 ? formatDay(contract.act_by) : null],
        ['Notice period', contract.notice_days !== null ? `${contract.notice_days} ${contract.notice_days === 1 ? 'day' : 'days'}` : null],
        ['Cancelled on', contract.cancelled_at ? formatDay(contract.cancelled_at) : null],
        ['Customer or contract number', contract.reference],
        ['Paid with', contract.payment_method],
        ['Added by', contract.creator?.name ?? null],
    ];

    return (
        <div className="space-y-5">
            <DialogHeader>
                <div className="flex items-start gap-3">
                    <CategoryGlyph category={category} />
                    <div className="min-w-0">
                        <DialogTitle className="truncate">{contract.name}</DialogTitle>
                        <DialogDescription>{contract.provider ?? 'No provider given'}</DialogDescription>
                    </div>
                </div>
            </DialogHeader>
            <NextStepChip contract={contract} today={today} />
            <dl className="grid grid-cols-[minmax(0,11rem)_minmax(0,1fr)] gap-x-4 gap-y-2 text-sm">
                {rows.filter(([, value]) => value !== null && value !== '').map(([label, value]) => (
                    <div key={label} className="contents">
                        <dt className="text-muted-foreground">{label}</dt>
                        <dd className="min-w-0 break-words">{value}</dd>
                    </div>
                ))}
            </dl>
            {contract.notes && <p className="whitespace-pre-wrap rounded-lg bg-muted/50 px-3 py-2 text-sm">{contract.notes}</p>}
            <div className="flex flex-wrap gap-x-5 gap-y-2 text-sm">
                {contract.url && (
                    <a href={contract.url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 font-medium underline-offset-2 hover:underline">
                        <ExternalLink className="size-3.5" />Open the portal
                    </a>
                )}
                {contract.document && (
                    <a href={contract.document.url} className="inline-flex items-center gap-1.5 font-medium underline-offset-2 hover:underline">
                        <FileCheck2 className="size-3.5" />{contract.document.title}
                    </a>
                )}
                {contract.document_hidden && (
                    <span className="inline-flex items-center gap-1.5 text-muted-foreground"><Lock className="size-3.5" />A scan is linked that you cannot open.</span>
                )}
            </div>
            <p className="text-xs text-muted-foreground">You can read this contract. People who can edit its collection change it.</p>
        </div>
    );
}
