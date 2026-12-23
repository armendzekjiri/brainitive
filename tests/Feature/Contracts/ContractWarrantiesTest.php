<?php

namespace Tests\Feature\Contracts;

use App\Models\Contract;
use App\Support\Contracts\ContractTerms;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Warranties (v1.56.0): the second kind of entry. Bought from, bought on, warranty until, a price — and none of
 * what only a contract has (billing cycle, renewal, notice period, cancellation).
 */
class ContractWarrantiesTest extends ContractsTestCase
{
    private function addWarranty($user, array $fields = [], $collection = null)
    {
        return $this->add($user, ['kind' => 'warranty', 'name' => 'Bosch dishwasher', ...$fields], $collection);
    }

    public function test_a_warranty_is_added_with_what_a_warranty_has(): void
    {
        $this->addWarranty($this->editor, [
            'provider' => 'MediaMarkt', 'start_date' => '2026-03-14', 'end_date' => '2028-03-14', 'amount' => '499', 'currency' => 'EUR', 'reference' => 'SN 4711-A',
            'url' => 'https://www.bosch-home.com/manuals', 'notes' => 'Extended to two years',
            'reminder_amount' => 3, 'reminder_unit' => 'months', 'reminder_repeat_days' => 3, 'reminder_times' => 5,
            // what a warranty does not have is not kept, whatever the form sends
            'cycle_months' => 12, 'auto_renews' => true, 'notice_days' => 30, 'cancelled_at' => '2026-12-01', 'payment_method' => 'Card',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', '“Bosch dishwasher” added');

        $warranty = Contract::sole()->fresh();
        $this->assertSame(
            ['warranty', 'Bosch dishwasher', 'MediaMarkt', '2026-03-14', '2028-03-14', '499.00', 'SN 4711-A', [3, 'months', 3, 5], null, false, null, null, null],
            [$warranty->kind, $warranty->name, $warranty->provider, $warranty->start_date->toDateString(), $warranty->end_date->toDateString(), $warranty->amount, $warranty->reference,
                [$warranty->reminder_amount, $warranty->reminder_unit, $warranty->reminder_repeat_days, $warranty->reminder_times],
                $warranty->cycle_months, $warranty->auto_renews, $warranty->notice_days, $warranty->cancelled_at, $warranty->payment_method],
        );

        $this->actingAs($this->editor)->get(route('contracts.index', $this->workspace->slug))->assertInertia(fn (Assert $page) => $page
            ->component('Contracts/Index')
            ->where('contracts.0.kind', 'warranty')
            ->where('contracts.0.status', 'active')
            ->where('contracts.0.end_date', '2028-03-14')
            // the day to act is the day it ends; the first reminder three months before
            ->where('contracts.0.act_by', '2028-03-14')
            ->where('contracts.0.reminders.first_on', '2027-12-14')
            ->where('contracts.0.amount', 499)
            ->where('contracts.0.monthly_cost', null)->where('contracts.0.yearly_cost', null)
            ->where('contracts.0.auto_renews', false)->where('contracts.0.cycle_months', null)
            ->where('counts.kinds', ['contract' => 0, 'warranty' => 1])
            ->where('summary.running', 0)->where('summary.warranties', 1)->where('summary.totals', []));

        // a change keeps it a warranty: the contract-only fields stay empty, the rest is saved
        $this->change($this->editor, $warranty, ['kind' => 'contract', 'auto_renews' => true, 'cycle_months' => 1, 'notice_days' => 14, 'cancelled_at' => '2026-12-20', 'end_date' => '2029-03-14', 'reminder_amount' => null])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Warranty saved');
        $warranty->refresh();
        $this->assertSame(['warranty', '2029-03-14', null, false, null, null, null, 1], [$warranty->kind, $warranty->end_date->toDateString(), $warranty->cycle_months, $warranty->auto_renews, $warranty->notice_days, $warranty->cancelled_at, $warranty->reminder_amount, $warranty->reminder_times]);
        // what is checked for a contract is checked for a warranty
        $this->addWarranty($this->editor, ['name' => '', 'amount' => '-5', 'url' => 'javascript:alert(1)', 'start_date' => '2026-05-01', 'end_date' => '2026-04-30'])->assertSessionHasErrors(['name', 'amount', 'url', 'end_date']);
        $this->assertSame(1, Contract::count());

        $this->actingAs($this->editor)->delete(route('contracts.destroy', [$this->workspace->slug, $warranty->uuid]))->assertSessionHas('success', 'Warranty deleted');
        $this->assertSame(0, Contract::count());
    }

    public function test_a_warranty_is_valid_until_its_last_day_and_expired_after(): void
    {
        $terms = fn (array $attributes, string $today) => ContractTerms::of((new Contract)->forceFill(['kind' => 'warranty', 'currency' => 'EUR', ...$attributes]), $today);
        // columns of a contract that a warranty row might carry (an import, old data) change nothing
        $junk = ['auto_renews' => true, 'cycle_months' => 1, 'notice_days' => 30, 'cancelled_at' => '2026-01-01', 'amount' => 499];
        foreach ([[], $junk] as $extra) {
            $warranty = ['end_date' => '2028-03-14', ...$extra];
            $this->assertSame(['active', '2028-03-14', '2028-03-14', 0], array_values(array_intersect_key($terms($warranty, '2028-03-14')->toArray(), array_flip(['status', 'end_date', 'act_by', 'days_to_act']))));
            $this->assertSame(['ended', '2028-03-14', null], array_values(array_intersect_key($terms($warranty, '2028-03-15')->toArray(), array_flip(['status', 'end_date', 'act_by']))));
            $this->assertSame('ended', $terms($warranty, '2031-01-01')->status());
            $this->assertSame([null, null], [$terms($warranty, '2027-01-01')->monthlyCost(), $terms($warranty, '2027-01-01')->yearlyCost()]);
            // it stops running when it ends: counted as "ending" in its last 60 days, never after
            $this->assertSame([false, true, true, false], [$terms($warranty, '2028-01-13')->endsWithin(60), $terms($warranty, '2028-01-14')->endsWithin(60), $terms($warranty, '2028-03-14')->endsWithin(60), $terms($warranty, '2028-03-15')->endsWithin(60)]);
            $this->assertSame('The warranty for “Bike” ends on 14 Mar 2028.', $terms(['name' => 'Bike', ...$warranty], '2027-12-14')->headline());
            $this->assertSame('The warranty for “Bike” ended on 14 Mar 2028.', $terms(['name' => 'Bike', ...$warranty], '2028-04-01')->headline());
        }
        $this->assertSame(['active', null], [$terms([], '2030-01-01')->status(), $terms([], '2030-01-01')->actBy()]);
        $this->assertSame('The warranty for “Bike” has no end date.', $terms(['name' => 'Bike'], '2030-01-01')->headline());

        // contracts, for comparison: what renews by itself never "ends"; a cancelled or fixed-term one does
        $contract = fn (array $attributes, string $today) => ContractTerms::of((new Contract)->forceFill(['kind' => 'contract', ...$attributes]), $today);
        $this->assertFalse($contract(['end_date' => '2027-01-10', 'auto_renews' => true], '2026-12-23')->endsWithin(60));
        $this->assertTrue($contract(['end_date' => '2027-01-10'], '2026-12-23')->endsWithin(60));
        $this->assertTrue($contract(['end_date' => '2027-01-10', 'auto_renews' => true, 'cancelled_at' => '2026-12-01'], '2026-12-23')->endsWithin(60));
        $this->assertFalse($contract(['end_date' => '2026-12-22'], '2026-12-23')->endsWithin(60));
        $this->assertFalse($contract([], '2026-12-23')->endsWithin(60));
    }

    public function test_warranties_follow_the_same_role_rules_as_contracts(): void
    {
        $private = $this->collection($this->editor, 'private', 'Devices');
        $filed = $this->warranty($this->editor, $private, ['name' => 'MacBook Pro', 'end_date' => '2028-06-01']);
        $personal = $this->warranty($this->editor, null, ['name' => 'Headphones']);
        $private->collaborators()->attach($this->viewer->id, ['role' => 'viewer']);
        $show = fn (Contract $entry) => route('contracts.show', [$this->workspace->slug, $entry->uuid]);

        // adding: workspace editors and admins; into a collection, whoever may add to it
        $this->addWarranty($this->viewer)->assertForbidden();
        $this->addWarranty($this->outsider)->assertForbidden();
        $this->addWarranty($this->viewer, [], $private)->assertForbidden();
        $this->addWarranty($this->colleague, [], $private)->assertNotFound();
        $this->addWarranty($this->owner, ['name' => 'Monitor'], $private)->assertSessionHasNoErrors();

        // a personal warranty is its creator's alone
        foreach ([$this->owner, $this->colleague, $this->viewer] as $other) {
            $this->actingAs($other)->get($show($personal))->assertNotFound();
            $this->change($other, $personal, ['name' => 'x'])->assertNotFound();
        }
        $this->actingAs($this->outsider)->get($show($personal))->assertForbidden();

        // in a private collection: creator and admin manage, the invited reader reads, the others see nothing
        $this->actingAs($this->owner)->get($show($filed))->assertOk()->assertInertia(fn (Assert $page) => $page->where('opened.kind', 'warranty')->where('opened.can.update', true));
        $this->actingAs($this->viewer)->get($show($filed))->assertOk()->assertInertia(fn (Assert $page) => $page->where('opened.can', ['update' => false, 'personal' => false, 'stop' => false]));
        $this->change($this->viewer, $filed, ['name' => 'Mine'])->assertForbidden();
        $this->actingAs($this->viewer)->delete(route('contracts.destroy', [$this->workspace->slug, $filed->uuid]))->assertForbidden();
        $this->actingAs($this->colleague)->get($show($filed))->assertNotFound();
        $this->actingAs($this->colleague)->delete(route('contracts.destroy', [$this->workspace->slug, $filed->uuid]))->assertNotFound();
        $this->assertSame([], $this->page($this->colleague, ['kind' => 'warranty'])['contracts']);
        $this->assertSame(['MacBook Pro', 'Monitor'], array_column($this->page($this->viewer, ['kind' => 'warranty'])['contracts'], 'name'));
        $this->assertSame('MacBook Pro', $filed->fresh()->name);

        // leaving: a personal warranty goes to the workspace owner like a personal contract
        $this->workspace->removeUser($this->editor);
        $this->assertSame([$this->owner->id, $this->editor->id], [$personal->fresh()->created_by, $filed->fresh()->created_by]);
        $this->actingAs($this->owner)->get($show($personal))->assertOk();
    }
}
