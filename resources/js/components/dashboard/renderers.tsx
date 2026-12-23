import { Link } from '@inertiajs/react';
import { ArrowRight, Settings2 } from 'lucide-react';
import { StatusLozenge } from '@/components/board/ItemPrimitives';
import { Button } from '@/components/ui/button';
import { formatIssueDay } from '@/components/filters/IssueTable';
import { ColumnChart, DoughnutChart, LineChart, colored, useVizColors } from './charts';
import { cn } from '@/lib/utils';
import type { DashboardListItem, DashboardPayload } from '@/types';

/*
 * Dashboard (v1.56.0): one renderer per kind of payload (WidgetData). A widget never brings its own markup:
 * a new one picks a kind. This file is .tsx: Tailwind scans it.
 */

/** Our own addresses go through Inertia; anything else is a plain link in a new tab. */
function Anchor({ href, className, children }: { href: string; className?: string; children: React.ReactNode }) {
    // by origin, not by prefix: https://our-host.example.evil is not ours
    let own = href.startsWith('/') && !href.startsWith('//');
    try {
        own = own || new URL(href, window.location.origin).origin === window.location.origin;
    } catch {
        own = false;
    }
    return own
        ? <Link href={href} className={className}>{children}</Link>
        : <a href={href} target="_blank" rel="noopener noreferrer" className={className}>{children}</a>;
}

function ago(iso: string): string {
    const minutes = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000));
    if (minutes < 1) return 'now';
    if (minutes < 60) return `${minutes}m`;
    if (minutes < 60 * 24) return `${Math.round(minutes / 60)}h`;
    return `${Math.round(minutes / (60 * 24))}d`;
}

function More({ more }: { more?: { label: string; url: string } | null }) {
    if (!more) return null;
    return (
        <Anchor href={more.url} className="mt-2 inline-flex items-center gap-1 text-[13px] font-medium text-muted-foreground hover:text-foreground">
            {more.label}
            <ArrowRight className="size-3.5" />
        </Anchor>
    );
}

function Row({ item }: { item: DashboardListItem }) {
    const body = (
        <>
            {item.color && <span className="mt-1.5 size-2 shrink-0 rounded-full" style={{ background: item.color }} aria-hidden="true" />}
            <span className="min-w-0 flex-1">
                <span className="flex items-baseline gap-2">
                    {item.key && <span className="shrink-0 font-mono text-xs text-muted-foreground">{item.key}</span>}
                    <span className="truncate text-sm font-medium text-foreground">{item.title}</span>
                </span>
                {item.subtitle && <span className="block truncate text-[13px] text-muted-foreground">{item.subtitle}</span>}
            </span>
            <span className="flex shrink-0 items-center gap-2 text-xs text-muted-foreground">
                {item.badge && <span className="rounded-full bg-destructive/10 px-2 py-0.5 font-medium text-destructive">{item.badge}</span>}
                {item.status && <StatusLozenge name={item.status.name} category={item.status.category} className="hidden sm:inline-flex" />}
                {item.meta && <span>{item.meta}</span>}
                {item.date && <span className={cn('tabular-nums', item.tone === 'danger' && 'font-medium text-destructive')}>{formatIssueDay(item.date)}</span>}
                {!item.date && item.at && <time dateTime={item.at} className="tabular-nums">{ago(item.at)}</time>}
            </span>
        </>
    );
    const classes = '-mx-2 flex items-start gap-2 rounded-md px-2 py-1.5';
    return item.url ? <Anchor href={item.url} className={cn(classes, 'transition-colors hover:bg-muted/60')}>{body}</Anchor> : <div className={classes}>{body}</div>;
}

type BarsPayload = Extract<DashboardPayload, { kind: 'bars' }>;

const amount = (value: number) => (Number.isInteger(value) ? value.toLocaleString() : value.toFixed(1));

/** Counts as a chart: ranked bars (the default), columns, or a doughnut with its legend. */
function Bars({ payload, fill }: { payload: BarsPayload; fill: boolean }) {
    const [root, colors] = useVizColors<HTMLDivElement>();
    const [list] = useVizColors<HTMLUListElement>();
    const chart = payload.chart ?? 'bars';

    if (payload.total === 0 && !payload.headline) {
        return <div ref={root} className="viz-root"><p className="py-4 text-sm text-muted-foreground">Nothing to count.</p></div>;
    }

    if (chart === 'doughnut') {
        const parts = colored(payload.bars, colors, payload.semantic ?? false);
        return (
            <div ref={root} className="viz-root flex flex-wrap items-center justify-center gap-x-6 gap-y-3 py-1">
                <DoughnutChart parts={parts} total={payload.total} unit={payload.unit} colors={colors} label={`${payload.total} ${payload.unit ?? ''}: ${parts.map((part) => `${part.label} ${part.value}`).join(', ')}`} />
                {/* the same numbers as text: a doughnut is never read by colour alone */}
                <ul className="min-w-[9rem] flex-1 space-y-0.5" aria-label="Counts">
                    {parts.map((part, index) => {
                        const row = (
                            <>
                                <span className="size-2.5 shrink-0 rounded-sm" style={{ background: part.paint }} aria-hidden="true" />
                                <span className="min-w-0 flex-1 truncate text-[13px] text-foreground/90">{part.label}</span>
                                <span className="shrink-0 text-[13px] tabular-nums text-muted-foreground">{amount(part.value)}</span>
                            </>
                        );
                        return (
                            <li key={`${part.label}-${index}`}>
                                {part.url
                                    ? <Anchor href={part.url} className="-mx-2 flex items-center gap-2 rounded-md px-2 py-1 transition-colors hover:bg-muted/60">{row}</Anchor>
                                    : <div className="flex items-center gap-2 py-1">{row}</div>}
                            </li>
                        );
                    })}
                </ul>
            </div>
        );
    }

    if (chart === 'columns') {
        return (
            <div ref={root} className={cn('viz-root flex flex-col', fill && 'h-full')}>
                {payload.headline && (
                    <p className="text-2xl font-semibold tabular-nums tracking-tight">{amount(payload.total)}<span className="ml-1 text-sm font-normal text-muted-foreground">{payload.unit}</span></p>
                )}
                <div className={cn('relative mt-2', fill ? 'min-h-[7rem] flex-1' : 'h-40')}>
                    <ColumnChart parts={payload.bars} unit={payload.unit} colors={colors} semantic={payload.semantic} label={payload.bars.map((bar) => `${bar.label} ${amount(bar.value)}`).join(', ')} />
                </div>
                {/* the same numbers as text, for people who do not see the chart */}
                <ul className="sr-only" aria-label="Values">
                    {payload.bars.map((bar, index) => <li key={`${bar.label}-${index}`}>{bar.label}: {amount(bar.value)} {payload.unit}</li>)}
                </ul>
                <More more={payload.more} />
            </div>
        );
    }

    const max = Math.max(1, ...payload.bars.map((bar) => bar.value));
    return (
        <ul ref={list} className="viz-root space-y-1.5" aria-label="Counts">
            {payload.bars.map((bar, index) => {
                const row = (
                    <>
                        <span className="w-28 shrink-0 truncate text-[13px] text-foreground/90">{bar.label}</span>
                        <span className="h-2.5 min-w-0 flex-1 overflow-hidden rounded-full bg-muted">
                            {/* one hue for every bar: the length says how many. Colour only where it means something (status) */}
                            <span className="block h-full rounded-full" style={{ width: `${(bar.value / max) * 100}%`, background: (payload.semantic && bar.color) || 'var(--viz-series-1)' }} />
                        </span>
                        <span className="w-8 shrink-0 text-right text-[13px] tabular-nums text-muted-foreground">{amount(bar.value)}</span>
                    </>
                );
                return (
                    <li key={`${bar.label}-${index}`}>
                        {bar.url
                            ? <Anchor href={bar.url} className="-mx-2 flex items-center gap-3 rounded-md px-2 py-1 transition-colors hover:bg-muted/60">{row}</Anchor>
                            : <div className="flex items-center gap-3 py-1">{row}</div>}
                    </li>
                );
            })}
        </ul>
    );
}

function Lines({ payload, fill }: { payload: Extract<DashboardPayload, { kind: 'lines' }>; fill: boolean }) {
    const [root, colors] = useVizColors<HTMLElement>();
    return (
        <figure ref={root} className={cn('viz-root flex flex-col', fill && 'h-full')}>
            <div className={cn('relative', fill ? 'min-h-[7rem] flex-1' : 'h-44')}>
                <LineChart labels={payload.labels} series={payload.series} colors={colors} label={payload.series.map((s) => s.name).join(' and ')} />
            </div>
            <figcaption className="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-1 text-xs text-muted-foreground">
                <span className="flex gap-3">
                    {payload.series.map((series) => (
                        <span key={series.name} className="inline-flex items-center gap-1.5">
                            <span className="h-0.5 w-4" style={{ background: series.role === 'reference' ? 'var(--viz-reference)' : 'var(--viz-series-1)' }} aria-hidden="true" />
                            {series.name}
                        </span>
                    ))}
                </span>
                {payload.summary && <span>{payload.summary}</span>}
            </figcaption>
        </figure>
    );
}

/**
 * What a widget shows. `onSetup` opens its settings (for "choose a filter first"); `fill`: the widget has a fixed
 * height, so a chart takes all of it.
 */
export function WidgetBody({ payload, onSetup, fill = false }: { payload: DashboardPayload; onSetup?: () => void; fill?: boolean }) {
    switch (payload.kind) {
        case 'list':
            return payload.items.length === 0 ? (
                <div><p className="py-4 text-sm text-muted-foreground">{payload.empty ?? 'Nothing here.'}</p><More more={payload.more} /></div>
            ) : (
                <div>
                    <ul className="space-y-0.5">{payload.items.map((item, index) => <li key={`${item.key ?? item.title}-${index}`}><Row item={item} /></li>)}</ul>
                    <More more={payload.more} />
                </div>
            );
        case 'stat': {
            const value = <span className="text-4xl font-semibold tabular-nums tracking-tight">{payload.value.toLocaleString()}</span>;
            return (
                <div className="py-2">
                    {payload.url ? <Anchor href={payload.url} className="hover:underline">{value}</Anchor> : value}
                    <p className="mt-1 text-sm text-muted-foreground">{payload.label}</p>
                </div>
            );
        }
        case 'bars':
            return <Bars payload={payload} fill={fill} />;
        case 'lines':
            return <Lines payload={payload} fill={fill} />;
        case 'progress': {
            const percent = payload.total > 0 ? Math.round((payload.done / payload.total) * 100) : 0;
            const head = <span className="truncate text-sm font-medium">{payload.label}</span>;
            return (
                <div className="viz-root py-1">
                    <div className="flex items-baseline justify-between gap-3">
                        {payload.url ? <Anchor href={payload.url} className="min-w-0 hover:underline">{head}</Anchor> : head}
                        <span className="shrink-0 text-2xl font-semibold tabular-nums tracking-tight">{percent}%</span>
                    </div>
                    <div className="mt-2 h-2.5 overflow-hidden rounded-full bg-muted" role="progressbar" aria-valuenow={percent} aria-valuemin={0} aria-valuemax={100} aria-label={payload.label}>
                        <div className="h-full rounded-full" style={{ width: `${percent}%`, background: 'var(--viz-series-1)' }} />
                    </div>
                    <p className="mt-2 text-[13px] text-muted-foreground">{payload.done} of {payload.total} {payload.unit} done{payload.sub ? ` · ${payload.sub}` : ''}</p>
                </div>
            );
        }
        case 'note':
            return <p className="whitespace-pre-wrap break-words text-sm leading-relaxed text-foreground/90">{payload.text}</p>;
        case 'links':
            return (
                <ul className="space-y-0.5">
                    {payload.links.map((link, index) => (
                        <li key={`${index}-${link.url}`}>
                            <Anchor href={link.url} className="-mx-2 block truncate rounded-md px-2 py-1.5 text-sm font-medium text-primary transition-colors hover:bg-muted/60">{link.label}</Anchor>
                        </li>
                    ))}
                </ul>
            );
        case 'setup':
            return (
                <div className="py-3">
                    <p className="text-sm text-muted-foreground">{payload.message}</p>
                    {onSetup && <Button size="sm" variant="outline" className="mt-3 h-8 gap-1.5" onClick={onSetup}><Settings2 className="size-3.5" />Settings</Button>}
                </div>
            );
        default:
            return <p className="py-3 text-sm text-destructive" role="alert">{payload.message}</p>;
    }
}

export function WidgetSkeleton() {
    return (
        <div className="space-y-2 py-1" aria-hidden="true">
            {[72, 88, 60].map((width) => <div key={width} className="h-4 animate-pulse rounded bg-muted" style={{ width: `${width}%` }} />)}
        </div>
    );
}
