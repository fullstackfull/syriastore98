<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P2.5-H-03` — THE STRONGEST CLAIM IN THE PROJECT STATE RESTS ON THE WEAKEST EVIDENCE IN IT.
 * =================================================================================================
 *
 * `PROJECT-STATE.md` is the first file CLAUDE.md tells a new or transferred session to open, and it
 * says **"All 24 Premium surfaces were visually accepted by the owner after thirteen corrections"**.
 * Nothing quotes the owner. The document it cites for that,
 * `PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md`, says in its own header *"No design is marked approved,
 * here or anywhere else"* and in §6 that *"the 12 the owner found acceptable remain unsigned too"*,
 * and the Phase 2.5 decision register ends at `D-42` with no entry for the acceptance.
 *
 * THIS TEST DOES NOT DECIDE WHICH DOCUMENT IS RIGHT, AND MUST NOT. Whether the owner accepted is
 * the owner's to say. What engineering owns is that the contradiction cannot be read as settled and
 * cannot be closed by assertion — the exact silent-closure risk the owner's own rule exists to
 * prevent, and the one `P2.5-H-03` is open for.
 *
 * SO IT ASSERTS A DISJUNCTION, which is what lets it keep working after the owner answers:
 *
 *   EITHER the decision register carries a dated entry recording the visual acceptance — in which
 *   case the claim is evidenced and needs no qualification, and this test passes without it;
 *   OR the claim in `PROJECT-STATE.md` carries its qualification and points at `P2.5-H-03`.
 *
 * Deleting the qualification while the register stays silent is the one state this refuses. That is
 * not a hypothetical edit: the qualification reads like boilerplate beside a confident sentence, and
 * the confident sentence is the one a transferred session acts on.
 *
 * WHY A TEST AND NOT A NOTE. A note is what `PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md` §6 already is,
 * and it was overtaken by two later documents asserting the opposite without reading it. CLAUDE.md's
 * rule for duplicated figures applies to duplicated STATUSES too: it is only safe if something
 * checks it.
 */
final class OwnerVisualAcceptanceIsNotAssertedSilentlyTest extends TestCase
{
    private const STATE = 'docs/development/PROJECT-STATE.md';
    private const REGISTER = 'docs/development/phase-2.5/PHASE-2.5-DECISION-REGISTER.md';
    private const CORRECTIONS = 'docs/development/phase-2.5/PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md';

    private const CLAIM = 'visually accepted by the owner';

    private function read(string $relative): string
    {
        $path = base_path($relative);

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * A register entry that RECORDS the visual acceptance, rather than merely mentioning the words.
     * Deliberately generous about the id and the wording — the point is that an entry exists and is
     * about this — because guessing the shape of a decision nobody has written yet would make this
     * test refuse the very thing it is waiting for.
     */
    private function registerRecordsTheAcceptance(): bool
    {
        $register = $this->read(self::REGISTER);

        return (bool) preg_match(
            '/^#{2,3}\s*D-\d+(?:\.\d+)?\s*—.*(?:visual|premium surface).*(?:accept|approv)/im',
            $register
        );
    }

    /**
     * THE PREMISE. Every assertion below reads one string out of one document, and all of them pass
     * vacuously if the claim is simply no longer worded that way — which a rewrite of that section
     * could do innocently. Then this file would be guarding nothing and saying nothing.
     */
    #[Test]
    public function test_premise_the_project_state_still_makes_the_claim_this_file_guards(): void
    {
        $state = $this->read(self::STATE);

        $this->assertStringContainsString(self::CLAIM, $state, sprintf(
            'PROJECT-STATE.md no longer contains "%s", so this ratchet is reading nothing. If the '
            . 'claim was deliberately removed, delete this test and close P2.5-H-03 with the reason; '
            . 'if it was reworded, update CLAIM here so the guard follows it.',
            self::CLAIM
        ));
    }

    /**
     * AND THE OTHER HALF OF THE PREMISE: the contradiction is still a contradiction. If
     * `PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md` stopped denying the approval, the thing this file
     * exists for would have changed and a reader deserves to be sent back to the row.
     */
    #[Test]
    public function test_premise_the_phase_document_still_denies_that_anything_is_approved(): void
    {
        $corrections = $this->read(self::CORRECTIONS);

        /* WHITESPACE-TOLERANT, BECAUSE THE SENTENCE IS WRAPPED. The source reads
           "**No design is\nmarked approved**" across lines 7 and 8, so a literal
           `assertStringContainsString` of the sentence a READER sees fails on a document that
           plainly contains it — this test's own first red run. Same family as CLAUDE.md's note
           that a census over source is a census of a different document than the reader gets. */
        $this->assertMatchesRegularExpression('/No design is\s+marked approved/', $corrections,
            'PHASE-2.5-OWNER-VISUAL-CORRECTIONS.md no longer denies that any design is approved. '
            . 'The contradiction P2.5-H-03 tracks may have been resolved — read the row and both '
            . 'documents before changing this test, because resolving it in the DOCUMENT rather '
            . 'than in the REGISTER is the silent closure the row exists to prevent.');
    }

    #[Test]
    public function test_the_acceptance_claim_is_either_registered_or_qualified(): void
    {
        if ($this->registerRecordsTheAcceptance()) {
            $this->assertTrue(true,
                'The decision register now records the owner visual acceptance, so the claim in '
                . 'PROJECT-STATE.md is evidenced and needs no qualification.');

            return;
        }

        $state = $this->read(self::STATE);
        $position = strpos($state, self::CLAIM);

        $this->assertNotFalse($position);

        /* Scoped to the claim's own paragraph. CLAUDE.md: an assertion over a whole document
           answers "does this string exist anywhere", and a 1,400-line handoff mentioning
           `P2.5-H-03` in some other section would satisfy a whole-file search while the claim
           itself still read as settled. */
        $paragraph = substr($state, (int) $position, 1400);

        $this->assertStringContainsString('P2.5-H-03', $paragraph,
            'PROJECT-STATE.md claims the owner visually accepted the 24 Premium surfaces, no '
            . 'decision-register entry records it, and the claim no longer points at P2.5-H-03. '
            . 'That is the silent closure the row is open for: the first file a transferred '
            . 'session reads would state the acceptance as fact with nothing behind it. Either '
            . 'record the owner\'s decision in PHASE-2.5-DECISION-REGISTER.md — quoting the owner, '
            . 'dated — or leave the claim qualified.');

        $this->assertMatchesRegularExpression('/ASSERTION AND NOT A\s+QUOTED DECISION/', $paragraph,
            'The claim points at P2.5-H-03 but no longer says that it is an assertion rather than '
            . 'a quoted decision. A cross-reference alone reads as "tracked and fine"; the sentence '
            . 'has to say what it is.');
    }
}
