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

const DATE_HINTS = ['today()', '7d', '-7d', '-30d', 'startOfWeek()', 'endOfWeek()', 'startOfMonth()', 'endOfMonth()'];
const NO_ORDER = '__none';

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
        if (type === 'date' || type === 'datetime') return DATE_HINTS;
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
                                    <Input
                                        aria-label={`Value of condition ${index + 1}`}
                                        className="h-9 min-w-[12rem] flex-1"
                                        list={hints.length > 0 ? listId : undefined}
                                        inputMode={definition.type === 'number' ? 'decimal' : undefined}
                                        placeholder={isList(clause.op) ? 'One, another, …' : definition.type === 'date' || definition.type === 'datetime' ? '2026-12-31, 7d or today()' : 'Value'}
                                        value={isList(clause.op) ? clause.values.join(', ') : clause.values[0] ?? ''}
                                        onChange={(e) => setClause(index, { values: isList(clause.op) ? e.target.value.split(',').map((v) => v.trimStart()) : [e.target.value] })}
                                    />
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
                    <Select value={order?.field ?? NO_ORDER} onValueChange={(key) => onChange({ ...state, order: key === NO_ORDER ? [] : [{ field: key, dir: order?.dir ?? 'asc' }] })}>
                        <SelectTrigger aria-label="Sort by" className="h-8 w-40"><SelectValue /></SelectTrigger>
                        <SelectContent>
                            <SelectItem value={NO_ORDER}>Last updated</SelectItem>
                            {language.fields.filter((f) => f.sortable).map((f) => <SelectItem key={f.key} value={f.key}>{f.label}</SelectItem>)}
                        </SelectContent>
                    </Select>
                    {order && (
                        <Select value={order.dir} onValueChange={(dir) => onChange({ ...state, order: [{ field: order.field, dir: dir as 'asc' | 'desc' }] })}>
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
