import { type FormEvent, type ReactNode, useEffect, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { BellOff, BellRing, ExternalLink, FileCheck2, Lock } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { formatDay, toastErrors, toastFlash } from '@/components/documents/shared';
import type { ContractCollectionSummary, ContractKind, ContractReminderUnit, ContractSummary } from '@/types';
import { CONTRACT_CYCLES, KindGlyph, NextStepChip, costLabel, formatMoney, reminderRule, reminderState, suggestedTermEnd } from './shared';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    workspace: { slug: string; name: string };
    /** Edit (or, without the right to, read) this one; without it a new entry of `kind` is added. */
    contract: ContractSummary | null;
    /** What a new entry is. An existing one keeps its own kind. */
    kind: ContractKind;
    /** Every collection the reader sees; only the ones they may add to are offered. */
    collections: ContractCollectionSummary[];
    currencies: string[];
    defaultCurrency: string;
    /** Where a new entry goes: a collection's uuid, or null for a personal one. */
    defaultCollection: string | null;
    /** May the reader keep personal entries at all (workspace editors and admins)? */
    canPersonal: boolean;
    /** The reader's calendar day (Y-m-d), from the server. */
    today: string;
    /** What a reminder starts with when it is switched on (Contracts::REMINDER_DEFAULTS). */
    reminderDefaults: { reminder_amount: number; reminder_unit: ContractReminderUnit; reminder_repeat_days: number; reminder_times: number };
    /** Documents the reader may open, for "scanned contract" / "receipt"; loaded when the dialog opens. */
    documentChoices?: { uuid: string; title: string }[];
}

/* Radix selects have no empty value: these stand for "no collection", "paid once" and "no document". */
const PERSONAL = 'personal';
const ONCE = 'once';
const NO_DOCUMENT = 'none';

/** The words that differ between the two kinds of entry. */
const WORDS = {
    contract: {
        thing: 'contract', name: 'Name', namePlaceholder: 'Cloud server, example.com, Spotify …', provider: 'Provider', providerPlaceholder: 'Who you pay',
        amount: 'Amount', start: 'Started on', end: 'Current term ends on', endHint: 'The day it renews or expires.', reference: 'Customer or contract number',
        url: 'Link to the portal', document: 'Scanned contract', actDay: 'the last day to cancel',
        intro: 'What it is, when it renews or ends, and what it costs. Only the name is needed; add the rest when you know it.',
    },
    warranty: {
        thing: 'warranty', name: 'Product', namePlaceholder: 'Bosch dishwasher, MacBook Pro …', provider: 'Bought from', providerPlaceholder: 'Shop or seller',
        amount: 'Price', start: 'Bought on', end: 'Warranty until', endHint: 'The last day the warranty holds.', reference: 'Serial or order number',
        url: 'Link', document: 'Receipt', actDay: 'the warranty ends',
        intro: 'What you bought, and until when its warranty holds. Only the product is needed; add the rest when you know it.',
    },
} as const;

interface Fields {
    name: string;
    provider: string;
    collection: string;
    amount: string;
    currency: string;
    cycle_months: string;
    start_date: string;
    end_date: string;
    auto_renews: boolean;
    notice_days: string;
    cancelled: boolean;
    cancelled_at: string;
    remind: boolean;
    reminder_amount: string;
    reminder_unit: ContractReminderUnit;
    reminder_times: string;
    reminder_repeat_days: string;
    reference: string;
    url: string;
    payment_method: string;
    notes: string;
    document: string;
}

const text = (value: string | number | null | undefined) => (value === null || value === undefined ? '' : String(value));

/** Add or change a contract or a warranty. Someone who may only read it gets its details instead of the form. */
export function ContractDialog({ open, onOpenChange, workspace, contract, kind: newKind, collections, currencies, defaultCurrency, defaultCollection, canPersonal, today, reminderDefaults, documentChoices }: Props) {
    const kind: ContractKind = contract?.kind ?? newKind;
    const warranty = kind === 'warranty';
    const words = WORDS[kind];
    const readOnly = contract !== null && !contract.can.update;
    const blank = (): Fields => ({
        name: contract?.name ?? '',
        provider: text(contract?.provider),
        collection: contract ? (contract.collection?.uuid ?? PERSONAL) : (defaultCollection ?? PERSONAL),
        amount: text(contract?.amount),
        currency: contract?.currency ?? defaultCurrency,
        cycle_months: contract ? (contract.cycle_months === null ? ONCE : String(contract.cycle_months)) : '1',
        start_date: text(contract?.start_date),
        end_date: text(contract?.end_date),
        auto_renews: contract?.auto_renews ?? false,
        notice_days: text(contract?.notice_days),
        cancelled: contract ? contract.cancelled_at !== null : false,
        cancelled_at: text(contract?.cancelled_at),
        remind: contract ? contract.reminder_amount !== null : false,
        reminder_amount: text(contract?.reminder_amount ?? reminderDefaults.reminder_amount),
        reminder_unit: contract?.reminder_unit ?? reminderDefaults.reminder_unit,
        reminder_times: text(contract && contract.reminder_amount !== null ? contract.reminder_times : reminderDefaults.reminder_times),
        // a single reminder has no rhythm stored: offer the default one, for when "how many" is raised
        reminder_repeat_days: text(contract?.reminder_repeat_days ?? reminderDefaults.reminder_repeat_days),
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
        // navigation (saving, closing a linked entry): a late answer would put the old page back.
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
        // only when the dialog opens (or for another entry, or the other kind)
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, contract?.uuid, kind]);

    // a visit while the dialog is open (a save with a mistake, stopping the reminders) cancels that request:
    // ask again when the visit is over and the documents are still missing
    useEffect(() => {
        if (!open || readOnly || documentChoices !== undefined) return;
        return router.on('finish', (event) => {
            if (!event.detail.visit.async) router.reload({ only: ['documentChoices'] });
        });
    }, [open, readOnly, documentChoices]);

    // where it may live: collections the reader adds to; "personal" only for the one who added it
    const targets = collections.filter((c) => c.access !== 'viewer' || c.uuid === contract?.collection?.uuid);
    const offerPersonal = contract ? contract.can.personal : canPersonal;
    // a linked scan the reader may not open stays as it is unless they pick another one
    const keepsHiddenDocument = contract?.document_hidden === true && data.document === NO_DOCUMENT;
    const documents = [...(contract?.document ? [contract.document] : []), ...(documentChoices ?? []).filter((d) => d.uuid !== contract?.document?.uuid)];

    const suggestion = !warranty && data.end_date === '' && data.start_date !== '' && data.cycle_months !== ONCE
        ? suggestedTermEnd(data.start_date, Number(data.cycle_months), today)
        : null;
    const several = Number(data.reminder_times) > 1;
    const rule = data.remind && Number(data.reminder_amount) > 0
        ? reminderRule({
            reminder_amount: Number(data.reminder_amount), reminder_unit: data.reminder_unit,
            reminder_repeat_days: several && Number(data.reminder_repeat_days) > 0 ? Number(data.reminder_repeat_days) : null, reminder_times: Number(data.reminder_times) || 1,
        })
        : null;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        // a reminder that is switched on needs its numbers: an empty box would silently switch it off, or make
        // "5 times" one time
        if (data.remind) {
            const missing: Record<string, string> = {};
            if (data.reminder_amount.trim() === '') missing.reminder_amount = 'Say how long before the first reminder comes.';
            if (Number(data.reminder_times) > 1 && data.reminder_repeat_days.trim() === '') missing.reminder_repeat_days = 'Say every how many days the reminders repeat.';
            if (Object.keys(missing).length > 0) {
                form.clearErrors();
                form.setError(missing as Record<keyof Fields, string>);
                toast.error('Check the marked fields.');
                return;
            }
        }
        const orNull = (value: string) => (value.trim() === '' ? null : value.trim());
        const number = (value: string) => (value.trim() === '' ? null : Number(value));
        form.transform((fields) => ({
            ...(contract ? {} : { kind }),
            name: fields.name.trim(),
            provider: orNull(fields.provider),
            collection: fields.collection === PERSONAL ? null : fields.collection,
            amount: orNull(fields.amount.replace(',', '.')),
            currency: fields.currency,
            start_date: orNull(fields.start_date),
            end_date: orNull(fields.end_date),
            // a warranty has none of these: the server would drop them anyway
            ...(warranty ? {} : {
                cycle_months: fields.cycle_months === ONCE ? null : Number(fields.cycle_months),
                auto_renews: fields.auto_renews,
                notice_days: number(fields.notice_days),
                cancelled_at: fields.cancelled ? (fields.cancelled_at || today) : null,
                payment_method: orNull(fields.payment_method),
            }),
            reminder_amount: fields.remind ? number(fields.reminder_amount) : null,
            reminder_unit: fields.remind ? fields.reminder_unit : null,
            reminder_times: fields.remind ? (number(fields.reminder_times) ?? 1) : 1,
            reminder_repeat_days: fields.remind && Number(fields.reminder_times) > 1 ? number(fields.reminder_repeat_days) : null,
            reference: orNull(fields.reference),
            url: orNull(fields.url),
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
    const LEGEND = 'text-xs font-semibold uppercase tracking-wide text-muted-foreground';

    if (readOnly && contract) {
        return (
            <Dialog open={open} onOpenChange={onOpenChange}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                    <ContractDetails contract={contract} workspace={workspace} today={today} />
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
                        <DialogTitle>{contract ? `Edit ${words.thing}` : `New ${words.thing}`}</DialogTitle>
                        <DialogDescription>{words.intro}</DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="contract-name">{words.name}</Label>
                            <Input id="contract-name" value={data.name} onChange={(e) => setData('name', e.target.value)} placeholder={words.namePlaceholder} maxLength={160} autoFocus required />
                            {error('name')}
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="contract-provider">{words.provider} {optional}</Label>
                            <Input id="contract-provider" value={data.provider} onChange={(e) => setData('provider', e.target.value)} placeholder={words.providerPlaceholder} maxLength={160} />
                            {error('provider')}
                        </div>
                        <div className="space-y-1.5 sm:col-span-2">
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
                        <legend className={LEGEND}>{warranty ? 'Warranty' : 'Term'}</legend>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-start">{words.start} {optional}</Label>
                                <Input id="contract-start" type="date" value={data.start_date} onChange={(e) => setData('start_date', e.target.value)} />
                                {error('start_date')}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-end">{words.end} {optional}</Label>
                                <Input id="contract-end" type="date" value={data.end_date} onChange={(e) => setData('end_date', e.target.value)} aria-describedby="contract-end-hint" />
                                <p id="contract-end-hint" className="text-xs text-muted-foreground">
                                    {words.endHint}
                                    {suggestion && (
                                        <button type="button" onClick={() => setData('end_date', suggestion)} className="ml-1 font-medium text-foreground underline underline-offset-2">
                                            Use {formatDay(suggestion)}
                                        </button>
                                    )}
                                </p>
                                {error('end_date')}
                            </div>
                        </div>
                        {!warranty && (
                            <>
                                <label className="flex items-start gap-2.5 text-sm">
                                    <input type="checkbox" className="mt-0.5 rounded border-input" checked={data.auto_renews} onChange={(e) => setData('auto_renews', e.target.checked)} />
                                    <span>
                                        <span className="font-medium">Renews automatically</span>
                                        <span className="block text-muted-foreground">On that day a new term starts, until it is cancelled.</span>
                                    </span>
                                </label>
                                <div className="space-y-1.5 sm:max-w-[calc(50%-0.5rem)]">
                                    <Label htmlFor="contract-notice">Notice period in days {optional}</Label>
                                    <Input id="contract-notice" type="number" min={0} max={3650} inputMode="numeric" value={data.notice_days} onChange={(e) => setData('notice_days', e.target.value)} placeholder="e.g. 30" aria-describedby="contract-notice-hint" />
                                    <p id="contract-notice-hint" className="text-xs text-muted-foreground">How long before the end it must be cancelled.</p>
                                    {error('notice_days')}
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
                            </>
                        )}
                    </fieldset>

                    <fieldset className="space-y-3">
                        <legend className={LEGEND}>Reminder</legend>
                        <label className="flex items-start gap-2.5 text-sm">
                            <input type="checkbox" className="mt-0.5 rounded border-input" checked={data.remind} onChange={(e) => setData('remind', e.target.checked)} />
                            <span>
                                <span className="font-medium">Remind me before {words.actDay}</span>
                                <span className="block text-muted-foreground">
                                    {contract && !contract.can.personal && contract.creator
                                        ? `The reminders go to ${contract.creator.name}, who added this ${words.thing}.`
                                        : `You choose when the first one comes and how often they repeat. Needs the day ${warranty ? 'the warranty ends' : 'the term ends'}.`}
                                </span>
                            </span>
                        </label>
                        {data.remind && (
                            <>
                                <div className="grid gap-4 sm:grid-cols-4">
                                    <div className="space-y-1.5">
                                        <Label htmlFor="contract-reminder-amount">First reminder</Label>
                                        <Input id="contract-reminder-amount" type="number" min={1} max={999} inputMode="numeric" value={data.reminder_amount} onChange={(e) => setData('reminder_amount', e.target.value)} />
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label htmlFor="contract-reminder-unit">Before</Label>
                                        <Select value={data.reminder_unit} onValueChange={(value) => setData('reminder_unit', value as ContractReminderUnit)}>
                                            <SelectTrigger id="contract-reminder-unit" aria-label="Unit of the first reminder"><SelectValue /></SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="days">days before</SelectItem>
                                                <SelectItem value="weeks">weeks before</SelectItem>
                                                <SelectItem value="months">months before</SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label htmlFor="contract-reminder-times">How many reminders</Label>
                                        <Input id="contract-reminder-times" type="number" min={1} max={20} inputMode="numeric" value={data.reminder_times} onChange={(e) => setData('reminder_times', e.target.value)} />
                                    </div>
                                    {several && (
                                        <div className="space-y-1.5">
                                            <Label htmlFor="contract-reminder-repeat">Every … days</Label>
                                            <Input id="contract-reminder-repeat" type="number" min={1} max={90} inputMode="numeric" value={data.reminder_repeat_days} onChange={(e) => setData('reminder_repeat_days', e.target.value)} />
                                        </div>
                                    )}
                                </div>
                                {rule && <p className="text-xs text-muted-foreground" role="note">{rule[0].toUpperCase() + rule.slice(1)}. You can stop them at any time.</p>}
                                {error('reminder_amount')}{error('reminder_unit')}{error('reminder_times')}{error('reminder_repeat_days')}
                            </>
                        )}
                        {contract && <ReminderState contract={contract} workspace={workspace} today={today} />}
                    </fieldset>

                    <fieldset className="space-y-3">
                        <legend className={LEGEND}>{warranty ? 'Purchase' : 'Cost'}</legend>
                        <div className={warranty ? 'grid gap-4 sm:grid-cols-[minmax(0,1fr)_8rem]' : 'grid gap-4 sm:grid-cols-[minmax(0,1fr)_8rem_minmax(0,1fr)]'}>
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-amount">{words.amount} {optional}</Label>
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
                            {!warranty && (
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
                            )}
                        </div>
                        {error('amount')}{error('currency')}{error('cycle_months')}
                    </fieldset>

                    <fieldset className="space-y-3">
                        <legend className={LEGEND}>Details</legend>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-reference">{words.reference} {optional}</Label>
                                <Input id="contract-reference" value={data.reference} onChange={(e) => setData('reference', e.target.value)} maxLength={120} />
                                {error('reference')}
                            </div>
                            {!warranty && (
                                <div className="space-y-1.5">
                                    <Label htmlFor="contract-payment">Paid with {optional}</Label>
                                    <Input id="contract-payment" value={data.payment_method} onChange={(e) => setData('payment_method', e.target.value)} placeholder="Card ending 4242, SEPA, PayPal …" maxLength={80} />
                                    {error('payment_method')}
                                </div>
                            )}
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-url">{words.url} {optional}</Label>
                                <Input id="contract-url" type="url" inputMode="url" value={data.url} onChange={(e) => setData('url', e.target.value)} placeholder="https://" maxLength={2000} />
                                {error('url')}
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="contract-document">{words.document} {optional}</Label>
                                <Select value={data.document} onValueChange={(value) => setData('document', value)}>
                                    <SelectTrigger id="contract-document" aria-label={words.document}><SelectValue /></SelectTrigger>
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
                        <Button type="submit" disabled={form.processing || data.name.trim() === ''}>{contract ? 'Save' : `Add ${words.thing}`}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** What the reminders of the running term are doing, and the button that stops them (or switches them on again). */
function ReminderState({ contract, workspace, today }: { contract: ContractSummary; workspace: { slug: string }; today: string }) {
    const reminders = contract.reminders;
    // the two buttons share one place: a second click must not land on the other one while the first is on its way
    const [busy, setBusy] = useState(false);
    if (!reminders) return null;
    const act = (name: 'contracts.reminders.stop' | 'contracts.reminders.resume') => router.post(route(name, [workspace.slug, contract.uuid]), {}, {
        preserveScroll: true,
        preserveState: true,
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
        onSuccess: (page) => toastFlash(page),
        onError: (errors) => toastErrors(errors, 'That did not work. Try again.'),
    });
    // nothing to stop when no reminder is left; a stopped series can always be switched on again
    const canStop = contract.can.stop && !reminders.stopped && reminders.next_on !== null;

    return (
        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-lg border border-border px-3 py-2 text-sm" role="status" aria-label="Reminders of this term">
            <span className="flex min-w-0 items-center gap-2">
                {reminders.stopped ? <BellOff className="size-4 shrink-0 text-muted-foreground" /> : <BellRing className="size-4 shrink-0 text-muted-foreground" />}
                <span>Reminders: {reminderState(reminders, today)}</span>
            </span>
            {canStop && <Button type="button" size="sm" variant="outline" className="h-8" disabled={busy} onClick={() => act('contracts.reminders.stop')}>Stop reminding me</Button>}
            {contract.can.stop && reminders.stopped && <Button type="button" size="sm" variant="outline" className="h-8" disabled={busy} onClick={() => act('contracts.reminders.resume')}>Remind me again</Button>}
        </div>
    );
}

/** A contract or warranty for someone who may read it but not change it. */
function ContractDetails({ contract, workspace, today }: { contract: ContractSummary; workspace: { slug: string }; today: string }) {
    const warranty = contract.kind === 'warranty';
    const words = WORDS[contract.kind];
    const cycle = CONTRACT_CYCLES.find((c) => c.value === contract.cycle_months);
    const day = (value: string | null) => (value ? formatDay(value) : null);
    const rows: [string, ReactNode][] = [
        ['Collection', contract.collection ? contract.collection.name : 'Personal'],
        [words.start, day(contract.start_date)],
        [warranty ? words.end : contract.status === 'ended' ? 'Ended on' : contract.auto_renews && contract.status === 'active' ? 'Renews on' : 'Ends on', day(contract.end_date)],
        // only while that day is still ahead: a passed one is no advice
        ['Cancel by', !warranty && contract.act_by && (contract.notice_days ?? 0) > 0 && (contract.days_to_act ?? -1) >= 0 ? day(contract.act_by) : null],
        ['Notice period', contract.notice_days !== null ? `${contract.notice_days} ${contract.notice_days === 1 ? 'day' : 'days'}` : null],
        ['Cancelled on', day(contract.cancelled_at)],
        [warranty ? 'Price' : 'Cost', costLabel(contract)],
        ['Per year', contract.yearly_cost !== null && cycle?.value !== 12 ? formatMoney(contract.yearly_cost, contract.currency) : null],
        [words.reference, contract.reference],
        ['Paid with', contract.payment_method],
        ['Reminder', reminderRule(contract)],
        ['Added by', contract.creator?.name ?? null],
    ];

    return (
        <div className="space-y-5">
            <DialogHeader>
                <div className="flex items-start gap-3">
                    <KindGlyph kind={contract.kind} color={contract.collection?.color} />
                    <div className="min-w-0">
                        {/* in full: this is the only place someone who may only read it sees the whole name */}
                        <DialogTitle className="break-words">{contract.name}</DialogTitle>
                        <DialogDescription>{contract.provider ?? (warranty ? 'Warranty' : 'Contract')}</DialogDescription>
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
            <ReminderState contract={contract} workspace={workspace} today={today} />
            {contract.notes && <p className="whitespace-pre-wrap rounded-lg bg-muted/50 px-3 py-2 text-sm">{contract.notes}</p>}
            <div className="flex flex-wrap gap-x-5 gap-y-2 text-sm">
                {contract.url && (
                    <a href={contract.url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 font-medium underline-offset-2 hover:underline">
                        <ExternalLink className="size-3.5" />Open the link
                    </a>
                )}
                {contract.document && (
                    <a href={contract.document.url} className="inline-flex items-center gap-1.5 font-medium underline-offset-2 hover:underline">
                        <FileCheck2 className="size-3.5" />{contract.document.title}
                    </a>
                )}
                {contract.document_hidden && (
                    <span className="inline-flex items-center gap-1.5 text-muted-foreground"><Lock className="size-3.5" />A document is linked that you cannot open.</span>
                )}
            </div>
            <p className="text-xs text-muted-foreground">You can read this {words.thing}. People who can edit its collection change it.</p>
        </div>
    );
}
