import { useEffect, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import {
    ArcElement, BarElement, CategoryScale, Chart as ChartJS, LineElement, LinearScale, PointElement, Tooltip, type ChartOptions, type TooltipItem,
} from 'chart.js';
import { Bar, Doughnut, Line } from 'react-chartjs-2';

/*
 * Dashboard charts (v1.56.0) with Chart.js. Colours are never written here: they are read from the `.viz-root`
 * roles in app.css (one measured series, a grey reference, eight categorical slots in a fixed, validated order),
 * again when the theme changes. Every chart has a tooltip on hover and sits next to a list or legend with the
 * same numbers as text, so nothing is told by colour alone. This file is .tsx: Tailwind scans it.
 */

ChartJS.register(ArcElement, BarElement, CategoryScale, LinearScale, LineElement, PointElement, Tooltip);

export interface VizColors {
    surface: string;
    series: string;
    reference: string;
    grid: string;
    ink: string;
    muted: string;
    /** The eight categorical slots, in their fixed order. */
    categories: string[];
}

const FALLBACK: VizColors = { surface: '#ffffff', series: '#2a78d6', reference: '#8a8983', grid: '#e7e7e7', ink: '#191919', muted: '#666666', categories: ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'] };

/** The chart colours of the current theme, read from the element's own CSS variables. */
export function useVizColors<T extends HTMLElement = HTMLDivElement>(): [React.RefObject<T>, VizColors] {
    const ref = useRef<T>(null);
    const [colors, setColors] = useState<VizColors>(FALLBACK);
    // the theme is a class on <html>: watch it, so a chart follows the theme menu at once (a canvas has no CSS)
    const [theme, setTheme] = useState(0);
    useEffect(() => {
        const observer = new MutationObserver(() => setTheme((n) => n + 1));
        observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
        return () => observer.disconnect();
    }, []);

    useEffect(() => {
        if (!ref.current) return;
        // a canvas cannot use "hsl(var(--x))": resolve each role to a plain colour through a probe element
        const probe = document.createElement('span');
        probe.style.display = 'none';
        ref.current.appendChild(probe);
        const read = (name: string, fallback: string) => {
            probe.style.color = '';
            probe.style.color = `var(${name})`;
            return getComputedStyle(probe).color || fallback;
        };
        setColors({
            surface: read('--viz-surface', FALLBACK.surface),
            series: read('--viz-series-1', FALLBACK.series),
            reference: read('--viz-reference', FALLBACK.reference),
            grid: read('--viz-grid', FALLBACK.grid),
            ink: read('--viz-ink', FALLBACK.ink),
            muted: read('--viz-ink-muted', FALLBACK.muted),
            categories: FALLBACK.categories.map((fallback, index) => read(`--viz-cat-${index + 1}`, fallback)),
        });
        probe.remove();
    }, [theme]);

    return [ref, colors];
}

const FONT = { family: "'Inter Variable', ui-sans-serif, system-ui, sans-serif", size: 11 };

function tooltip(colors: VizColors) {
    return { backgroundColor: colors.ink, titleColor: colors.surface, bodyColor: colors.surface, titleFont: FONT, bodyFont: FONT, padding: 8, cornerRadius: 6, displayColors: true, boxPadding: 4 };
}

const number = (value: number) => (Number.isInteger(value) ? value.toLocaleString() : value.toFixed(1));

/** Past six parts a doughnut cannot be read: the rest become one grey "Other". */
const MAX_PARTS = 6;

export interface ChartPart {
    label: string;
    value: number;
    color?: string | null;
    url?: string | null;
}

/** Parts with the colour each is drawn in: its own when colours carry meaning, else the next categorical slot. */
export function colored(parts: ChartPart[], colors: VizColors, semantic: boolean): (ChartPart & { paint: string })[] {
    const shown = parts.filter((part) => part.value > 0);
    const head = shown.slice(0, shown.length > MAX_PARTS ? MAX_PARTS - 1 : MAX_PARTS);
    const tail = shown.slice(head.length);
    const painted = head.map((part, index) => ({ ...part, paint: (semantic && part.color) || colors.categories[index % colors.categories.length] }));
    return tail.length === 0 ? painted : [...painted, { label: 'Other', value: tail.reduce((sum, part) => sum + part.value, 0), paint: colors.reference, url: null }];
}

export function DoughnutChart({ parts, total, unit, colors, label }: { parts: (ChartPart & { paint: string })[]; total: number; unit?: string; colors: VizColors; label: string }) {
    const data = useMemo(() => ({
        labels: parts.map((part) => part.label),
        datasets: [{ data: parts.map((part) => part.value), backgroundColor: parts.map((part) => part.paint), borderColor: colors.surface, borderWidth: 2, hoverOffset: 4 }],
    }), [parts, colors.surface]);
    const options = useMemo<ChartOptions<'doughnut'>>(() => ({
        responsive: true,
        maintainAspectRatio: false,
        cutout: '64%',
        animation: { duration: 250 },
        plugins: { legend: { display: false }, tooltip: { ...tooltip(colors), callbacks: { label: (item: TooltipItem<'doughnut'>) => ` ${item.label}: ${number(item.parsed)} (${Math.round((item.parsed / Math.max(1, total)) * 100)}%)` } } },
        onHover: (event, elements) => { (event.native?.target as HTMLElement | undefined)?.style.setProperty('cursor', elements.length > 0 && parts[elements[0].index]?.url ? 'pointer' : 'default'); },
        onClick: (_event, elements) => { const url = elements.length > 0 ? parts[elements[0].index]?.url : null; if (url) router.visit(url); },
    }), [colors, parts, total]);

    return (
        <div className="relative mx-auto size-40 shrink-0">
            <Doughnut data={data} options={options} role="img" aria-label={label} />
            <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                <span className="text-2xl font-semibold tabular-nums leading-none tracking-tight">{number(total)}</span>
                {unit && <span className="mt-1 text-xs text-muted-foreground">{unit}</span>}
            </div>
        </div>
    );
}

function axes(colors: VizColors, wholeNumbers: boolean): ChartOptions<'bar'>['scales'] {
    return {
        x: { grid: { display: false }, border: { color: colors.grid }, ticks: { color: colors.muted, font: FONT, maxRotation: 0, autoSkip: true, autoSkipPadding: 12 } },
        y: { beginAtZero: true, grid: { color: colors.grid, drawTicks: false }, border: { display: false }, ticks: { color: colors.muted, font: FONT, maxTicksLimit: 5, padding: 6, precision: wholeNumbers ? 0 : undefined } },
    };
}

/** One measured series as columns: one hue for every column (length carries the value, not colour). */
export function ColumnChart({ parts, unit, colors, label, semantic = false }: { parts: ChartPart[]; unit?: string; colors: VizColors; label: string; semantic?: boolean }) {
    const data = useMemo(() => ({
        labels: parts.map((part) => part.label),
        datasets: [{ data: parts.map((part) => part.value), backgroundColor: parts.map((part) => (semantic && part.color) || colors.series), borderRadius: 4, borderSkipped: 'bottom' as const, maxBarThickness: 32 }],
    }), [parts, colors.series, semantic]);
    const options = useMemo<ChartOptions<'bar'>>(() => ({
        responsive: true,
        maintainAspectRatio: false,
        animation: { duration: 250 },
        scales: axes(colors, parts.every((part) => Number.isInteger(part.value))),
        plugins: { legend: { display: false }, tooltip: { ...tooltip(colors), displayColors: false, callbacks: { label: (item: TooltipItem<'bar'>) => `${number(item.parsed.y ?? 0)}${unit ? ` ${unit}` : ''}` } } },
        onHover: (event, elements) => { (event.native?.target as HTMLElement | undefined)?.style.setProperty('cursor', elements.length > 0 && parts[elements[0].index]?.url ? 'pointer' : 'default'); },
        onClick: (_event, elements) => { const url = elements.length > 0 ? parts[elements[0].index]?.url : null; if (url) router.visit(url); },
    }), [colors, parts, unit]);

    return <Bar data={data} options={options} role="img" aria-label={label} />;
}

export interface LineSeries {
    name: string;
    role: 'series' | 'reference';
    values: (number | null)[];
}

/** Lines over days: the measured series in the series colour, the guideline grey and dashed. One y axis. */
export function LineChart({ labels, series, colors, label }: { labels: string[]; series: LineSeries[]; colors: VizColors; label: string }) {
    const short = useMemo(() => labels.map((day) => {
        const [y, m, d] = day.split('-').map(Number);
        return new Date(y, (m || 1) - 1, d || 1).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
    }), [labels]);
    const data = useMemo(() => ({
        labels: short,
        datasets: series.map((line) => ({
            label: line.name,
            data: line.values,
            borderColor: line.role === 'reference' ? colors.reference : colors.series,
            backgroundColor: line.role === 'reference' ? colors.reference : colors.series,
            borderWidth: line.role === 'reference' ? 1.5 : 2,
            borderDash: line.role === 'reference' ? [5, 4] : undefined,
            pointRadius: 0,
            pointHoverRadius: 4,
            pointHitRadius: 12,
            tension: 0,
            spanGaps: false,
        })),
    }), [short, series, colors.reference, colors.series]);
    const options = useMemo<ChartOptions<'line'>>(() => ({
        responsive: true,
        maintainAspectRatio: false,
        animation: { duration: 250 },
        interaction: { mode: 'index', intersect: false },
        scales: axes(colors, true) as ChartOptions<'line'>['scales'],
        plugins: { legend: { display: false }, tooltip: { ...tooltip(colors), callbacks: { label: (item: TooltipItem<'line'>) => ` ${item.dataset.label}: ${number(item.parsed.y ?? 0)}` } } },
    }), [colors]);

    return <Line data={data} options={options} role="img" aria-label={label} />;
}
