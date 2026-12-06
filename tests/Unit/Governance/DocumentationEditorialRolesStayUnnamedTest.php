<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P03-D-04` / owner ruling `I10` + `I19` — THE TWO EDITORIAL ROLES STAY UNNAMED, AND THE PROCESS
 * DOCUMENT STAYS TRUE ABOUT WHO CAN REACH THE SCREEN.
 * =================================================================================================
 *
 * TWO OPPOSITE FAILURES, AND THIS FILE EXISTS BECAUSE ONE OF THEM HAD ALREADY HAPPENED.
 *
 * **(1) A NAME GETS INVENTED.** The owner's ruling is verbatim: *"The owner will assign actual
 * people later. **Do not invent named personnel.**"* A plausible-looking name in a roles table is
 * the worst kind of fabrication this project can produce, because it reads as an authority and
 * nothing downstream questions it — `CLAUDE.md` §4.1 is explicit that an engineering report
 * deferring something is not an owner deferral, and the same logic makes an engineering document
 * naming a reviewer not an appointment. The two role rows must keep saying they are unnamed.
 *
 * **(2) THE DOCUMENT GOES STALE IN THE OTHER DIRECTION — WHICH IS WHAT ACTUALLY HAPPENED.** Until
 * 2026-12-06 `PHASE-03-DOCS-EDITORIAL-WORKFLOW.md` §3.2 step 3 told the Arabic reviewer to open
 * `/platform/documentation` and called it *"(platform operator only)"*, and §4 ended with *"the
 * operator cannot DELEGATE documentation review to a non-operator user today"*. Both were true of
 * the gate when they were written and both were false by then: `Review Documentation` is seeded in
 * `Utility::addNewData()`, `documentation_reviewers` has a migration, the delegate form is on the
 * operator's screen, and `DocumentationEditorialAccess` admits a delegate. So the process document
 * was telling a reviewer they could not do the thing the product had shipped for them — and the
 * traceability row still carried the same clause as its *remaining* work, which is how a built
 * feature gets counted as an open requirement.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS A DOCUMENT TEST AND NOT A CODE TEST, AND WHAT IT DELIBERATELY DOES NOT DUPLICATE
 * -------------------------------------------------------------------------------------------------
 *
 * The gate's BEHAVIOUR is `DocumentationDelegationTest`'s, which drives all four combinations of
 * permission and delegation row against the real routes. Nothing here re-asserts any of that; a
 * second copy of a behavioural claim is the duplicated-figure hazard `CLAUDE.md` §3 records. What
 * this file asserts is the thing no behavioural test can see: that the **written process a human
 * follows** agrees with the gate, and that the two names the owner reserved are still reserved.
 *
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE. "Does this table contain a person's name" has
 * no reliable spelling — that is the census lesson `CLAUDE.md` §3 states — so the assertion is the
 * other way round: each of the two role rows must carry the exact reserved marker, and that marker
 * is what keeps the cell honest. A cell rewritten to anything else, name or not, fails.
 */
class DocumentationEditorialRolesStayUnnamedTest extends TestCase
{
    private const PROCESS = 'docs/development/phase-3/PHASE-03-DOCS-EDITORIAL-WORKFLOW.md';

    /** The marker that stands in for a person the owner has not appointed. */
    private const RESERVED = 'NOT YET NAMED';

    /** The two roles the owner reserved. Neither may be filled in by engineering. */
    private const RESERVED_ROLES = ['Documentation owner', 'Arabic reviewer'];

    private function process(): string
    {
        $path = base_path(self::PROCESS);

        $this->assertFileExists($path,
            'The editorial process document is gone. `P03-D-04`\'s requirement is "establish '
            . 'editorial ownership and a content release process"; the process IS this file.');

        return (string) file_get_contents($path);
    }

    /** The `| Role | Who | What they do |` table rows of §3.1, keyed by role name. */
    private function roleRows(): array
    {
        $rows = [];

        foreach (explode("\n", $this->process()) as $line) {
            if (! str_starts_with(trim($line), '|')) {
                continue;
            }

            $cells = array_map('trim', explode('|', trim($line, " \t|")));

            if (count($cells) !== 3) {
                continue;
            }

            $role = trim($cells[0], ' *');

            if (in_array($role, self::RESERVED_ROLES, true)) {
                $rows[$role] = $cells[1];
            }
        }

        return $rows;
    }

    /* ============================================================== the premise, asserted first */

    /**
     * WITHOUT THIS, EVERY ASSERTION BELOW IS A STATEMENT ABOUT AN EMPTY ARRAY.
     *
     * The parser above keys on a three-cell Markdown row whose first cell is one of two role names.
     * A table reformatted, renamed or moved yields NO rows, and "no row names a person" is true of
     * nothing at all — which is exactly the shape of vacuous pass this repository keeps finding.
     */
    #[Test]
    public function test_premise_the_roles_table_still_has_both_reserved_rows(): void
    {
        $this->assertSame(self::RESERVED_ROLES, array_keys($this->roleRows()),
            'The §3.1 roles table no longer has a row for each reserved role, so this file cannot '
            . 'see whether either has been filled in. Either the table was reformatted (fix the '
            . 'parser) or a role was removed (which is a scope reduction, not a tidy-up).');
    }

    /* ========================================================= (1) nobody invents an appointment */

    /**
     * THE OWNER'S RULING, ASSERTED: *"Do not invent named personnel."*
     */
    #[Test]
    public function test_neither_reserved_role_has_been_given_a_person(): void
    {
        foreach ($this->roleRows() as $role => $who) {
            $this->assertStringContainsString(self::RESERVED, $who,
                "The §3.1 roles table's `{$role}` row no longer says `" . self::RESERVED . "`. It "
                . "now reads: \"{$who}\". The owner's standing ruling on `I10`/`I19` is \"The owner "
                . 'will assign actual people later. Do not invent named personnel." An engineering '
                . 'document naming a reviewer is not an appointment, and it reads like one.');
        }
    }

    /**
     * AND THE RULING ITSELF IS QUOTED IN THE DOCUMENT, so the next reader does not have to find it.
     *
     * A rule enforced only by a test is a rule nobody editing the file can see.
     */
    #[Test]
    public function test_the_document_quotes_the_ruling_it_is_obeying(): void
    {
        $this->assertStringContainsString('Do not invent named personnel', $this->process(),
            'The process document no longer quotes the ruling that keeps the two role rows blank, '
            . 'so an editor filling one in has nothing on the page telling them not to.');
    }

    /* ============================ (2) the written process agrees with the gate that actually runs */

    /**
     * THE STALE CLAUSE THAT WAS THERE, ASSERTED ABSENT IN THE FORM IT HAD.
     *
     * §3.2 step 3 said the reviewer's screen was *"(platform operator only)"* for a week after
     * delegation shipped. Keyed on the parenthesised phrase, which is the whole of what was wrong —
     * the screen IS reachable by the operator, so an assertion that the words "platform operator"
     * are absent would be wrong in the other direction.
     */
    #[Test]
    public function test_the_review_step_does_not_still_say_the_screen_is_operator_only(): void
    {
        $process = $this->process();

        $this->assertStringNotContainsString('`/platform/documentation` (platform operator' . "\n", $process,
            'The Arabic-review step still describes the editorial screen as operator-only. '
            . 'Delegation ships: a reviewer holding `Review Documentation` with a live row in '
            . '`documentation_reviewers` reaches it too, which is the whole point of `I19`.');

        $this->assertStringNotContainsString('(platform operator\n   only)', $process,
            'The Arabic-review step still describes the editorial screen as operator-only.');
    }

    /**
     * AND IT NAMES THE DELEGATED PATH, which is the positive half — "the stale words are gone" is
     * also true of a step that says nothing about who may review.
     *
     * All three parts of the conjunction are required by name, because a document that names only
     * the permission describes a gate a merchant could self-assign into, and that is precisely the
     * reading `DocumentationEditorialAccess` exists to prevent.
     */
    #[Test]
    public function test_the_document_states_the_delegated_path_and_its_conjunction(): void
    {
        $process = $this->process();

        foreach ([
            'Review Documentation' => 'the seeded permission',
            'documentation_reviewers' => 'the delegation row only the operator can write',
            'DocumentationEditorialAccess' => 'the class that holds the rule',
        ] as $needle => $what) {
            $this->assertStringContainsString($needle, $process,
                "The process document does not mention `{$needle}` ({$what}), so the written "
                . 'process does not describe the gate that actually runs.');
        }

        $this->assertMatchesRegularExpression('/conjunction/i', $process,
            'The document does not say the gate is a CONJUNCTION. A reader who takes it for a '
            . 'permission check will conclude every merchant can read unreleased platform content, '
            . 'because a merchant mints their own roles — which is the misreading the gate\'s own '
            . 'docblock was written to prevent.');
    }
}
