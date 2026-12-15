<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * NO REQUIREMENT ROW MAY BE LEFT UNOWNED.
 * =================================================================================================
 *
 * WHAT THIS MEASURES, AND IT COST A LANE DISPATCH. `P01-DEFECT-PROFILE` and `P01-DEFECT-REG` each
 * carried `Responsible: app/ owner — unassigned` for seventeen days after their engineering landed,
 * under a `Status: VERIFIED COMPLETE` and directly beneath a blockquote saying the work was
 * finished, with a `Next action` still in the present imperative: *"Add the null-store guard and
 * remove the manifest entry"* and *"Fix the silent tolerance and delete the manifest entry"*.
 *
 * A lane read that combination as live, unowned engineering and reported it as such. It was neither.
 * Measured by execution 2026-12-13: `.github/known-test-outcomes.json` carries
 * `"expected_failures": {}` and `"expected_skips": {}` — both entries deleted, on 2026-11-20 and
 * 2026-11-26 — `HomeController::getThemeUrl()` holds the null-and-slugless guard, and
 * `RegisteredUserController::store()` resolves the role above the first write and REFUSES
 * registration when it is absent, which is the decision the `Gap` bullet had asked somebody to
 * take. `ProfileTest`, `StorelessChromeRendersTest`, `RegistrationTest`,
 * `RegistrationRoleProvisioningTest`, `RegistrationRoleGuardTest` and `KnownTestOutcomesCheckerTest`
 * together: **46 passed, 156 assertions, 0 failed**.
 *
 * **THE ROWS KEPT THEIR ORIGINAL WORDING ON PURPOSE** — each blockquote says so: *"it records what
 * was true when it was written."* That intent is right and is preserved; the mistake was keeping the
 * wording **LIVE** instead of **STRUCK**, which is this project's practice in every other corrected
 * row. A struck imperative records history. An un-struck one dispatches work, and cannot be told
 * apart from a real one without going and reading the code — which is the cost these two rows
 * imposed, twice.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHY "UNOWNED" IS THE WORST OF THE STALE SHAPES
 * ------------------------------------------------------------------------------------------------
 *
 * A stale `Next action` sends somebody to do finished work and they find out in an hour. A
 * `Responsible` that assigns to nobody does the opposite: it guarantees the row is never picked up
 * at all, because every lane reading the matrix for work correctly skips what is not theirs and
 * nothing is theirs. These two were reported by one lane, declined by it as out of scope, and
 * reached a second lane only because a coordinator carried them by hand.
 *
 * ------------------------------------------------------------------------------------------------
 *  THIS IS A DANGEROUS-TOKEN CENSUS, WHICH `CLAUDE.md` WARNS AGAINST — SO HERE IS THE COST, STATED
 * ------------------------------------------------------------------------------------------------
 *
 * The house rule is to enumerate the SAFE set, because a list of dangerous spellings is always short
 * by the one nobody thought of. The safe set here would be "every acceptable way of naming an
 * owner", which is unbounded prose — `Responsible` bullets in this document range from `Owner` and
 * `phase` (five characters) to paragraphs. So this census keys on the one token the matrix itself
 * uses for the state, and the honest consequences are:
 *
 *   - **a missed synonym leaves a row unowned, which is the status quo, not a regression.** The
 *     downside of under-reach here is bounded in a way it is not for a security census;
 *   - the gate therefore also asserts a FLOOR on how many `Responsible` bullets it read and that
 *     each says *something*, so it cannot pass by reading nothing — which is the failure mode a
 *     single-token census really dies of;
 *   - and if a second spelling is ever found, add it to `UNOWNED_TOKENS` rather than rewriting this
 *     into a safe-set census it cannot be.
 *
 * ------------------------------------------------------------------------------------------------
 *  IT READS THE BULLET'S *LIVE* TEXT, AND THAT IS NOT A CONVENIENCE
 * ------------------------------------------------------------------------------------------------
 *
 * Struck spans are removed before the comparison, because this document keeps superseded wording
 * verbatim under `~~ ~~` rather than deleting it — so both corrected bullets still contain the token
 * and must not be findings. **The correction that emptied this census tripped it on its first run:**
 * the sentence explaining why the word is dangerous contained the word, in the live half of the same
 * bullet. That is `CLAUDE.md`'s census-reads-its-own-prose trap arriving inside the very bullet
 * being corrected, and it was fixed by rewriting the sentence to describe the SHAPE rather than
 * quote the word.
 *
 * `DECLARED` exists for the next person who cannot do that — a row whose live `Responsible` must
 * quote the token for a reason somebody has read and can state. **It is empty today, on purpose**,
 * and the paragraph above is why the mechanism is here at all.
 *
 * ------------------------------------------------------------------------------------------------
 *  BOTH DIRECTIONS
 * ------------------------------------------------------------------------------------------------
 *
 *   1. a row's live `Responsible` says nobody owns it -> fail;
 *   2. the historical wording is quietly DELETED instead of struck -> fail, because this document's
 *      practice is to keep what a bullet used to say and the deletion would erase the only record
 *      that two rows sat unowned for seventeen days;
 *   3. the parse stops reading -> the premise test fails on the floor rather than reporting clean;
 *   4. a declared exemption that is no longer needed -> fail, so `DECLARED` cannot fill up.
 */
class EveryRowSaysWhoOwnsItTest extends TestCase
{
    private const DOCUMENT = 'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md';

    /**
     * The matrix's own vocabulary for "nobody owns this". Measured 2026-12-13: exactly two bullets
     * carried it, both phrased `app/ owner — unassigned`, both on the pair named in the docblock.
     *
     * **ONLY MEASURED TOKENS BELONG HERE, AND THE BAR WAS LEARNED THE EXPENSIVE WAY IN THIS FILE'S
     * OWN FIRST RUN.** The list was written as `['unassigned', 'unowned', 'no owner',
     * 'nobody owns']` -- one token measured in the population and THREE GUESSED. The run reported
     * `P01-DEFECT-PROFILE` as unowned, on the guessed `no owner`, matched inside the very sentence
     * that corrects the row: *"This bullet named no owner for seventeen days."* So a speculative
     * token produced a false finding against CORRECT prose, immediately, on the first row the gate
     * was built for -- the third instance of `CLAUDE.md`'s census-reads-its-own-prose trap inside
     * one task, and the only one that came from reaching for coverage nobody had measured.
     *
     * The three guesses are withdrawn. Add a token only when a `Responsible` bullet in this document
     * is actually found carrying it, and expect writing ABOUT this hazard to produce the phrase in
     * prose -- which is why the reach of this census is deliberately narrow and its cost is stated
     * in the docblock rather than hidden behind a longer list.
     *
     * @var list<string>
     */
    private const UNOWNED_TOKENS = ['unassigned'];

    /**
     * The two rows whose struck `Responsible` must keep the history. Asserted in both directions:
     * the live text must be clean AND the struck text must still carry it.
     *
     * @var list<string>
     */
    private const HISTORY_KEPT_BY = ['P01-DEFECT-PROFILE', 'P01-DEFECT-REG'];

    /**
     * row => the verbatim quote that must appear in its LIVE `Responsible`, plus the reason a human
     * established by reading it. EMPTY ON PURPOSE — see the docblock.
     *
     * @var array<string, array{quote: string, reason: string}>
     */
    private const DECLARED = [];

    /** A floor, not the count: 392 `Responsible` bullets on 2026-12-13. */
    private const MIN_BULLETS = 340;

    private static function document(): string
    {
        $path = dirname(__DIR__, 3) . '/' . self::DOCUMENT;

        self::assertFileExists($path, self::DOCUMENT . ' is missing, so this census has no subject.');

        return (string) preg_replace('{<!--.*?-->}s', '', (string) file_get_contents($path));
    }

    /**
     * row id => ['live' => ..., 'struck' => ...] for its `Responsible` bullet.
     *
     * A row runs from its `### `ID` — ` heading to the next heading of ANY level, the rule
     * {@see RowsCarryOneDecisionBulletPerFieldTest} asserts in both directions and for the same two
     * measured reasons (`P06-08`'s `#### ` premise note, the `CHAN-001 … CHAN-004` family heading).
     *
     * @return array<string, array{live: string, struck: string}>
     */
    private static function responsibleBullets(string $document): array
    {
        $out = [];
        $current = null;

        foreach (explode("\n", $document) as $line) {
            if (preg_match('{^### `([^`]+)` — }', $line, $m) === 1) {
                $current = $m[1];

                continue;
            }

            if ($current !== null && preg_match('{^#{1,6} }', $line) === 1) {
                $current = null;

                continue;
            }

            if ($current === null || ! str_starts_with($line, '- **Responsible:**')) {
                continue;
            }

            preg_match_all('{~~(.+?)~~}s', $line, $struck);

            $out[$current] = [
                'live' => strtolower((string) preg_replace('{~~.+?~~}s', '', $line)),
                'struck' => strtolower(implode(' ', $struck[1])),
            ];
        }

        return $out;
    }

    /**
     * Every row whose LIVE `Responsible` says nobody owns it.
     *
     * @return list<string>
     */
    private static function unownedIn(string $document): array
    {
        $offenders = [];

        foreach (self::responsibleBullets($document) as $id => $bullet) {
            foreach (self::UNOWNED_TOKENS as $token) {
                if (! str_contains($bullet['live'], $token)) {
                    continue;
                }

                if (isset(self::DECLARED[$id])) {
                    continue 2;
                }

                $offenders[] = sprintf('`%s` — live `Responsible` contains "%s"', $id, $token);

                continue 2;
            }
        }

        sort($offenders);

        return $offenders;
    }

    #[Test]
    public function test_premise_every_row_carries_a_responsible_bullet_that_says_something(): void
    {
        $bullets = self::responsibleBullets(self::document());

        $this->assertGreaterThanOrEqual(self::MIN_BULLETS, count($bullets), sprintf(
            'Only %d `- **Responsible:**` bullets were read out of %s. The parse has stopped '
            . 'finding them, so the assertion below is vacuous — a single-token census dies of '
            . 'reading nothing far more often than of a missed synonym.',
            count($bullets),
            self::DOCUMENT
        ));

        $silent = [];

        foreach ($bullets as $id => $bullet) {
            $said = trim((string) preg_replace(
                '{[`*]}',
                '',
                (string) preg_replace('{^- \*\*responsible:\*\*}', '', $bullet['live'])
            ));

            if (strlen($said) < 3) {
                $silent[] = $id;
            }
        }

        $this->assertSame([], $silent, 'These rows carry a `Responsible` bullet whose live text says '
            . 'nothing at all, which is the same state as naming nobody: ' . implode(', ', $silent));
    }

    #[Test]
    public function test_no_row_is_left_unowned(): void
    {
        $offenders = self::unownedIn(self::document());

        $this->assertSame([], $offenders, sprintf(
            "These rows name nobody as responsible, which guarantees they are never picked up — "
            . "every lane reading this matrix for work correctly skips what is not theirs, and "
            . "nothing is theirs:\n  %s\n\n"
            . "`P01-DEFECT-PROFILE` and `P01-DEFECT-REG` sat in that state for seventeen days AFTER "
            . "their engineering had landed, under a VERIFIED COMPLETE status, and were reported as "
            . "live unowned work by a lane that then declined them.\n\n"
            . "Name an owner, or — if the work is finished — say so and strike the old wording, "
            . "which keeps the history without dispatching anything.",
            implode("\n  ", $offenders)
        ));
    }

    #[Test]
    public function test_the_two_rows_that_were_unowned_keep_that_history_in_strikethrough(): void
    {
        $bullets = self::responsibleBullets(self::document());

        foreach (self::HISTORY_KEPT_BY as $id) {
            $this->assertArrayHasKey($id, $bullets, sprintf('PREMISE: `%s` is no longer a row.', $id));

            $carries = false;

            foreach (self::UNOWNED_TOKENS as $token) {
                if (str_contains($bullets[$id]['struck'], $token)) {
                    $carries = true;

                    break;
                }
            }

            $this->assertTrue($carries, sprintf(
                '`%s`\'s `Responsible` no longer carries its original wording under `~~ ~~`. This '
                . 'document keeps what a bullet used to say rather than deleting it, and deleting it '
                . 'here would erase the only record that this row sat unowned for seventeen days '
                . 'while reading VERIFIED COMPLETE. Strike it, do not drop it.',
                $id
            ));
        }
    }

    #[Test]
    public function test_every_declared_exemption_is_still_needed_and_states_a_reason(): void
    {
        $bullets = self::responsibleBullets(self::document());

        foreach (self::DECLARED as $id => $entry) {
            $this->assertArrayHasKey($id, $bullets, sprintf('`%s` is declared and is not a row.', $id));

            $this->assertStringContainsString(strtolower($entry['quote']), $bullets[$id]['live'],
                sprintf('`%s`\'s declared quote is not in its live `Responsible`, so the exemption '
                    . 'excuses nothing: delete the entry.', $id));

            $this->assertGreaterThan(40, strlen($entry['reason']), sprintf(
                '`%s` is declared with no real reason. The reason is what a reviewer checks when '
                . 'somebody wants to add an entry.', $id
            ));
        }
    }

    /**
     * THE DETECTOR FIRES. A single-token census that reads the wrong thing passes silently, and
     * there are three places for that here: the row scope, the bullet prefix and the strikethrough
     * removal.
     */
    #[Test]
    public function test_the_detector_fires_on_an_injected_unowned_row(): void
    {
        $document = self::document();

        $this->assertSame([], self::unownedIn($document),
            'PREMISE: the real document is not clean, so this control cannot distinguish anything.');

        $injected = (string) preg_replace(
            '{^- \*\*Responsible:\*\*}m',
            '- **Responsible:** unassigned —',
            $document,
            1
        );

        $this->assertNotSame($document, $injected, 'PREMISE: the injection changed nothing.');

        $this->assertNotSame([], self::unownedIn($injected),
            'An unowned `Responsible` was injected into a copy of the document and this census '
            . 'reported nothing. It is blind, so its clean run means nothing.');

        /* And the strikethrough removal is load-bearing in the other direction: the same token
           inside `~~ ~~` must NOT be a finding, which is what both corrected rows rely on. */
        $struckOnly = (string) preg_replace(
            '{^- \*\*Responsible:\*\*}m',
            '- **Responsible:** ~~unassigned~~ somebody —',
            $document,
            1
        );

        $this->assertSame([], self::unownedIn($struckOnly),
            'A token inside `~~ ~~` was reported as a finding. The struck half is history and must '
            . 'not fire, or no corrected row can ever go green.');
    }
}
