import { AssigneeAvatar } from '@/components/board/ItemPrimitives';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';
import type { TaskListItem, User } from '@/types';
import { AlignLeft, Bell, CalendarDays, Check, Copy, GripVertical, MoreHorizontal, PanelRightOpen, Repeat, Trash2 } from 'lucide-react';
import type { DragEvent } from 'react';
import { DUE_TONE_CLASSES, RECURRENCE_LABELS, RECURRENCE_SHORT, dueInfo, reminderLabel } from './taskDates';
import { DuePicker } from './TaskPickers';

export const hasNotes = (item: TaskListItem) => {
    const html = (item.description as { html?: string } | null)?.html ?? '';
    return html.replace(/<[^>]*>/g, '').trim().length > 0;
};

export interface TaskRowHandlers {
    onToggle: (item: TaskListItem) => void;
    onOpen: (item: TaskListItem) => void;
    onUpdate: (item: TaskListItem, patch: Partial<TaskListItem>) => void;
    onDuplicate: (item: TaskListItem) => void;
    onDelete: (item: TaskListItem) => void;
}

export default function TaskRow({ item, members, canManage, handlers, drag }: {
    item: TaskListItem;
    members: User[];
    canManage: boolean;
    handlers: TaskRowHandlers;
    drag?: { onDragStart: (e: DragEvent) => void; onDragOver: (e: DragEvent) => void; onDrop: (e: DragEvent) => void; onDragEnd: () => void; over: 'above' | 'below' | null; dragging: boolean };
}) {
    const done = item.status === 'done';
    const due = dueInfo(item);
    const assignee = item.assignee ?? members.find((m) => m.id === item.assignee_id) ?? null;
    const reminder = item.due_date ? reminderLabel(item.reminder_minutes) : null;
    const notes = hasNotes(item);

    return (
        <div
            id={`task-${item.id}`}
            draggable={!!drag && canManage}
            onDragStart={drag?.onDragStart}
            onDragOver={drag?.onDragOver}
            onDrop={drag?.onDrop}
            onDragEnd={drag?.onDragEnd}
            className={cn(
                // Todoist-like: the checkbox sits on the page's left edge, the grip in the gutter beside it
                'group relative flex items-start gap-2.5 py-2.5',
                drag?.dragging && 'opacity-40',
                drag?.over === 'above' && 'before:absolute before:inset-x-0 before:-top-px before:h-0.5 before:rounded-full before:bg-primary',
                drag?.over === 'below' && 'after:absolute after:inset-x-0 after:-bottom-px after:h-0.5 after:rounded-full after:bg-primary',
            )}
        >
            {drag && canManage && (
                <span className="absolute -left-7 top-2 flex size-6 cursor-grab items-center justify-center rounded text-muted-foreground opacity-0 transition-opacity hover:bg-muted group-hover:opacity-100" aria-hidden>
                    <GripVertical className="size-4" />
                </span>
            )}

            <button
                type="button"
                onClick={() => handlers.onToggle(item)}
                disabled={!canManage}
                aria-label={done ? `Mark “${item.title}” as not done` : `Complete “${item.title}”`}
                className={cn(
                    'group/check mt-[1.5px] flex size-[18px] shrink-0 items-center justify-center rounded-full border-[1.5px] transition-colors disabled:cursor-default',
                    done
                        ? 'border-brand-green bg-brand-green text-white'
                        : due?.tone === 'overdue'
                            ? 'border-destructive bg-destructive/10 hover:bg-destructive/20'
                            : 'border-muted-foreground/60 hover:border-brand-green hover:bg-brand-green/10',
                )}
            >
                <Check className={cn('size-3 stroke-[3]', done ? 'opacity-100' : cn('opacity-0 group-hover/check:opacity-100', due?.tone === 'overdue' ? 'text-destructive' : 'text-brand-green'))} />
            </button>

            <button type="button" onClick={() => handlers.onOpen(item)} className="min-w-0 flex-1 text-left">
                <span className={cn('block break-words text-sm leading-[21px]', done && 'text-muted-foreground line-through decoration-muted-foreground/50')}>{item.title}</span>
                {(due || item.recurrence || reminder || notes) && (
                    <span className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs">
                        {due && (
                            <span className={cn('inline-flex items-center gap-1', DUE_TONE_CLASSES[due.tone])}>
                                <CalendarDays className="size-3" /> {due.label}
                            </span>
                        )}
                        {item.recurrence && (
                            <span className="inline-flex items-center gap-1 text-muted-foreground" title={RECURRENCE_LABELS[item.recurrence]}>
                                <Repeat className="size-3" /> {RECURRENCE_SHORT[item.recurrence]}
                            </span>
                        )}
                        {reminder && !done && (
                            <span className="inline-flex items-center gap-1 text-muted-foreground" title={`Reminder ${reminder}`}>
                                <Bell className="size-3" /> {reminder}
                            </span>
                        )}
                        {notes && <AlignLeft className="size-3 text-muted-foreground" aria-label="Has notes" />}
                    </span>
                )}
            </button>

            <div className="-my-0.5 flex shrink-0 items-center gap-0.5">
                {canManage && !done && (
                    <DuePicker date={item.due_date} time={item.due_time} onChange={(d, t) => handlers.onUpdate(item, { due_date: d, due_time: t, ...(d ? {} : { reminder_minutes: null, recurrence: null }) })}>
                        <button type="button" aria-label="Set due date" className="flex size-7 items-center justify-center rounded text-muted-foreground opacity-0 transition-opacity hover:bg-muted hover:text-foreground focus-visible:opacity-100 group-hover:opacity-100">
                            <CalendarDays className="size-4" />
                        </button>
                    </DuePicker>
                )}
                {canManage && (
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <button type="button" aria-label="More actions" className="flex size-7 items-center justify-center rounded text-muted-foreground opacity-0 transition-opacity hover:bg-muted hover:text-foreground focus-visible:opacity-100 group-hover:opacity-100 data-[state=open]:opacity-100">
                                <MoreHorizontal className="size-4" />
                            </button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="w-44">
                            <DropdownMenuItem onClick={() => handlers.onOpen(item)}><PanelRightOpen className="mr-2 size-4" /> Open details</DropdownMenuItem>
                            <DropdownMenuItem onClick={() => handlers.onDuplicate(item)}><Copy className="mr-2 size-4" /> Duplicate</DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem className="text-destructive focus:text-destructive" onClick={() => handlers.onDelete(item)}>
                                <Trash2 className="mr-2 size-4" /> Delete
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
                {assignee && <AssigneeAvatar user={assignee} size={24} className="ml-1.5" />}
            </div>
        </div>
    );
}
