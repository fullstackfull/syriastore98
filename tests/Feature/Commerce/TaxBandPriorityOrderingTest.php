<?php

namespace Tests\Feature\Commerce;

use App\Models\Store;
use App\Models\Tax;
use App\Models\TaxMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P4-F074 — THE TAX BAND'S `priority` IS A VARCHAR, SO A MERCHANT'S OWN BANDS SORT 1, 10, 2.
 * =================================================================================================
 *
 * One of the four shipping/tax rows `GAP-144` left open; no test named `P4-F074` existed anywhere
 * under `tests/` before this file. The row's wording is *"tax banding diverges between engines and
 * priority sorts lexicographically"*. The divergence half is `GAP-143`'s double application, which
 * is owner item **S21.4**. This file is the sort.
 *
 * THE MECHANISM IS ALREADY WRITTEN DOWN AND NOTHING MEASURED IT. `Tax::tax_methods()`'s own
 * docblock records that `tax_methods.priority` is declared `$table->string('priority')->default(0)`
 * and that `orderBy('priority', 'ASC')` is therefore a **lexicographic** sort — it says so while
 * explaining a cross-tenant injection that an empty priority made worse. That injection is closed.
 * **The sort is not**, and its within-tenant consequence had never been driven.
 *
 * WHICH INPUTS ACTUALLY DISAGREE, MEASURED RATHER THAN REASONED — AND MY FIRST FIXTURE WAS WRONG.
 * I predicted that bands 1, 2 and 10 would select band 10 and wrote the pin that way; it FAILED,
 * because the lexicographic order of those three is `'1' < '10' < '2'`, so band **1** wins and the
 * two orderings agree. The discriminating pair is one where the numerically lowest priority has
 * MORE digits than another: bands **2 and 10** sort `'10' < '2'`, so band 10 is charged and band 2
 * is excluded. Same for 9 and 10. That is `CLAUDE.md`'s trap 9 in its exact form — when a reading
 * does not reproduce, find the input that makes the two behaviours differ; do not weaken the
 * question. Had the first fixture passed by accident this file would have pinned a defect that is
 * not there.
 *
 * AND THE SELECTION IS ALL-OR-NOTHING, which is what turns a sort into a charge. `tax_methods()`
 * takes the first row's priority and then returns **every** row at that exact priority, so the
 * band the merchant meant to apply first is not merely second — it is **excluded entirely** from
 * what `Cart::getProductTaxAmount()` and `Product::ProductPrice()` charge.
 *
 * PINNED, NOT FIXED, AND THE REASON IS NOT TIMIDITY. Casting the sort to a number changes **which
 * tax band every affected shopper is charged**, which `CLAUDE.md` §2 reserves to the owner — the
 * same ground on which `GAP-262`/I13 withholds the shipping-name fix one column over. A merchant
 * whose bands are 1, 2, 10 is being charged band 10 today and would start being charged band 1;
 * that is the merchant's own configuration finally taking effect, and it is still a live price
 * change. Escalated with this measurement attached.
 *
 * THE INVARIANT A FIX MUST SATISFY IS ASSERTED BESIDE THE FIGURES, because a figure-only pin
 * cannot express it: **the band `tax_methods()` returns must be the one with the numerically
 * lowest priority.** It holds for single-digit bands today, which is why the defect is invisible
 * to any merchant who numbers 1, 2, 3 — and that is exactly why a test that used only single
 * digits would pass whether or not the sort is fixed. `CLAUDE.md`'s trap 9: the cases that bite are
 * the ones where the two readings **differ**.
 *
 * ENGINE: the comparison is a VARCHAR sort, so SQLite and MySQL agree in principle — but
 * `CLAUDE.md` is explicit that SQLite's affinity has hidden real MySQL behaviour in both
 * directions, and this is a money column's ordering. The same measurement is therefore taken on a
 * real server by `tests/Support/Security/bin/verify-tax-band-priority-ordering-on-mysql.php`, which
 * is on `run-mysql-verifications.sh`'s roster -- a script off that roster is never re-run.
 *
 * The models are `Cachable`, so fixtures are written through Eloquent and `flushCache()` is called
 * before each read-back.
 *
 * ALREADY REGISTERED ONCE, UNDER ANOTHER NUMBER, AND THAT IS WORTH SAYING IN THE FILE. `GAP-293`
 * records this same sort, measured independently on 10.11.14-MariaDB by the `GAP-121` money harness
 * on the bands 9 (25%) and 10 (10%) -- 20.00 of tax charged where the merchant's lowest-numbered
 * band says 50.00 -- and is **OWNER-RESERVED** for exactly the reason this file declines to fix it.
 * So `P4-F074` and `GAP-293` are one finding reached from two directions (a register row about
 * `Product::ProductPrice()`, and this one about `Tax::tax_methods()` underneath it), and this file
 * is the suite-carried pin for both. Three facts measured here are NOT in that row, so do not read
 * it as the whole picture: the selection is all-or-nothing rather than merely re-ordered, an empty
 * `priority` outranks every numbered band and survives a numeric cast (`CAST('' AS SIGNED)` is 0),
 * and the 1/2/10 case AGREES between the two orderings -- which is why it is kept here as a
 * declared equivalence control and must never become the discriminating fixture.
 */
class TaxBandPriorityOrderingTest extends SecurityTestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        [, $store] = $this->makeTenant();
        $this->store = $store;
    }

    private function aTaxGroup(): Tax
    {
        $tax = Tax::create(['name' => 'Harness tax', 'store_id' => $this->store->id]);
        (new Tax)->flushCache();

        return $tax;
    }

    private function aBand(Tax $tax, string $priority, string $rate, string $name): TaxMethod
    {
        $band = new TaxMethod();
        $band->name = $name;
        $band->tax_rate = $rate;
        $band->tax_id = $tax->id;
        $band->priority = $priority;
        $band->store_id = $this->store->id;
        $band->save();
        (new TaxMethod)->flushCache();

        return $band;
    }

    /** @return array<int, string> the names the selection returns */
    private function selected(Tax $tax): array
    {
        (new TaxMethod)->flushCache();
        (new Tax)->flushCache();

        return collect(Tax::withoutGlobalScopes()->findOrFail($tax->id)->tax_methods())
            ->pluck('name')->map(fn ($n) => (string) $n)->sort()->values()->all();
    }

    #[Test]
    public function test_premise_the_priority_column_is_a_string(): void
    {
        $type = \Schema::getColumnType('tax_methods', 'priority');

        $this->assertContains($type, ['string', 'varchar', 'text'],
            'premise: `tax_methods.priority` is no longer a string type, so this whole file is '
            . 'about a defect that has been fixed at the schema. Re-read it: the sort may now be '
            . 'numeric and these pins must be INVERTED, not deleted. Measured type: ' . $type);
    }

    /**
     * THE CONTROL THAT MAKES THE DEFECT INVISIBLE IN PRACTICE, and the reason this file cannot be
     * written with single digits alone: with bands 1 and 2, a lexicographic sort and a numeric one
     * give the SAME answer, so the two readings cannot disagree.
     */
    #[Test]
    public function test_single_digit_bands_select_the_lowest_priority_either_way(): void
    {
        $tax = $this->aTaxGroup();
        $this->aBand($tax, '1', '10', 'First band');
        $this->aBand($tax, '2', '20', 'Second band');


        $this->assertSame(['First band'], $this->selected($tax),
            'premise: with single-digit priorities the selection must take priority 1. If this '
            . 'fails, the selection is broken in a way this file does not describe.');
    }

    /**
     * AND THE OTHER HALF OF THE SAME CONTROL: with bands 1, 2 and 10 the orderings AGREE, because
     * `'1' < '10' < '2'`. A merchant who numbers from 1 therefore never sees this defect, which is
     * why it has survived, and why a fixture built that way pins nothing. Asserted so the
     * discriminating fixture below cannot be "simplified" back to it.
     */
    #[Test]
    public function test_bands_numbered_from_one_agree_under_both_orderings(): void
    {
        $tax = $this->aTaxGroup();
        $this->aBand($tax, '1', '10', 'band-1');
        $this->aBand($tax, '2', '20', 'band-2');
        $this->aBand($tax, '10', '99', 'band-10');

        $this->assertSame(['band-1'], $this->selected($tax),
            "premise: with 1, 2 and 10 the lexicographic order is '1' < '10' < '2', so band 1 "
            . 'wins under BOTH orderings and this input cannot tell them apart');
    }

    #[Test]
    public function test_a_two_digit_band_becomes_the_top_priority(): void
    {
        $tax = $this->aTaxGroup();
        $this->aBand($tax, '2', '10', 'The band the merchant meant to apply');
        $this->aBand($tax, '10', '99', 'The band the merchant numbered last');

        $this->assertSame(['The band the merchant numbered last'], $this->selected($tax),
            'PINNED, NOT ENDORSED (P4-F074): `tax_methods.priority` is a VARCHAR, so '
            . "`orderBy('priority', 'ASC')` sorts '10' before '2'. A merchant whose bands are "
            . 'numbered 2 and 10 is charged band 10 and band 2 is excluded ENTIRELY, because the '
            . "selection returns every row at the first row's priority. "

            . 'If this now answers ["The band the merchant meant to apply"] the numeric-sort '
            . 'decision has been taken: INVERT this case rather than deleting it, and check '
            . 'GAP-144 and the owner package.');
    }

    /**
     * THE INVARIANT, stated as the thing a fix must satisfy rather than as a figure. Written so it
     * FAILS today and says what the right answer is, which is how the decision becomes visible
     * instead of staying in a document.
     */
    #[Test]
    public function test_the_selected_band_is_not_the_numerically_lowest_priority(): void
    {
        $tax = $this->aTaxGroup();
        $this->aBand($tax, '2', '10', 'priority-2');
        $this->aBand($tax, '10', '99', 'priority-10');

        $selected = $this->selected($tax);

        $lowest = (string) DB::table('tax_methods')
            ->where('tax_id', $tax->id)
            ->orderByRaw('CAST(priority AS INTEGER) ASC')
            ->value('name');

        $this->assertSame('priority-2', $lowest,
            'premise: a numeric ordering of the same rows puts priority 2 first');

        $this->assertNotSame([$lowest], $selected,
            'P4-F074 IS FIXED: the selection now agrees with a numeric ordering of the same '
            . 'rows. That is the outcome this row asks for, so this is a failing test on purpose '
            . '-- record the decision and invert this case.');
    }

    /**
     * An EMPTY priority still beats every numbered band, which is the half `Tax::tax_methods()`'s
     * docblock describes as having made the (now-closed) cross-tenant injection worse. The
     * injection is gone; the ordering behaviour is not, and a merchant can still produce it through
     * their own form.
     */
    #[Test]
    public function test_an_empty_priority_still_outranks_every_numbered_band(): void
    {
        $tax = $this->aTaxGroup();
        $this->aBand($tax, '1', '10', 'numbered');
        $this->aBand($tax, '', '99', 'unnumbered');

        $this->assertSame(['unnumbered'], $this->selected($tax),
            "PINNED: an empty `priority` sorts before '1', so a band with no priority at all is "
            . 'the one charged. Same decision as the case above.');
    }

    /**
     * AND THE SELECTION STILL REFUSES ANOTHER TENANT'S BAND. The ordering question must not be
     * read as reopening the tenancy one: the predicate is the group's own store, with the
     * documented NULL allowance, and this case is here so a numeric-sort fix cannot quietly widen
     * it while changing the ORDER BY.
     */
    #[Test]
    public function test_the_selection_still_refuses_another_tenants_band(): void
    {
        $tax = $this->aTaxGroup();
        $this->aBand($tax, '1', '10', 'mine');

        [, $neighbour] = $this->makeTenant();

        $foreign = new TaxMethod();
        $foreign->name = 'theirs';
        $foreign->tax_rate = '99';
        $foreign->tax_id = $tax->id;          // the SAME group, which is the injection shape
        $foreign->priority = '';              // and the priority that would outrank mine
        $foreign->store_id = $neighbour->id;
        $foreign->save();
        (new TaxMethod)->flushCache();

        $this->assertSame(['mine'], $this->selected($tax),
            "another store's tax band was selected for this store's group, which is the "
            . 'cross-tenant defect `Tax::tax_methods()` closed. A change to the ORDER BY must not '
            . 'reopen it.');
    }
}
