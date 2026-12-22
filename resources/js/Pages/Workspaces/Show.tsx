import AppLayout from '@/Layouts/AppLayout';
import { openCreateProject } from '@/components/projects/CreateProjectDialog';
import { Head, Link } from '@inertiajs/react';
import { PageProps, Workspace, Project, Bookmark, SnippetCollection, User } from '@/types';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Plus, LayoutGrid, ArrowRight, FileText, Settings, Sparkles, UserPlus, TrendingUp, ListChecks, CircleDot, CheckCircle2, Timer, HeartPulse, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { ProjectIcon } from '@/components/ProjectIcon';
import { cn } from '@/lib/utils';
import PageIcon from '@/components/page/PageIcon';
import { TONED, tint, tone } from '@/components/tone';

type ProjRef = { slug: string; name: string; color?: string | null };
type DueItem = { id: number; key: string; title: string; due_date: string; board?: { slug: string; name: string; project?: ProjRef } };
type ActivityItem = { id: number; key: string; title: string; updated_at: string; completed_at?: string | null; assignee?: User | null; board?: { slug: string; project?: ProjRef } };
type PinnedBoard = { id: number; name: string; slug: string; active_count: number; done_count: number; project?: ProjRef };
type ListItem = { id: number; name: string; slug: string; items_count?: number; updated_at?: string; project?: ProjRef };
type DocItem = { id: number; uuid: string; name: string; slug: string; icon?: string | null; updated_at?: string; project?: ProjRef };

interface Props extends PageProps {
    workspace: Workspace & {
        projects: (Project & { boards_count?: number; pages_count?: number; items_active?: number; items_done?: number })[];
        bookmarks?: Bookmark[];
        snippet_collections?: SnippetCollection[];
        users?: User[];
    };
    userRole: string;
    stats: { open_tasks: number; done_last_7d: number; avg_cycle_days: number | null };
    upcomingDue: DueItem[];
    recentActivity: ActivityItem[];
    pinnedBoards: PinnedBoard[];
    lists: ListItem[];
    documents: DocItem[];
}

function relativeTime(iso: string): string {
    const d = new Date(iso).getTime();
    const m = Math.floor((Date.now() - d) / 60000);
    if (m < 1) return 'just now';
    if (m < 60) return `${m}m ago`;
    const h = Math.floor(m / 60);
    if (h < 24) return `${h}h ago`;
    const days = Math.floor(h / 24);
    if (days === 1) return 'yesterday';
    if (days < 7) return `${days}d ago`;
    return new Date(iso).toLocaleDateString('en', { month: 'short', day: 'numeric' });
}

function dueLabel(iso: string): { label: string; tone: string } {
    const due = new Date(iso); due.setHours(0, 0, 0, 0);
    const today = new Date(); today.setHours(0, 0, 0, 0);
    const days = Math.round((due.getTime() - today.getTime()) / 86400000);
    if (days <= 0) return { label: 'Due today', tone: 'text-red-600 bg-red-500/10' };
    if (days === 1) return { label: 'Tomorrow', tone: 'text-amber-600 bg-amber-500/10' };
    return { label: `in ${days} days`, tone: 'text-muted-foreground bg-muted' };
}

const plural = (count: number, word: string) => `${count} ${word}${count !== 1 ? 's' : ''}`;

/** Section heading in the sidebar's header style, with an optional action on the right. */
function SectionHeading({ title, action }: { title: string; action?: React.ReactNode }) {
    return (
        <div className="mb-2 flex items-center justify-between gap-3">
            <h2 className="text-[13px] font-semibold tracking-[0.03em] text-foreground/70">{title}</h2>
            {action}
        </div>
    );
}

const ACTION_LINK = 'inline-flex items-center gap-1 text-[13px] font-medium text-foreground/70 hover:text-foreground transition-colors';
/** A full-width list row: no box, a quiet grey step on hover. */
const ROW = 'group -mx-3 flex items-center gap-3 rounded-lg px-3 py-2.5 transition-colors hover:bg-muted/70';

function Stat({ label, value, sub, icon: Icon, color }: { label: string; value: React.ReactNode; sub?: React.ReactNode; icon: LucideIcon; color: string }) {
    return (
        <div className="bg-card px-5 py-4">
            <div className="flex items-center gap-2 text-[13px] font-medium text-muted-foreground">
                <span className="flex size-6 items-center justify-center rounded-md" style={{ background: tint(color, 14), color }} aria-hidden="true"><Icon className="size-3.5" /></span>
                {label}
            </div>
            <div className="mt-2 text-2xl font-semibold tabular-nums tracking-tight">{value}</div>
            {sub && <div className="mt-1 text-xs">{sub}</div>}
        </div>
    );
}

/** The dot + name of a row's project. */
function ProjectTag({ project }: { project?: ProjRef }) {
    if (!project) return null;
    return (
        <span className="inline-flex min-w-0 items-center gap-1.5">
            <span className="size-1.5 shrink-0 rounded-full" style={{ background: project.color || '#94a3b8' }} />
            <span className="truncate">{project.name}</span>
        </span>
    );
}

/** One row of the Pages / Lists / Bookmarks / Snippets tabs. */
function ContentRow({ href, icon, title, meta, color }: { href: string; icon: React.ReactNode; title: string; meta?: React.ReactNode; color?: string }) {
    return (
        <Link href={href} className={ROW}>
            <span
                className={cn('flex size-8 shrink-0 items-center justify-center overflow-hidden rounded-md', !color && 'bg-muted text-muted-foreground')}
                style={color ? { background: tint(color, 14), color } : undefined}
            >
                {icon}
            </span>
            <span className="min-w-0 flex-1">
                <span className="block truncate text-[15px] font-medium leading-snug">{title}</span>
                {meta && <span className="mt-0.5 flex items-center gap-1.5 text-[13px] text-muted-foreground">{meta}</span>}
            </span>
        </Link>
    );
}

function EmptyTab({ text, action }: { text: string; action?: React.ReactNode }) {
    return (
        <div className="flex flex-wrap items-center gap-3 py-6 text-sm text-muted-foreground">
            <span>{text}</span>
            {action}
        </div>
    );
}

function RailSection({ title, action, children }: { title: string; action?: React.ReactNode; children: React.ReactNode }) {
    return (
        <section>
            <SectionHeading title={title} action={action} />
            {children}
        </section>
    );
}

const TAB_TRIGGER =
    '-mb-px gap-1.5 rounded-none border-b-2 border-transparent bg-transparent px-0 pb-2.5 pt-1 text-sm font-medium text-muted-foreground shadow-none transition-colors hover:text-foreground '
    + 'data-[state=active]:border-foreground data-[state=active]:bg-transparent data-[state=active]:text-foreground data-[state=active]:shadow-none';

type ContentTab = 'documents' | 'lists' | 'bookmarks' | 'snippets';

export default function WorkspacesShow({ workspace, userRole, stats, upcomingDue, recentActivity, pinnedBoards, lists, documents }: Props) {
    const canManage = userRole === 'admin';
    const canCreateProjects = ['admin', 'editor'].includes(userRole);
    const bookmarks = workspace.bookmarks ?? [];
    const projects = workspace.projects ?? [];
    const snippetCollections = workspace.snippet_collections ?? [];
    const members = workspace.users ?? [];
    const [tab, setTab] = useState<ContentTab>('documents');

    const totalBoards = projects.reduce((s, p) => s + (p.boards_count ?? 0), 0);
    const totalDocs = projects.reduce((s, p) => s + (p.pages_count ?? 0), 0);
    const accent = workspace.branding?.primary_color || 'hsl(var(--primary))';

    const logoUrl = workspace.logo_display ?? workspace.logo;
    const hasLogo = typeof logoUrl === 'string' && (logoUrl.startsWith('http') || logoUrl.startsWith('/'));
    const cover = workspace.header_image_display;

    const health = stats.done_last_7d > 0
        ? { label: 'Healthy', tone: 'text-green-600 bg-green-500/10' }
        : stats.open_tasks > 0
            ? { label: 'Quiet', tone: 'text-amber-600 bg-amber-500/10' }
            : { label: 'Clear', tone: 'text-muted-foreground bg-muted' };

    const isImage = (icon?: string | null) => !!icon && (icon.startsWith('http') || icon.startsWith('/'));
    const tabs: { key: ContentTab; label: string; count: number }[] = [
        { key: 'documents', label: 'Pages', count: documents.length },
        { key: 'lists', label: 'Lists', count: lists.length },
        { key: 'bookmarks', label: 'Bookmarks', count: bookmarks.length },
        { key: 'snippets', label: 'Snippets', count: snippetCollections.length },
    ];
    const viewAll = tab === 'bookmarks'
        ? route('bookmarks.index', workspace.slug)
        : tab === 'snippets' ? route('snippets.index', workspace.slug) : null;

    return (
        <AppLayout>
            <Head title={workspace.name} />

            {/* A white page across the full width: no boxes around the lists, rows with a grey hover */}
            <div className="min-h-full bg-card" style={cover ? undefined : { backgroundImage: `linear-gradient(180deg, ${tint(accent, 11)}, ${tint(accent, 3)} 180px, transparent 320px)` }}>
                {/* Cover: the workspace's header image as a plain strip, nothing printed over it */}
                {cover && (
                    <div
                        className="h-28 w-full border-b border-border md:h-36"
                        style={{ backgroundImage: `url(${cover})`, backgroundSize: 'cover', backgroundPosition: 'center' }}
                        role="presentation"
                    />
                )}

                <div className="px-6 pb-16 md:px-10 xl:px-14">
                    {/* ── Identity ── */}
                    <header className={cn('flex flex-wrap items-end justify-between gap-x-6 gap-y-4', cover ? 'pt-0' : 'pt-10')}>
                        <div className="flex min-w-0 items-end gap-4">
                            <div
                                className={cn(
                                    'grid size-16 shrink-0 place-items-center overflow-hidden rounded-xl border border-border bg-card',
                                    cover && '-mt-8 ring-4 ring-card',
                                )}
                                style={hasLogo ? undefined : { background: accent }}
                            >
                                {hasLogo ? (
                                    <img src={logoUrl as string} alt="" className="size-full object-cover" />
                                ) : (
                                    <span className="text-2xl font-semibold text-white">{workspace.name.charAt(0).toUpperCase()}</span>
                                )}
                            </div>
                            <div className={cn('min-w-0', cover && 'pt-4')}>
                                <h1 className="truncate text-[28px] font-semibold leading-tight tracking-tight">{workspace.name}</h1>
                                <p className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-[13px] text-muted-foreground">
                                    {workspace.owner && (
                                        <>
                                            <span className="inline-flex items-center gap-1.5">
                                                <Avatar className="size-4">
                                                    {workspace.owner.avatar_display && <AvatarImage src={workspace.owner.avatar_display} alt="" />}
                                                    <AvatarFallback className="bg-brand-slate text-[8px] text-white">{workspace.owner.name.charAt(0)}</AvatarFallback>
                                                </Avatar>
                                                {workspace.owner.name}
                                            </span>
                                            <span aria-hidden="true">·</span>
                                        </>
                                    )}
                                    <span>{plural(projects.length, 'project')}</span>
                                    <span aria-hidden="true">·</span>
                                    <span>{plural(totalBoards, 'board')}</span>
                                    <span aria-hidden="true">·</span>
                                    <span>{plural(totalDocs, 'page')}</span>
                                    <span aria-hidden="true">·</span>
                                    <span>{plural(members.length, 'member')}</span>
                                    <span aria-hidden="true">·</span>
                                    <span>Created {new Date(workspace.created_at).toLocaleDateString('en', { month: 'short', day: 'numeric', year: 'numeric' })}</span>
                                </p>
                            </div>
                        </div>
                        <div className="flex shrink-0 items-center gap-2">
                            {canManage && (
                                <Link href={route('workspaces.edit', workspace.slug)}>
                                    <Button variant="outline" size="sm" className="h-8 gap-1.5"><UserPlus className="size-3.5" />Invite</Button>
                                </Link>
                            )}
                            {canManage && (
                                <Button asChild variant="ghost" size="icon" className="size-8 text-muted-foreground">
                                    <Link href={route('workspaces.edit', workspace.slug)} aria-label="Workspace settings" title="Workspace settings"><Settings className="size-4" /></Link>
                                </Button>
                            )}
                            {canCreateProjects && (
                                <Button size="sm" className="h-8 gap-1.5" onClick={() => openCreateProject()}><Plus className="size-3.5" />New project</Button>
                            )}
                        </div>
                    </header>

                    {/* ── Numbers: one strip, hairlines between the cells ── */}
                    <div className="mt-8 grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-border bg-border lg:grid-cols-4">
                        <Stat icon={CircleDot} color="#0E83DC" label="Open tasks" value={stats.open_tasks} sub={<span className="text-muted-foreground">across {plural(projects.length, 'project')}</span>} />
                        <Stat icon={CheckCircle2} color="#4F9A2E" label="Done (7d)" value={stats.done_last_7d} sub={<span className="inline-flex items-center gap-1 text-green-600"><TrendingUp className="size-3" />last 7 days</span>} />
                        <Stat icon={Timer} color="#7C3AED" label="Avg cycle" value={stats.avg_cycle_days != null ? `${stats.avg_cycle_days}d` : '—'} sub={<span className="text-muted-foreground">to close</span>} />
                        <Stat icon={HeartPulse} color="#E11D48" label="Health" value={health.label} sub={<span className={cn('inline-flex items-center gap-1 rounded-full px-1.5 py-0.5 font-medium', health.tone)}><span className="size-1.5 rounded-full bg-current" />{stats.open_tasks} open</span>} />
                    </div>

                    <div className="mt-10 grid gap-x-12 gap-y-10 xl:grid-cols-[minmax(0,1fr)_340px]">
                        <main className="min-w-0 space-y-10">
                            {/* Recently active boards */}
                            {pinnedBoards.length > 0 && (
                                <section>
                                    <SectionHeading title="Recent boards" />
                                    <div className="grid gap-3 [grid-template-columns:repeat(auto-fill,minmax(240px,1fr))]">
                                        {pinnedBoards.map((b) => {
                                            const tone_ = b.project?.color || '#0E83DC';
                                            const total = b.active_count + b.done_count;
                                            return (
                                                <Link
                                                    key={b.id}
                                                    href={route('boards.show', [workspace.slug, b.project?.slug ?? '', b.slug])}
                                                    style={tone(tone_)}
                                                    className={cn(TONED, 'rounded-lg p-3.5')}
                                                >
                                                    <div className="flex items-center gap-2.5">
                                                        <span className="grid size-8 shrink-0 place-items-center rounded-md" style={{ background: tone_ }}>
                                                            <LayoutGrid className="size-4 text-white" />
                                                        </span>
                                                        <div className="min-w-0">
                                                            <div className="truncate text-[15px] font-medium leading-snug">{b.name}</div>
                                                            <div className="text-[13px] text-muted-foreground">{b.active_count} active · {b.done_count} done</div>
                                                        </div>
                                                    </div>
                                                    <div className="mt-3 flex h-1 overflow-hidden rounded-full bg-foreground/10">
                                                        {total > 0 && <span style={{ flex: b.done_count, background: '#16A34A' }} />}
                                                        {total > 0 && <span style={{ flex: b.active_count, background: tone_ }} />}
                                                    </div>
                                                </Link>
                                            );
                                        })}
                                    </div>
                                </section>
                            )}

                            {/* Projects */}
                            <section>
                                <SectionHeading title="Projects" />
                                {projects.length === 0 ? (
                                    <div className="flex flex-col items-center rounded-lg border border-dashed border-border px-6 py-12 text-center">
                                        <div className="mb-4 grid size-12 place-items-center rounded-xl bg-primary/10"><Sparkles className="size-6 text-primary" /></div>
                                        <h3 className="text-base font-semibold">No projects yet</h3>
                                        <p className="mt-1 max-w-md text-sm text-muted-foreground">Create your first project to manage boards, documents, and tasks.</p>
                                        {canCreateProjects && (
                                            <Button className="mt-5 gap-2" onClick={() => openCreateProject()}><Plus className="size-4" />Create project</Button>
                                        )}
                                    </div>
                                ) : (
                                    <div>
                                        {projects.map((project) => {
                                            const total = (project.items_active ?? 0) + (project.items_done ?? 0);
                                            const pct = total > 0 ? Math.round(((project.items_done ?? 0) / total) * 100) : 0;
                                            const projectColor = project.color || '#0E83DC';
                                            return (
                                                <Link key={project.id} href={route('projects.show', [workspace.slug, project.slug])} className={cn(ROW, 'gap-4 py-3')}>
                                                    <ProjectIcon project={project} size="md" className="shrink-0" />
                                                    <div className="min-w-0 flex-1">
                                                        <div className="flex items-baseline gap-2">
                                                            <h3 className="truncate text-[15px] font-medium leading-snug">{project.name}</h3>
                                                            <span className="shrink-0 font-mono text-xs text-muted-foreground">{project.key}</span>
                                                        </div>
                                                        <p className="mt-0.5 truncate text-[13px] text-muted-foreground">
                                                            {project.description || `${plural(project.boards_count ?? 0, 'board')} · ${plural(project.pages_count ?? 0, 'page')} · ${project.items_active ?? 0} open`}
                                                        </p>
                                                    </div>
                                                    {project.description && (
                                                        <span className="hidden shrink-0 text-[13px] tabular-nums text-muted-foreground lg:block">
                                                            {plural(project.boards_count ?? 0, 'board')} · {plural(project.pages_count ?? 0, 'page')} · {project.items_active ?? 0} open
                                                        </span>
                                                    )}
                                                    <span className="hidden w-40 shrink-0 items-center gap-2 sm:flex" title={`${pct}% of the issues are done`}>
                                                        <span className="h-1 flex-1 overflow-hidden rounded-full bg-foreground/10">
                                                            <span className="block h-full rounded-full" style={{ width: `${pct}%`, background: projectColor }} />
                                                        </span>
                                                        <span className="w-9 text-right text-xs tabular-nums text-muted-foreground">{pct}%</span>
                                                    </span>
                                                    <ArrowRight className="size-4 shrink-0 text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100" aria-hidden="true" />
                                                </Link>
                                            );
                                        })}
                                    </div>
                                )}
                            </section>

                            {/* Pages · Lists · Bookmarks · Snippets (one word for the type everywhere: "Pages", as in the sidebar) */}
                            <Tabs value={tab} onValueChange={(value) => setTab(value as ContentTab)}>
                                <div className="flex items-end justify-between gap-4 border-b border-border">
                                    <TabsList aria-label="Workspace content" className="h-auto justify-start gap-6 rounded-none bg-transparent p-0">
                                        {tabs.map(({ key, label, count }) => (
                                            <TabsTrigger key={key} value={key} className={TAB_TRIGGER}>
                                                {label}
                                                {count > 0 && <span className="text-xs tabular-nums text-muted-foreground" aria-hidden="true">{count}</span>}
                                            </TabsTrigger>
                                        ))}
                                    </TabsList>
                                    {viewAll && <Link href={viewAll} className={cn(ACTION_LINK, 'pb-2.5')}>View all</Link>}
                                </div>

                                <TabsContent value="documents" className="mt-2">
                                    {documents.length === 0 ? <EmptyTab text="No pages yet." /> : documents.map((doc) => (
                                        <ContentRow
                                            key={doc.id}
                                            href={doc.project ? route('pages.show', [workspace.slug, doc.project.slug, doc.uuid]) : '#'}
                                            icon={doc.icon ? <PageIcon icon={doc.icon} className="text-lg leading-none" imageClassName="size-5" /> : <FileText className="size-4" />}
                                            title={doc.name}
                                            color={doc.project?.color || '#D97706'}
                                            meta={<>
                                                {doc.updated_at && <span>Updated {relativeTime(doc.updated_at)}</span>}
                                                {doc.updated_at && doc.project && <span aria-hidden="true">·</span>}
                                                <ProjectTag project={doc.project} />
                                            </>}
                                        />
                                    ))}
                                </TabsContent>

                                <TabsContent value="lists" className="mt-2">
                                    {lists.length === 0 ? <EmptyTab text="No lists yet." /> : lists.map((list) => (
                                        <ContentRow
                                            key={list.id}
                                            href={list.project ? route('task-lists.show', [workspace.slug, list.project.slug, list.slug]) : '#'}
                                            icon={<ListChecks className="size-4" />}
                                            title={list.name}
                                            color="#4F9A2E"
                                            meta={<>
                                                <span>{plural(list.items_count ?? 0, 'item')}</span>
                                                {list.project && <span aria-hidden="true">·</span>}
                                                <ProjectTag project={list.project} />
                                            </>}
                                        />
                                    ))}
                                </TabsContent>

                                <TabsContent value="bookmarks" className="mt-2">
                                    {bookmarks.length === 0 ? (
                                        <EmptyTab
                                            text="No bookmarks yet."
                                            action={<Link href={route('bookmarks.index', workspace.slug)}><Button variant="outline" size="sm" className="h-8 gap-1.5"><Plus className="size-3.5" />Add bookmarks</Button></Link>}
                                        />
                                    ) : bookmarks.map((bookmark) => (
                                        <ContentRow
                                            key={bookmark.id}
                                            href={route('bookmarks.show', [workspace.slug, bookmark.slug])}
                                            icon={isImage(bookmark.icon_display)
                                                ? <img src={bookmark.icon_display as string} alt="" className="size-full object-cover" />
                                                : <span className="text-lg leading-none">{bookmark.icon_display || '🔖'}</span>}
                                            title={bookmark.name}
                                            meta={bookmark.description ? <span className="truncate">{bookmark.description}</span> : undefined}
                                        />
                                    ))}
                                </TabsContent>

                                <TabsContent value="snippets" className="mt-2">
                                    {snippetCollections.length === 0 ? (
                                        <EmptyTab
                                            text="No snippet collections yet."
                                            action={<Link href={route('snippets.index', workspace.slug)}><Button variant="outline" size="sm" className="h-8 gap-1.5"><Plus className="size-3.5" />Add snippets</Button></Link>}
                                        />
                                    ) : snippetCollections.map((collection) => (
                                        <ContentRow
                                            key={collection.id}
                                            href={route('snippets.show', [workspace.slug, collection.id])}
                                            icon={isImage(collection.icon)
                                                ? <img src={collection.icon as string} alt="" className="size-5 rounded object-contain" />
                                                : <span className="text-lg leading-none">{collection.icon || '📋'}</span>}
                                            title={collection.name}
                                            meta={<span>{plural(collection.snippets_count ?? 0, 'snippet')}</span>}
                                        />
                                    ))}
                                </TabsContent>
                            </Tabs>
                        </main>

                        {/* ── Side rail: plain sections behind a hairline ── */}
                        <aside className="space-y-9 xl:border-l xl:border-border xl:pl-12">
                            <RailSection title="Recent activity">
                                {recentActivity.length === 0 ? (
                                    <p className="py-1 text-[13px] text-muted-foreground">No recent activity.</p>
                                ) : recentActivity.map((it) => {
                                    const proj = it.board?.project;
                                    const href = it.board && proj ? route('boards.items.show', [workspace.slug, proj.slug, it.board.slug, it.id]) : '#';
                                    return (
                                        <Link key={it.id} href={href} className={cn(ROW, 'items-start gap-2.5 py-2')}>
                                            <Avatar className="mt-0.5 size-6 shrink-0">
                                                {it.assignee?.avatar_display && <AvatarImage src={it.assignee.avatar_display} alt={it.assignee.name} />}
                                                <AvatarFallback className="bg-brand-slate text-[9px] text-white">{(it.assignee?.name ?? '?').charAt(0).toUpperCase()}</AvatarFallback>
                                            </Avatar>
                                            <div className="min-w-0 flex-1">
                                                <div className="text-sm leading-snug">
                                                    <span className="mr-1.5 font-mono text-[11px] text-muted-foreground">{it.key}</span>
                                                    <span className="font-medium">{it.title}</span>
                                                </div>
                                                <div className="mt-0.5 flex items-center gap-1.5 text-xs text-muted-foreground">
                                                    <ProjectTag project={proj} />
                                                    {proj && <span aria-hidden="true">·</span>}
                                                    <span className="shrink-0">{relativeTime(it.updated_at)}</span>
                                                </div>
                                            </div>
                                        </Link>
                                    );
                                })}
                            </RailSection>

                            <RailSection title="Upcoming due dates">
                                {upcomingDue.length === 0 ? (
                                    <p className="py-1 text-[13px] text-muted-foreground">Nothing due soon.</p>
                                ) : upcomingDue.map((it) => {
                                    const proj = it.board?.project;
                                    const href = it.board && proj ? route('boards.items.show', [workspace.slug, proj.slug, it.board.slug, it.id]) : '#';
                                    const dl = dueLabel(it.due_date);
                                    const d = new Date(it.due_date);
                                    return (
                                        <Link key={it.id} href={href} className={cn(ROW, 'py-2')}>
                                            <div className="flex size-9 shrink-0 flex-col items-center justify-center rounded-md bg-muted">
                                                <span className="text-sm font-semibold leading-none tabular-nums">{d.getDate()}</span>
                                                <span className="text-[9px] uppercase text-muted-foreground">{d.toLocaleDateString('en', { month: 'short' })}</span>
                                            </div>
                                            <div className="min-w-0 flex-1">
                                                <div className="truncate text-sm font-medium">{it.title}</div>
                                                <span className={cn('mt-0.5 inline-flex items-center gap-1 rounded-full px-1.5 py-0.5 text-[11px] font-medium', dl.tone)}>
                                                    <span className="size-1.5 rounded-full bg-current" />{dl.label}
                                                </span>
                                            </div>
                                        </Link>
                                    );
                                })}
                            </RailSection>

                            <RailSection
                                title="Team"
                                action={canManage && (
                                    <Link href={route('workspaces.edit', workspace.slug)} className={ACTION_LINK}><Plus className="size-3.5" />Invite</Link>
                                )}
                            >
                                {members.length === 0 ? (
                                    <p className="py-1 text-[13px] text-muted-foreground">No members yet.</p>
                                ) : members.slice(0, 8).map((m) => (
                                    <div key={m.id} className="flex items-center gap-2.5 py-1.5">
                                        <Avatar className="size-7 shrink-0">
                                            {m.avatar_display && <AvatarImage src={m.avatar_display} alt={m.name} />}
                                            <AvatarFallback className="bg-brand-slate text-[10px] text-white">{m.name.charAt(0).toUpperCase()}</AvatarFallback>
                                        </Avatar>
                                        <div className="min-w-0 flex-1">
                                            <div className="truncate text-sm font-medium">{m.name}</div>
                                            <div className="text-xs text-muted-foreground">{m.id === workspace.owner_id ? 'Owner' : 'Member'}</div>
                                        </div>
                                    </div>
                                ))}
                            </RailSection>
                        </aside>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
