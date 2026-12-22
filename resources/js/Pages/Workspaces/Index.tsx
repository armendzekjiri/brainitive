import AppLayout from '@/Layouts/AppLayout';
import { Head, Link } from '@inertiajs/react';
import { PageProps, Workspace } from '@/types';
import { Button } from '@/components/ui/button';
import { Plus, FolderKanban, ArrowRight } from 'lucide-react';
import { SetupChecklist } from '@/components/Onboarding/SetupChecklist';

interface Props extends PageProps {
    workspaces: Workspace[];
}

const plural = (count: number, word: string) => `${count} ${word}${count !== 1 ? 's' : ''}`;

// Colour of the initial tile for a workspace without a logo
function getWorkspaceBg(name: string): string {
    const colors = ['bg-brand-blue', 'bg-brand-slate', 'bg-brand-green', 'bg-brand-blue', 'bg-brand-slate', 'bg-brand-green'];
    return colors[name.charCodeAt(0) % colors.length];
}

/**
 * All workspaces of the user. A white page across the full width; each workspace is a row: its
 * logo, name and role, what it is for, and how big it is. A workspace's header image shows as a
 * small strip at the end of its row.
 */
export default function WorkspacesIndex({ workspaces }: Props) {
    return (
        <AppLayout>
            <Head title="Workspaces" />

            <div className="min-h-full bg-card px-6 pb-16 pt-10 md:px-10 xl:px-14">
                <SetupChecklist />
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-[28px] font-semibold leading-tight tracking-tight">Workspaces</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {workspaces.length === 0
                                ? 'A workspace holds your projects and the people who work on them.'
                                : `You are in ${plural(workspaces.length, 'workspace')}. Open one to see its projects.`}
                        </p>
                    </div>
                    <Button asChild size="sm" className="h-8 gap-1.5">
                        <Link href={route('workspaces.create')}><Plus className="size-3.5" />New workspace</Link>
                    </Button>
                </div>

                {workspaces.length === 0 ? (
                    <div className="mt-10 flex flex-col items-center rounded-lg border border-dashed border-border px-6 py-16 text-center">
                        <div className="mb-4 grid size-12 place-items-center rounded-xl bg-primary/10"><FolderKanban className="size-6 text-primary" /></div>
                        <h3 className="text-base font-semibold">No workspaces yet</h3>
                        <p className="mt-1 max-w-md text-sm text-muted-foreground">
                            Create your first workspace to organize your projects and collaborate with your team.
                        </p>
                        <Button asChild className="mt-5 gap-2">
                            <Link href={route('workspaces.create')}><Plus className="size-4" />Create workspace</Link>
                        </Button>
                    </div>
                ) : (
                    <ul className="mt-8 divide-y divide-border/70 border-y border-border/70" aria-label="Workspaces">
                        {workspaces.map((workspace) => (
                            <li key={workspace.id}>
                                <Link
                                    href={route('workspaces.show', workspace.slug)}
                                    className="group -mx-3 flex items-center gap-4 rounded-lg px-3 py-4 transition-colors hover:bg-muted/70 focus-visible:bg-muted/70 focus-visible:outline-none"
                                >
                                    <span
                                        className={`grid size-12 shrink-0 place-items-center overflow-hidden rounded-xl border border-border ${workspace.logo_display ? 'bg-card' : getWorkspaceBg(workspace.name)}`}
                                        aria-hidden="true"
                                    >
                                        {workspace.logo_display ? (
                                            <img src={workspace.logo_display} alt="" className="size-full object-cover" />
                                        ) : (
                                            <span className="text-xl font-semibold text-white">{workspace.name.charAt(0).toUpperCase()}</span>
                                        )}
                                    </span>

                                    <div className="min-w-0 flex-1">
                                        <div className="flex items-center gap-2">
                                            <h3 className="truncate text-base font-semibold leading-snug">{workspace.name}</h3>
                                            {workspace.pivot?.role && (
                                                <span className="shrink-0 rounded-full bg-muted px-2 py-0.5 text-[11px] font-medium capitalize text-muted-foreground">{workspace.pivot.role}</span>
                                            )}
                                        </div>
                                        <p className="mt-0.5 truncate text-[13px] text-muted-foreground">
                                            {workspace.description || 'No description'}
                                        </p>
                                        <div className="mt-1 flex flex-wrap items-center gap-x-1.5 text-[13px] text-muted-foreground">
                                            <span>{plural(workspace.projects_count ?? 0, 'project')}</span>
                                            <span aria-hidden="true">·</span>
                                            <span>{plural(workspace.users_count ?? 0, 'member')}</span>
                                            {workspace.owner && (
                                                <>
                                                    <span aria-hidden="true">·</span>
                                                    <span className="truncate">Owner: {workspace.owner.name}</span>
                                                </>
                                            )}
                                        </div>
                                    </div>

                                    {workspace.header_image_display && (
                                        <img
                                            src={workspace.header_image_display}
                                            alt=""
                                            className="hidden h-14 w-44 shrink-0 rounded-md border border-border object-cover lg:block"
                                        />
                                    )}
                                    <ArrowRight className="size-4 shrink-0 text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100" aria-hidden="true" />
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </AppLayout>
    );
}
