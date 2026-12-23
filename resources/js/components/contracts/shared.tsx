import { FileSignature, type LucideIcon, ShieldCheck } from 'lucide-react';
import type { CollectionKind } from '@/components/documents/shared';
import { tint } from '@/components/tone';
import { cn } from '@/lib/utils';
import type { ContractCycle, ContractKind, ContractReminderUnit, ContractReminders, ContractSummary } from '@/types';

/* Contracts & warranties (v1.56.0): pieces the page and the dialog share. This file is .tsx: Tailwind scans it. */

export const CONTRACTS_COLOR = '#7C3AED';

/** The documents collection dialogs, for collections of contracts. */
export const CONTRACT_COLLECTIONS: CollectionKind = {
    routes: {
        store: 'contracts.collections.store',
        update: 'contracts.collections.update',
        invite: 'contracts.collections.people.store',
        role: 'contracts.collections.people.update',
        remove: 'contracts.collections.people.destroy',
    },
    things: 'contracts and warranties',
    example: 'IT & subscriptions',
};

/** Offered on an empty page: one click makes the collection. */
export const COLLECTION_SUGGESTIONS = [
    { name: 'IT & subscriptions', visibility: 'workspace', color: '#0E83DC', text: 'Domains, hosting, tools and devices the whole workspace should see.' },
    { name: 'Private', visibility: 'private', color: '#7C3AED', text: 'Only you and the people you invite.' },
] as const;

/** The two kinds of entry: their icon and their words. */
export const KINDS: Record<ContractKind, { Icon: LucideIcon; label: string; plural: string }> = {
    contract: { Icon: FileSignature, label: 'Contract', plural: 'Contracts' },
    warranty: { Icon: ShieldCheck, label: 'Warranty', plural: 'Warranties' },
};

/** A row's icon: what kind of entry it is, in its collection's colour (the module's own without one). */
export function KindGlyph({ kind, color, className }: { kind: ContractKind; color?: string | null; className?: string }) {
    const { Icon, label } = KINDS[kind] ?? KINDS.contract;
    const tone = color ?? CONTRACTS_COLOR;
    return (
        <span className={cn('flex size-9 shrink-0 items-center justify-center rounded-lg', className)} style={{ background: tint(tone, 12), color: tone }} role="img" aria-label={label}>
            <Icon className="size-[18px]" aria-hidden="true" />
        </span>
    );
}

/** How often a contract is paid. `per` completes "€12.00 / …". */
export const CONTRACT_CYCLES: { value: ContractCycle; label: string; per: string }[] = [
    { value: 1, label: 'Monthly', per: 'month' },
    { value: 3, label: 'Quarterly', per: 'quarter' },
    { value: 6, label: 'Every 6 months', per: '6 months' },
    { value: 12, label: 'Yearly', per: 'year' },
    { value: 24, label: 'Every 2 years', per: '2 years' },
];

/** An amount in its own currency, written the way the reader's browser writes money. Never converted. */
export function formatMoney(amount: number, currency: string): string {
    try {
        return new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(amount);
    } catch {
        // a code the browser does not accept as a currency
        return `${amount.toFixed(2)} ${currency}`;
    }
}

/** "€12.90 / month", "€500.00 once"; a warranty: its price. null without an amount. */
export function costLabel(contract: Pick<ContractSummary, 'kind' | 'amount' | 'currency' | 'cycle_months'>): string | null {
    if (contract.amount === null) return null;
    if (contract.kind === 'warranty') return formatMoney(contract.amount, contract.currency);
    const cycle = CONTRACT_CYCLES.find((c) => c.value === contract.cycle_months);
    return `${formatMoney(contract.amount, contract.currency)} ${cycle ? `/ ${cycle.per}` : 'once'}`;
}

/** A Y-m-d day as "15 Dec", with the year when it is not `today`'s. Built from its parts: no time zone moves it. */
export function shortDay(day: string, today: string): string {
    const [y, m, d] = day.split('-').map(Number);
    const sameYear = day.slice(0, 4) === today.slice(0, 4);
    return new Date(y, (m || 1) - 1, d || 1).toLocaleDateString(undefined, { day: 'numeric', month: 'short', ...(sameYear ? {} : { year: 'numeric' }) });
}

/** "today", "tomorrow", "in 12 days"; a date when it is further away than two months. */
function when(days: number, day: string, today: string): string {
    if (days === 0) return 'today';
    if (days === 1) return 'tomorrow';
    return days <= 60 ? `in ${days} days` : shortDay(day, today);
}

export type ContractTone = 'urgent' | 'soon' | 'calm' | 'muted';

const TONE_COLORS: Record<ContractTone, string> = { urgent: '#DC2626', soon: '#D97706', calm: '#4F9A2E', muted: '#64748B' };

type Nextable = Pick<ContractSummary, 'kind' | 'status' | 'end_date' | 'auto_renews' | 'notice_days' | 'act_by' | 'days_to_end' | 'days_to_act'>;

/**
 * What happens next, in a few words: "Cancel by 15 Dec", "Renews in 12 days", "Ends today", "Cancelled, ends
 * 31 Jan", "Ended 30 Jun"; a warranty: "Warranty until 14 Mar 2028", "Warranty ends in 20 days", "Warranty
 * expired". null for a running entry without an end date. The server derived the days (ContractTerms); this only
 * words them.
 */
export function nextStep(contract: Nextable, today: string): { label: string; tone: ContractTone } | null {
    const end = contract.end_date;
    if (contract.kind === 'warranty') {
        if (contract.status === 'ended') return { label: 'Warranty expired', tone: 'muted' };
        if (end === null || contract.days_to_end === null) return null;
        const days = contract.days_to_end;
        // far away it is a fact ("until"), close by it is news ("ends in")
        if (days > 60) return { label: `Warranty until ${shortDay(end, today)}`, tone: 'calm' };
        return { label: `Warranty ends ${when(days, end, today)}`, tone: days <= 7 ? 'urgent' : 'soon' };
    }
    if (contract.status === 'ended') return { label: end ? `Ended ${shortDay(end, today)}` : 'Ended', tone: 'muted' };
    if (contract.status === 'cancelled') return { label: end ? `Cancelled, ends ${shortDay(end, today)}` : 'Cancelled', tone: 'muted' };
    if (end === null || contract.days_to_end === null) return null;

    const tone = (days: number): ContractTone => (days <= 7 ? 'urgent' : days <= 30 ? 'soon' : 'calm');
    // there is a last day to cancel, and it is still ahead
    if (contract.auto_renews && (contract.notice_days ?? 0) > 0 && contract.act_by !== null && contract.days_to_act !== null && contract.days_to_act >= 0) {
        const label = contract.days_to_act === 0 ? 'Cancel today' : `Cancel by ${shortDay(contract.act_by, today)}`;
        return { label, tone: tone(contract.days_to_act) };
    }
    const verb = contract.auto_renews ? 'Renews' : 'Ends';
    // an auto-renewal nobody can stop any more is news, not a task
    return { label: `${verb} ${when(contract.days_to_end, end, today)}`, tone: contract.auto_renews && (contract.notice_days ?? 0) > 0 ? 'calm' : tone(contract.days_to_end) };
}

export function NextStepChip({ contract, today, className }: { contract: Nextable; today: string; className?: string }) {
    const next = nextStep(contract, today);
    if (!next) return null;
    const color = TONE_COLORS[next.tone];
    return (
        <span
            className={cn('inline-flex shrink-0 items-center whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium', className)}
            style={{ background: tint(color, 14), color: `color-mix(in srgb, ${color} 72%, hsl(var(--foreground)))` }}
        >
            {next.label}
        </span>
    );
}

/** "3 months", "1 week": a reminder's lead time in words. */
export function leadTime(amount: number, unit: ContractReminderUnit | null): string {
    const word = (unit ?? 'days').replace(/s$/, '');
    return `${amount} ${amount === 1 ? word : `${word}s`}`;
}

/** The reminder as it is set: "3 months before, then every 3 days, 5 in total". */
export function reminderRule(contract: Pick<ContractSummary, 'reminder_amount' | 'reminder_unit' | 'reminder_repeat_days' | 'reminder_times'>): string | null {
    if (contract.reminder_amount === null) return null;
    const first = `${leadTime(contract.reminder_amount, contract.reminder_unit)} before`;
    if (contract.reminder_repeat_days === null || contract.reminder_times <= 1) return `${first}, once`;
    return `${first}, then every ${contract.reminder_repeat_days === 1 ? 'day' : `${contract.reminder_repeat_days} days`}, ${contract.reminder_times} in total`;
}

/** What this term's reminders are doing: "Reminder 2 of 5 sent, next on 12 Jan", "5 reminders, next on 28 Feb". */
export function reminderState(reminders: ContractReminders, today: string): string {
    if (reminders.stopped) return 'Stopped for this term';
    if (reminders.total === 0) return 'None for this term';
    const next = reminders.next_on === null ? null : reminders.next_on === today ? 'today' : `on ${shortDay(reminders.next_on, today)}`;
    if (reminders.sent === 0) return next ? `${reminders.total === 1 ? 'One reminder' : `${reminders.total} reminders`}, next ${next}` : 'None left for this term';
    const sent = reminders.total === 1 ? 'Reminder sent' : `Reminder ${reminders.sent} of ${reminders.total} sent`;
    return next ? `${sent}, next ${next}` : `${sent}, none left`;
}

/**
 * The end of the term that runs on `today` for something that started on `start` and is paid every `cycle`
 * months (both days Y-m-d). Only a suggestion for the form's "term ends" field: the server never uses it.
 */
export function suggestedTermEnd(start: string, cycle: number, today: string): string | null {
    const [y, m, d] = start.split('-').map(Number);
    if (!y || !m || !d || cycle <= 0) return null;
    const ymd = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    for (let terms = 1; terms <= 1200; terms++) {
        const months = m - 1 + terms * cycle;
        // the same day of the month, or its last day (31 Jan + 1 month = 28 Feb)
        const lastDay = new Date(y, months + 1, 0).getDate();
        const end = ymd(new Date(y, months, Math.min(d, lastDay)));
        if (end >= today) return end;
    }
    return null;
}
