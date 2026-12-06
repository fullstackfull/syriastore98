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
 */
class ShopperFavouritesMutationRosterIsLiveTest extends TestCase
{
    /** roster => the size recorded in that slice's document. */
    private const ROSTERS = [
        'tests/Support/bin/mutate-shopper-favourites-no-script.py' => 9,
        'tests/Support/bin/mutate-catalogue-search-no-script.py' => 9,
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
