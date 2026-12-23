import { toast } from 'sonner';
import { tint } from '@/components/tone';
import { cn } from '@/lib/utils';
import type { ToolSecretLink, ToolSecretState } from '@/types';

/* Tools → one-time secret (v1.56.0): pieces the creator's and the recipient's page share. .tsx: Tailwind scans it. */

export const EXPIRY_LABELS: Record<string, string> = {
    '1h': '1 hour',
    '1d': '1 day',
    '7d': '7 days',
    '30d': '30 days',
    '90d': '90 days',
};

export const times = (count: number) => `${count} ${count === 1 ? 'time' : 'times'}`;

export function formatMoment(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '–';
}

export function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(bytes < 10240 ? 1 : 0)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

/** Copy text and say so. The clipboard needs a secure page, like the encryption itself. */
export async function copyText(text: string, done: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
        toast.success(done);
    } catch {
        toast.error('Could not copy. Select the text and copy it yourself.');
    }
}

const STATE_COLORS: Record<ToolSecretState, string> = {
    waiting: '#0E83DC',
    opened: '#D97706',
    used_up: '#4F9A2E',
    expired: '#64748B',
    wrong_passphrase: '#DC2626',
    deleted: '#64748B',
};

export function secretStateLabel(link: Pick<ToolSecretLink, 'state' | 'opens_count' | 'max_opens'>): string {
    switch (link.state) {
        case 'waiting':
            return 'Waiting';
        case 'opened':
            return `Opened ${link.opens_count} of ${link.max_opens}`;
        case 'used_up':
            return 'Used up';
        case 'expired':
            return 'Expired';
        case 'wrong_passphrase':
            return 'Destroyed after wrong passphrases';
        case 'deleted':
            return 'Deleted by you';
    }
}

export function SecretStateChip({ link, className }: { link: Pick<ToolSecretLink, 'state' | 'opens_count' | 'max_opens'>; className?: string }) {
    const color = STATE_COLORS[link.state];

    return (
        <span
            className={cn('inline-flex items-center whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium', className)}
            style={{ background: tint(color, 14), color: `color-mix(in srgb, ${color} 72%, hsl(var(--foreground)))` }}
        >
            {secretStateLabel(link)}
        </span>
    );
}
