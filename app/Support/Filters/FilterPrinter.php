<?php

namespace App\Support\Filters;

/** Writes a FilterQuery back as text (v1.56.0), the way the editor shows it: canonical names, upper-case keywords. */
final class FilterPrinter
{
    public static function print(FilterQuery $query): string
    {
        $text = $query->where === null ? '' : self::node($query->where, false);
        if ($query->order !== []) {
            $order = implode(', ', array_map(fn (array $o) => $o['field'].($o['dir'] === 'desc' ? ' DESC' : ''), $query->order));
            $text = trim($text.' ORDER BY '.$order);
        }

        return $text;
    }

    private static function node(array $node, bool $nested): string
    {
        return match ($node['type']) {
            'and', 'or' => (function () use ($node, $nested) {
                $joined = implode($node['type'] === 'and' ? ' AND ' : ' OR ', array_map(fn (array $item) => self::node($item, true), $node['items']));

                return $nested ? "({$joined})" : $joined;
            })(),
            'not' => 'NOT '.self::node($node['item'], true),
            default => self::clause($node),
        };
    }

    private static function clause(array $clause): string
    {
        $values = array_map(self::value(...), $clause['values']);

        return match ($clause['op']) {
            'empty' => "{$clause['field']} IS EMPTY",
            'not empty' => "{$clause['field']} IS NOT EMPTY",
            'in' => "{$clause['field']} IN (".implode(', ', $values).')',
            'not in' => "{$clause['field']} NOT IN (".implode(', ', $values).')',
            default => "{$clause['field']} {$clause['op']} ".($values[0] ?? '""'),
        };
    }

    public static function value(array $value): string
    {
        return match ($value['kind']) {
            'func' => FilterFields::FUNCTIONS[$value['value']]['label'],
            'date' => (string) $value['value'],
            'relative' => $value['value'].$value['unit'],
            'number' => rtrim(rtrim(number_format((float) $value['value'], 4, '.', ''), '0'), '.'),
            default => self::text((string) $value['value']),
        };
    }

    /** A bare word when it can only be read as one; quoted otherwise. */
    private static function text(string $text): string
    {
        // \z, not $: "null\n" must stay a quoted text, not become the keyword
        $plain = preg_match('/^[\p{L}_][\p{L}\p{N}_.@-]*\z/u', $text)
            && ! in_array(strtolower($text), ['and', 'or', 'not', 'in', 'is', 'empty', 'null', 'order', 'by', 'asc', 'desc'], true)
            && ! preg_match('/^[+-]?[0-9]{1,4}[hdwmy]\z/i', $text);

        return $plain ? $text : '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $text).'"';
    }
}
