import {
    FileText, Globe, IdCard, KeyRound, Landmark, type LucideIcon, Server, ShieldCheck, Smartphone, Sparkles, Tv, Zap,
} from 'lucide-react';
import type { CollectionKind } from '@/components/documents/shared';
import { tint } from '@/components/tone';
import { cn } from '@/lib/utils';
import type { ContractCategory, ContractCycle, ContractSummary } from '@/types';

/* Contracts (v1.56.0): pieces the page, the dialog and (later) dashboard widgets share. This file is .tsx: Tailwind scans it. */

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
    things: 'contracts',
    example: 'IT & subscriptions',
};

/** Offered on an empty page: one click makes the collection. */
export const COLLECTION_SUGGESTIONS = [
    { name: 'IT & subscriptions', visibility: 'workspace', color: '#0E83DC', text: 'Domains, hosting and tools the whole workspace should see.' },
    { name: 'Private', visibility: 'private', color: '#7C3AED', text: 'Only you and the people you invite.' },
] as const;

/** Lucide icons the built-in categories name (ContractCategories::ALL in PHP). An unknown name gets the neutral one. */
const CATEGORY_ICONS: Record<string, LucideIcon> = {
    Globe, Server, Sparkles, Smartphone, ShieldCheck, Tv, Zap, IdCard, KeyRound, Landmark, FileText,
};

export function categoryIcon(category: Pick<ContractCategory, 'icon'> | undefined): LucideIcon {
    return (category && CATEGORY_ICONS[category.icon]) || FileText;
}

export function CategoryGlyph({ category, className }: { category: Pick<ContractCategory, 'icon' | 'color'> | undefined; className?: string }) {
    const Icon = categoryIcon(category);
    const color = category?.color ?? '#64748B';
    return (
        <span className={cn('flex size-9 shrink-0 items-center justify-center rounded-lg', className)} style={{ background: tint(color, 12), color }} aria-hidden="true">
            <Icon className="size-[18px]" />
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

/** Quick starts of the "New contract" dialog: they set the category and the billing cycle. */
export const CONTRACT_PRESETS: { label: string; category: string; cycle: ContractCycle }[] = [
    { label: 'Domain', category: 'domains', cycle: 12 },
    { label: 'Hosting', category: 'hosting', cycle: 1 },
    { label: 'AI subscription', category: 'software', cycle: 1 },
    { label: 'Streaming', category: 'streaming', cycle: 1 },
    { label: 'Insurance', category: 'insurance', cycle: 12 },
    { label: 'Phone plan', category: 'telecom', cycle: 1 },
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

/** "€12.90 / month", "€500.00 once"; null without an amount. */
export function costLabel(contract: Pick<ContractSummary, 'amount' | 'currency' | 'cycle_months'>): string | null {
    if (contract.amount === null) return null;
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

type Nextable = Pick<ContractSummary, 'status' | 'end_date' | 'auto_renews' | 'notice_days' | 'act_by' | 'days_to_end' | 'days_to_act'>;

/**
 * What happens next with a contract, in a few words: "Cancel by 15 Dec", "Renews in 12 days", "Ends today",
 * "Cancelled, ends 31 Jan", "Ended 30 Jun". null for a running contract without an end date. The server derived
 * the days (ContractTerms); this only words them.
 */
export function nextStep(contract: Nextable, today: string): { label: string; tone: ContractTone } | null {
    const end = contract.end_date;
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
