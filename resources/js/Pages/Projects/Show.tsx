import AppLayout, { useGlobalCreateModal } from '@/Layouts/AppLayout';
import HelpdeskTemplatePicker from '@/components/helpdesk/HelpdeskTemplatePicker';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { PageProps, Workspace, Project, Board, TaskList, Page as PageType, Helpdesk, PlanSummary, RecentContentEntry, SidebarPinType } from '@/types';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Badge } from '@/components/ui/badge';
import {
    Plus, Settings, Kanban, FileText, Folder, PencilRuler, Headphones, List, GanttChart, Magnet, ListChecks,
    Pin, History, Briefcase, BookOpen, Users2, Wrench, HeartPulse, Gauge, Rocket, FolderPlus, Workflow, type LucideIcon,
} from 'lucide-react';
import { formatDistanceToNow } from 'date-fns';
import LeadFormTemplatePicker from '@/components/leadForms/LeadFormTemplatePicker';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { ProjectIcon } from '@/components/ProjectIcon';
import { useState, type ReactNode } from 'react';
import { cn } from '@/lib/utils';
import { safeHtmlProp } from '@/lib/sanitize';
import ProjectAiAssistant from '@/components/projects/ProjectAiAssistant';
import ExtractActionItemsDialog from '@/components/meetingNotes/ExtractActionItemsDialog';
import { PinButton } from '@/components/sidebar/PinButton';
import { PageTreeRow, usePageTreeDndState } from '@/components/sidebar/PageTreeDnd';
import { PageRowContextMenu, PageRowMenu, usePageItemMenuState } from '@/components/sidebar/PageItemMenu';
import { PinIcon, resolvePins, type PinKind, type SidebarProject } from '@/components/sidebar/pins';
import { projectPreferences, useSidebarPreferences } from '@/lib/sidebarPreferences';
import PageIcon from '@/components/page/PageIcon';
import { TONED, tint, tone } from '@/components/tone';

type PageWithChildren = PageType & { children?: PageWithChildren[] };

type ShowProject = Project & {
    boards: Board[];
    task_lists?: TaskList[];
    plans?: PlanSummary[];
    pages?: PageWithChildren[];
    helpdesks?: Helpdesk[];
    creator?: { id: number; name: string; avatar?: string | null; avatar_display?: string | null };
    users_count?: number;
};

interface ProjectMember {
    id: number;
    name: string;
    avatar_display?: string | null;
}

interface Props extends PageProps {
    workspace: Workspace;
    project: ShowProject;
    members?: ProjectMember[];
    recentlyUpdated?: RecentContentEntry[];
    canUpdate?: boolean;
    canCreatePages?: boolean;
    aiConfigured?: boolean;
    canCreateIssues?: boolean;
}

/** The sections stay in the first column when "Recently updated" takes the second (xl screens). */
const COL_MAIN = 'xl:col-start-1';

/** One colour and icon per kind of content: the page's colour comes from these, not from boxes. */
const KIND_COLORS: Record<PinKind, string> = {
    board: '#0E83DC', list: '#4F9A2E', plan: '#7C3AED', helpdesk: '#0D9488', lead_form: '#EA580C', page: '#D97706', whiteboard: '#DB2777', folder: '#D97706',
};
const KIND_ICONS: Record<PinKind, LucideIcon> = {
    board: Kanban, list: List, plan: GanttChart, helpdesk: Headphones, lead_form: Magnet, page: FileText, whiteboard: PencilRuler, folder: Folder,
};
const KIND_LABELS: Record<PinKind, string> = {
    board: 'Board', list: 'List', plan: 'Plan', helpdesk: 'Helpdesk', lead_form: 'Lead form', page: 'Page', whiteboard: 'Whiteboard', folder: 'Folder',
};

function kindOf(entry: RecentContentEntry): PinKind {
    return entry.type === 'page' ? (entry.is_whiteboard ? 'whiteboard' : 'page') : entry.type;
}

/** A top-level section of the project page (Pinned, Recently updated, Work, Docs, …). */
function Section({ title, icon: Icon, accent, children, aside, className }: { title: string; icon: LucideIcon; accent: string; children: ReactNode; aside?: ReactNode; className?: string }) {
    return (
        <section className={cn('min-w-0', className)}>
            <div className="mb-3 flex items-center gap-2.5">
                <span className="flex size-7 shrink-0 items-center justify-center rounded-md" style={{ background: tint(accent, 14), color: accent }} aria-hidden="true"><Icon className="size-4" /></span>
                <h2 className="text-lg font-semibold tracking-tight">{title}</h2>
                {aside && <div className="ml-auto">{aside}</div>}
            </div>
            {children}
        </section>
    );
}

/** A full-width list row: no box, a grey step on hover. */
const ROW = '-mx-3 rounded-lg px-3 transition-colors hover:bg-muted/70';
const SUB_BUTTON = 'h-7 gap-1 px-2 text-xs text-muted-foreground';

/**
 * One kind of content inside a section. The header row holds the h3 and its "Add" button (e2e:
 * `heading('Boards').locator('..').getByRole('button', { name: 'Add' })`). Without items, the
 * header row is all there is: one compact row instead of a big empty card.
 */
function Subsection({
    title,
    kind,
    count,
    empty,
    onAdd,
    addLabel,
    extraAction,
    children,
}: {
    title: string;
    kind: PinKind;
    count: number;
    empty: string;
    onAdd?: () => void;
    addLabel: string;
    extraAction?: ReactNode;
    children?: ReactNode;
}) {
    const addButton = onAdd && (
        <Button size="sm" variant="ghost" className={SUB_BUTTON} onClick={onAdd}>
            <Plus className="size-3.5" />Add<span className="sr-only"> {addLabel}</span>
        </Button>
    );
    const KindIcon = KIND_ICONS[kind];
    const heading = (
        <>
            <KindIcon className="size-4 shrink-0" style={{ color: KIND_COLORS[kind] }} aria-hidden="true" />
            <h3 className="text-[13px] font-semibold tracking-[0.03em] text-foreground/75">{title}</h3>
        </>
    );

    if (count === 0) {
        return (
            <div className="flex min-h-8 min-w-0 items-center gap-2">
                {heading}
                <span className="hidden min-w-0 truncate text-[13px] text-muted-foreground sm:inline">· {empty}</span>
                <span className="ml-auto flex shrink-0 items-center gap-1">{extraAction}{addButton}</span>
            </div>
        );
    }

    return (
        <div className="space-y-2">
            <div className="flex min-h-8 min-w-0 items-center gap-2">
                {heading}
                <span className="rounded-full px-1.5 text-[11px] font-medium tabular-nums leading-[18px]" style={{ background: tint(KIND_COLORS[kind], 12), color: KIND_COLORS[kind] }}>{count}</span>
                <span className="ml-auto flex shrink-0 items-center gap-1">{extraAction}{addButton}</span>
            </div>
            {children}
        </div>
    );
}

/** A content card with a pin toggle; the card title stays an h3 (helpdesk.spec matches it). */
function ContentCard({
    href,
    projectId,
    pinType,
    id,
    name,
    kind,
    children,
}: {
    href: string;
    projectId: number;
    pinType: SidebarPinType;
    id: number;
    name: string;
    kind: PinKind;
    children?: ReactNode;
}) {
    return (
        <div className="group/pin relative h-full min-w-0">
            <Link href={href} style={tone(KIND_COLORS[kind])} className={cn(TONED, 'flex h-full items-start gap-3 rounded-lg p-3.5 pr-11 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring')}>
                <KindChip kind={kind} />
                <div className="min-w-0 flex-1">
                    <h3 className="truncate text-[15px] font-medium leading-snug">{name}</h3>
                    {children}
                </div>
            </Link>
            <PinButton projectId={projectId} type={pinType} id={id} name={name} size="md" className="absolute right-1.5 top-2 hover:bg-foreground/10" />
        </div>
    );
}

/** The icon of a kind of content on a chip in that kind's colour. */
function KindChip({ kind, children }: { kind: PinKind; children?: ReactNode }) {
    const Icon = KIND_ICONS[kind];
    return (
        <span className="flex size-8 shrink-0 items-center justify-center rounded-md [&>svg]:size-4" style={{ background: tint(KIND_COLORS[kind], 16), color: KIND_COLORS[kind] }}>
            {children ?? <Icon />}
        </span>
    );
}

// as many cards per row as fit: the page uses the full width
const grid = 'grid gap-3 [grid-template-columns:repeat(auto-fill,minmax(min(100%,260px),1fr))]';

function ProjectOverview({ workspace, project, members = [], recentlyUpdated = [], canUpdate = false, canCreatePages = false, aiConfigured = false, canCreateIssues = false }: Props) {
    const [meetingNotesOpen, setMeetingNotesOpen] = useState(false);
    const [createBoardDialogOpen, setCreateBoardDialogOpen] = useState(false);
    const [createHelpdeskDialogOpen, setCreateHelpdeskDialogOpen] = useState(false);
    const [createLeadFormOpen, setCreateLeadFormOpen] = useState(false);
    const [createListDialogOpen, setCreateListDialogOpen] = useState(false);
    const [createPlanDialogOpen, setCreatePlanDialogOpen] = useState(false);
    const { planTemplates = [], currentWorkspace } = usePage<PageProps>().props;
    const { openCreateTaskModal } = useGlobalCreateModal();

    const boardForm = useForm({ name: '', description: '' });
    const helpdeskForm = useForm({ name: '', description: '', template: '' });
    const listForm = useForm({ name: '', description: '' });
    const planForm = useForm({ name: '', template: 'blank' });

    const createBoard = (e: React.FormEvent) => {
        e.preventDefault();
        boardForm.post(route('boards.store', [workspace.slug, project.slug]), { onSuccess: () => { setCreateBoardDialogOpen(false); boardForm.reset(); } });
    };
    const createHelpdesk = (e: React.FormEvent) => {
        e.preventDefault();
        helpdeskForm.post(route('helpdesks.store', [workspace.slug, project.slug]), { onSuccess: () => { setCreateHelpdeskDialogOpen(false); helpdeskForm.reset(); } });
    };
    const createPlan = (e: React.FormEvent) => {
        e.preventDefault();
        planForm.post(route('plans.store', [workspace.slug, project.slug]), { onSuccess: () => { setCreatePlanDialogOpen(false); planForm.reset(); } });
    };
    const createList = (e: React.FormEvent) => {
        e.preventDefault();
        listForm.post(route('task-lists.store', [workspace.slug, project.slug]), { onSuccess: () => { setCreateListDialogOpen(false); listForm.reset(); } });
    };

    // The sidebar payload carries the full (visible) page tree; this page's own props only two levels
    const sidebarProject = currentWorkspace?.projects?.find((p) => p.id === project.id) as SidebarProject | undefined;
    // The docs tree works like the sidebar's: drag a row by its grip to move it, ⋯ / right-click for
    // Rename, Duplicate, Move… and Delete (same hooks, so the same rules and dialogs).
    const treeProject = sidebarProject ?? (project as SidebarProject);
    const pageDnd = usePageTreeDndState(workspace, treeProject);
    const pageMenu = usePageItemMenuState(workspace, treeProject, null);
    const pages: PageWithChildren[] = pageDnd.tree as PageWithChildren[];
    const treePages = pages.filter((p) => !(p.type === 'page' && p.is_whiteboard));
    const countTree = (ps: PageWithChildren[]): number => ps.reduce((n, p) => n + (p.type === 'page' && p.is_whiteboard ? 0 : 1 + countTree(p.children ?? [])), 0);
    const whiteboardPages = pages.filter((p) => p.type === 'page' && p.is_whiteboard);
    const accent = project.color || '#0E83DC';
    const params = [workspace.slug, project.slug];

    const prefs = projectPreferences(useSidebarPreferences(), project.id);
    const pinned = resolvePins(workspace.slug, sidebarProject ?? (project as SidebarProject), prefs.pins);

    const description = project.description?.trim() ?? '';
    const hasRecent = recentlyUpdated.length > 0;
    const memberCount = project.users_count ?? members.length;

    function renderPageItem(page: PageWithChildren, depth = 0): ReactNode {
        if (page.type === 'page' && page.is_whiteboard) return null;
        const isFolder = page.type === 'folder';
        const pageIcon = page.icon && !page.icon.startsWith('data:') && !page.icon.startsWith('http') && !page.icon.startsWith('/') ? page.icon : null;
        return (
            <div key={page.id} className="min-w-0">
                <PageTreeRow page={page} level={depth}>
                <PageRowContextMenu page={page}>
                <div className={cn(ROW, 'group/row group/pin flex min-w-0 items-center gap-1 data-[state=open]:bg-muted/70')}>
                    <Link href={route('pages.show', [...params, page.uuid])} className="flex min-w-0 flex-1 items-center gap-2.5 py-2" style={{ paddingLeft: depth * 16 }}>
                        <span className="flex size-5 shrink-0 items-center justify-center">
                            {isFolder ? <Folder className="size-4" style={{ color: KIND_COLORS.folder }} /> : pageIcon ? <PageIcon icon={pageIcon} className="text-base leading-none" imageClassName="size-5" /> : <FileText className="size-4" style={{ color: KIND_COLORS.page }} />}
                        </span>
                        <span className="truncate text-[15px] font-medium leading-snug">{page.name}</span>
                    </Link>
                    <PageRowMenu page={page} />
                    <PinButton projectId={project.id} type="page" id={page.id} name={page.name} className="hover:bg-foreground/10" />
                </div>
                </PageRowContextMenu>
                </PageTreeRow>
                {(page.children ?? []).map((child) => renderPageItem(child, depth + 1))}
            </div>
        );
    }

    const quickLinks = [
        { label: 'Health', aria: 'Project health', href: route('projects.health', params), icon: HeartPulse, color: '#E11D48' },
        { label: 'Workload', aria: 'Project workload', href: route('workload.index', params), icon: Gauge, color: '#D97706' },
        { label: 'Releases', aria: 'Project releases', href: route('releases.index', params), icon: Rocket, color: '#7C3AED' },
        { label: 'Client portal', aria: 'Project client portal', href: route('client-portal.manage.index', params), icon: Briefcase, color: '#0E83DC' },
        ...(canUpdate ? [{ label: 'Feedback', aria: 'Feedback portal', href: route('projects.feedback.index', params), icon: Users2, color: '#4F9A2E' }] : []), // BRAI-60: project admins
    ];

    return (
        <div className="min-h-full bg-card" style={{ backgroundImage: `linear-gradient(180deg, ${tint(accent, 11)}, ${tint(accent, 3)} 180px, transparent 320px)` }}>
            {/* ── Header: name, key, description, members, quick links, on a soft wash of the project's colour ── */}
            <div className="px-6 pt-10 md:px-10 xl:px-14">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="flex min-w-0 items-start gap-4">
                        <ProjectIcon project={project} size="xl" className="shrink-0" />
                        <div className="min-w-0">
                            <div className="flex items-center gap-2">
                                <h1 className="truncate text-[28px] font-semibold leading-tight tracking-tight">{project.name}</h1>
                                {project.key && <span className="shrink-0 rounded px-1.5 py-0.5 font-mono text-xs font-medium" style={{ background: tint(accent, 14), color: accent }} title="Project key">{project.key}</span>}
                            </div>
                            {description !== '' && (
                                <div
                                    className="prose prose-sm mt-1 max-w-3xl text-muted-foreground line-clamp-2 dark:prose-invert [&_*]:my-0"
                                    dangerouslySetInnerHTML={safeHtmlProp(description.startsWith('<') ? description : `<p>${description.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')}</p>`)}
                                />
                            )}
                            {members.length > 0 && (
                                <div className="mt-3 flex items-center gap-2">
                                    <div className="flex -space-x-1.5">
                                        {members.slice(0, 5).map((member) => (
                                            <Avatar key={member.id} className="size-6 ring-2 ring-card" title={member.name}>
                                                {member.avatar_display && <AvatarImage src={member.avatar_display} alt={member.name} />}
                                                <AvatarFallback className="bg-brand-slate text-[9px] font-semibold text-white">{member.name.charAt(0).toUpperCase()}</AvatarFallback>
                                            </Avatar>
                                        ))}
                                    </div>
                                    <span className="text-[13px] text-muted-foreground">{memberCount} member{memberCount !== 1 ? 's' : ''}</span>
                                </div>
                            )}
                        </div>
                    </div>
                    <div className="flex shrink-0 items-center gap-2">
                        {canUpdate && (
                            <Button asChild variant="ghost" size="icon" className="size-8 text-muted-foreground">
                                <Link href={route('projects.edit', params)} aria-label="Project settings" title="Project settings"><Settings className="size-4" /></Link>
                            </Button>
                        )}
                        <Dialog open={createBoardDialogOpen} onOpenChange={setCreateBoardDialogOpen}>
                            <DialogTrigger asChild>
                                <Button size="sm" className="h-8 gap-1.5"><Plus className="size-3.5" />New board</Button>
                            </DialogTrigger>
                            <DialogContent className="sm:max-w-md">
                                <DialogHeader><DialogTitle>Create Board</DialogTitle><DialogDescription>Create a new board to track your work.</DialogDescription></DialogHeader>
                                <form onSubmit={createBoard} className="space-y-4 mt-4">
                                    <div className="space-y-2"><Label>Board Name</Label><Input value={boardForm.data.name} onChange={(e) => boardForm.setData('name', e.target.value)} placeholder="e.g., Sprint Board" required />{boardForm.errors.name && <p className="text-sm text-destructive">{boardForm.errors.name}</p>}</div>
                                    <div className="space-y-2"><Label>Description (optional)</Label><Textarea value={boardForm.data.description} onChange={(e) => boardForm.setData('description', e.target.value)} placeholder="What is this board for?" /></div>
                                    <div className="flex justify-end gap-2"><Button type="button" variant="outline" onClick={() => setCreateBoardDialogOpen(false)}>Cancel</Button><Button type="submit" disabled={boardForm.processing}>{boardForm.processing ? 'Creating…' : 'Create'}</Button></div>
                                </form>
                            </DialogContent>
                        </Dialog>
                    </div>
                </div>

                {/* quick links: a row of text links on a hairline, like tabs */}
                <nav aria-label="Project tools" className="mt-6 flex flex-wrap items-center gap-2">
                    {quickLinks.map((link) => (
                        <Link
                            key={link.label}
                            href={link.href}
                            aria-label={link.aria}
                            style={tone(link.color)}
                            className={cn(TONED, 'inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-[13px] font-medium text-foreground/80 hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring')}
                        >
                            <link.icon className="size-3.5" style={{ color: link.color }} />{link.label}
                        </Link>
                    ))}
                </nav>
            </div>

            {/* ── Content: full width; "Recently updated" sits beside the sections on wide screens (same DOM order) ── */}
            <div className={cn('flex flex-col gap-10 px-6 pb-16 pt-8 md:px-10 xl:px-14', hasRecent && 'xl:grid xl:grid-cols-[minmax(0,1fr)_340px] xl:grid-rows-[repeat(5,auto)_1fr] xl:gap-x-12')}>
                {/* Pinned: the user's pins in this project (also first in the sidebar) */}
                <Section title="Pinned" icon={Pin} accent={accent} className={COL_MAIN}>
                    {pinned.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            Pin the boards, lists and pages you use most: they show up here and at the top of your sidebar. Hover a card and click its pin <Pin className="inline size-3.5 align-[-2px]" aria-hidden="true" />.
                        </p>
                    ) : (
                        <ul className={grid} aria-label="Pinned items">
                            {pinned.map((entry) => (
                                <li key={`${entry.pin.type}-${entry.pin.id}`} className="group/pin relative min-w-0">
                                    <Link href={entry.href} style={tone(KIND_COLORS[entry.kind])} className={cn(TONED, 'flex min-w-0 items-center gap-3 rounded-lg px-3.5 py-3 pr-11')}>
                                        <KindChip kind={entry.kind}><PinIcon entry={entry} className="text-current" /></KindChip>
                                        <span className="min-w-0">
                                            <span className="block truncate text-[15px] font-medium leading-snug">{entry.name}</span>
                                            <span className="block text-[13px] text-muted-foreground">{KIND_LABELS[entry.kind]}</span>
                                        </span>
                                    </Link>
                                    <PinButton projectId={project.id} type={entry.pin.type} id={entry.pin.id} name={entry.name} size="md" className="absolute right-1.5 top-1/2 -translate-y-1/2 hover:bg-foreground/10" />
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>

                {/* Recently updated: 5 items across types */}
                {hasRecent && (
                    <Section title="Recently updated" icon={History} accent={accent} className="xl:col-start-2 xl:row-span-6 xl:row-start-1 xl:border-l xl:border-border xl:pl-12">
                        <ul aria-label="Recently updated">
                            {recentlyUpdated.map((entry) => {
                                const kind = kindOf(entry);
                                return (
                                    <li key={`${entry.type}-${entry.id}`}>
                                        <Link href={entry.url} className={cn(ROW, 'flex min-w-0 items-center gap-3 py-2')}>
                                            <KindChip kind={kind}><PinIcon entry={{ kind, pageIcon: entry.icon }} className="text-current" /></KindChip>
                                            <span className="min-w-0 flex-1">
                                                <span className="block truncate text-sm font-medium leading-snug">{entry.name}</span>
                                                <span className="block text-xs text-muted-foreground">
                                                    {KIND_LABELS[kind]} · <time dateTime={entry.updated_at}>{formatDistanceToNow(new Date(entry.updated_at), { addSuffix: true })}</time>
                                                </span>
                                            </span>
                                        </Link>
                                    </li>
                                );
                            })}
                        </ul>
                    </Section>
                )}

                {/* Work: boards, lists, plans */}
                <Section title="Work" icon={Briefcase} accent={accent} className={COL_MAIN}>
                    <div className="space-y-4">
                        <Subsection title="Boards" kind="board" count={project.boards.length} empty="Track issues on a Kanban or Scrum board" addLabel="board" onAdd={() => setCreateBoardDialogOpen(true)}>
                            <div className={grid}>
                                {project.boards.map((board) => (
                                    <ContentCard key={board.id} href={route('boards.show', [...params, board.slug])} projectId={project.id} pinType="board" id={board.id} name={board.name} kind="board">
                                        <p className="mt-0.5 truncate text-[13px] text-muted-foreground">{board.description || 'No description'}</p>
                                    </ContentCard>
                                ))}
                            </div>
                        </Subsection>

                        <Subsection title="Lists" kind="list" count={project.task_lists?.length ?? 0} empty="Simple task lists with assignees and due dates" addLabel="list" onAdd={() => setCreateListDialogOpen(true)}>
                            <div className={grid}>
                                {(project.task_lists ?? []).map((tl) => (
                                    <ContentCard key={tl.id} href={route('task-lists.show', [...params, tl.slug])} projectId={project.id} pinType="list" id={tl.id} name={tl.name} kind="list">
                                        {tl.description && <p className="mt-0.5 truncate text-[13px] text-muted-foreground">{tl.description}</p>}
                                    </ContentCard>
                                ))}
                            </div>
                        </Subsection>

                        <Subsection title="Plans" kind="plan" count={project.plans?.length ?? 0} empty="Phases, milestones and who does what on a timeline" addLabel="plan" onAdd={() => setCreatePlanDialogOpen(true)}>
                            <div className={grid}>
                                {(project.plans ?? []).map((plan) => (
                                    <ContentCard key={plan.id} href={route('plans.show', [...params, plan.slug])} projectId={project.id} pinType="plan" id={plan.id} name={plan.name} kind="plan">
                                        <p className="mt-0.5 truncate text-[13px] text-muted-foreground">{plan.description || (plan.updated_at ? `Updated ${new Date(plan.updated_at).toLocaleDateString('en', { month: 'short', day: 'numeric' })}` : 'Plan')}</p>
                                    </ContentCard>
                                ))}
                            </div>
                        </Subsection>
                    </div>
                </Section>

                {/* Pages & whiteboards: pages and folders tree, whiteboards */}
                <Section title="Pages & whiteboards" icon={BookOpen} accent={accent} className={COL_MAIN}>
                    <div className="space-y-4">
                        <Subsection
                            title="Pages"
                            kind="page"
                            count={countTree(treePages)}
                            empty="Write docs, specs and notes"
                            addLabel="page"
                            onAdd={canCreatePages ? () => openCreateTaskModal(project.id, undefined, undefined, 'page') : undefined}
                            extraAction={canCreatePages ? (
                                <Button size="sm" variant="ghost" className={SUB_BUTTON} onClick={() => openCreateTaskModal(project.id, undefined, undefined, 'folder')}>
                                    <FolderPlus className="size-3.5" />Folder<span className="sr-only"> (new)</span>
                                </Button>
                            ) : undefined}
                        >
                            <pageDnd.Provider value={pageDnd.value}>
                                <pageMenu.Provider value={pageMenu.value}>
                                    <div data-project-page-tree>{treePages.map((p) => renderPageItem(p))}</div>
                                </pageMenu.Provider>
                            </pageDnd.Provider>
                            {pageDnd.dialogs}
                            {pageMenu.dialogs}
                        </Subsection>

                        <Subsection
                            title="Whiteboards"
                            kind="whiteboard"
                            count={whiteboardPages.length}
                            empty="Sketch ideas on an Excalidraw canvas"
                            addLabel="whiteboard"
                            onAdd={canCreatePages ? () => openCreateTaskModal(project.id, undefined, undefined, 'whiteboard') : undefined}
                        >
                            <div className={grid}>
                                {whiteboardPages.map((page) => (
                                    <ContentCard key={page.id} href={route('pages.show', [...params, page.uuid])} projectId={project.id} pinType="page" id={page.id} name={page.name} kind="whiteboard">
                                        <Badge variant="secondary" className="mt-1 text-xs">Whiteboard</Badge>
                                    </ContentCard>
                                ))}
                            </div>
                        </Subsection>
                    </div>
                </Section>

                {/* Customer-facing: helpdesks, lead forms */}
                <Section title="Customer-facing" icon={Users2} accent={accent} className={COL_MAIN}>
                    <div className="space-y-4">
                        <Subsection title="Helpdesks" kind="helpdesk" count={project.helpdesks?.length ?? 0} empty="Support tickets from a widget, a form or email" addLabel="helpdesk" onAdd={() => setCreateHelpdeskDialogOpen(true)}>
                            <div className={grid}>
                                {(project.helpdesks ?? []).map((hd) => (
                                    <ContentCard key={hd.id} href={route('helpdesks.show', [...params, hd.slug])} projectId={project.id} pinType="helpdesk" id={hd.id} name={hd.name} kind="helpdesk">
                                        <p className="mt-0.5 truncate text-[13px] text-muted-foreground">{hd.description || 'No description'}</p>
                                    </ContentCard>
                                ))}
                            </div>
                        </Subsection>

                        {/* Lead forms (BRAI-93) */}
                        <Subsection title="Lead forms" kind="lead_form" count={project.lead_forms?.length ?? 0} empty="Multi-step forms that land leads on their own board" addLabel="lead form" onAdd={canUpdate ? () => setCreateLeadFormOpen(true) : undefined}>
                            <div className={grid}>
                                {(project.lead_forms ?? []).map((lf) => (
                                    <ContentCard key={lf.id} href={route('lead-forms.show', [...params, lf.slug])} projectId={project.id} pinType="lead_form" id={lf.id} name={lf.name} kind="lead_form">
                                        <Badge variant="secondary" className={cn('mt-1 text-xs', lf.status === 'published' && 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300')}>{lf.status === 'published' ? 'Live' : 'Draft'}</Badge>
                                    </ContentCard>
                                ))}
                            </div>
                        </Subsection>
                    </div>
                </Section>

                {/* Tools: AI assistant, automations, meeting notes → issues */}
                <Section title="Tools" icon={Wrench} accent={accent} className={COL_MAIN}>
                    <div className="space-y-3">
                        <ProjectAiAssistant workspace={workspace} project={project} aiConfigured={aiConfigured} canUpdate={canUpdate} canCreatePages={canCreatePages} />
                        {canUpdate && (
                            <div className="rounded-lg border border-border/70 bg-muted/40">
                                <div className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
                                    <div className="flex min-w-0 flex-1 items-start gap-3">
                                        <div className="flex size-8 shrink-0 items-center justify-center rounded-md" style={{ background: tint('#7C3AED', 16), color: '#7C3AED' }}><Workflow className="size-4" /></div>
                                        <div className="min-w-0">
                                            <p className="text-sm font-medium">Automations</p>
                                            <p className="text-[13px] text-muted-foreground">When an issue or ticket arrives, moves or is assigned: assign it, move it, set fields, comment or notify — automatically.</p>
                                        </div>
                                    </div>
                                    <Button variant="outline" size="sm" className="shrink-0 gap-1.5" asChild>
                                        <Link href={route('automations.index', params)}><Workflow className="size-3.5" /> Open automations</Link>
                                    </Button>
                                </div>
                            </div>
                        )}
                        {canCreateIssues && (
                            <div className="rounded-lg border border-border/70 bg-muted/40">
                                <div className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
                                    <div className="flex min-w-0 flex-1 items-start gap-3">
                                        <div className="flex size-8 shrink-0 items-center justify-center rounded-md" style={{ background: tint('#0D9488', 16), color: '#0D9488' }}><ListChecks className="size-4" /></div>
                                        <div className="min-w-0">
                                            <p className="text-sm font-medium">Meeting notes → issues</p>
                                            <p className="text-[13px] text-muted-foreground">Paste notes from a meeting. AI suggests the action items, you review them, then create the ones you want.</p>
                                        </div>
                                    </div>
                                    <Button variant="outline" size="sm" className="shrink-0 gap-1.5" onClick={() => setMeetingNotesOpen(true)}>
                                        <ListChecks className="size-3.5" /> Extract action items
                                    </Button>
                                </div>
                            </div>
                        )}
                    </div>
                    <ExtractActionItemsDialog open={meetingNotesOpen} onOpenChange={setMeetingNotesOpen} workspace={workspace} project={project} />
                </Section>
            </div>

            {/* Create dialogs */}
            <Dialog open={createLeadFormOpen} onOpenChange={setCreateLeadFormOpen}>
                <DialogContent className="sm:max-w-4xl">
                    <DialogHeader><DialogTitle>Create Lead Form</DialogTitle><DialogDescription>Start from a template — multi-step questions, icon cards and its own leads board. You can change everything later.</DialogDescription></DialogHeader>
                    {createLeadFormOpen && <LeadFormTemplatePicker workspaceSlug={workspace.slug} projectSlug={project.slug} onCreated={() => setCreateLeadFormOpen(false)} />}
                </DialogContent>
            </Dialog>
            <Dialog open={createHelpdeskDialogOpen} onOpenChange={setCreateHelpdeskDialogOpen}>
                <DialogContent className="sm:max-w-2xl max-h-[90vh] overflow-y-auto">
                    <DialogHeader><DialogTitle>Create Helpdesk</DialogTitle><DialogDescription>Start from a template — support desk, contact form, registration, applications and more.</DialogDescription></DialogHeader>
                    <form onSubmit={createHelpdesk} className="space-y-4 mt-4">
                        <HelpdeskTemplatePicker
                            workspaceSlug={workspace.slug}
                            value={helpdeskForm.data.template}
                            onChange={(key, template) => helpdeskForm.setData((d) => ({ ...d, template: key, name: d.name || (template?.name ?? '') }))}
                        />
                        <div className="space-y-2"><Label>Helpdesk Name</Label><Input value={helpdeskForm.data.name} onChange={(e) => helpdeskForm.setData('name', e.target.value)} placeholder="e.g., Customer Support" required />{helpdeskForm.errors.name && <p className="text-sm text-destructive">{helpdeskForm.errors.name}</p>}</div>
                        <div className="space-y-2"><Label>Description (optional)</Label><Textarea value={helpdeskForm.data.description} onChange={(e) => helpdeskForm.setData('description', e.target.value)} placeholder="Brief description" /></div>
                        <div className="flex justify-end gap-2"><Button type="button" variant="outline" onClick={() => setCreateHelpdeskDialogOpen(false)}>Cancel</Button><Button type="submit" disabled={helpdeskForm.processing}>{helpdeskForm.processing ? 'Creating…' : 'Create'}</Button></div>
                    </form>
                </DialogContent>
            </Dialog>
            <Dialog open={createPlanDialogOpen} onOpenChange={setCreatePlanDialogOpen}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader><DialogTitle>Create Plan</DialogTitle><DialogDescription>A Gantt plan for the big picture: phases, bars, milestones and who does what.</DialogDescription></DialogHeader>
                    <form onSubmit={createPlan} className="space-y-4 mt-4">
                        <div className="space-y-2"><Label>Plan Name</Label><Input value={planForm.data.name} onChange={(e) => planForm.setData('name', e.target.value)} placeholder="e.g., Roadmap 2027" required autoFocus />{planForm.errors.name && <p className="text-sm text-destructive">{planForm.errors.name}</p>}</div>
                        <div className="space-y-2">
                            <Label>Start from</Label>
                            <div className="grid grid-cols-2 gap-2" role="radiogroup" aria-label="Template">
                                {planTemplates.map((template) => (
                                    <button key={template.key} type="button" role="radio" aria-checked={planForm.data.template === template.key} onClick={() => planForm.setData('template', template.key)} className={cn('rounded-lg border px-3 py-2 text-left transition-colors hover:border-primary/60', planForm.data.template === template.key && 'border-primary bg-primary/5 ring-1 ring-primary')}>
                                        <span className="block text-sm font-medium">{template.name}</span>
                                        <span className="block text-xs text-muted-foreground">{template.description}</span>
                                    </button>
                                ))}
                            </div>
                        </div>
                        <div className="flex justify-end gap-2"><Button type="button" variant="outline" onClick={() => setCreatePlanDialogOpen(false)}>Cancel</Button><Button type="submit" disabled={planForm.processing}>{planForm.processing ? 'Creating…' : 'Create'}</Button></div>
                    </form>
                </DialogContent>
            </Dialog>
            <Dialog open={createListDialogOpen} onOpenChange={setCreateListDialogOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader><DialogTitle>Create List</DialogTitle><DialogDescription>Create a task list with assignees and due dates.</DialogDescription></DialogHeader>
                    <form onSubmit={createList} className="space-y-4 mt-4">
                        <div className="space-y-2"><Label>List Name</Label><Input value={listForm.data.name} onChange={(e) => listForm.setData('name', e.target.value)} placeholder="e.g., Sprint Backlog" required autoFocus />{listForm.errors.name && <p className="text-sm text-destructive">{listForm.errors.name}</p>}</div>
                        <div className="space-y-2"><Label>Description (optional)</Label><Textarea value={listForm.data.description} onChange={(e) => listForm.setData('description', e.target.value)} placeholder="What is this list for?" /></div>
                        <div className="flex justify-end gap-2"><Button type="button" variant="outline" onClick={() => setCreateListDialogOpen(false)}>Cancel</Button><Button type="submit" disabled={listForm.processing}>{listForm.processing ? 'Creating…' : 'Create'}</Button></div>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    );
}

/**
 * Project page (BRAI-106 order): header, Pinned, Recently updated, then Work (Boards, Lists, Plans),
 * Pages & whiteboards (Pages, Whiteboards), Customer-facing (Helpdesks, Lead forms) and Tools.
 */
export default function ProjectsShow(props: Props) {
    return (
        <AppLayout>
            <Head title={props.project.name} />
            <ProjectOverview {...props} />
        </AppLayout>
    );
}
