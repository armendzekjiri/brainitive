import { FormEvent, useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import type { DashboardCatalogEntry, DashboardSettingField, DashboardSettingValue, DashboardWidget, DashboardWidgetHeight } from '@/types';

export interface DashboardChoices {
    projects: { value: number; label: string }[];
    boards: { value: number; label: string }[];
    filters: { value: string; label: string }[];
}

interface Props {
    widget: DashboardWidget | null;
    entry: DashboardCatalogEntry | null;
    choices: DashboardChoices;
    onClose: () => void;
    /** Saves; resolves to whether it worked. The dialog closes only then. */
    onSave: (widget: DashboardWidget) => Promise<boolean>;
}

/** Widths offered by name; any width from 3 to 12 columns can be set by dragging a widget's right edge. */
export const WIDTHS: { cols: number; label: string }[] = [
    { cols: 3, label: 'A quarter' }, { cols: 4, label: 'A third' }, { cols: 6, label: 'Half' }, { cols: 8, label: 'Two thirds' }, { cols: 9, label: 'Three quarters' }, { cols: 12, label: 'Full width' },
];

export const HEIGHT_LABELS: Record<DashboardWidgetHeight, string> = { auto: 'As tall as its content', sm: 'Short', md: 'Medium', lg: 'Tall' };
const NONE = '__none';

/** A widget's settings (v1.56.0): its own title, its width, and the fields its catalog entry asks for. */
export function WidgetSettingsDialog({ widget, entry, choices, onClose, onSave }: Props) {
    const [title, setTitle] = useState('');
    const [cols, setCols] = useState(6);
    const [height, setHeight] = useState<DashboardWidgetHeight>('auto');
    const [settings, setSettings] = useState<Record<string, DashboardSettingValue>>({});
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (!widget) return;
        setTitle(widget.title ?? '');
        setCols(widget.cols);
        setHeight(widget.height);
        setSettings(widget.settings);
    }, [widget]);

    if (!widget || !entry) return null;

    const set = (name: string, value: DashboardSettingValue) => setSettings((current) => ({ ...current, [name]: value }));
    const submit = async (e: FormEvent) => {
        e.preventDefault();
        if (saving) return;
        setSaving(true);
        try {
            await onSave({ ...widget, title: title.trim() === '' ? null : title.trim(), cols, height, settings });
        } finally {
            setSaving(false);
        }
    };

    const picker = (field: DashboardSettingField, options: { value: string | number; label: string }[], placeholder: string) => (
        <Select value={settings[field.name] === null || settings[field.name] === undefined ? NONE : String(settings[field.name])} onValueChange={(value) => set(field.name, value === NONE ? null : field.type === 'filter' ? value : Number(value))}>
            <SelectTrigger id={`setting-${field.name}`}><SelectValue placeholder={placeholder} /></SelectTrigger>
            <SelectContent>
                {(field.optional || settings[field.name] === null || settings[field.name] === undefined) && <SelectItem value={NONE}>{field.empty ?? placeholder}</SelectItem>}
                {options.map((option) => <SelectItem key={option.value} value={String(option.value)}>{option.label}</SelectItem>)}
            </SelectContent>
        </Select>
    );

    return (
        <Dialog open onOpenChange={(open) => { if (!open && !saving) onClose(); }}>
            <DialogContent className="overflow-y-auto sm:max-w-md" style={{ maxHeight: '90vh' }}>
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>{entry.title}</DialogTitle>
                        <DialogDescription>{entry.description}</DialogDescription>
                    </DialogHeader>

                    <div className="space-y-1.5">
                        <Label htmlFor="widget-title">Title <span className="font-normal text-muted-foreground">(optional)</span></Label>
                        <Input id="widget-title" value={title} onChange={(e) => setTitle(e.target.value)} placeholder={entry.title} maxLength={80} />
                    </div>

                    {entry.settings.map((field) => (
                        <div key={field.name} className="space-y-1.5">
                            <Label htmlFor={`setting-${field.name}`}>{field.label}</Label>
                            {field.type === 'project' && picker(field, choices.projects, 'Choose a project')}
                            {field.type === 'board' && picker(field, choices.boards, 'Choose a board')}
                            {field.type === 'filter' && picker(field, choices.filters, 'Choose a filter')}
                            {field.type === 'select' && (
                                <Select value={String(settings[field.name] ?? field.default ?? '')} onValueChange={(value) => set(field.name, value)}>
                                    <SelectTrigger id={`setting-${field.name}`}><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        {Object.entries(field.options ?? {}).map(([value, label]) => <SelectItem key={value} value={value}>{label}</SelectItem>)}
                                    </SelectContent>
                                </Select>
                            )}
                            {field.type === 'number' && (
                                <Input
                                    id={`setting-${field.name}`} type="number" min={field.min} max={field.max} className="w-28"
                                    value={settings[field.name] ?? field.default ?? ''}
                                    onChange={(e) => set(field.name, e.target.value === '' ? null : Number(e.target.value))}
                                />
                            )}
                            {field.type === 'text' && <Input id={`setting-${field.name}`} value={String(settings[field.name] ?? '')} maxLength={field.max} onChange={(e) => set(field.name, e.target.value)} />}
                            {field.type === 'textarea' && <Textarea id={`setting-${field.name}`} rows={5} value={String(settings[field.name] ?? '')} maxLength={field.max} onChange={(e) => set(field.name, e.target.value)} />}
                            {field.help && <p className="text-[13px] text-muted-foreground">{field.help}</p>}
                        </div>
                    ))}

                    <div className="grid grid-cols-2 gap-3">
                        <div className="space-y-1.5">
                            <Label htmlFor="widget-width">Width</Label>
                            <Select value={String(cols)} onValueChange={(value) => setCols(Number(value))}>
                                <SelectTrigger id="widget-width"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    {WIDTHS.map((width) => <SelectItem key={width.cols} value={String(width.cols)}>{width.label}</SelectItem>)}
                                    {!WIDTHS.some((width) => width.cols === cols) && <SelectItem value={String(cols)}>{cols} of 12 columns</SelectItem>}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="widget-height">Height</Label>
                            <Select value={height} onValueChange={(value) => setHeight(value as DashboardWidgetHeight)}>
                                <SelectTrigger id="widget-height"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    {(Object.keys(HEIGHT_LABELS) as DashboardWidgetHeight[]).map((key) => <SelectItem key={key} value={key}>{HEIGHT_LABELS[key]}</SelectItem>)}
                                </SelectContent>
                            </Select>
                        </div>
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose} disabled={saving}>Cancel</Button>
                        <Button type="submit" disabled={saving}>{saving ? 'Saving…' : 'Save'}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
