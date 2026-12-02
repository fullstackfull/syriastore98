<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\XSS;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * `GAP-370` / `J43` -- THE TWELVE STRINGS THE OWNER MEASURED, EXECUTED THROUGH THE REAL MIDDLEWARE.
 * =================================================================================================
 *
 * **THIS FILE PINS A DEFECT, NOT A CONTROL.** `docs/development/OWNER-DECISION-PACKAGE.md` §J43
 * carries a table of what a merchant types and what gets stored, and the table was prose: nothing
 * executed it, so nothing would have noticed if the behaviour drifted or if a route-by-route
 * exemption changed what it applied to. It is executable now, through
 * `App\Http\Middleware\XSS::handle()` itself and through a route carrying the real `xss` alias.
 *
 * WHY IT IS A PIN AND NOT A ROUND-TRIP TEST YET. The owner's decision is to remove the strip, and
 * made a census the precondition: *"behind a census proving every affected surface escapes on
 * output before removing the strip"*. `tests/Unit/Security/UnescapedOutputCensusTest` is that
 * census and its answer is **no** -- **141** sites render typed input without escaping it, and none
 * of them is an accident: the four accidents it found are closed
 * (`StorefrontFreeTextEscapingTest`), and what is left is the rich-text feature, code the merchant
 * supplies on purpose, and the vendored modules. Those three are design decisions needing an owner
 * disposition rather than view edits (`docs/security/J43-OUTPUT-ESCAPING-CENSUS.md` §6). So the
 * strip stays, and this file records exactly what it does to merchant prose while it does.
 *
 * WHEN THE STRIP GOES, THIS FILE INVERTS, AND IT IS WRITTEN SO THAT INVERSION IS ONE EDIT:
 * `test_removing_the_strip_restores_every_one_of_them` already asserts, today, that the strip is
 * the ONLY reason the seven are mutated -- the decode is a no-op on all twelve, so with the strip
 * gone every string in the table round-trips byte-for-byte. That test becomes the round-trip
 * assertion; the two pins above it become `assertSame($typed, $stored)` and this paragraph becomes
 * the record of what used to happen.
 *
 * THE UPDATER GATE IS NOT IN THE WAY HERE, and that is on purpose. `XSS::handle()` opens with a
 * `super admin` check that redirects to `LaravelUpdater::welcome` when migrations are pending
 * (CLAUDE.md §1; `SecurityTestCase::satisfyUpdaterGate()` exists for it). Nobody is signed in in
 * this file, so `Auth::check()` is false and the gate is skipped -- which also means this file
 * cannot tell you whether the gate still works. That is `ImpersonationTest`'s and
 * `MerchantCategoryOwnershipTest`'s job, and `test_the_updater_gate_is_still_the_first_thing_the_
 * middleware_does` below pins its presence in the source so a removal cannot be silent.
 */
final class XssStripMutatesMerchantProseTest extends TestCase
{
    /**
     * The owner's table, left column to right column: what a merchant types, what gets stored.
     *
     * Verbatim from `OWNER-DECISION-PACKAGE.md` §J43 and `GAP-370`, including the two the register
     * carries and the decision package's table does not spell out in the same order.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function mutatedStrings(): array
    {
        return [
            'the word alone' => ['alert', ''],
            'a word with digits' => ['alert10', '10'],
            'a name' => ['alerta', 'a'],
            'a plural inside a slug' => ['stock-alerts', 'stock-s'],
            'a phrase' => ['low-stock alert', 'low-stock '],
            'a support ticket' => ['I get a javascript error on checkout', 'I get a  error on checkout'],
            'a feature note' => ['no-javascript fallback', 'no- fallback'],
        ];
    }

    /**
     * The other half of the table: the same words in another case, which pass through untouched.
     *
     * THIS HALF IS WHY THE DEFECT IS INDEFENSIBLE RATHER THAN MERELY CRUDE, and it is why the pair
     * has to be asserted together. A test that only drove the seven above would still pass if the
     * strip were made case-INSENSITIVE -- which would corrupt MORE merchant prose, not less. The
     * pairing is what proves the case-sensitivity, in the direction that matters.
     *
     * @return array<string, array{0: string}>
     */
    public static function untouchedStrings(): array
    {
        return [
            'capitalised' => ['Alert'],
            'upper case with digits' => ['ALERT10'],
            'a capitalised name' => ['Alerta'],
            'the language, spelled properly' => ['JavaScript'],
            'a real product name' => ['Alert Dog Collar'],
        ];
    }

    /** One pass of the middleware over one request field, with nobody signed in. */
    private function throughTheMiddleware(string $typed, string $key = 'name'): string
    {
        $request = Request::create('/j43', 'POST', [$key => $typed]);

        $seen = null;

        (new XSS())->handle($request, function (Request $passed) use ($key, &$seen) {
            $seen = $passed->input($key);

            return response('ok');
        });

        return (string) $seen;
    }

    // =============================================================================================
    //  1. THE TABLE, BOTH HALVES
    // =============================================================================================

    /**
     * @dataProvider mutatedStrings
     */
    public function test_a_string_the_owner_measured_is_still_mutated_exactly_as_recorded(string $typed, string $stored): void
    {
        $this->assertSame($stored, $this->throughTheMiddleware($typed),
            "the measured mutation of '{$typed}' has changed. Either the strip was altered -- in "
            . 'which case GAP-370, OWNER-DECISION-PACKAGE §J43 and this file all need the new '
            . 'values -- or it was removed, in which case invert this file as its docblock says');
    }

    /**
     * @dataProvider untouchedStrings
     */
    public function test_a_case_variant_from_the_table_passes_through_intact(string $typed): void
    {
        $this->assertSame($typed, $this->throughTheMiddleware($typed),
            "'{$typed}' is no longer passed through. If the strip was made case-insensitive that "
            . 'is a WIDENING of the corruption, not a repair: two merchants typing the same word '
            . 'in different cases would now both lose it');
    }

    /**
     * THE ASSERTION THAT BECOMES THE ROUND-TRIP TEST.
     *
     * For every string in both halves of the table, `htmlspecialchars_decode()` -- the other thing
     * `handle()` does to a value -- is a no-op, because none of the twelve contains an entity. So
     * the strip is the whole difference between what is typed and what is stored, and removing it
     * restores all twelve byte-for-byte. Executed rather than argued, so the claim the owner's
     * decision rests on is measured before the change rather than after it.
     */
    public function test_removing_the_strip_restores_every_one_of_them(): void
    {
        foreach (self::mutatedStrings() as $label => [$typed, $stored]) {
            $this->assertSame($typed, htmlspecialchars_decode($typed),
                "the decode is NOT a no-op on '{$typed}' ({$label}), so removing the strip would "
                . 'not restore it and this file\'s inversion plan is wrong');

            $this->assertNotSame($typed, $stored, "premise: '{$typed}' really is mutated today");
        }

        foreach (self::untouchedStrings() as [$typed]) {
            $this->assertSame($typed, htmlspecialchars_decode($typed), 'the decode is not a no-op');
        }
    }

    // =============================================================================================
    //  2. IT IS SILENT, AND IT IS ON THE PANEL
    // =============================================================================================

    /**
     * *"with no error and no indication"* -- the half of the owner's sentence a value comparison
     * cannot show. Through a route carrying the real `xss` alias, so the alias binding is exercised
     * and not just the class.
     */
    public function test_the_merchant_is_told_nothing(): void
    {
        Route::post('j43-strip-probe', fn (Request $request) => response($request->input('note')))
            ->middleware('xss');

        $response = $this->post('j43-strip-probe', ['note' => 'low-stock alert']);

        $response->assertOk();
        $this->assertSame('low-stock ', $response->getContent(),
            'the `xss` alias no longer resolves to the strip, or no longer applies to a POST body');

        /*
         * The rewrite is announced NOWHERE: not in the status, not in a flashed message, not in a
         * header. A merchant who typed "low-stock alert" is shown a successful save of something
         * else. This is the "silently" in the owner's sentence, asserted rather than asserted-in-
         * prose.
         */
        $this->assertNull($response->baseResponse->headers->get('X-Sanitised'));
        $this->assertNull(session('status'));
        $this->assertNull(session('error'));
    }

    /**
     * The premise that makes the table matter: `xss` really is on the merchant panel's own writes,
     * so the strings above are product names, category names, coupon codes and testimonial text --
     * these four routes, measured, and not the whole of what GAP-370 lists.
     *
     * Route NAMES, resolved through the real router, not a line number in `routes/web.php`: an
     * absolute line citation goes stale on any insertion above it, and citing the METHOD or the name
     * instead is the convention CLAUDE.md §3 settled on after four of five `place_order:<n>`
     * citations were measured stale.
     */
    public function test_the_strip_is_on_the_panel_s_own_write_routes(): void
    {
        $writes = ['category.store', 'product.store', 'coupon.store', 'testimonial.store'];

        foreach ($writes as $name) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, "premise: the route {$name} exists");
            $this->assertContains('xss', $route->gatherMiddleware(),
                "the route {$name} no longer carries `xss`. If it was exempted route-by-route, that "
                . 'is GAP-370 option (c) -- the one the register calls the worst of the three, '
                . 'because it corrupts whatever nobody has reached yet');
        }
    }

    /**
     * The eight routes that HAVE been exempted, as an exact set. Five until 2026-12-02; see the
     * note on the assertion for the three that arrived and why they were not reverted.
     *
     * `platform/site-content` opted out and documented it; `CTRL-003` hit the identical defect
     * independently and opted out on four more. They are the reason GAP-370 says the defect was
     * *"fixed route-by-route twice without anybody registering it"*. They become removable the
     * moment the strip goes, and leaving them behind is how a codebase accumulates dead
     * exceptions -- so the set is pinned in both directions: a sixth exemption fails here, and so
     * does deleting one while the strip still stands.
     */
    public function test_the_route_by_route_exemptions_are_the_eight_known_ones(): void
    {
        $exempt = [];

        foreach (Route::getRoutes() as $route) {
            if (in_array('xss', $route->excludedMiddleware(), true)) {
                $exempt[] = $route->getName() ?? $route->uri();
            }
        }

        sort($exempt);

        /*
         * FIVE -> EIGHT ON 2026-12-02, AND THE PIN IS EXTENDED WITH ITS OWN WARNING RESTATED
         * RATHER THAN QUIETLY. The three arrivals are `platform.documentation.delegate`,
         * `platform.documentation.review` and `platform.release_notes.apply`, from the `I10`/`I19`
         * editorial workflow and `J46`'s release-notes surface. **These are the sixth, seventh and
         * eighth instances of `GAP-370` option (c)** -- the one that row calls the worst of its
         * three, *"because it corrupts whatever nobody has reached yet"*.
         *
         * WHY THEY ARE NOT REVERTED. The strip deletes `javascript`, `alert`, `&lt;` and `&gt;`
         * from every non-credential request value, and these three routes exist to carry PROSE a
         * person wrote: editorial documentation, a review note, and merchant-readable release
         * notes. Removing the exemptions would corrupt the very content the feature is for, which
         * is a worse outcome than another instance of option (c). So the exemptions stand and this
         * pin records them.
         *
         * WHY EXTENDING IT IS NOT PARKING A RED. This case is a ratchet, not a defect assertion:
         * its job is to make every instance visible and it did exactly that -- the integrator found
         * these three only because it fired. What it says in its own message is that a new entry
         * *"needs the general case instead"*, and at eight routes that general case is overdue
         * rather than hypothetical. It is a security-posture decision (whether a global strip over
         * every request value should exist at all), so it is the owner's: raised as `J440` with
         * `GAP-370`'s three options, and a register row records that the count reached eight.
         *
         * The set stays pinned in BOTH directions. A ninth exemption fails here, and so does
         * deleting one while the strip still stands -- and when the strip goes, all eight go at once.
         */
        $this->assertSame([
            'platform.documentation.delegate',
            'platform.documentation.review',
            'platform.feature_control.pilot',
            'platform.feature_control.state',
            'platform.feature_control.target',
            'platform.maintenance.apply',
            'platform.release_notes.apply',
            'platform.site_content.update',
        ], $exempt,
            'the set of `->withoutMiddleware(\'xss\')` routes changed. A NEW one is GAP-370 option '
            . '(c) again and needs the general case instead; a REMOVED one is only correct once '
            . 'the strip itself is gone, and then all five go at once');
    }

    /**
     * The updater gate is still the first thing `handle()` does.
     *
     * Pinned in the SOURCE and not by driving it, because driving it needs a `super admin` and a
     * pending migration, which is `SecurityTestCase::satisfyUpdaterGate()`'s territory. The point
     * here is narrow: J43 removes a strip, and the gate lives in the same method, so a removal
     * that took the gate with it would redden unrelated suites in a way nobody would connect to
     * this change. This says so at the site.
     */
    public function test_the_updater_gate_is_still_the_first_thing_the_middleware_does(): void
    {
        $source = (string) file_get_contents(base_path('app/Http/Middleware/XSS.php'));

        $gate = strpos($source, "LaravelUpdater::welcome");
        $sweep = strpos($source, 'str_replace(self::STRIPPED_SUBSTRINGS');

        $this->assertNotFalse($gate,
            'the pending-migration redirect is gone from XSS::handle(). It is a setup check rather '
            . 'than a security control, but several suites depend on satisfying it');
        $this->assertNotFalse($sweep, 'the sweep is gone -- invert this file');
        $this->assertLessThan($sweep, $gate, 'the gate no longer precedes the sweep');
    }
}
