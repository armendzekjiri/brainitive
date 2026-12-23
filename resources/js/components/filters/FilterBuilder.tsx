import { useEffect, useState } from 'react';
import { Plus, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { OP_LABELS, isList, needsValue } from '@/lib/filters/print';
import type { FilterBuilderState, FilterLanguage, FilterOp } from '@/types';

interface Props {
    state: FilterBuilderState;
    onChange: (state: FilterBuilderState) => void;
    language: FilterLanguage;
    /** Names per field type (statuses, people, labels …) offered as suggestions. */
    options: Record<string, string[]>;
}

/** Spans offered for dates, next to the date functions of the language. */
const DATE_SPANS = ['7d', '-7d', '-30d'];
const NO_ORDER = '__none';

/** "a, "Smith, John", b" → its values: commas split, except inside double quotes. */
function splitList(text: string): string[] {
    const values: string[] = [];
    let current = '';
    let quoted = false;
    for (const char of text) {
        if (char === '"') quoted = !quoted;
        else if (char === ',' && !quoted) { values.push(current.trim()); current = ''; } else current += char;
    }
    values.push(current.trim());
    return values.filter((value) => value !== '');
}

const joinList = (values: string[]) => values.map((value) => (value.includes(',') ? `"${value}"` : value)).join(', ');

/**
 * The value box of "is any of": the text stays as it is typed (a comma can be deleted again, the caret does not
 * jump); it is read into values on every change. It only takes the values over from outside when they are not
 * what its own text already says.
 */
function ListInput({ values, onChange, ...props }: { values: string[]; onChange: (values: string[]) => void } & Omit<React.ComponentProps<typeof Input>, 'value' | 'onChange'>) {
    const [text, setText] = useState(() => joinList(values));
    const key = values.join('\u0000');
    useEffect(() => {
        setText((current) => (splitList(current).join('\u0000') === key ? current : joinList(values)));
        // only when the values change from outside
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key]);
    return <Input {...props} value={text} onChange={(e) => { setText(e.target.value); onChange(splitList(e.target.value)); }} />;
}

/**
 * The basic view of a filter (v1.56.0): one row per condition — field, how it compares, value — joined by
 * "all" or "any", plus one sort order. It edits the same query the text view shows.
 */
export function FilterBuilder({ state, onChange, language, options }: Props) {
    const field = (key: string) => language.fields.find((f) => f.key === key) ?? language.fields[0];
    const setClause = (index: number, change: Partial<FilterBuilderState['clauses'][number]>) =>
        onChange({ ...state, clauses: state.clauses.map((clause, i) => (i === index ? { ...clause, ...change } : clause)) });

    const suggestions = (type: string): string[] => {
        const functions = language.functions.filter((f) => f.types.includes(type as never)).map((f) => f.label);
        if (type === 'date' || type === 'datetime') return [...functions, ...DATE_SPANS];
        return [...functions, ...(options[type] ?? [])];
    };

    const order = state.order[0];

    return (
        <div className="space-y-3">
            {state.clauses.length > 1 && (
                <p className="flex items-center gap-2 text-sm text-muted-foreground">
                    Find issues that match
                    <Select value={state.match} onValueChange={(match) => onChange({ ...state, match: match as 'all' | 'any' })}>
                        <SelectTrigger aria-label="Match" className="h-8 w-24"><SelectValue /></SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">all</SelectItem>
                            <SelectItem value="any">any</SelectItem>
                        </SelectContent>
                    </Select>
                    of these:
                </p>
            )}

            <ul className="space-y-2" aria-label="Conditions">
                {state.clauses.map((clause, index) => {
                    const definition = field(clause.field);
                    const listId = `filter-values-${index}`;
                    const hints = suggestions(definition.type);
                    return (
                        <li key={index} className="flex flex-wrap items-center gap-2">
                            <Select
                                value={clause.field}
                                onValueChange={(key) => {
                                    const next = field(key);
                                    // another kind of field starts with its own first comparison (a text field with "contains", not "is")
                                    const same = next.type === definition.type;
                                    setClause(index, { field: key, op: same && next.ops.includes(clause.op) ? clause.op : next.ops[0], values: same ? clause.values : [] });
                                }}
                            >
                                <SelectTrigger aria-label={`Field of condition ${index + 1}`} className="h-9 w-44"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    {language.fields.map((f) => <SelectItem key={f.key} value={f.key}>{f.label}</SelectItem>)}
                                </SelectContent>
                            </Select>
                            <Select value={clause.op} onValueChange={(op) => setClause(index, { op: op as FilterOp })}>
                                <SelectTrigger aria-label={`Comparison of condition ${index + 1}`} className="h-9 w-44"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    {definition.ops.map((op) => <SelectItem key={op} value={op}>{OP_LABELS[op]}</SelectItem>)}
                                </SelectContent>
                            </Select>
                            {needsValue(clause.op) && (
                                <>
                                    {isList(clause.op) ? (
                                        <ListInput
                                            aria-label={`Value of condition ${index + 1}`}
                                            className="h-9 min-w-[12rem] flex-1"
                                            placeholder="One, another, …"
                                            values={clause.values}
                                            onChange={(values) => setClause(index, { values })}
                                        />
                                    ) : (
                                        <Input
                                            aria-label={`Value of condition ${index + 1}`}
                                            className="h-9 min-w-[12rem] flex-1"
                                            list={hints.length > 0 ? listId : undefined}
                                            inputMode={definition.type === 'number' ? 'decimal' : undefined}
                                            placeholder={definition.type === 'date' || definition.type === 'datetime' ? '2026-12-31, 7d or today()' : 'Value'}
                                            value={clause.values[0] ?? ''}
                                            onChange={(e) => setClause(index, { values: [e.target.value] })}
                                        />
                                    )}
                                    {hints.length > 0 && <datalist id={listId}>{hints.map((hint) => <option key={hint} value={hint} />)}</datalist>}
                                </>
                            )}
                            <Button type="button" variant="ghost" size="icon" className="size-9 text-muted-foreground" aria-label={`Remove condition ${index + 1}`} onClick={() => onChange({ ...state, clauses: state.clauses.filter((_, i) => i !== index) })}>
                                <X className="size-4" />
                            </Button>
                        </li>
                    );
                })}
            </ul>

            <div className="flex flex-wrap items-center gap-x-6 gap-y-2">
                <Button type="button" variant="outline" size="sm" className="h-8 gap-1.5" onClick={() => onChange({ ...state, clauses: [...state.clauses, { field: 'assignee', op: '=', values: ['me()'] }] })}>
                    <Plus className="size-3.5" />
                    Add a condition
                </Button>
                <span className="flex items-center gap-2 text-sm text-muted-foreground">
                    Sort by
                    <Select value={order?.field ?? NO_ORDER} onValueChange={(key) => onChange({ ...state, order: key === NO_ORDER ? [] : [{ field: key, dir: order?.dir ?? 'asc' }, ...state.order.slice(1).filter((o) => o.field !== key)] })}>
                        <SelectTrigger aria-label="Sort by" className="h-8 w-40"><SelectValue /></SelectTrigger>
                        <SelectContent>
                            <SelectItem value={NO_ORDER}>Last updated</SelectItem>
                            {language.fields.filter((f) => f.sortable).map((f) => <SelectItem key={f.key} value={f.key}>{f.label}</SelectItem>)}
                        </SelectContent>
                    </Select>
                    {order && (
                        <Select value={order.dir} onValueChange={(dir) => onChange({ ...state, order: [{ field: order.field, dir: dir as 'asc' | 'desc' }, ...state.order.slice(1)] })}>
                            <SelectTrigger aria-label="Direction" className="h-8 w-36"><SelectValue /></SelectTrigger>
                            <SelectContent>
                                <SelectItem value="asc">Ascending</SelectItem>
                                <SelectItem value="desc">Descending</SelectItem>
                            </SelectContent>
                        </Select>
                    )}
                </span>
            </div>
        </div>
    );
}
