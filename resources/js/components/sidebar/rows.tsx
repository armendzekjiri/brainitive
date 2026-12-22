import { ChevronRight } from 'lucide-react';
import { usePage } from '@inertiajs/react';
import { cn } from '@/lib/utils';

/*
 * The one look of every row in the app sidebar (main nav, project rows, page tree): 14px at
 * weight 475 on a 24px line, 30px high, dark slate text that turns near-black on a neutral grey
 * step for hover and one step darker for the current row. Use these instead of hand-written
 * classes, so the rows stay the same everywhere.
 */

/**
 * The row itself: carries the hover / current background, so its action buttons sit inside it.
 * Buttons inside show with `group-hover/row:` — never the bare `group-hover:`, which also matches the
 * whole sidebar (ui/sidebar's root is a `group`) and would show every row's buttons at once.
 */
export const SIDEBAR_ROW =
    'group/row group/pin relative flex min-h-[30px] min-w-0 items-center rounded text-sm font-[475] leading-6 text-sidebar-muted transition-colors '
    + 'hover:bg-sidebar-accent hover:text-sidebar-accent-foreground data-[state=open]:bg-sidebar-accent '
    + 'has-[[aria-haspopup=menu][data-state=open]]:bg-sidebar-accent max-md:min-h-9';

/** Added to SIDEBAR_ROW for the row of the page the user is on. */
export const SIDEBAR_ROW_ACTIVE = 'bg-sidebar-active text-sidebar-accent-foreground hover:bg-sidebar-active';

/** The link / button that fills a row which also has action buttons. */
export const SIDEBAR_ROW_LINK =
    'flex min-w-0 flex-1 items-center gap-2 self-stretch rounded px-2 py-[3px] text-left outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-sidebar-ring';

/** A row that is only a link or a button (no action buttons). */
export const SIDEBAR_ROW_SIMPLE = `${SIDEBAR_ROW} w-full gap-2 px-2 py-[3px] text-left outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-sidebar-ring`;

/** The 20px box every row icon sits in, so names line up whatever the icon is. */
export const SIDEBAR_ICON_SLOT = 'flex size-5 shrink-0 items-center justify-center [&>svg]:size-4';

/** Hover style of the small buttons inside a row (they sit on the row's grey, not on white). */
export const SIDEBAR_ROW_BUTTON = 'hover:bg-foreground/10 hover:text-foreground';

/*
 * Room for the action buttons, which lie over the end of the row and only show on hover: the name
 * gets the full width until then. On touch screens the buttons are part of the row instead.
 */
const ACTION_ROOM = {
    1: '[@media(hover:hover)]:group-hover/row:pr-7 [@media(hover:hover)]:group-focus-within/row:pr-7',
    2: '[@media(hover:hover)]:group-hover/row:pr-[52px] [@media(hover:hover)]:group-focus-within/row:pr-[52px]',
    3: '[@media(hover:hover)]:group-hover/row:pr-[76px] [@media(hover:hover)]:group-focus-within/row:pr-[76px]',
} as const;

/** Classes for a row's link: keeps `count` action buttons clear of the name while they show. */
export function sidebarActionRoom(count: 1 | 2 | 3): string {
    // a pinned row's pin stays visible (last button), so it always needs its place
    return cn(ACTION_ROOM[count], '[@media(hover:hover)]:group-has-[[data-pin-shown]]/row:pr-7');
}

/** The action buttons of a row (⋯, +, pin). Put the pin last. */
export function SidebarRowActions({ children }: { children: React.ReactNode }) {
    return (
        <span className="absolute inset-y-0 right-0.5 flex items-center [@media(hover:none)]:static [@media(hover:none)]:shrink-0">
            {children}
        </span>
    );
}

/**
 * A row's icon that turns into the expand / collapse chevron while the row is hovered or its
 * toggle has keyboard focus (`group/toggle` on the toggle button).
 */
export function SidebarDisclosureIcon({ open, children }: { open: boolean; children: React.ReactNode }) {
    return (
        <span className={cn(SIDEBAR_ICON_SLOT, 'relative')}>
            <span className="flex items-center justify-center transition-opacity group-hover/row:opacity-0 group-focus-visible/toggle:opacity-0 [&>svg]:size-4">
                {children}
            </span>
            <ChevronRight
                aria-hidden="true"
                className={cn(
                    'absolute opacity-0 transition group-hover/row:opacity-100 group-focus-visible/toggle:opacity-100',
                    open && 'rotate-90',
                )}
            />
        </span>
    );
}

/** Collapsible group header of the project sidebar (Boards, Lists, Pinned, …). */
export function SidebarGroupToggle({ label, open, onToggle }: { label: string; open: boolean; onToggle: (open: boolean) => void }) {
    return (
        <button
            type="button"
            onClick={() => onToggle(!open)}
            aria-expanded={open}
            className="group/header flex min-h-[26px] w-full items-center gap-0.5 rounded px-2 py-0.5 text-left text-[13px] font-semibold tracking-[0.03em] text-sidebar-muted outline-none transition-colors hover:text-sidebar-accent-foreground focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-sidebar-ring"
        >
            <span className="min-w-0 truncate">{label}</span>
            {/* always shown while collapsed, so a closed group never looks empty */}
            <ChevronRight
                aria-hidden="true"
                className={cn(
                    'size-3.5 shrink-0 transition',
                    open ? 'rotate-90 opacity-0 group-hover/header:opacity-100 group-focus-visible/header:opacity-100' : 'opacity-100',
                )}
            />
        </button>
    );
}

/** Whether `href` (absolute or relative) is the page at `currentUrl`, or a page below it. */
export function isCurrentPath(currentUrl: string, href: string): boolean {
    const pathOf = (url: string) => {
        try {
            return new URL(url, 'http://localhost').pathname.replace(/\/+$/, '');
        } catch {
            return url;
        }
    };
    const current = pathOf(currentUrl);
    const target = pathOf(href);
    return target !== '' && (current === target || current.startsWith(`${target}/`));
}

/** True when the sidebar row for `href` is where the user is right now. */
export function useIsCurrentPath(href: string): boolean {
    return isCurrentPath(usePage().url, href);
}
