import { KeyboardEvent, useMemo, useRef, useState } from 'react';
import { Textarea } from '@/components/ui/textarea';
import { printValue } from '@/lib/filters/print';
import { cn } from '@/lib/utils';
import type { FilterLanguage } from '@/types';

interface Props {
    value: string;
    onChange: (value: string) => void;
    /** Run the query (Enter, or Ctrl+Enter). */
    onRun: () => void;
    language: FilterLanguage;
    options: Record<string, string[]>;
    invalid?: boolean;
}

interface Suggestion {
    label: string;
    /** What is put in place of the word being typed. */
    insert: string;
    hint?: string;
}

const KEYWORDS: Suggestion[] = [
    { label: 'AND', insert: 'AND ' }, { label: 'OR', insert: 'OR ' }, { label: 'NOT', insert: 'NOT ' },
    { label: 'ORDER BY', insert: 'ORDER BY ' }, { label: 'IN', insert: 'IN (' }, { label: 'IS EMPTY', insert: 'IS EMPTY ' }, { label: 'IS NOT EMPTY', insert: 'IS NOT EMPTY ' },
];
// "<field> <operator> <start of a value>" at the very end of the text before the caret: the value is either
// an opened quote (anything inside) or a bare word without spaces — so only the condition being typed matches,
// not an earlier one ("status = Done AND ass" is about "ass", not about status)
const VALUE_CONTEXT = /([A-Za-z]+)\s*(?:!=|<=|>=|!~|=|<|>|~|\b(?:not\s+)?in\s*\((?:[^()]*,)?)\s*(?:"([^"]*)|([^\s"(),]*))$/i;
const WORD_CONTEXT = /(?:^|[\s(])([A-Za-z]+)$/;
const WORD_REST = /^[\p{L}\p{N}_.@-]*/u;

/**
 * The text view of a filter (v1.56.0): a query in the filter language, with suggestions for the word being
 * typed — field names and keywords, or the names a field can have (statuses, people, labels …) after an operator.
 */
export function QueryInput({ value, onChange, onRun, language, options, invalid }: Props) {
    const input = useRef<HTMLTextAreaElement>(null);
    const [caret, setCaret] = useState(value.length);
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);

    const context = useMemo(() => {
        const before = value.slice(0, caret);
        // the word under the caret reaches to its end: accepting replaces all of it, not only what is left of the caret
        const end = caret + (WORD_REST.exec(value.slice(caret))?.[0].length ?? 0);
        const inValue = VALUE_CONTEXT.exec(before);
        if (inValue) {
            const field = language.fields.find((f) => f.key.toLowerCase() === inValue[1].toLowerCase());
            if (field) {
                const quoted = inValue[2] !== undefined;
                const prefix = quoted ? inValue[2] : inValue[3] ?? '';
                const start = before.length - prefix.length - (quoted ? 1 : 0);
                const functions = language.functions.filter((f) => f.types.includes(field.type)).map((f): Suggestion => ({ label: f.label, insert: f.label + ' ', hint: f.help }));
                // written as the server's parser reads a value of this field (7d stays bare for a date, a name with
                // a space or a keyword is quoted)
                const names = (field.type === 'date' || field.type === 'datetime' ? ['7d', '-7d', '-30d'] : options[field.type] ?? [])
                    .map((name): Suggestion => ({ label: name, insert: printValue(name, field.type, language) + ' ' }));
                const needle = prefix.toLowerCase();
                const items = [...functions, ...names].filter((s) => s.label.toLowerCase().includes(needle) && s.label.toLowerCase() !== needle).slice(0, 8);
                if (items.length > 0 || quoted) return { start, end: quoted ? caret : end, items };
            }
        }
        const word = WORD_CONTEXT.exec(before);
        if (word) {
            const needle = word[1].toLowerCase();
            const fields = language.fields.map((f): Suggestion => ({ label: f.key, insert: f.key + ' ', hint: f.label }));
            return { start: before.length - word[1].length, end, items: [...fields, ...KEYWORDS].filter((s) => s.label.toLowerCase().startsWith(needle) && s.label.toLowerCase() !== needle).slice(0, 8) };
        }
        return { start: caret, end: caret, items: [] as Suggestion[] };
    }, [value, caret, language, options]);

    const shown = open && context.items.length > 0;

    const accept = (suggestion: Suggestion) => {
        const next = value.slice(0, context.start) + suggestion.insert + value.slice(context.end).replace(/^ /, '');
        const position = context.start + suggestion.insert.length;
        onChange(next);
        setCaret(position);
        setOpen(false);
        requestAnimationFrame(() => {
            input.current?.focus();
            input.current?.setSelectionRange(position, position);
        });
    };

    const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        // Enter that finishes typing a character with an input method (Japanese, Chinese …) is not ours
        if (event.nativeEvent.isComposing || event.keyCode === 229) return;
        if (shown && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            setActive((index) => (index + (event.key === 'ArrowDown' ? 1 : -1) + context.items.length) % context.items.length);
        } else if (shown && (event.key === 'Tab' || (event.key === 'Enter' && !event.ctrlKey && !event.metaKey))) {
            event.preventDefault();
            accept(context.items[Math.min(active, context.items.length - 1)]);
        } else if (event.key === 'Escape' && shown) {
            event.preventDefault();
            setOpen(false);
        } else if (event.key === 'Enter') {
            event.preventDefault();
            onRun();
        }
    };

    return (
        <div className="relative">
            <Textarea
                ref={input}
                rows={2}
                spellCheck={false}
                autoCapitalize="off"
                autoCorrect="off"
                aria-label="Filter query"
                aria-invalid={invalid || undefined}
                aria-autocomplete="list"
                aria-expanded={shown}
                aria-controls="filter-suggestions"
                aria-activedescendant={shown ? `filter-suggestion-${Math.min(active, context.items.length - 1)}` : undefined}
                role="combobox"
                placeholder="assignee = me() AND statusCategory != done ORDER BY due"
                className={cn('resize-y font-mono text-[13px] leading-relaxed', invalid && 'border-destructive')}
                value={value}
                onChange={(e) => { onChange(e.target.value); setCaret(e.target.selectionStart ?? e.target.value.length); setOpen(true); setActive(0); }}
                onSelect={(e) => setCaret(e.currentTarget.selectionStart ?? 0)}
                onKeyDown={onKeyDown}
                onBlur={() => window.setTimeout(() => setOpen(false), 150)}
            />
            {shown && (
                <ul id="filter-suggestions" role="listbox" aria-label="Suggestions" className="absolute left-0 top-full z-20 mt-1 max-h-64 w-72 overflow-auto rounded-md border border-border bg-popover p-1 shadow-md">
                    {context.items.map((suggestion, index) => (
                        <li key={suggestion.label} id={`filter-suggestion-${index}`} role="option" aria-selected={index === active}>
                            <button
                                type="button"
                                // mousedown: before the textarea loses focus
                                onMouseDown={(e) => { e.preventDefault(); accept(suggestion); }}
                                className={cn('flex w-full items-center justify-between gap-3 rounded px-2 py-1.5 text-left text-sm', index === active ? 'bg-accent text-accent-foreground' : 'hover:bg-accent/60')}
                            >
                                <span className="truncate font-mono text-[13px]">{suggestion.label}</span>
                                {suggestion.hint && <span className="shrink-0 text-xs text-muted-foreground">{suggestion.hint}</span>}
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
