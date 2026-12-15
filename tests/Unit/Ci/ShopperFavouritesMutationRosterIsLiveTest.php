<?php

namespace Tests\Unit\Ci;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `CUST-005` AND `CUST-003` — THE MUTATION ROSTERS STILL MEASURE SOMETHING.
 * =================================================================================================
 *
 * THE FIFTH WAY A MUTATION RUN LIES, asked in seconds instead of twenty minutes. A roster's
 * anchors are quoted source and its filters are quoted method names, so an unrelated edit to
 * either file silently turns a mutation into a no-op: `anchor appears 0 times -- NOT APPLIED,
 * proves nothing`, printed only by a run nobody performs. `tests/Support/bin/mutate.py`'s own
 * docstring records FOUR dead anchors found that way on 2026-12-03, two of them killed by the very
 * fixes they guarded.
 *
 * So this asks each harness's `--check`, which asserts every anchor occurs EXACTLY ONCE in its file
 * and every filter names a method that exists. It runs nothing and changes nothing.
 *
 * THE ROSTER SIZE IS ASSERTED TOO, because a checker that read no mutations at all reports success
 * — the same failure as a regex that matches nothing. Each size is the set recorded in that slice's
 * document (`docs/development/phase-3/PHASE-03-CUST-005-SHOPPER-FAVOURITES.md` and
 * `docs/development/phase-3/PHASE-03-CUST-003-CATALOGUE-SEARCH-NO-SCRIPT.md`), each of which says
 * which mutations were run and what each one is for; a further mutation is welcome and should
 * arrive with the number here.
 *
 * THE CATALOGUE ROSTER WENT 9 -> 13 ON 2026-12-06, when the mobile search popup was closed on the
 * same terms as the header: four copies of the component, and the toggle that opens it. One of
 * those four SURVIVED its first run and that survival is the whole reason the popup case is now a
 * data provider rather than a loop — see the docblock on
 * `ShopperCatalogueSearchWithoutJavascriptTest::test_the_mobile_search_popup_is_a_real_get_form()`.
 *
 * THE `GAP-335` ROSTER (12) ARRIVED 2026-12-14 with the review-author predicate, and it EARNED ITS
 * KEEP BEFORE IT WAS COMMITTED: its cast mutation SURVIVED the first version of the strictness case,
 * because that case posted ids that coerce to **1, the platform operator**, whom the tenant limb
 * refuses anyway — the refusal was arriving for the right reason by accident. The case now posts
 * values that coerce to the store's own owner. Two of the eleven are aimed at the writer census and
 * the reachability assertion rather than at behaviour, because those two are the BOUND on a
 * per-writer decision and no behavioural case can see a seventh writer appear.
 *
 * **THAT FIGURE READ 11 AGAINST A MAP OF 12 UNTIL 2026-12-14** — the roster gained its `M10`
 * (`input()` versus `all()`) after the paragraph was written, and nothing asserts the PROSE, only
 * the map. Corrected by the lane that added the `GAP-335-R1` roster beside it, which is the one
 * reader of both. CLAUDE.md §3: a duplicated figure is only safe if something checks it — so if you
 * are about to update a number in this docblock, consider whether the sentence needs it at all.
 *
 * THE `GAP-335-R1` ROSTER (17) ARRIVED THE SAME DAY with the PASSIVE half of that same column: the
 * merchant-panel writer assigned nothing, so every panel review carried `user_id = 1` — the
 * platform operator — and both storefront product-detail doors published that address with no
 * attacker request at all. Four of its seventeen (R6-R8, R2b/R2c aside) mutate the WRITER's
 * predicate and name a READER case, because the reader CALLS `authorRefusalFor()` instead of
 * copying it; if the two ever stop sharing, those entries survive and say so, and no behavioural
 * case can see a second copy appear. R12 mutates `landingpage()`'s eager load to a BARE
 * `with('UserData')` — the spelling that carries every `users` column into a serialised row, which
 * no `->email` grep and no behavioural case can see — and R13 is a DECLARED SURVIVOR whose
 * equivalence argument is written beside it.
 *
 * THE D-26 ROSTER (8) ARRIVED 2026-12-06 with the ruling that sends a scripted search to the
 * catalogue instead of the error page. THREE of its eight survived their first run and none of the
 * three was a code defect: one mutated a CALL SITE the case ran in isolation, and two were
 * satisfied by the comments this slice itself wrote about the change — the census-reads-comments
 * trap, inside the fix for it. §9.5 of the catalogue-search document names each.
 */
class ShopperFavouritesMutationRosterIsLiveTest extends TestCase
{
    /** roster => the size recorded in that slice's document. */
    private const ROSTERS = [
        'tests/Support/bin/mutate-shopper-favourites-no-script.py' => 9,
        'tests/Support/bin/mutate-catalogue-search-no-script.py' => 13,
        'tests/Support/bin/mutate-d26-catalogue-search-redirect.py' => 8,
        'tests/Support/bin/mutate-item11-catalogue-filter-panel.py' => 12,
        'tests/Support/bin/mutate-item12-favourites-pagination.py' => 7,
        'tests/Support/bin/mutate-item13-14-favourites-badge.py' => 9,
        'tests/Support/bin/mutate-prd005-refused-selection-restore.py' => 9,
        'tests/Support/bin/mutate-cust003-typeahead-and-price-band.py' => 15,
        'tests/Support/bin/mutate-cust005-favourites-mailer-tenancy.py' => 6,
        'tests/Support/bin/mutate-cust005-order-mail-product-table.py' => 5,
        'tests/Support/bin/mutate-prd003-shopper-journey.py' => 31,
        'tests/Support/bin/mutate-prd004-order-record.py' => 27,
        'tests/Support/bin/mutate-prd006-storefront-slot.py' => 17,
        'tests/Support/bin/mutate-memo-view-finder.py' => 7,
        'tests/Support/bin/mutate-gap335-review-author-tenancy.py' => 12,
        'tests/Support/bin/mutate-gap335r1-review-author-disclosure.py' => 17,
    ];

    #[Test]
    public function test_every_anchor_and_filter_in_the_shopper_rosters_is_still_live(): void
    {
        foreach (self::ROSTERS as $relative => $size) {
            $roster = base_path($relative);

            $this->assertFileExists($roster);

            $output = [];
            $status = 0;
            exec(escapeshellcmd('python3') . ' ' . escapeshellarg($roster) . ' --check 2>&1', $output, $status);

            $printed = implode("\n", $output);

            $this->assertSame(0, $status,
                $relative . " no longer measures what it says:\n" . $printed);
            $this->assertStringContainsString('roster=' . $size, $printed,
                $relative . "'s size changed; update the figure here and in the slice document, "
                . 'which records which mutations were run and what each one is for');
        }
    }
}
