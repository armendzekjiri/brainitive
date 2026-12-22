import { AssigneeAvatar } from '@/components/board/ItemPrimitives';
import { Button } from '@/components/ui/button';
import type { TaskListItem, User } from '@/types';
import { router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useRef, useState, type FormEvent } from 'react';
import { toast } from 'sonner';
import { DUE_TONE_CLASSES, RECURRENCE_LABELS, dueInfo, reminderLabel, type Recurrence } from './taskDates';
import { AssigneePicker, DuePicker, PickerChip, PickerIcons, ReminderPicker, RepeatPicker } from './TaskPickers';

const EMPTY = { title: '', due_date: null as string | null, due_time: null as string | null, assignee_id: null as number | null, recurrence: null as Recurrence | null, reminder_minutes: null as number | null };

/** "Add task" row that opens into a composer: Enter adds and stays open for the next one. */
export default function TaskComposer({ storeUrl, members }: { storeUrl: string; members: User[] }) {
    const [open, setOpen] = useState(false);
    const [draft, setDraft] = useState(EMPTY);
    const [saving, setSaving] = useState(false);
    const input = useRef<HTMLInputElement>(null);
    const set = (patch: Partial<typeof EMPTY>) => setDraft((d) => ({ ...d, ...patch }));

    const submit = (e?: FormEvent) => {
        e?.preventDefault();
        if (!draft.title.trim() || saving) return;
        setSaving(true);
        router.post(storeUrl, { ...draft, title: draft.title.trim() }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                setDraft(EMPTY);
                input.current?.focus();
            },
            onError: (errors) => toast.error(Object.values(errors)[0] ?? 'Could not add the task.'),
            onFinish: () => setSaving(false),
        });
    };

    if (!open) {
        return (
            <button
                type="button"
                onClick={() => setOpen(true)}
                className="group flex w-full items-center gap-2.5 py-2.5 text-sm text-muted-foreground transition-colors hover:text-primary"
            >
                <span className="flex size-[18px] items-center justify-center rounded-full text-primary transition-colors group-hover:bg-primary group-hover:text-primary-foreground">
                    <Plus className="size-4" />
                </span>
                Add task
            </button>
        );
    }

    const due = dueInfo({ due_date: draft.due_date, due_time: draft.due_time, status: 'todo' } as TaskListItem);
    const assignee = members.find((m) => m.id === draft.assignee_id);

    return (
        <form
            onSubmit={submit}
            onKeyDown={(e) => { if (e.key === 'Escape') { setOpen(false); setDraft(EMPTY); } }}
            // Todoist-like composer: one box, the name written straight into it, a hairline above the buttons
            className="mt-2 rounded-[10px] border border-border bg-card transition-colors focus-within:border-foreground/40"
        >
            <div className="px-3 pb-2.5 pt-3">
            <input
                ref={input}
                autoFocus
                value={draft.title}
                onChange={(e) => set({ title: e.target.value })}
                placeholder="Task name"
                aria-label="Task name"
                maxLength={500}
                // a bare field: the box around the composer is the input's frame (no border, no focus ring of its own)
                className="block w-full border-0 bg-transparent p-0 text-sm font-semibold leading-[21px] shadow-none outline-none ring-0 placeholder:text-muted-foreground/70 focus:border-0 focus:outline-none focus:ring-0"
            />
            <div className="mt-2.5 flex flex-wrap items-center gap-1.5">
                <DuePicker date={draft.due_date} time={draft.due_time} onChange={(d, t) => set({ due_date: d, due_time: t, ...(d ? {} : { reminder_minutes: null, recurrence: null }) })}>
                    <PickerChip icon={<PickerIcons.due className="size-3.5" />} active={!!due} tone={due ? DUE_TONE_CLASSES[due.tone] : undefined}>
                        {due?.label ?? 'Date'}
                    </PickerChip>
                </DuePicker>
                <AssigneePicker value={draft.assignee_id} members={members} onChange={(id) => set({ assignee_id: id })}>
                    <PickerChip icon={assignee ? <AssigneeAvatar user={assignee} size={16} /> : <PickerIcons.assignee className="size-3.5" />} active={!!assignee}>
                        {assignee?.name ?? 'Assignee'}
                    </PickerChip>
                </AssigneePicker>
                <RepeatPicker value={draft.recurrence} hasDueDate={!!draft.due_date} onChange={(r) => set({ recurrence: r })}>
                    <PickerChip icon={<PickerIcons.repeat className="size-3.5" />} active={!!draft.recurrence}>
                        {draft.recurrence ? RECURRENCE_LABELS[draft.recurrence] : 'Repeat'}
                    </PickerChip>
                </RepeatPicker>
                <ReminderPicker value={draft.reminder_minutes} hasDueDate={!!draft.due_date} onChange={(m) => set({ reminder_minutes: m })}>
                    <PickerChip icon={<PickerIcons.reminder className="size-3.5" />} active={draft.reminder_minutes != null}>
                        {reminderLabel(draft.reminder_minutes) ?? 'Reminder'}
                    </PickerChip>
                </ReminderPicker>
            </div>
            </div>
            <div className="flex items-center gap-2 border-t border-border/70 px-3 py-2">
                <span className="mr-auto hidden text-xs text-muted-foreground sm:block">
                    <kbd className="font-sans font-medium">Enter</kbd> adds the task · <kbd className="font-sans font-medium">Esc</kbd> closes
                </span>
                <Button type="button" size="sm" variant="secondary" className="ml-auto h-8 px-3 text-[13px] font-semibold sm:ml-0" onClick={() => { setOpen(false); setDraft(EMPTY); }}>
                    Cancel
                </Button>
                <Button type="submit" size="sm" className="h-8 px-3 text-[13px] font-semibold" disabled={!draft.title.trim() || saving}>
                    Add task
                </Button>
            </div>
        </form>
    );
}
