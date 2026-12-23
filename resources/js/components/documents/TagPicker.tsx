import { KeyboardEvent, useEffect, useRef, useState } from 'react';
import { Input } from '@/components/ui/input';
import type { DocumentTagSummary } from '@/types';
import { TagChip } from './shared';

interface Props {
    /** The document's tags. */
    value: Pick<DocumentTagSummary, 'name' | 'slug' | 'color'>[];
    /** Every tag of the workspace (suggestions). */
    known: Pick<DocumentTagSummary, 'name' | 'slug' | 'color'>[];
    /** The new full list of tag names. */
    onChange: (names: string[]) => void;
    disabled?: boolean;
}

const NEW_COLOR = '#64748B';

/** A document's tags: remove with ×, add by typing (Enter) or picking a suggestion. New names create a tag. */
export function TagPicker({ value, known, onChange, disabled }: Props) {
    const [draft, setDraft] = useState('');
    // The list as the user left it: a second change must build on the first even while that one is still being
    // saved (the `value` prop only follows when the server answered). Reseeded whenever the server's tags change.
    const served = value.map((tag) => tag.name).join('\n');
    const [names, setNames] = useState<string[]>(() => value.map((tag) => tag.name));
    const latest = useRef(names);
    useEffect(() => {
        latest.current = served === '' ? [] : served.split('\n');
        setNames(latest.current);
    }, [served]);
    const commit = (next: string[]) => {
        latest.current = next;
        setNames(next);
        onChange(next);
    };
    const has = (name: string) => latest.current.some((n) => n.toLowerCase() === name.toLowerCase());
    const shown = names.map((name) => value.find((tag) => tag.name === name) ?? known.find((tag) => tag.name.toLowerCase() === name.toLowerCase()) ?? { name, slug: `new-${name}`, color: NEW_COLOR });
    const needle = draft.trim().toLowerCase();
    const suggestions = known.filter((tag) => !has(tag.name) && (needle === '' || tag.name.toLowerCase().includes(needle))).slice(0, 8);

    const add = (name: string) => {
        const clean = name.trim().replace(/\s+/g, ' ');
        setDraft('');
        if (clean === '' || has(clean)) return;
        commit([...latest.current, clean]);
    };
    const remove = (name: string) => commit(latest.current.filter((n) => n !== name));

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'Enter' || event.key === ',') {
            event.preventDefault();
            add(draft);
        } else if (event.key === 'Backspace' && !event.repeat && draft === '' && latest.current.length > 0) {
            // one press, one tag: a held key must not empty the list
            commit(latest.current.slice(0, -1));
        }
    };

    return (
        <div className="space-y-2">
            {shown.length > 0 && (
                <ul className="flex flex-wrap gap-1.5" aria-label="Tags of this document">
                    {shown.map((tag) => (
                        <li key={tag.slug}>
                            <TagChip tag={tag} onRemove={disabled ? undefined : () => remove(tag.name)} />
                        </li>
                    ))}
                </ul>
            )}
            {!disabled && (
                <>
                    <Input
                        aria-label="Add a tag"
                        placeholder="Add a tag…"
                        value={draft}
                        maxLength={60}
                        onChange={(e) => setDraft(e.target.value)}
                        onKeyDown={onKeyDown}
                        className="h-8"
                    />
                    {(suggestions.length > 0 || (needle !== '' && !known.some((tag) => tag.name.toLowerCase() === needle) && !has(draft.trim()))) && (
                        <ul className="flex flex-wrap gap-1.5" aria-label="Tag suggestions">
                            {suggestions.map((tag) => (
                                <li key={tag.slug}>
                                    <button type="button" onClick={() => add(tag.name)} className="rounded-full opacity-80 transition hover:opacity-100" aria-label={`Add tag ${tag.name}`}>
                                        <TagChip tag={tag} />
                                    </button>
                                </li>
                            ))}
                            {needle !== '' && !known.some((tag) => tag.name.toLowerCase() === needle) && !has(draft.trim()) && (
                                <li>
                                    <button type="button" onClick={() => add(draft)} className="rounded-full" aria-label={`Create tag ${draft.trim()}`}>
                                        <TagChip tag={{ name: `+ ${draft.trim()}`, color: NEW_COLOR }} />
                                    </button>
                                </li>
                            )}
                        </ul>
                    )}
                </>
            )}
            {disabled && shown.length === 0 && <p className="text-sm text-muted-foreground">No tags</p>}
        </div>
    );
}
