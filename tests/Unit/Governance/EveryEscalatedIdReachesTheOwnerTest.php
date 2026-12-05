<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * AN OWNER DECISION NAMED IN SHIPPED SOURCE MUST HAVE AN ENTRY THE OWNER CAN READ.
 * =================================================================================================
 *
 * WHY THIS EXISTS, AND IT IS NOT A HYPOTHETICAL. On 2026-12-02 three ids were live in `app/`
 * docblocks with no entry in `OWNER-DECISION-PACKAGE.md`: `J420` in
 * {@see \App\Support\Help\MerchantAnnouncements}, and `J180` / `J181` in
 * {@see \App\Support\Commerce\CouponSpendRule}. All three had been raised correctly by their lanes —
 * written up in a phase document, residual on a gap-register row, and deliberately NOT named with a
 * backticked id in the register, because the convention is that an id there is an escalation by
 * default and requires a package entry. The step that failed was the INTEGRATOR's: moving a lane's
 * question into the package is a person's job, and it was not done three times.
 *
 * WHAT MADE IT INVISIBLE. `OwnerDecisionPackageIntegrityTest` reads every backticked `J<n>` in the
 * GAP REGISTER and demands a matching package entry. That half of the convention worked perfectly.
 * But an id named in `app/`, in a phase document or in the observability inventory is read by
 * NOTHING — so a docblock could tell a reader "this is the owner's, raised as `J180`" while the
 * owner had never been shown it, and no gate anywhere said so. The three were found by a census run
 * on a hunch, which is not a control.
 *
 * THE SAFE SET IS THE DECLARED IDS, AND THAT ORDERING IS DELIBERATE. This test does not hunt for
 * dangerous spellings of an escalation. It enumerates what the package DECLARES and treats every id
 * named in `app/` that is not in that set as unlodged BY DEFAULT. CLAUDE.md records why: a list of
 * dangerous spellings is always short by the one nobody thought of, and a safe set keyed on one
 * spelling of the thing is a dangerous-spellings list wearing a safe-set costume.
 *
 * THE RECOGNITION AXIS IS THE PACKAGE'S OWN, NOT A SECOND COPY. The id patterns below are the ones
 * {@see OwnerDecisionBriefQuotesMeasuredFiguresTest::declaredIds()} uses, because a second copy of a
 * scanner is the same hazard as a second copy of a figure — and in this repository the second copy
 * has been wrong AND passing. If that method's patterns change, this test's premise case fails and
 * says so rather than quietly measuring something else.
 *
 * COMMENTS ARE WHERE THE ESCALATIONS LIVE, SO THIS CENSUS MUST NOT STRIP THEM. Every other census
 * here strips comments because prose about the subject can satisfy them. This one is the exception
 * and the reason is the inverse: an id raised in a docblock IS the escalation, so stripping comments
 * would make the census read zero and pass for the emptiest possible reason. The premise case below
 * asserts the census finds ids at all, so that inversion cannot go unnoticed.
 */
class EveryEscalatedIdReachesTheOwnerTest extends TestCase
{
    use StripsSourceComments;

    private const PACKAGE = 'docs/development/OWNER-DECISION-PACKAGE.md';

    /**
     * Ids named in `app/` that are deliberately NOT owner decisions, each with its reason.
     *
     * Empty, and it should stay that way. An entry here is a claim that a `J<n>` in shipped source
     * means something other than "the owner must answer this", which the convention does not allow.
     *
     * @var array<string, string>
     */
    private const NOT_AN_ESCALATION = [];

    /**
     * Every id the package declares, by the package's own two shapes.
     *
     * @return list<string>
     */
    private function declaredIds(): array
    {
        $doc = file_get_contents(base_path(self::PACKAGE));

        preg_match_all('/^#{3,4} +`?([A-Z]{1,2}[0-9]{1,3})`?\b/m', (string) $doc, $headings);
        preg_match_all('/^\| +\*\*`?([A-Z]{1,2}[0-9]{1,3})`?\*\* +\|/m', (string) $doc, $rows);

        return array_values(array_unique(array_merge($headings[1], $rows[1])));
    }

    /**
     * The populations an escalation can live in, with why each is here.
     *
     * `app/` — a docblock that tells a reader "this is the owner's, raised as `J<n>`" while the
     * owner has never been shown it. That was `J420`, `J180` and `J181`.
     *
     * `docs/development/phase-*` — WHERE THE CONVENTION ACTUALLY PUTS A LANE'S QUESTION, and the
     * population this test MISSED on the day it was written. It read `app/` alone, so when `J334`
     * arrived hours later — drafted in full in a phase document, correctly not named in the gap
     * register, and NOT in `app/` — the gate built to stop exactly this class would have let it
     * through. `J420` was caught only because it happened to be in `app/` as well. That is the
     * recognition-axis failure CLAUDE.md records repeatedly, arriving in the control written to
     * prevent it, one working day after the lesson. Proved on `J334` itself rather than on a
     * planted probe: red naming the id and the phase document, green once the entry existed.
     *
     * Not scanned, and each for a reason: `tests/` (an id in an assertion message is a citation of
     * a decision, not a new one), the register (already covered, in both directions, by
     * `OwnerDecisionPackageIntegrityTest`), and `packages/workdo/` (vendored).
     */
    private const ESCALATION_TREES = ['app', 'docs/development'];

    /**
     * True for a path this test holds responsible for carrying an escalation.
     */
    private function isEscalationSource(string $relative): bool
    {
        if (str_starts_with($relative, 'app/')) {
            return str_ends_with($relative, '.php');
        }

        return (bool) preg_match('~^docs/development/phase-[^/]+/.*\.md$~', $relative);
    }

    /**
     * The ids a file raises as questions, which is NOT every id it mentions.
     *
     * TWO POPULATIONS, TWO RECOGNITIONS, AND WIDENING ONLY ONE OF THEM WAS WRONG IN BOTH
     * DIRECTIONS ON THE SAME DAY. In `app/` any mention is an escalation: a docblock has no
     * headings, and a `J<n>` written there exists to tell a reader the owner must answer it.
     *
     * In a phase document that rule is too BROAD, and the first widened run proved it by flagging
     * three ids that are not questions at all -- `J421`, `J429` and `J439`, which appear only in
     * RESERVED ID BLOCK declarations ("reserved for this lane and unused: `J421`-`J429`"). Those
     * are allocation bookkeeping. A gate that reports them is noisy, and a noisy gate gets an
     * exemption list, and an exemption list is how this control would die.
     *
     * So a phase document raises a question the way the convention raises one: as a HEADING. Both
     * known real cases match -- `### `J334` -- may a merchant...` and
     * `### 8.3 `J420` -- OWNER QUESTION: ...` -- and neither reserved block does, because a range
     * is written in prose.
     *
     * THE LIMITATION, STATED RATHER THAN DISCOVERED LATER: a question raised in phase-document
     * PROSE with no heading is missed here. The other two channels still cover it -- any mention in
     * `app/`, and `OwnerDecisionPackageIntegrityTest` over the gap register -- so this is the
     * narrowest of the three recognitions and deliberately so. If a lane ever lodges a question in
     * prose alone, that is the hole, and the fix is a heading rather than a wider regex.
     *
     * @return list<string>
     */
    private function idsRaisedIn(string $relative, string $source): array
    {
        if (str_starts_with($relative, 'app/')) {
            preg_match_all('/\bJ(\d{1,3})\b/', $source, $matches);

            return array_unique($matches[1]);
        }

        preg_match_all('/^#{2,4} .*?\bJ(\d{1,3})\b/m', $source, $matches);

        return array_unique($matches[1]);
    }

    /**
     * Every `J<n>` named in a population that is expected to carry one, mapped to its files.
     *
     * @return array<string, list<string>>
     */
    private function idsNamedInApp(): array
    {
        $found = [];

        foreach (self::ESCALATION_TREES as $tree) {
            $base = base_path($tree);

            if (! is_dir($base)) {
                continue;
            }

            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($it as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $relative = $tree . explode('/' . $tree, $file->getPathname(), 2)[1];

                if (! $this->isEscalationSource($relative)) {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                foreach ($this->idsRaisedIn($relative, $source) as $number) {
                    $found['J' . $number][] = $relative;
                }
            }
        }

        ksort($found);

        return $found;
    }

    #[Test]
    public function test_the_premise_the_census_finds_ids_in_both_populations(): void
    {
        $declared = $this->declaredIds();
        $inApp = $this->idsNamedInApp();

        $this->assertNotSame([], $declared,
            'The package declared no ids at all. Either the document moved or its heading and '
            . 'table shapes changed, in which case this test is measuring nothing and the two '
            . 'patterns must be re-derived from the package itself.');

        $this->assertNotSame([], $inApp,
            'No `J<n>` was found anywhere in app/. That is not plausible while escalations are '
            . 'raised in docblocks, so the scanner is broken rather than the tree being clean. '
            . 'Note that this census must NOT strip comments: the escalations live in them.');

        $this->assertGreaterThan(
            100,
            count(array_filter($declared, static fn (string $id): bool => str_starts_with($id, 'J'))),
            'Fewer than 100 J-family ids are declared in the package. The J family was 128 when '
            . 'this test was written; a collapse means the recognition axis broke, not that the '
            . 'owner answered a hundred questions.'
        );
    }

    #[Test]
    public function test_every_owner_decision_named_in_app_has_an_entry_in_the_package(): void
    {
        $declared = $this->declaredIds();
        $unlodged = [];

        foreach ($this->idsNamedInApp() as $id => $files) {
            if (in_array($id, $declared, true) || array_key_exists($id, self::NOT_AN_ESCALATION)) {
                continue;
            }

            $unlodged[$id] = $files;
        }

        $message = '';

        foreach ($unlodged as $id => $files) {
            $message .= sprintf("\n  %s — named in %s", $id, implode(', ', array_unique($files)));
        }

        $this->assertSame([], $unlodged,
            'An owner decision is named in shipped application source with no entry in '
            . self::PACKAGE . ", so a docblock tells a reader the owner must answer it while the "
            . "owner has never been shown it:{$message}\n\n"
            . 'Moving a lane\'s question into the package is the integrator\'s step. This failed '
            . 'three times on 2026-12-02 (J420, J180, J181) before anything measured it. Add the '
            . 'entry with its seven fields — id, requirement, question, options, recommendation (or '
            . 'an explicit refusal to recommend), remaining programming, and what it blocks. Do NOT '
            . 'satisfy this test by deleting the id from the docblock: that hides the question '
            . 'instead of asking it.');
    }

    #[Test]
    public function test_the_exemption_list_is_empty_and_each_entry_would_state_a_reason(): void
    {
        foreach (self::NOT_AN_ESCALATION as $id => $reason) {
            $this->assertNotSame('', trim($reason),
                "The exemption for {$id} states no reason, so nobody can judge whether it is "
                . 'still true.');
        }

        $this->assertSame([], self::NOT_AN_ESCALATION,
            'The exemption list is no longer empty. An entry claims that a `J<n>` in shipped '
            . 'source means something other than an owner decision, which the convention does not '
            . 'allow — the whole point of a J id is that engineering may not pick the answer. If a '
            . 'docblock uses a J number for something else, renumber the docblock rather than '
            . 'exempting it here.');
    }
}
