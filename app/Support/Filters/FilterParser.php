<?php

namespace App\Support\Filters;

/**
 * Reads a filter query (v1.56.0) into a FilterQuery:
 *
 *   assignee = me() AND statusCategory != done AND due <= 7d ORDER BY priority DESC, updated
 *
 * Grammar (keywords in any case; AND binds tighter than OR; NOT tighter than AND):
 *   query  := [expr] [ORDER BY field [ASC|DESC] {, field [ASC|DESC]}]
 *   expr   := clause | expr AND expr | expr OR expr | NOT expr | ( expr )
 *   clause := field (= | != | < | <= | > | >= | ~ | !~) value
 *           | field [NOT] IN ( value {, value} ) | field IS [NOT] EMPTY
 *   value  := "text" | word | 12.5 | 2026-12-31 | -7d | 2w | function()
 *
 * Every error is a FilterSyntaxError with the position it was found at. Whether a *name* exists (a project,
 * a person) is not the parser's business: FilterCompiler resolves names and reports the unknown ones.
 */
final class FilterParser
{
    public const MAX_LENGTH = 2000;

    public const MAX_CLAUSES = 40;

    private const MAX_DEPTH = 12;

    private const KEYWORDS = ['and', 'or', 'not', 'in', 'is', 'empty', 'null', 'order', 'by', 'asc', 'desc'];

    /** @var list<array{t: string, v: mixed, p: int, unit?: string}> */
    private array $tokens = [];

    private int $at = 0;

    private int $clauses = 0;

    private function __construct(private readonly int $end) {}

    public static function parse(?string $text): FilterQuery
    {
        $text = (string) $text;
        if (mb_strlen($text) > self::MAX_LENGTH) {
            throw new FilterSyntaxError('The query is too long (at most '.self::MAX_LENGTH.' characters).', self::MAX_LENGTH);
        }
        $parser = new self(mb_strlen($text));
        $parser->tokens = self::tokens($text);

        $where = null;
        if ($parser->peek() !== null && ! $parser->isKeyword('order')) {
            $where = $parser->orExpr(0);
        }
        $order = $parser->isKeyword('order') ? $parser->order() : [];
        if (($extra = $parser->peek()) !== null) {
            throw new FilterSyntaxError($extra['t'] === ')' ? 'This closing bracket has no opening one.' : 'Expected AND, OR or ORDER BY here.', $extra['p']);
        }

        return new FilterQuery($where, $order);
    }

    // ── expressions ────────────────────────────────────────────────────────

    private function orExpr(int $depth): array
    {
        $items = [$this->andExpr($depth)];
        while ($this->isKeyword('or')) {
            $this->at++;
            $items[] = $this->andExpr($depth);
        }

        return count($items) === 1 ? $items[0] : ['type' => 'or', 'items' => $items];
    }

    private function andExpr(int $depth): array
    {
        $items = [$this->unary($depth)];
        while ($this->isKeyword('and')) {
            $this->at++;
            $items[] = $this->unary($depth);
        }

        return count($items) === 1 ? $items[0] : ['type' => 'and', 'items' => $items];
    }

    private function unary(int $depth): array
    {
        $token = $this->peek();
        if ($token === null) {
            throw new FilterSyntaxError('The query ends where a condition is expected.', $this->end);
        }
        if ($depth > self::MAX_DEPTH) {
            throw new FilterSyntaxError('Too many nested brackets.', $token['p']);
        }
        if ($this->isKeyword('not')) {
            $this->at++;

            return ['type' => 'not', 'item' => $this->unary($depth + 1)];
        }
        if ($token['t'] === '(') {
            $this->at++;
            $inner = $this->orExpr($depth + 1);
            if (($this->peek()['t'] ?? null) !== ')') {
                throw new FilterSyntaxError('This bracket is never closed.', $token['p']);
            }
            $this->at++;

            return $inner;
        }

        return $this->clause();
    }

    private function clause(): array
    {
        $token = $this->next();
        if ($token['t'] !== 'word' || in_array(strtolower($token['v']), self::KEYWORDS, true)) {
            throw new FilterSyntaxError('Expected a field name here, like assignee or status.', $token['p']);
        }
        $field = FilterFields::canonical($token['v']);
        if ($field === null) {
            throw new FilterSyntaxError("There is no field “{$token['v']}”.", $token['p']);
        }
        if (++$this->clauses > self::MAX_CLAUSES) {
            throw new FilterSyntaxError('Too many conditions (at most '.self::MAX_CLAUSES.').', $token['p']);
        }
        $definition = FilterFields::FIELDS[$field];
        $at = $this->peek();
        if ($at === null) {
            throw new FilterSyntaxError("“{$token['v']}” needs an operator and a value, like {$field} = …", $this->end);
        }

        // field IS [NOT] EMPTY
        if ($this->isKeyword('is')) {
            $this->at++;
            $not = $this->isKeyword('not');
            $this->at += $not ? 1 : 0;
            if (! $this->isKeyword('empty') && ! $this->isKeyword('null')) {
                throw new FilterSyntaxError('After IS comes EMPTY or NOT EMPTY.', $this->peek()['p'] ?? $this->end);
            }
            $this->at++;

            return $this->checked($field, $not ? 'not empty' : 'empty', [], $at['p']);
        }

        // field [NOT] IN ( … )
        $notIn = $this->isKeyword('not') && strtolower((string) ($this->tokens[$this->at + 1]['v'] ?? '')) === 'in';
        if ($notIn || $this->isKeyword('in')) {
            $this->at += $notIn ? 2 : 1;
            $open = $this->peek();
            if (($open['t'] ?? null) !== '(') {
                throw new FilterSyntaxError('After IN comes a list in brackets, like (a, b).', $open['p'] ?? $this->end);
            }
            $this->at++;
            $values = [];
            while (true) {
                $values[] = $this->value($definition['type'], $field);
                $separator = $this->peek();
                if (($separator['t'] ?? null) === ',') {
                    $this->at++;

                    continue;
                }
                if (($separator['t'] ?? null) === ')') {
                    $this->at++;
                    break;
                }
                throw new FilterSyntaxError('This list is never closed: expected , or ).', $separator['p'] ?? $this->end);
            }

            return $this->checked($field, $notIn ? 'not in' : 'in', $values, $at['p']);
        }

        if ($at['t'] !== 'op') {
            throw new FilterSyntaxError("After “{$token['v']}” comes an operator, like = or !=.", $at['p']);
        }
        $this->at++;
        // `field = EMPTY` reads naturally too
        if (in_array($at['v'], ['=', '!='], true) && ($this->isKeyword('empty') || $this->isKeyword('null'))) {
            $this->at++;

            return $this->checked($field, $at['v'] === '=' ? 'empty' : 'not empty', [], $at['p']);
        }

        return $this->checked($field, $at['v'], [$this->value($definition['type'], $field)], $at['p']);
    }

    /** @param  list<array<string, mixed>>  $values */
    private function checked(string $field, string $op, array $values, int $position): array
    {
        if (! in_array($op, FilterFields::FIELDS[$field]['ops'], true)) {
            $shown = strtoupper(str_replace(['not empty', 'empty'], ['IS NOT EMPTY', 'IS EMPTY'], $op));
            throw new FilterSyntaxError("“{$field}” cannot be used with {$shown}.", $position);
        }

        return ['type' => 'clause', 'field' => $field, 'op' => $op, 'values' => $values];
    }

    /** One value, of a kind that fits the field's type. */
    private function value(string $type, string $field): array
    {
        $token = $this->peek();
        if ($token === null || in_array($token['t'], ['(', ')', ',', 'op'], true)) {
            throw new FilterSyntaxError("“{$field}” needs a value here.", $token['p'] ?? $this->end);
        }
        $this->at++;
        $datish = in_array($type, ['date', 'datetime'], true);

        if ($token['t'] === 'word' && ($this->peek()['t'] ?? null) === '(') {
            $function = FilterFields::func($token['v']);
            if (($this->tokens[$this->at + 1]['t'] ?? null) !== ')') {
                throw new FilterSyntaxError("Write {$token['v']}() without anything in the brackets.", $token['p']);
            }
            $this->at += 2;
            if ($function === null) {
                throw new FilterSyntaxError("There is no function “{$token['v']}()”.", $token['p']);
            }
            if (! in_array($type, FilterFields::FUNCTIONS[$function]['types'], true)) {
                throw new FilterSyntaxError(FilterFields::FUNCTIONS[$function]['label']." cannot be a value of “{$field}”.", $token['p']);
            }

            return ['kind' => 'func', 'value' => $function];
        }

        if ($datish) {
            return match (true) {
                $token['t'] === 'date' => ['kind' => 'date', 'value' => $token['v']],
                $token['t'] === 'relative' => ['kind' => 'relative', 'value' => $token['v'], 'unit' => $token['unit']],
                // "2026-12-31" in quotes, or a bare word like today
                in_array($token['t'], ['string', 'word'], true) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', (string) $token['v']) && self::validDate($token['v']) => ['kind' => 'date', 'value' => $token['v']],
                $token['t'] === 'word' && FilterFields::func($token['v']) !== null && in_array($type, FilterFields::FUNCTIONS[FilterFields::func($token['v'])]['types'], true) => ['kind' => 'func', 'value' => FilterFields::func($token['v'])],
                default => throw new FilterSyntaxError("“{$field}” needs a date: 2026-12-31, a span like -7d or 2w, or today().", $token['p']),
            };
        }
        if ($type === 'number') {
            if ($token['t'] !== 'number') {
                throw new FilterSyntaxError("“{$field}” needs a number.", $token['p']);
            }

            return ['kind' => 'number', 'value' => $token['v']];
        }

        // names: a quoted text, a word, or something that only looked like a number / date / span ("2026", "7d")
        $text = match ($token['t']) {
            'string', 'word', 'date' => (string) $token['v'],
            'number' => $token['raw'] ?? (string) $token['v'],
            'relative' => $token['raw'] ?? $token['v'].$token['unit'],
            default => throw new FilterSyntaxError("“{$field}” needs a value here.", $token['p']),
        };
        if ($token['t'] === 'word' && in_array(strtolower($text), self::KEYWORDS, true)) {
            throw new FilterSyntaxError("“{$text}” is a keyword. Put it in quotes to use it as a value.", $token['p']);
        }
        if ($type === 'category' && FilterFields::category($text) === null) {
            throw new FilterSyntaxError('A status category is one of: to do, in progress, done.', $token['p']);
        }

        return ['kind' => 'text', 'value' => $text];
    }

    /** @return list<array{field: string, dir: 'asc'|'desc'}> */
    private function order(): array
    {
        $this->next();
        if (! $this->isKeyword('by')) {
            throw new FilterSyntaxError('After ORDER comes BY.', $this->peek()['p'] ?? $this->end);
        }
        $this->at++;
        $order = [];
        while (true) {
            $token = $this->peek();
            if ($token === null || $token['t'] !== 'word') {
                throw new FilterSyntaxError('ORDER BY needs a field, like updated or priority.', $token['p'] ?? $this->end);
            }
            $this->at++;
            $field = FilterFields::canonical($token['v']);
            if ($field === null) {
                throw new FilterSyntaxError("There is no field “{$token['v']}”.", $token['p']);
            }
            if (! (FilterFields::FIELDS[$field]['sortable'] ?? false)) {
                throw new FilterSyntaxError("Results cannot be sorted by “{$field}”.", $token['p']);
            }
            $dir = 'asc';
            if ($this->isKeyword('asc') || $this->isKeyword('desc')) {
                $dir = strtolower($this->next()['v']);
            }
            $order[] = ['field' => $field, 'dir' => $dir];
            if (count($order) > 5) {
                throw new FilterSyntaxError('Sort by at most five fields.', $token['p']);
            }
            if (($this->peek()['t'] ?? null) !== ',') {
                break;
            }
            $this->at++;
        }

        return $order;
    }

    // ── tokens ─────────────────────────────────────────────────────────────

    private function peek(): ?array
    {
        return $this->tokens[$this->at] ?? null;
    }

    private function next(): array
    {
        return $this->tokens[$this->at++] ?? throw new FilterSyntaxError('The query ends too early.', $this->end);
    }

    private function isKeyword(string $keyword): bool
    {
        $token = $this->peek();

        return $token !== null && $token['t'] === 'word' && strtolower((string) $token['v']) === $keyword;
    }

    /** @return list<array{t: string, v: mixed, p: int}> */
    private static function tokens(string $text): array
    {
        $tokens = [];
        $length = strlen($text);
        $i = 0;
        // positions are reported in characters, the scan runs on bytes
        $position = fn (int $byte) => mb_strlen(substr($text, 0, $byte));

        while ($i < $length) {
            $rest = substr($text, $i);
            if (preg_match('/^\s+/u', $rest, $m)) {
                $i += strlen($m[0]);

                continue;
            }
            $char = $text[$i];
            if ($char === '"' || $char === "'") {
                $value = '';
                $j = $i + 1;
                $closed = false;
                while ($j < $length) {
                    if ($text[$j] === '\\' && $j + 1 < $length) {
                        $value .= $text[$j + 1];
                        $j += 2;

                        continue;
                    }
                    if ($text[$j] === $char) {
                        $closed = true;
                        break;
                    }
                    $value .= $text[$j++];
                }
                if (! $closed) {
                    throw new FilterSyntaxError('This quote is never closed.', $position($i));
                }
                if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
                    throw new FilterSyntaxError('This text has a character that cannot be searched for.', $position($i));
                }
                $tokens[] = ['t' => 'string', 'v' => $value, 'p' => $position($i)];
                $i = $j + 1;

                continue;
            }
            if ($char === '(' || $char === ')' || $char === ',') {
                $tokens[] = ['t' => $char, 'v' => $char, 'p' => $position($i)];
                $i++;

                continue;
            }
            if (preg_match('/^(!=|<=|>=|!~|=|<|>|~)/', $rest, $m)) {
                $tokens[] = ['t' => 'op', 'v' => $m[1], 'p' => $position($i)];
                $i += strlen($m[1]);

                continue;
            }
            $boundary = '(?![\p{L}\p{N}_.@-])';
            // [0-9], not \d: under /u \d also takes digits of other scripts, which PHP then reads as 0
            if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}'.$boundary.'/u', $rest, $m)) {
                if (! self::validDate($m[0])) {
                    throw new FilterSyntaxError("“{$m[0]}” is not a date.", $position($i));
                }
                $tokens[] = ['t' => 'date', 'v' => $m[0], 'p' => $position($i)];
                $i += strlen($m[0]);

                continue;
            }
            if (preg_match('/^([+-]?[0-9]{1,4})([hdwmy])'.$boundary.'/iu', $rest, $m)) {
                // a span that leaves the calendar (-3000y) is no date a database takes
                if (abs((int) $m[1]) > ['h' => 9999, 'd' => 9999, 'w' => 5200, 'm' => 1200, 'y' => 100][strtolower($m[2])]) {
                    throw new FilterSyntaxError("“{$m[0]}” is too far away.", $position($i));
                }
                $tokens[] = ['t' => 'relative', 'v' => (int) $m[1], 'unit' => strtolower($m[2]), 'raw' => $m[0], 'p' => $position($i)];
                $i += strlen($m[0]);

                continue;
            }
            if (preg_match('/^-?[0-9]{1,12}(\.[0-9]{1,4})?'.$boundary.'/u', $rest, $m)) {
                $tokens[] = ['t' => 'number', 'v' => (float) $m[0], 'raw' => $m[0], 'p' => $position($i)];
                $i += strlen($m[0]);

                continue;
            }
            if (preg_match('/^[\p{L}\p{N}_][\p{L}\p{N}_.@-]*/u', $rest, $m)) {
                $tokens[] = ['t' => 'word', 'v' => $m[0], 'p' => $position($i)];
                $i += strlen($m[0]);

                continue;
            }
            $bad = mb_substr($rest, 0, 1);
            throw new FilterSyntaxError("“{$bad}” does not belong here. Put values with special characters in quotes.", $position($i));
        }

        return $tokens;
    }

    private static function validDate(string $date): bool
    {
        [$y, $m, $d] = array_map('intval', explode('-', $date));

        return checkdate($m, $d, $y);
    }
}
