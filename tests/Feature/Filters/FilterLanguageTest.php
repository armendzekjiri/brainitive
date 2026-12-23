<?php

namespace Tests\Feature\Filters;

use App\Support\Filters\FilterParser;
use App\Support\Filters\FilterPrinter;
use App\Support\Filters\FilterSyntaxError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The filter language (v1.56.0): reading a query, writing it back, and saying what is wrong where. */
class FilterLanguageTest extends TestCase
{
    #[DataProvider('queries')]
    public function test_a_query_is_read_and_written_back_in_its_canonical_form(string $written, string $canonical): void
    {
        $parsed = FilterParser::parse($written);

        $this->assertSame($canonical, FilterPrinter::print($parsed));
        // the canonical form reads back to the same tree
        $this->assertSame($parsed->toArray(), FilterParser::parse($canonical)->toArray());
    }

    public static function queries(): array
    {
        return [
            'empty' => ['', ''],
            'keywords in any case, aliases' => ['Summary ~ login and ISSUETYPE = Bug', 'title ~ login AND type = Bug'],
            'me and a relative day' => ['assignee = currentUser() AND due <= 7d', 'assignee = me() AND due <= 7d'],
            'quotes only where needed' => ['status = "In Review" and status = \'Done\'', 'status = "In Review" AND status = Done'],
            'and binds tighter than or' => ['label = a or project = WEB and label = bug', 'label = a OR (project = WEB AND label = bug)'],
            'brackets and not' => ['not (assignee is empty) and (priority = High or priority = Highest)', 'NOT assignee IS EMPTY AND (priority = High OR priority = Highest)'],
            'in lists' => ['project in (WEB, "Mobile app") and label not in (wontfix,duplicate)', 'project IN (WEB, "Mobile app") AND label NOT IN (wontfix, duplicate)'],
            'empty forms' => ['priority is null or sprint = empty or release != EMPTY', 'priority IS EMPTY OR sprint IS EMPTY OR release IS NOT EMPTY'],
            'numbers and dates' => ['points >= 3.5 and created >= 2026-12-01 and updated > -2w and resolved < now()', 'points >= 3.5 AND created >= 2026-12-01 AND updated > -2w AND resolved < now()'],
            'functions' => ['sprint = openSprints() and due < today() and start >= startOfMonth()', 'sprint = openSprints() AND due < today() AND start >= startOfMonth()'],
            'order only' => ['order by priority desc, updated', 'ORDER BY priority DESC, updated'],
            'keys and numbers as names' => ['key in (WEB-12, web-7) and sprint = 2026 and release = "1.56"', 'key IN (WEB-12, web-7) AND sprint = "2026" AND release = "1.56"'],
            'a word that looks like a span stays a name' => ['label = 7d', 'label = "7d"'],
            'categories' => ['statusCategory = "in progress" or category = done', 'statusCategory = "in progress" OR statusCategory = done'],
            'escaped quote' => ['title ~ "say \"hi\""', 'title ~ "say \"hi\""'],
            'a value that ends in a line break stays quoted' => ["sprint != \"null\n\"", "sprint != \"null\n\""],
        ];
    }

    public function test_precedence_and_the_builder_view(): void
    {
        $tree = FilterParser::parse('assignee = me() or project = WEB and label = bug')->where;
        $this->assertSame('or', $tree['type']);
        $this->assertSame('and', $tree['items'][1]['type']);

        $flat = FilterParser::parse('assignee = me() and label in (a, b) order by due')->simple();
        $this->assertSame(['all', 2], [$flat['match'], count($flat['clauses'])]);
        $this->assertSame('any', FilterParser::parse('label = a or label = b')->simple()['match']);
        $this->assertSame(['match' => 'all', 'clauses' => []], FilterParser::parse('')->simple());
        // brackets, NOT and mixed joins are for the text editor only
        $this->assertNull(FilterParser::parse('label = a or label = b and label = c')->simple());
        $this->assertNull(FilterParser::parse('not label = a')->simple());
    }

    #[DataProvider('mistakes')]
    public function test_a_mistake_is_reported_with_its_position(string $written, int $position, string $says): void
    {
        try {
            FilterParser::parse($written);
            $this->fail("“{$written}” was accepted.");
        } catch (FilterSyntaxError $e) {
            $this->assertSame($position, $e->position, $e->getMessage());
            $this->assertStringContainsString($says, $e->getMessage());
        }
    }

    public static function mistakes(): array
    {
        return [
            ['asignee = me()', 0, 'no field “asignee”'],
            ['assignee me()', 9, 'operator'],
            ['assignee =', 10, 'needs a value'],
            ['assignee = me() and', 19, 'ends'],
            ['(status = done', 0, 'never closed'],
            ['status = done)', 13, 'no opening'],
            ['status = done order', 19, 'BY'],
            ['status = done order by label', 23, 'cannot be sorted'],
            ['status = done order by', 22, 'needs a field'],
            ['points ~ 3', 7, 'cannot be used with ~'],
            ['points = many', 9, 'needs a number'],
            ['due = soon', 6, 'needs a date'],
            ['due = 2026-13-45', 6, 'not a date'],
            ['assignee = now()', 11, 'cannot be a value'],
            ['assignee = nobody()', 11, 'no function'],
            ['label = "open', 8, 'quote is never closed'],
            ['label in a, b', 9, 'brackets'],
            ['label in (a, b', 14, 'never closed'],
            ['status = a b', 11, 'Expected AND, OR or ORDER BY'],
            ['status = and', 9, 'keyword'],
            ['statusCategory = sideways', 17, 'one of: to do, in progress, done'],
            ['title ~ ünïcödé § x', 16, 'does not belong here'],
            ['priority is maybe', 12, 'EMPTY'],
            ['created > -3000y', 10, 'too far away'],
            ['due <= 200y', 7, 'too far away'],
            ["title ~ \"a\x01b\"", 8, 'cannot be searched'],
            ['points = 1234567890123456', 9, 'needs a number'],
        ];
    }

    public function test_limits(): void
    {
        $this->expectException(FilterSyntaxError::class);
        FilterParser::parse(implode(' and ', array_fill(0, FilterParser::MAX_CLAUSES + 1, 'label = a')));
    }

    public function test_a_query_that_is_too_long_or_too_deep_is_refused(): void
    {
        foreach ([str_repeat('(', 20).'label = a'.str_repeat(')', 20), 'title ~ "'.str_repeat('x', FilterParser::MAX_LENGTH).'"'] as $query) {
            try {
                FilterParser::parse($query);
                $this->fail('accepted');
            } catch (FilterSyntaxError $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
