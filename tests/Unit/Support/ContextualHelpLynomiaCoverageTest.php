<?php

namespace Tests\Unit\Support;

use App\Support\Docs\DocumentationLibrary;
use App\Support\Help\ContextualHelp;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `SUPPORT-002` — THE LAST DEFERRAL IN THE CONTEXTUAL-HELP MAP, AND THE DECISION THAT CLOSED IT.
 * =================================================================================================
 *
 * `ContextualHelp::SEGMENTS_WITH_NO_MERCHANT_HELP` held 104 declared segments, and its own docblock
 * said that **one of them was a deferral and not a statement**:
 *
 *     *"DEFERRED, and named as a deferral rather than as a decision: 33 screens, the largest single
 *      gap left in this map. `lynomia.*` is the first-party chat and campaign module and this
 *      requirement's documentation corpus has no article about it. Writing one would mean
 *      describing a module this slice has not driven ... so it is declared, counted, and left for
 *      whoever covers that module's help."*
 *
 * That reason was honest about what it was. It was also a reason that expires on nobody's calendar:
 * the next slice has the same reason available to it, and the requirement stays unbuilt while every
 * census stays green — a coverage gate cannot tell a deferral from a statement, because both are a
 * string with a reason in it. **DECIDED 2026-12-06 under the December directive, which says in
 * terms not to pick a conservative option that leaves an approved feature permanently unbuilt:**
 * the module was read, four bilingual articles were written from its own screens, and `lynomia` is
 * now mapped like any other segment.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS IS A SEPARATE FILE FROM THE COVERAGE CENSUS
 * -------------------------------------------------------------------------------------------------
 *
 * `ContextualHelpPanelCoverageTest` asks *"is every merchant screen mapped OR declared"*, and it
 * was GREEN the whole time `lynomia` was deferred — correctly, because a declared segment satisfies
 * it. So the census can never be the instrument for this decision; it is satisfied by either
 * answer. What is asserted here is the stronger claim the map now makes: **that no entry in the
 * exclusion list is a deferral at all.** The detector is driven against a fixture in both
 * directions, because a scan for a word is exactly the shape that silently stops matching.
 */
final class ContextualHelpLynomiaCoverageTest extends TestCase
{
    /**
     * The vocabulary a deferral is written in. Enumerated as the DANGEROUS set deliberately and
     * with its limit stated: this cannot be inverted into a safe set, because "a reason that states
     * why a screen carries no help" is prose and has no enumerable form. So the detector is driven
     * on a fixture that carries each word, and `test_the_deferral_detector_recognises_a_deferral`
     * is what stops it decaying into a scan that matches nothing.
     */
    private const DEFERRAL_WORDS = ['deferred', 'deferral', 'for now', 'left for whoever', 'to do later', 'not yet written'];

    /**
     * The module's merchant screens, named by ROUTE and not by segment.
     *
     * Named by route because the implementation keys on the segment, so asserting the segment
     * against itself would prove nothing — `ContextualHelpPanelCoverageTest` makes the same
     * argument for its own floor. And every one is checked against the ROUTER below: this list
     * read `lynomia.index` when it was first written, which is not a route this module declares
     * (`overview` is), and `surfaceForRoute()` answered `messaging` for it anyway because the
     * match is on the first segment. A list of screens that do not exist is a floor that cannot
     * fall.
     *
     * `LynomiaChat` IS reachable in a test with `add_on_managers` EMPTY — it is one of the two
     * modules in `PackageServiceProvider::register()`'s `$staticAddons`, so its routes resolve
     * here. That premise is what makes `Route::has()` meaningful below rather than vacuously
     * false for every WorkDo module.
     */
    private const LYNOMIA_SCREENS = [
        'lynomia.overview',
        'lynomia.inbox',
        'lynomia.campaigns',
        'lynomia.audiences',
        'lynomia.automation',
        'lynomia.templates',
    ];

    #[Test]
    public function test_the_chat_and_campaign_module_resolves_a_help_surface(): void
    {
        foreach (self::LYNOMIA_SCREENS as $route) {
            $this->assertTrue(
                \Illuminate\Support\Facades\Route::has($route),
                $route.' is not a registered route, so naming it here measures nothing: '
                . '`surfaceForRoute()` answers from the first segment and would resolve '
                . '`messaging` for a route that does not exist.'
            );

            $this->assertSame(
                'messaging',
                ContextualHelp::surfaceForRoute($route),
                $route.' resolves no contextual-help surface. This was the one DEFERRED entry in '
                . 'the exclusion map and it was closed by writing the help, not by relabelling it; '
                . 'a change that un-maps it is putting the deferral back.'
            );
        }
    }

    /**
     * THE SEGMENT IS NO LONGER DECLARED HELP-FREE, AND THE TWO LISTS STILL CANNOT BOTH HOLD IT.
     *
     * `no_segment_is_both_mapped_and_declared_without_help` already refuses the overlap, so this
     * case is about which side of it `lynomia` sits on — the overlap test passes whichever list
     * holds it alone.
     */
    #[Test]
    public function test_the_module_is_not_declared_as_carrying_no_merchant_help(): void
    {
        $this->assertArrayNotHasKey(
            'lynomia',
            ContextualHelp::SEGMENTS_WITH_NO_MERCHANT_HELP,
            'the chat module is back in the exclusion map.'
        );

        $this->assertArrayHasKey('lynomia', ContextualHelp::routeSegments());
    }

    /** NO REMAINING EXCLUSION IS A DEFERRAL — the claim the map could not make before. */
    #[Test]
    public function test_no_declared_exclusion_is_a_deferral(): void
    {
        $deferrals = [];

        foreach (ContextualHelp::SEGMENTS_WITH_NO_MERCHANT_HELP as $segment => $reason) {
            if ($this->readsAsADeferral((string) $reason)) {
                $deferrals[] = $segment;
            }
        }

        $this->assertSame(
            [],
            $deferrals,
            count($deferrals).' declared exclusion(s) read as a DEFERRAL rather than as a statement '
            . 'that the screen should not carry merchant help: '.implode(', ', $deferrals).". \n"
            . "A deferral in this list is invisible to the coverage census, which is satisfied by \n"
            . "any declared segment. Either write the help and map the segment -- which is what \n"
            . "`lynomia` did on 2026-12-06 -- or state the reason the screen is not a merchant \n"
            . 'screen. "Nobody has written it yet" is not that reason.'
        );
    }

    /** THE OTHER DIRECTION: the detector really recognises the wording it is looking for. */
    #[Test]
    public function test_the_deferral_detector_recognises_a_deferral(): void
    {
        $this->assertTrue(
            $this->readsAsADeferral(
                'DEFERRED, and named as a deferral rather than as a decision: 33 screens, the '
                . 'largest single gap left in this map.'
            ),
            'the detector does not recognise the exact wording this decision removed, so '
            . 'test_no_declared_exclusion_is_a_deferral would pass against the state it exists to '
            . 'refuse.'
        );

        foreach (self::DEFERRAL_WORDS as $word) {
            $this->assertTrue($this->readsAsADeferral('A reason containing '.$word.' in it.'), $word);
        }

        $this->assertFalse(
            $this->readsAsADeferral(
                'The PLATFORM\'s own public website and add-on marketplace. A merchant never '
                . 'reaches it.'
            ),
            'the detector reads a legitimate statement as a deferral, so every real exclusion '
            . 'would be a finding.'
        );
    }

    /**
     * EVERY ARTICLE THE NEW SURFACE NAMES EXISTS **PER LOCALE**.
     *
     * Per locale and not once: `DocumentationLibrary`'s fallback is deliberately visible, so an
     * article that exists only in English resolves for an Arabic reader and a one-locale assertion
     * photographs that as working. This is `ContextualHelpTest`'s first case applied to the four
     * articles written with this decision, here rather than there because the id list is the thing
     * this change added.
     */
    #[Test]
    public function test_the_new_surfaces_articles_exist_in_both_languages(): void
    {
        $ids = ContextualHelp::SURFACES['messaging'] ?? null;

        $this->assertIsArray($ids);
        $this->assertNotSame([], $ids, 'the messaging surface names no articles, so the help panel '
            . 'opens on nothing — which the class docblock calls worse than not offering it.');

        $published = DocumentationLibrary::published();

        foreach (['en', 'ar'] as $locale) {
            foreach ($ids as $id) {
                $this->assertArrayHasKey(
                    $id,
                    $published[$locale]['articles'] ?? [],
                    $id.' is not published in '.$locale.'. An id that names nothing is the one way '
                    . 'this map can fail.'
                );
            }
        }
    }

    /** The Arabic is really Arabic, and really different prose — not the English pair twice. */
    #[Test]
    public function test_the_arabic_articles_are_not_the_english_ones(): void
    {
        $published = DocumentationLibrary::published();
        $en = $published['en']['articles'] ?? [];
        $ar = $published['ar']['articles'] ?? [];

        foreach (ContextualHelp::SURFACES['messaging'] as $id) {
            $english = (string) ($en[$id]['title'] ?? '');
            $arabic = (string) ($ar[$id]['title'] ?? '');

            $this->assertNotSame('', $arabic);
            $this->assertNotSame(
                $english,
                $arabic,
                $id.'\'s Arabic title is identical to its English one, which is what an untranslated '
                . 'file looks like at HTTP 200.'
            );

            $this->assertSame(
                1,
                preg_match('/\p{Arabic}/u', $arabic),
                $id.'\'s Arabic title carries no Arabic character.'
            );
        }
    }

    private function readsAsADeferral(string $reason): bool
    {
        $lower = mb_strtolower($reason);

        foreach (self::DEFERRAL_WORDS as $word) {
            if (str_contains($lower, $word)) {
                return true;
            }
        }

        return false;
    }
}
