<?php

namespace Tests\Unit\Governance;

use App\Support\Platform\PlatformContent;
use Tests\TestCase;

/**
 * THE FIVE UNWRITTEN POLICIES ARE A RELEASE BLOCKER BY OWNER DECISION, SO THE REGISTER THAT SAYS SO
 * IS ASSERTED RATHER THAN TRUSTED.
 *
 * On 2026-11-30 the owner answered `J44` with "Keep them owed, block release on them." A blocker
 * nobody checks is a sentence, not a blocker — and this repository has the scar tissue to prove it:
 * eleven docblocks carried a stale model-caching figure that nothing asserted, a traceability
 * headline disagreed with its own body for a day, and a gap statement outlived its gap eight times.
 * The rule CLAUDE.md draws from those is that a duplicated fact is only safe if something checks it.
 *
 * BOTH DIRECTIONS, which is the whole point:
 *   - a legal document that is still owed and is NOT named in the register fails here, so a sixth
 *     document cannot be added without the blocker following it;
 *   - a legal document that has acquired text and is STILL named fails here, so the entry has to be
 *     deleted deliberately when the owner supplies the words. A ticked, stale blocker is the failure
 *     mode `.github/known-test-outcomes.json` exists to prevent, and this follows its rule: a
 *     resolved entry is DELETED, never ticked.
 *
 * It asserts no particular NUMBER of documents. Five is today's count, not a requirement, and
 * pinning it would turn the owner supplying one policy into a failing test for the wrong reason.
 */
class ReleaseBlockerRegisterTest extends TestCase
{
    private const REGISTER = 'docs/development/RELEASE-BLOCKERS.md';

    private string $register;

    protected function setUp(): void
    {
        parent::setUp();
        $this->register = file_get_contents(base_path(self::REGISTER));
    }

    public function test_the_premise_that_the_register_and_the_documents_can_both_be_read(): void
    {
        $this->assertNotSame('', trim($this->register), self::REGISTER . ' is empty or unreadable.');
        $this->assertGreaterThan(0, count(PlatformContent::LEGAL_DOCUMENTS),
            'PREMISE: PlatformContent::LEGAL_DOCUMENTS is empty, so every assertion below would be vacuous.');
    }

    /**
     * The register's §1 table must name exactly the legal documents that are still OWED.
     *
     * "Owed" is read from the field registry rather than from the constant, because the constant is
     * only a list of titles — whether a document has WORDS is `default => null` plus `owed => true`
     * on its `legal.<id>.text` field, and that is the thing a release is blocked on.
     */
    public function test_the_register_names_exactly_the_policies_that_are_still_owed(): void
    {
        $fields = PlatformContent::fields();
        $owed = [];
        $written = [];

        foreach (array_keys(PlatformContent::LEGAL_DOCUMENTS) as $id) {
            $key = 'legal.' . $id . '.text';
            $this->assertArrayHasKey($key, $fields,
                "PREMISE: '{$key}' is not a declared content field, so this test cannot tell whether "
                . "the '{$id}' policy is owed. Either the field naming changed or the document is "
                . 'no longer rendered from the registry.');

            $isOwed = ($fields[$key]['owed'] ?? false) === true
                && ($fields[$key]['default'] ?? null) === null;

            $isOwed ? $owed[] = $id : $written[] = $id;
        }

        foreach ($owed as $id) {
            $this->assertMatchesRegularExpression(
                '/^\| `' . preg_quote($id, '/') . '` \| .+ \|$/m',
                $this->register,
                "The '{$id}' policy is still owed — `legal.{$id}.text` has no default and is marked "
                . 'owed — but ' . self::REGISTER . " does not name it in §1's table. The owner's J44 "
                . 'decision blocks release on these, so a policy that is owed must be listed.'
            );
        }

        foreach ($written as $id) {
            $this->assertDoesNotMatchRegularExpression(
                '/^\| `' . preg_quote($id, '/') . '` \| .+ \|$/m',
                $this->register,
                "The '{$id}' policy now HAS text, so it no longer blocks release — but "
                . self::REGISTER . ' still lists it. A resolved blocker is DELETED, not ticked: '
                . "remove its row, and if it was the last one remove §1 with it. (If this is the "
                . 'last policy, say so in the commit, because that closes CTRL-003.)'
            );
        }
    }

    /**
     * The register must not quietly become a second copy of the two things CLAUDE.md §4.1 requires
     * to be tracked SEPARATELY. It may name them and point at their home; it may not restate them.
     */
    public function test_the_register_points_at_the_phase_one_gates_rather_than_copying_them(): void
    {
        $this->assertStringContainsString(
            'docs/development/phase-1/PHASE-01-CLOSURE-EXECUTION.md',
            $this->register,
            'The register must name where the Phase 01 release gates live. CLAUDE.md §4.1 requires '
            . 'them preserved and separately tracked.'
        );

        /*
         * The Phase 01 list's own blocker names. If the register starts carrying these it has become
         * a second copy, which is exactly the drift this file's own §"The rule" forbids.
         */
        foreach (['GATE F schema dump', 'Wildcard DNS'] as $theirs) {
            $this->assertStringNotContainsString($theirs, $this->register,
                "The register restates '{$theirs}', which belongs to PHASE-01-CLOSURE-EXECUTION.md. "
                . 'Two copies of a blocker drift; point at it instead.');
        }
    }

    /**
     * AND THE PAGE MUST STAY HONEST WHILE THE BLOCKER STANDS. The owner chose "no placeholder, no
     * draft, no interim notice", which is only safe because an unpublished document already renders
     * as a summary plus a "not published yet" tag rather than as empty terms. If that behaviour were
     * removed, the blocker would stop being a commercial exposure and start being a live defect — a
     * blank page presented as policy — so the register's claim about it is asserted too.
     */
    public function test_an_owed_policy_still_renders_as_unpublished_rather_than_as_empty_terms(): void
    {
        $view = file_get_contents(base_path('resources/views/platform/legal.blade.php'));

        $this->assertStringContainsString('not published yet', $view,
            'resources/views/platform/legal.blade.php no longer carries the "not published yet" '
            . 'treatment. While the five policies are owed, that tag is the only thing keeping the '
            . 'page from presenting an empty document as terms. The register says so in §1; if the '
            . 'treatment moved, update both.');

        $this->assertStringContainsString('nothing in it is binding on you or on us', $view,
            'The non-binding sentence the register quotes in §1 is gone from the legal page. Either '
            . 'restore it or correct the register — a quotation nothing checks is how a document '
            . 'starts lying.');
    }
}
