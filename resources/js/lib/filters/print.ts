import type { FilterBuilderState, FilterLanguage, FilterOp } from '@/types';

/*
 * Filters (v1.56.0): the builder's rows written as a query in the filter language. Only writing happens in the
 * browser; reading (and every check) is the server's FilterParser, which sends the rows back for a query the
 * builder can show. Keep the quoting rule in step with App\Support\Filters\FilterPrinter::text().
 */

const KEYWORDS = ['and', 'or', 'not', 'in', 'is', 'empty', 'null', 'order', 'by', 'asc', 'desc'];
const PLAIN_WORD = /^[\p{L}_][\p{L}\p{N}_.@-]*$/u;
const SPAN = /^[+-]?\d{1,4}[hdwmy]$/i;
const DAY = /^\d{4}-\d{2}-\d{2}$/;
const NUMBER = /^-?\d+(\.\d+)?$/;
const CALL = /^([A-Za-z]+)\(\)$/;

export function quote(text: string): string {
    return `"${text.replace(/\\/g, '\\\\').replace(/"/g, '\\"')}"`;
}

/** One value as the language reads it for a field of this type. */
export function printValue(raw: string, fieldType: string, language: FilterLanguage): string {
    const value = raw.trim();
    const call = CALL.exec(value);
    if (call && language.functions.some((f) => f.key === call[1].toLowerCase() && f.types.includes(fieldType as never))) {
        return language.functions.find((f) => f.key === call[1].toLowerCase())!.label;
    }
    if (fieldType === 'date' || fieldType === 'datetime') {
        // a day, a span like -7d, or whatever was typed (the server then says what is wrong with it)
        return DAY.test(value) || SPAN.test(value) ? value : value === '' ? '""' : quote(value);
    }
    if (fieldType === 'number') return NUMBER.test(value) ? value : quote(value);
    return PLAIN_WORD.test(value) && !KEYWORDS.includes(value.toLowerCase()) && !SPAN.test(value) ? value : quote(value);
}

export function needsValue(op: FilterOp): boolean {
    return op !== 'empty' && op !== 'not empty';
}

export function isList(op: FilterOp): boolean {
    return op === 'in' || op === 'not in';
}

/** The builder's rows as text. Rows without a value yet are left out, so a half-filled row is no error. */
export function printQuery(state: FilterBuilderState, language: FilterLanguage): string {
    const typeOf = (field: string) => language.fields.find((f) => f.key === field)?.type ?? 'text';
    const clauses = state.clauses.flatMap((clause) => {
        const type = typeOf(clause.field);
        if (clause.op === 'empty') return [`${clause.field} IS EMPTY`];
        if (clause.op === 'not empty') return [`${clause.field} IS NOT EMPTY`];
        const values = clause.values.map((v) => v.trim()).filter((v) => v !== '');
        if (values.length === 0) return [];
        if (isList(clause.op)) return [`${clause.field} ${clause.op === 'in' ? 'IN' : 'NOT IN'} (${values.map((v) => printValue(v, type, language)).join(', ')})`];
        return [`${clause.field} ${clause.op} ${printValue(values[0], type, language)}`];
    });
    const where = clauses.join(state.match === 'all' ? ' AND ' : ' OR ');
    const order = state.order.length > 0 ? `ORDER BY ${state.order.map((o) => o.field + (o.dir === 'desc' ? ' DESC' : '')).join(', ')}` : '';
    return [where, order].filter(Boolean).join(' ');
}

export const OP_LABELS: Record<FilterOp, string> = {
    '=': 'is',
    '!=': 'is not',
    '<': 'before / less than',
    '<=': 'up to',
    '>': 'after / more than',
    '>=': 'from',
    '~': 'contains',
    '!~': 'does not contain',
    in: 'is any of',
    'not in': 'is none of',
    empty: 'is empty',
    'not empty': 'is not empty',
};
