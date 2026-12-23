import {
    Activity, Bell, CalendarClock, ChartBar, ChartLine, ChartPie, Clock, FileSignature, FolderKanban, Gauge, Hash, History, LayoutGrid, LifeBuoy, Lightbulb, Link as LinkIcon,
    ListFilter, Magnet, Rocket, ScanText, StickyNote, TrendingDown, UserCheck, Users, Wallet, type LucideIcon,
} from 'lucide-react';

/** Lucide icons by the names the widget catalog uses (DashboardWidgets::TYPES). */
const ICONS: Record<string, LucideIcon> = {
    'user-check': UserCheck, 'calendar-clock': CalendarClock, clock: Clock, 'list-filter': ListFilter, hash: Hash, 'chart-bar': ChartBar, 'folder-kanban': FolderKanban,
    'chart-pie': ChartPie, 'chart-line': ChartLine, history: History, activity: Activity, rocket: Rocket, gauge: Gauge, 'trending-down': TrendingDown, users: Users,
    bell: Bell, lightbulb: Lightbulb, 'scan-text': ScanText, 'life-buoy': LifeBuoy, magnet: Magnet, link: LinkIcon, 'sticky-note': StickyNote, 'file-signature': FileSignature, wallet: Wallet,
};

export function widgetIcon(name: string): LucideIcon {
    return ICONS[name] ?? LayoutGrid;
}
