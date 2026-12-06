<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P03-C-01`, `P03-C-02`, `P03-C-05` — THE FOUR OFFICIAL-WEBSITE DECISIONS, RATCHETED.
 * =================================================================================================
 *
 * `PHASE-03-C-FAMILY-DISPOSITIONS.md` §5 listed six questions for the owner. Four of them were not
 * content questions at all — they were product decisions, and the December brief grants the lane
 * authority to take them and instructs it not to stop because an older document says *"owner
 * decision required"*. They were taken on 2026-12-06 and are recorded in §5A.
 *
 * **WHY A TEST AND NOT JUST A PARAGRAPH.** `P03-D-04` is the precedent and it is recent: a decision
 * was taken and engineered, the row and the written process both went on describing it as open, and
 * *"two governance documents about one requirement, one current and one stale, and nothing compared
 * them"* was how it was found. A decision that lives only in prose decays into an open question the
 * next reader re-asks — and in this family the next reader is a lane choosing work, which is the
 * `GAP-305` mis-dispatch shape.
 *
 * **BOTH DIRECTIONS, which is the part that makes it a ratchet rather than a spell-check.** Half
 * asserts §5A still states each verdict. The other half asserts the two *content* questions are
 * STILL open — because the cheapest way to make this file green would be to declare all six
 * decided, and questions 3 and 4 are published contact details and approved legal text, which
 * nobody here may invent.
 */
final class Phase03OfficialSiteDecisionsStayRecordedTest extends TestCase
{
    private const DISPOSITIONS = 'docs/development/phase-3/PHASE-03-C-FAMILY-DISPOSITIONS.md';

    /**
     * The four verdicts, each keyed on the needle that carries the DECISION rather than the
     * question. A needle naming the question would be satisfied by the document still asking it.
     *
     * @var array<string,string>
     */
    private const DECIDED = [
        'Q1 C-01, the first-party pages' => 'The official site stays first-party Blade pages. **APPROVED.**',
        'Q2 C-02, the front door default' => '**DECIDED: the default does not move.**',
        'Q5 C-05, content outside git / delegation' => 'Delegation to a non-operator: **REFUSED, and the distinction is the reason.**',
        'Q6 C-05, the audit trail' => 'An audit trail is **REQUIRED before the five legal documents land**, and not before.',
    ];

    /**
     * The two that must STAY open. Owner content, and inventing either would be fabricating a
     * legal or commercial fact.
     *
     * @var array<string,string>
     */
    private const STILL_THE_OWNER_S = [
        'Q3, published contact details' => 'Supply published contact details',
        'Q4, approved legal text' => 'Supply approved legal text for the five documents',
    ];

    private function dispositions(): string
    {
        $path = base_path(self::DISPOSITIONS);

        $this->assertFileExists($path, 'PREMISE: the dispositions document is gone.');

        return (string) file_get_contents($path);
    }

    #[Test]
    public function test_every_decision_is_still_stated(): void
    {
        $document = $this->dispositions();

        $this->assertStringContainsString('## 5A.', $document,
            'the section holding the four decisions is gone, so they are recorded nowhere');

        foreach (self::DECIDED as $what => $needle) {
            $this->assertStringContainsString($needle, $document,
                "the decision on {$what} is no longer stated in §5A. A decision that lives only in "
                . 'prose decays into an open question the next lane re-asks.');
        }
    }

    #[Test]
    public function test_each_decision_still_carries_its_reason(): void
    {
        $document = $this->dispositions();

        /* A VERDICT WITHOUT ITS REASON IS NOT A RECORD. Each needle below is the specific
           measurement or constraint the decision rests on, so stripping the argument and keeping
           the word APPROVED fails here. */
        $reasons = [
            'Q1 rests on "engine" being what the direction prohibited'
                => 'a second unrelated landing-page **engine**',
            'Q2 rests on the switch already existing in the product'
                => 'setting/brand_setting.blade.php',
            'Q2 rests on the owner\'s own backward-compatibility constraint'
                => 'preserve existing shared URLs and use a backward-compatible URL strategy',
            'Q5 delegation rests on the capability-versus-policy distinction'
                => 'commercial and legal policy',
            'Q5 delegation rests on a merchant minting their own roles'
                => 'any permission name is substantially self-assignable',
            /* A NEEDLE MUST NOT CROSS A HARD WRAP. This read `what a merchant agreed to, on a
               date` and went red against a document that says exactly that — with a newline
               between `merchant` and `agreed`, because the Markdown is wrapped at 100 columns. A
               prose assertion over a wrapped document has to fit inside one line, or normalise the
               whitespace first; the shortest fragment that still carries the meaning is the safer
               of the two. */
            'Q6 audit trail rests on historical text being contestable'
                => 'agreed to, on a date',
        ];

        foreach ($reasons as $what => $needle) {
            $this->assertStringContainsString($needle, $document,
                "§5A no longer carries the reason: {$what}");
        }
    }

    #[Test]
    public function test_the_two_content_questions_are_still_the_owners(): void
    {
        $document = $this->dispositions();

        foreach (self::STILL_THE_OWNER_S as $what => $needle) {
            $this->assertStringContainsString($needle, $document,
                "{$what} is no longer listed as the owner's. It is owner CONTENT — inventing "
                . 'published contact details or approved legal text would be fabricating a fact, '
                . 'and the cheapest way to make this file green is to declare all six decided.');
        }

        $this->assertStringContainsString('Questions 3 and 4 are NOT, and cannot be', $document,
            '§5A no longer says which two questions engineering may not answer');
    }

    #[Test]
    public function test_no_phase_03_document_still_waits_on_these_four(): void
    {
        /* THE SECOND HALF OF THE RATCHET, and the one `P03-D-04` shows is needed: a decision can be
           taken, recorded and engineered while another document goes on telling a reader it is
           open. Keyed on the sentences that assert a WAIT, not on the row names.

           THIS CASE'S FIRST DRAFT WAS `assertStringNotContainsString`, AND IT CONTRADICTED ITS OWN
           FAILURE MESSAGE — which told the reader to STRIKE the sentence and keep the reasoning,
           while the assertion could only be satisfied by DELETING it. Measured: the strike-through
           landed, the reasoning survived, and the test stayed red against a document that was now
           correct. Deleting a superseded `Next action` is the worse repair, because the sentence is
           the record of what the decision was weighed against; a reader who finds only the ruling
           cannot tell whether the alternative was considered. So the assertion is now the stronger
           one the message always described: the sentence may still be PRESENT, but every occurrence
           must sit inside a `~~ … ~~` span, so no reader is told a settled question is open. */
        $stale = [
            'docs/development/MASTER-PLAN-REQUIREMENT-TRACEABILITY.md' => [
                'Put the deviation to the owner explicitly',
                'Owner to answer one question — should `/` **serve** the official site?',
            ],
        ];

        foreach ($stale as $relative => $needles) {
            $document = (string) file_get_contents(base_path($relative));

            /* The segment walk is only sound over balanced delimiters, so measure that first
               rather than assuming it: an odd count would silently invert every verdict below. */
            $this->assertSame(0, substr_count($document, '~~') % 2,
                "`{$relative}` has an unbalanced number of `~~` delimiters, so a struck span "
                . 'cannot be told from a live one and this case would read every verdict backwards.');

            $segments = explode('~~', $document);

            foreach ($needles as $needle) {
                $live = 0;
                $struck = 0;

                foreach ($segments as $index => $segment) {
                    $index % 2 === 0
                        ? $live += substr_count($segment, $needle)
                        : $struck += substr_count($segment, $needle);
                }

                $this->assertSame(0, $live,
                    "`{$relative}` still presents a decision taken on 2026-12-06 as waiting on the "
                    . "owner: \"{$needle}\". Strike it and point at §5A rather than deleting the "
                    . 'reasoning, which is still why the decision went the way it did.');

                $this->assertGreaterThan(0, $struck,
                    "`{$relative}` no longer carries \"{$needle}\" even as struck text. The "
                    . 'superseded next action is the record of what the decision was weighed '
                    . 'against — strike it, do not delete it.');
            }

            $this->assertStringContainsString('§5A', $document,
                "`{$relative}` strikes the open questions without pointing anywhere, so a reader "
                . 'cannot find the ruling that replaced them.');
        }
    }
}
