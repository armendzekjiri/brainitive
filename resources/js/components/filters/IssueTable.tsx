import { Link } from '@inertiajs/react';
import { StatusLozenge } from '@/components/board/ItemPrimitives';
import { cn } from '@/lib/utils';
import type { IssueRow } from '@/types';

/** A Y-m-d day in the reader's format, built from its parts so no time zone moves it. */
export function formatIssueDay(day: string | null): string {
    if (!day) return '';
    const [y, m, d] = day.split('-').map(Number);
    return new Date(y, (m || 1) - 1, d || 1).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
}

export function isOverdue(row: Pick<IssueRow, 'due_date' | 'status'>): boolean {
    if (!row.due_date || row.status?.category === 'done') return false;
    const today = new Date();
    const local = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
    return row.due_date < local;
}

/** The issues a filter found (v1.56.0), as a table that turns into stacked rows on a phone. */
export function IssueTable({ rows }: { rows: IssueRow[] }) {
    return (
        <table className="w-full text-sm" aria-label="Issues">
            <thead className="hidden border-b border-border text-left text-xs font-semibold uppercase tracking-wide text-muted-foreground md:table-header-group">
                <tr>
                    <th scope="col" className="w-24 py-2 pr-3 font-semibold">Key</th>
                    <th scope="col" className="py-2 pr-3 font-semibold">Title</th>
                    <th scope="col" className="w-36 py-2 pr-3 font-semibold">Status</th>
                    <th scope="col" className="w-36 py-2 pr-3 font-semibold">Assignee</th>
                    <th scope="col" className="w-28 py-2 pr-3 font-semibold">Priority</th>
                    <th scope="col" className="w-28 py-2 font-semibold">Due</th>
                </tr>
            </thead>
            <tbody>
                {rows.map((row) => (
                    <tr key={row.id} className="group flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-border/60 py-2.5 hover:bg-muted/50 md:table-row md:py-0">
                        <td className="whitespace-nowrap font-mono text-xs text-muted-foreground md:py-2.5 md:pr-3">{row.key}</td>
                        <td className="min-w-0 basis-full md:basis-auto md:py-2.5 md:pr-3">
                            {row.url
                                ? <Link href={row.url} className="font-medium text-foreground hover:underline">{row.title}</Link>
                                : <span className="font-medium">{row.title}</span>}
                            {row.type && <span className="ml-2 text-xs text-muted-foreground">{row.type.name}</span>}
                        </td>
                        <td className="md:py-2.5 md:pr-3">{row.status && <StatusLozenge name={row.status.name} category={row.status.category} />}</td>
                        <td className="truncate text-muted-foreground md:py-2.5 md:pr-3">{row.assignee?.name ?? <span className="text-muted-foreground/70">Unassigned</span>}</td>
                        <td className="md:py-2.5 md:pr-3">
                            {row.priority && (
                                <span className="inline-flex items-center gap-1.5 text-muted-foreground">
                                    <span className="size-2 rounded-full" style={{ background: row.priority.color ?? '#64748B' }} aria-hidden="true" />
                                    {row.priority.name}
                                </span>
                            )}
                        </td>
                        <td className={cn('whitespace-nowrap tabular-nums md:py-2.5', isOverdue(row) ? 'font-medium text-destructive' : 'text-muted-foreground')}>{formatIssueDay(row.due_date)}</td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}
