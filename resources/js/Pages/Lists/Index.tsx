import AppLayout from '@/Layouts/AppLayout';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { tint } from '@/components/tone';
import type { PageProps, Project, TaskList, Workspace } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { ChevronRight, ListChecks, Plus } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type ListSummary = TaskList & { items_count: number; done_count: number; overdue_count: number };

interface Props extends PageProps {
    workspace: Workspace;
    project: Project;
    lists: ListSummary[];
    canCreate: boolean;
}

const LIST_COLOR = '#4F9A2E';

/** The project's task lists with their progress. Same white, single-column look as a list itself. */
export default function TaskListsIndex({ workspace, project, lists, canCreate }: Props) {
    const [creating, setCreating] = useState(false);
    const form = useForm({ name: '', description: '' });
    const params = [workspace.slug, project.slug];

    const create = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('task-lists.store', params), { onSuccess: () => { setCreating(false); form.reset(); } });
    };

    return (
        <AppLayout>
            <Head title={`Lists — ${project.name}`} />

            <div className="flex h-full flex-col bg-card">
                <div className="flex shrink-0 items-center justify-between gap-4 border-b border-border/70 px-6 py-2.5">
                    <nav className="flex min-w-0 items-center gap-2 text-sm" aria-label="Breadcrumb">
                        <Link href={route('projects.show', params)} className="truncate text-muted-foreground hover:text-foreground">{project.name}</Link>
                        <ChevronRight className="size-3.5 shrink-0 text-muted-foreground" />
                        <span className="truncate font-medium">Lists</span>
                    </nav>
                    {canCreate && (
                        <Button size="sm" className="h-8 gap-1.5" onClick={() => setCreating(true)}>
                            <Plus className="size-3.5" /> New list
                        </Button>
                    )}
                </div>

                <div className="flex-1 overflow-y-auto">
                    <div className="mx-auto max-w-[800px] px-8 pb-24 pt-10 sm:px-12">
                        <header className="mb-5">
                            <h1 className="text-[26px] font-bold leading-tight tracking-tight">Lists</h1>
                            <p className="mt-1.5 text-sm text-muted-foreground">
                                {lists.length === 0 ? 'Simple task lists with assignees, due dates and reminders.' : `${lists.length} ${lists.length === 1 ? 'list' : 'lists'} in ${project.name}`}
                            </p>
                        </header>

                        {lists.length === 0 ? (
                            <div className="py-12 text-center">
                                <ListChecks className="mx-auto mb-3 size-10 text-muted-foreground/30" />
                                <p className="text-sm font-medium">No lists yet</p>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {canCreate ? 'Create the first one — a shopping list, a launch checklist, the team’s weekly to-dos.' : 'Nobody has added a list to this project yet.'}
                                </p>
                                {canCreate && (
                                    <Button size="sm" className="mt-5 h-8 gap-1.5" onClick={() => setCreating(true)}>
                                        <Plus className="size-3.5" /> New list
                                    </Button>
                                )}
                            </div>
                        ) : (
                            <ul className="divide-y divide-border/70 border-y border-border/70" aria-label="Lists">
                                {lists.map((list) => {
                                    const percent = list.items_count > 0 ? Math.round((list.done_count / list.items_count) * 100) : 0;
                                    return (
                                        <li key={list.id}>
                                            <Link
                                                href={route('task-lists.show', [...params, list.slug])}
                                                className="group -mx-3 flex items-center gap-3 rounded-lg px-3 py-3 transition-colors hover:bg-muted/70 focus-visible:bg-muted/70 focus-visible:outline-none"
                                            >
                                                <span className="flex size-8 shrink-0 items-center justify-center rounded-md" style={{ background: tint(LIST_COLOR, 14), color: LIST_COLOR }} aria-hidden="true">
                                                    <ListChecks className="size-4" />
                                                </span>
                                                <span className="min-w-0 flex-1">
                                                    <span className="block truncate text-[15px] font-medium leading-snug">{list.name}</span>
                                                    <span className="mt-0.5 block truncate text-[13px] text-muted-foreground">
                                                        {list.items_count === 0
                                                            ? 'No tasks yet'
                                                            : <>{list.done_count} of {list.items_count} done{list.overdue_count > 0 && <span className="text-destructive"> · {list.overdue_count} overdue</span>}</>}
                                                        {list.description ? ` · ${list.description}` : ''}
                                                    </span>
                                                </span>
                                                {list.items_count > 0 && (
                                                    <span className="hidden w-36 shrink-0 items-center gap-2 sm:flex" aria-hidden="true">
                                                        <span className="h-1 flex-1 overflow-hidden rounded-full bg-muted">
                                                            <span className="block h-full rounded-full bg-brand-green" style={{ width: `${percent}%` }} />
                                                        </span>
                                                        <span className="w-9 text-right text-xs tabular-nums text-muted-foreground">{percent}%</span>
                                                    </span>
                                                )}
                                                <ChevronRight className="size-4 shrink-0 text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100" aria-hidden="true" />
                                            </Link>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </div>
                </div>
            </div>

            <Dialog open={creating} onOpenChange={setCreating}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Create List</DialogTitle>
                        <DialogDescription>Create a task list with assignees and due dates.</DialogDescription>
                    </DialogHeader>
                    <form onSubmit={create} className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="new-list-name">List Name</Label>
                            <Input id="new-list-name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} placeholder="e.g., Sprint Backlog" required autoFocus maxLength={255} />
                            {form.errors.name && <p className="text-sm text-destructive">{form.errors.name}</p>}
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="new-list-description">Description <span className="font-normal text-muted-foreground">(optional)</span></Label>
                            <Textarea id="new-list-description" value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} rows={2} maxLength={1000} placeholder="What is this list for?" className="resize-none" />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setCreating(false)}>Cancel</Button>
                            <Button type="submit" disabled={form.processing}>{form.processing ? 'Creating…' : 'Create'}</Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
