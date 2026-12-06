<?php

namespace Tests\Unit\Ci;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `J15` / `GAP-300` — THE KEYBOARD HARNESS CAN SEE THE TWO-TONE INDICATOR IT WILL BE ASKED ABOUT.
 * =================================================================================================
 *
 * THE OWNER'S RULING OF 2026-12-06 CAME WITH A CONDITION: *"measure it, do not assert it"* — hold
 * the real-browser capture for the consolidated stage, but write the harness now, so that capture
 * is **a run rather than a build**. This is the half of that condition that can be executed today.
 *
 * WHY IT MATTERS MORE THAN IT LOOKS. `tests/Support/bin/check-storefront-keyboard-live.cjs` read
 * the indicator as ONE band: the outline if there was one, a box-shadow otherwise. Every one of the
 * 104 weak-indicator findings is that single band — the `--ss-focus-ring` token — measured against
 * a brand-coloured bar. `public/css/storefront-keyboard.css` now draws THREE bands, and an
 * instrument that still looked only at the middle one would find the same token at the same 1.02:1
 * on techzonix's purple, never look at the white band 2px inside it, and print the same 104 after
 * the remedy as before it. **A measurement that cannot see the fix is worse than no measurement,
 * because it is believed** — and it would have been believed by the consolidated capture, which is
 * the one run nobody re-runs by hand.
 *
 * SO THE INSTRUMENT IS EXERCISED, NOT INSPECTED. The arithmetic half of that harness is pure: hand
 * it the computed-style strings Chromium produces and it answers without a browser, a fixture or
 * ten minutes. Re-implementing the band parse in PHP to avoid running it would be the
 * second-copy-of-a-figure hazard `CLAUDE.md` §3 records, and the second copy is always the one that
 * is wrong AND passing. This runs the real file.
 *
 * AND THE NEGATIVE CONTROL IS THE DECISIVE CASE. A verdict change that makes a figure smaller must
 * be shown not to have made the ORIGINAL defect invisible, so the pre-remedy shape — one opaque
 * outline on techzonix's purple, exactly what produced the 104 — is driven through the extended
 * reading and must still come out below 3:1 with no rescuing pair.
 *
 * IT DEPENDS ON `node`, DELIBERATELY, AND FAILS RATHER THAN SKIPS IF IT IS ABSENT.
 * `CLAUDE.md` §3: a conditionally-skipped test would break the declared outcome set.
 * `PerformanceComparabilityIsReachableTest` makes the same choice in the same suite for the same
 * reason. This is NOT a reversal of the decision recorded in
 * `StorefrontKeyboardMeasurementTest::test_the_live_harnesses_in_page_instrument_has_no_backtick_in_it()`,
 * which stays pure PHP: a stray backtick is a whole class catchable structurally, whereas contrast
 * arithmetic cannot be checked without being performed.
 */
class StorefrontKeyboardBandReadingIsLiveTest extends TestCase
{
    private const HARNESS = 'tests/Support/bin/check-storefront-keyboard-live.cjs';

    /**
     * The three brand colours the ruling rests on, as this repository's themes declare them.
     *
     * Each is a `--primary-color` read out of the theme's own stylesheet, and each is a surface a
     * focus ring really lands on: techzonix's purple utility bar, greentic's green search bar,
     * stylique's coral swiper arrow.
     */
    private const BRAND_SURFACES = [
        'techzonix purple' => 'rgb(153, 82, 224)',
        'greentic green' => 'rgb(57, 132, 60)',
        'stylique coral' => 'rgb(248, 121, 108)',
    ];

    /** What `storefront-keyboard.css` resolves to in a browser, token by token. */
    private const TWO_TONE_SHADOW = 'rgb(255, 255, 255) 0px 0px 0px 2px, '
        . 'rgb(11, 18, 32) 0px 0px 0px 6px';

    private const TOKEN_OUTLINE = 'solid|2px|rgb(79, 119, 192)|2px';

    #[Test]
    public function test_the_harness_reads_all_three_bands_of_the_authorised_indicator(): void
    {
        $read = $this->read(self::TOKEN_OUTLINE, self::TWO_TONE_SHADOW, 'rgb(255, 255, 255)');

        $this->assertSame(3, count($read['bands']), 'the harness no longer reads three bands from '
            . 'the indicator the storefront declares, so its weak-indicator verdict is being taken '
            . 'over part of the ring. Bands read: ' . json_encode($read['bands']));

        /* ORDERED OUTWARD BY THE BAND'S OUTER EDGE, because the two-tone argument is about bands
           that TOUCH. White fills 0..2px, the token outline 2..4px, the near-black 4..6px. An
           order that put the token first would pair white with near-black across it. */
        $this->assertSame(
            [['255', '255', '255'], ['79', '119', '192'], ['11', '18', '32']],
            array_map(static fn (array $band): array => $band['colour'], $read['bands']),
            'the bands are no longer ordered white -> token -> near-black. The pairing compares '
            . 'CONSECUTIVE bands, so the order is part of the measurement, not presentation.'
        );
    }

    #[Test]
    public function test_the_harness_clears_the_indicator_on_every_brand_surface(): void
    {
        foreach (self::BRAND_SURFACES as $name => $surface) {
            $read = $this->read(self::TOKEN_OUTLINE, self::TWO_TONE_SHADOW, $surface);

            /* THE RING ITSELF IS STILL BAD ON THESE SURFACES AND THE HARNESS STILL SAYS SO. The
               figure the owner ruled on is not being retired by the remedy, and a run that stopped
               reporting it would have erased its own evidence. */
            $this->assertLessThan(3.0, (float) $read['ringRatio'], sprintf(
                'the token ring now reads %s:1 on %s. That is the figure J15 rests on; if it has '
                . 'really changed, the ruling and the 104 both need re-reading.',
                $read['ringRatio'],
                $name
            ));

            $this->assertGreaterThanOrEqual(3.0, (float) $read['bandFloor'], sprintf(
                'no band of the authorised indicator clears 3:1 on %s (%s). Best band %s:1. The '
                . 'whole point of the two-tone build is that one of the two fixed tones always '
                . 'does. Bands: %s',
                $name,
                $surface,
                $read['bandFloor'],
                json_encode($read['bands'])
            ));

            /* The pair rule is the one WCAG's Focus Appearance understanding names, and it holds
               here independently of the background — so the stop is conformant twice over. */
            $this->assertGreaterThanOrEqual(3.0, (float) $read['bestPair'], sprintf(
                'the adjacent band pair is only %s:1 apart on %s, so the two-tone mechanism does '
                . 'not hold and the indicator depends on the background after all.',
                $read['bestPair'],
                $name
            ));
        }
    }

    /**
     * THE NEGATIVE CONTROL: the pre-remedy indicator must still be reported as weak.
     *
     * Same surface, same instrument, one band — the shape that produced all 104 findings. If this
     * came out conformant, the extension would have deleted the defect rather than measured the
     * fix, and the consolidated capture would print a clean sweep over a storefront whose CSS had
     * been reverted.
     */
    #[Test]
    public function test_the_single_band_ring_is_still_weak_on_a_brand_surface(): void
    {
        $read = $this->read(self::TOKEN_OUTLINE, 'none', self::BRAND_SURFACES['techzonix purple']);

        $this->assertSame(1, count($read['bands']),
            'premise: a focus state with no box-shadow should read as ONE band, so this control is '
            . 'measuring the pre-remedy shape. Read: ' . json_encode($read['bands']));

        $this->assertLessThan(3.0, (float) $read['bandFloor'], sprintf(
            'the single-band ring now reads %s:1 on techzonix purple. The harness has stopped '
            . 'reporting the very defect the 104 is, which is the one direction this extension '
            . 'must never get wrong.',
            $read['bandFloor']
        ));

        $this->assertSame('none', $read['bestPair'], 'one band cannot form a pair, so the two-tone '
            . 'rule must not be applicable here. It reported ' . $read['bestPair']);
    }

    /**
     * AND A LATENT PARSE DEFECT THE EXTENSION FOUND AND FIXED, PINNED SO IT CANNOT RETURN.
     *
     * The old box-shadow branch handed the WHOLE computed declaration to a bare digit scan, so
     * `rgb(11, 18, 32) 0px 0px 0px 6px` gave it seven numbers: it took `11,18,32` as the colour and
     * the fourth number — the `0px` x-offset — as the ALPHA, and then called a fully opaque ring
     * invisible. A stop whose only indicator is a box-shadow would have been reported as having NO
     * indicator at all. It never bit, because every measured stop also carries an outline and that
     * branch returns first; it would have bitten the first theme to drop the outline.
     */
    #[Test]
    public function test_an_opaque_box_shadow_only_ring_is_not_read_as_invisible(): void
    {
        $read = $this->read('none|0px|rgb(0, 0, 0)|0px', 'rgb(11, 18, 32) 0px 0px 0px 6px',
            'rgb(255, 255, 255)');

        $this->assertSame(1, count($read['bands']),
            'an opaque box-shadow ring with no outline reads as no band at all, which is the digit '
            . 'scan bug returning. Read: ' . json_encode($read['bands']));

        $this->assertFalse($read['bands'][0]['invisible'],
            'an opaque box-shadow ring is being read as invisible again');
    }

    /**
     * AND THE MUTATION ROSTER FOR THIS WORK STILL MEASURES SOMETHING.
     *
     * Nine mutations — six over the focus layer, three over the harness's band reading — are
     * recorded in `tests/Support/bin/mutate-two-tone-focus-indicator.py` and were ALL CAUGHT on
     * 2026-12-06. Two of the five are the PLATFORM SITE's defect imported: the rule stops matching
     * `<input>`, then `<textarea>`, and the selector-coverage census must redden for both — a ring
     * with perfect contrast that never paints on a text input is worth nothing, and that lane
     * measured exactly that hole at 1.15:1 in dark mode. A roster's anchors are quoted source, so an unrelated edit to either file turns a
     * mutation into a no-op that prints `NOT APPLIED, proves nothing` in a run nobody performs.
     * `--check` asserts every anchor occurs exactly once and every filter names a real method, and
     * the SIZE is asserted too, because a checker that read no mutations reports success.
     *
     * It lives here rather than in `ShopperFavouritesMutationRosterIsLiveTest` because that class
     * is named for two shopper rows and this roster belongs to the focus ruling; the two files make
     * the same assertion about different work.
     */
    #[Test]
    public function test_the_two_tone_mutation_roster_is_still_live(): void
    {
        $roster = base_path('tests/Support/bin/mutate-two-tone-focus-indicator.py');

        $this->assertFileExists($roster);

        $output = [];
        $status = 0;
        exec(escapeshellcmd('python3') . ' ' . escapeshellarg($roster) . ' --check 2>&1',
            $output, $status);

        $printed = implode("\n", $output);

        $this->assertSame(0, $status,
            "the two-tone mutation roster no longer measures what it says:\n" . $printed);
        $this->assertStringContainsString('roster=9', $printed,
            "the roster's size changed; update the figure here and in "
            . 'docs/development/phase-3/PHASE-03-J15-TWO-TONE-FOCUS-INDICATOR.md, which records '
            . 'which mutations were run and what each one is for');
    }

    /**
     * Drive the harness's own band reading over one computed focus state.
     *
     * @return array{bands: list<array{kind: string, colour: list<string>, reach: int|float, invisible: bool}>, ringRatio: string, bandFloor: string, bestPair: string}
     */
    private function read(string $outline, string $boxShadow, string $parentBackdrop): array
    {
        $path = base_path(self::HARNESS);

        $this->assertFileExists($path, 'premise: the storefront keyboard harness is missing, so '
            . 'nothing below measured anything.');

        $probe = <<<'JS'
            const h = require(process.argv[1]);
            const after = {
                outline: process.argv[2],
                boxShadow: process.argv[3],
                parentBackdrop: process.argv[4],
                backdrop: process.argv[4],
            };
            const bands = h.indicatorBands(after);
            const surface = (b) => h.rgba(b.drawnOn === 'parent' ? after.parentBackdrop : after.backdrop).slice(0, 3);
            const ratios = bands.map((b) => h.contrast(b.colour.slice(0, 3), surface(b)));
            const pairs = h.adjacentBandPairs(bands).map((p) => p.ratio);
            const ring = h.rgba(String(after.outline).split('|')[2] || '');
            process.stdout.write(JSON.stringify({
                bands: bands.map((b) => ({
                    kind: b.kind,
                    colour: b.colour.slice(0, 3).map(String),
                    reach: b.reach,
                    invisible: b.invisible,
                })),
                ringRatio: ring
                    ? h.contrast(ring.slice(0, 3), h.rgba(after.parentBackdrop).slice(0, 3)).toFixed(2)
                    : 'none',
                bandFloor: ratios.length ? Math.max(...ratios).toFixed(2) : 'none',
                bestPair: pairs.length ? Math.max(...pairs).toFixed(2) : 'none',
            }));
            JS;

        $command = escapeshellcmd('node')
            . ' -e ' . escapeshellarg($probe)
            . ' ' . escapeshellarg($path)
            . ' ' . escapeshellarg($outline)
            . ' ' . escapeshellarg($boxShadow)
            . ' ' . escapeshellarg($parentBackdrop)
            . ' 2>&1';

        $output = (string) shell_exec($command);
        $read = json_decode($output, true);

        $this->assertIsArray($read, 'premise: the harness band reading produced no JSON. This case '
            . 'requires `node` on PATH and FAILS rather than skips without it, because a '
            . 'conditionally-skipped test would break the declared outcome set (CLAUDE.md §3). '
            . "Output was:\n" . $output);

        return $read;
    }
}
