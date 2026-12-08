<?php

namespace Tests\Unit\Search;

use App\Support\Search\SynonymRegistry;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `CUST-003` / owner decision `J38` — THE CURATED SYNONYM DICTIONARY, AS A MECHANISM.
 * =================================================================================================
 *
 * «مرادفات». This asserts the registry in isolation against a CONTROLLED config, so the cases do
 * not depend on the shipped default (which is a replaceable working default, not a fixed lexicon).
 * The shipped default's presence and wiring are asserted separately at the real doors in
 * `Tests\Feature\Storefront\CuratedSynonymSearchTest`.
 *
 * The registry is modelled on `App\Support\Catalogue\BusinessTypeRegistry` (`J61`): one place asks
 * every question, the config is validated once per process, an empty or malformed config refuses
 * cleanly and nothing throws, and `forget()` is the seam for a config changed mid-process.
 */
final class SynonymRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SynonymRegistry::forget();
    }

    protected function tearDown(): void
    {
        SynonymRegistry::forget();
        parent::tearDown();
    }

    /** Point the registry at a known set of groups for the case that follows. */
    private function withGroups(array $groups): void
    {
        config(['search_synonyms.groups' => $groups]);
        SynonymRegistry::forget();
    }

    /* ======================================================================== expansion */

    #[Test]
    public function test_a_term_expands_to_the_other_members_of_its_group(): void
    {
        $this->withGroups([['tv', 'television', 'تلفاز']]);

        $out = SynonymRegistry::expand('tv');
        sort($out);

        $this->assertSame(['television', 'تلفاز'], $out,
            'a search for one member must expand to the OTHER members of its group, and must not '
            . 'include the typed term itself (the main search limb already matches that).');
    }

    #[Test]
    public function test_expansion_is_symmetric(): void
    {
        $this->withGroups([['tv', 'television', 'تلفاز']]);

        $this->assertContains('tv', SynonymRegistry::expand('television'),
            'the relationship is symmetric: searching television must reach tv.');
        $this->assertContains('tv', SynonymRegistry::expand('تلفاز'),
            'and the Arabic member reaches the English ones.');
    }

    #[Test]
    public function test_the_lookup_is_orthography_and_case_insensitive(): void
    {
        $this->withGroups([['جوال', 'هاتف'], ['tv', 'television']]);

        $this->assertContains('هاتف', SynonymRegistry::expand('جوّال'),
            'a shadda on the typed term must not stop the lookup — it is folded through '
            . 'ArabicSearchText::fold() exactly as the rest of search is.');
        $this->assertContains('television', SynonymRegistry::expand('  TV '),
            'case and surrounding whitespace must not stop the lookup.');
    }

    #[Test]
    public function test_an_unknown_term_expands_to_nothing(): void
    {
        $this->withGroups([['tv', 'television']]);

        $this->assertSame([], SynonymRegistry::expand('qwxyz-not-a-synonym'),
            'an unlisted word must expand to NOTHING, so a search for it behaves exactly as it does '
            . 'with no dictionary at all.');
    }

    #[Test]
    public function test_the_empty_string_and_odd_input_expand_to_nothing(): void
    {
        $this->withGroups([['tv', 'television']]);

        $this->assertSame([], SynonymRegistry::expand(''));
        $this->assertSame([], SynonymRegistry::expand('   '));
    }

    /* ======================================================================== config hardening */

    #[Test]
    public function test_an_empty_or_missing_config_refuses_cleanly(): void
    {
        $this->withGroups([]);
        $this->assertSame([], SynonymRegistry::expand('tv'));
        $this->assertSame([], SynonymRegistry::groups());

        config(['search_synonyms' => null]);
        SynonymRegistry::forget();
        $this->assertSame([], SynonymRegistry::expand('tv'),
            'a missing config section must not throw — the feature is simply off.');
    }

    #[Test]
    public function test_a_group_of_fewer_than_two_usable_members_is_dropped(): void
    {
        $this->withGroups([
            ['tv'],                 // one member — no synonym relationship
            ['', '   '],            // no usable members
            ['sofa', 'couch'],      // the only real group
            'not-even-an-array',
            [['nested'], 'couch'],  // a non-string member is skipped, leaving one — dropped
        ]);

        $this->assertSame([['sofa', 'couch']], SynonymRegistry::groups(),
            'only groups with two or more usable string members express a synonym relationship.');
        $this->assertSame([], SynonymRegistry::expand('tv'),
            'the one-member group gives no expansion.');
    }

    #[Test]
    public function test_duplicate_folds_within_a_group_do_not_produce_duplicate_expansions(): void
    {
        /* 'TV' and 'tv' fold identically; the expansion must carry one, not two. */
        $this->withGroups([['television', 'TV', 'tv']]);

        $out = SynonymRegistry::expand('television');

        $this->assertCount(1, $out,
            'two spellings that fold to the same key are one synonym, not two.');
    }

    #[Test]
    public function test_the_expansion_is_capped(): void
    {
        $big = array_map(static fn (int $i): string => 'term' . $i, range(1, SynonymRegistry::MAX_PER_TERM + 20));
        $this->withGroups([$big]);

        $this->assertLessThanOrEqual(
            SynonymRegistry::MAX_PER_TERM,
            count(SynonymRegistry::expand('term1')),
            'a pathologically large group must not expand into an unbounded query.'
        );
    }

    /* ======================================================================== the shipped default */

    #[Test]
    public function test_the_shipped_default_is_a_non_empty_set_of_real_groups(): void
    {
        /* No injected config: read the file the application ships with. */
        SynonymRegistry::forget();

        $groups = SynonymRegistry::groups();

        $this->assertNotSame([], $groups,
            'the shipped default dictionary is empty. CUST-003 ships a working default (J38), not '
            . 'an empty allowlist — the empty posture is J61/J31, a different decision.');

        foreach ($groups as $group) {
            $this->assertGreaterThanOrEqual(2, count($group),
                'every shipped group must express a real synonym relationship (>= 2 members).');
        }

        /* Pick the first group and prove the registry really expands within it, whatever it is. */
        $first = $groups[0];
        $peers = SynonymRegistry::expand($first[0]);

        $this->assertNotSame([], $peers,
            'the first shipped group does not expand — the default is present but not wired.');
    }
}
