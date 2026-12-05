<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE "DO NOT RE-ASK" LIST MUST NOT CLOSE A DECISION NOBODY ANSWERED.
 * =================================================================================================
 *
 * WHY THIS EXISTS, and it is a defect that was live in the repository rather than a hypothetical.
 *
 * `OWNER-DECISION-PACKAGE.md` carries a section headed "Already decided -- do not re-ask". Until
 * 2026-12-02 its first sentence read "`H1`, `H2`, `H3`, `H4`, `H5` were decided 2026-11-25
 * (section H's own heading records it)". Measured against section H itself: the heading says
 * "ALL THREE DECIDED 2026-11-25", the owner's verbatim block inside it names H1, H2 and H3 and no
 * others, and H4 and H5 each still carry an open "The choice" row and no dated DECIDED line
 * anywhere. So two decisions were closed by a sentence rather than by an answer.
 *
 * THE DIRECTION OF THE ERROR IS WHY IT MATTERS. `H4` is a money and stock path -- the waypoint
 * `6 (SHIPPED) -> 0 (PENDING) -> 2 (CANCELLED)` lands, the cancel arm restocks and reverses the
 * merchant's entitlement, and on the courier webhook the principal is a third party holding the
 * merchant's secret. A reader who trusted the "do not re-ask" heading would have filed a live
 * stock defect as owner-approved and stopped.
 *
 * The same sentence also named "`J1`...`J9`", and none of those nine carries a decision marker
 * anywhere in docs/development/ either -- six of them are money, and section J's fourth column is
 * headed "why it is yours and not engineering's", which is the REASON each is the owner's and not
 * an answer to it.
 *
 * `CLAUDE.md` records the class: "a duplicated statement of which decisions are closed is only
 * safe if something checks it, and nothing checks this one." That sentence is in this very
 * document, one paragraph above the sentence that was wrong. This file is the check.
 *
 * HOW THE CENSUS IS KEYED, because getting this wrong is the recorded hazard of its own kind.
 * The safe set is enumerated, not the dangerous one: an id named in that section passes only if it
 * is PROVABLY DECIDED (a dated `DECIDED <date>` marker in its own entry, in its own table row, or
 * in a section whose heading carries one) or EXPLICITLY EXCEPTED by the section's own prose. An id
 * that is neither -- including one in a spelling nobody anticipated -- fails by default.
 *
 * Both directions are pinned. A premise case asserts the prover still finds a known-decided id, so
 * it cannot go blind and pass everything by finding nothing; another asserts it does NOT find a
 * known-open one, so it cannot go permissive and pass everything by finding everything. Those two
 * are the ones that keep this test honest when the document is restructured.
 */
class AlreadyDecidedSectionNamesOnlyDecidedIdsTest extends TestCase
{
    private const PACKAGE = 'docs/development/OWNER-DECISION-PACKAGE.md';

    /** An id whose own entry carries a dated DECIDED row. */
    private const KNOWN_DECIDED = 'H1';

    /** An id that is open: a COD order marked Paid with no cash recorded, awaiting a cash policy. */
    private const KNOWN_OPEN = 'J57';

    private function document(): string
    {
        return (string) file_get_contents(base_path(self::PACKAGE));
    }

    /** The "Already decided -- do not re-ask" section, heading included. */
    private function alreadyDecidedSection(): string
    {
        $lines = explode("\n", $this->document());

        $start = null;

        foreach ($lines as $i => $line) {
            if (preg_match('/^#{3} +Already decided/', $line) === 1) {
                $start = $i;

                break;
            }
        }

        if ($start === null) {
            return '';
        }

        $end = $start + 1;

        while ($end < count($lines) && preg_match('/^#{2,3} /', $lines[$end]) !== 1) {
            $end++;
        }

        return implode("\n", array_slice($lines, $start, $end - $start));
    }

    /** @return list<string> every decision id the section names */
    private function idsNamedInSection(): array
    {
        preg_match_all('/`([A-Z]{1,2}[0-9]{1,3})`/', $this->alreadyDecidedSection(), $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * Ids that can be shown decided from the document itself.
     *
     * @return list<string>
     */
    private function provablyDecidedIds(): array
    {
        $lines = explode("\n", $this->document());
        $section = $this->alreadyDecidedSection();

        $headings = [];

        foreach ($lines as $i => $line) {
            if (preg_match('/^#{2,3} /', $line) === 1) {
                $headings[] = $i;
            }
        }

        $headings[] = count($lines);
        $decided = [];

        for ($k = 0; $k < count($headings) - 1; $k++) {
            $from = $headings[$k];
            $to = $headings[$k + 1];
            $heading = $lines[$from];
            $body = implode("\n", array_slice($lines, $from, $to - $from));

            // The section under audit may not vouch for itself.
            if (str_starts_with($heading, '### Already decided')) {
                continue;
            }

            // A whole section declared decided by its own heading vouches for the ids inside it.
            if (preg_match('/DECIDED \d{4}-\d{2}-\d{2}/', $heading) === 1
                || str_contains($heading, 'ALL THREE DECIDED')) {
                preg_match_all('/`([A-Z]{1,2}[0-9]{1,3})`/', $body, $m);
                $decided = array_merge($decided, $m[1]);
            }

            // An entry of its own carrying a dated DECIDED row.
            if (preg_match('/^#{3} +`?([A-Z]{1,2}[0-9]{1,3})`?\b/', $heading, $own) === 1
                && preg_match('/DECIDED \d{4}-\d{2}-\d{2}/', $body) === 1) {
                $decided[] = $own[1];
            }
        }

        // A single table row that both declares an id and records its decision.
        foreach ($lines as $line) {
            if (preg_match('/^\| +\*\*`?([A-Z]{1,2}[0-9]{1,3})`?\*\* +\|/', $line, $row) === 1
                && preg_match('/DECIDED \d{4}-\d{2}-\d{2}/', $line) === 1) {
                $decided[] = $row[1];
            }
        }

        unset($section);

        return array_values(array_unique($decided));
    }

    /**
     * Ids the section itself says are NOT decided.
     *
     * @return list<string>
     */
    private function excepedIds(): array
    {
        $section = $this->alreadyDecidedSection();

        preg_match_all(
            '/`([A-Z]{1,2}[0-9]{1,3})`(?=[^.]{0,160}?(?:ARE NOT DECIDED|IS NOT DECIDED|are not decided|is not decided))/',
            $section,
            $m
        );

        return array_values(array_unique($m[1]));
    }

    #[Test]
    public function test_premise_the_section_exists_and_names_decisions(): void
    {
        $this->assertNotSame('', $this->alreadyDecidedSection(),
            'The "Already decided -- do not re-ask" section was not found. Either it was renamed or '
            . 'this pattern has gone blind -- and a blind pattern makes this whole assertion pass '
            . 'by measuring nothing, which is the failure mode it exists to prevent.');

        $this->assertNotEmpty($this->idsNamedInSection(),
            'The section names no decision ids at all. If that is now true the section is empty and '
            . 'this test is pointless; far more likely the id spelling changed.');
    }

    #[Test]
    public function test_premise_the_prover_still_finds_a_known_decided_id(): void
    {
        $this->assertContains(self::KNOWN_DECIDED, $this->provablyDecidedIds(),
            self::KNOWN_DECIDED . ' carries a dated DECIDED row in its own entry and the prover no '
            . 'longer finds it. The prover has gone BLIND, which would make every id in the section '
            . 'fail -- loud, but for the wrong reason. Fix the prover, not the document.');
    }

    #[Test]
    public function test_premise_the_prover_does_not_classify_an_open_decision_as_decided(): void
    {
        $this->assertNotContains(self::KNOWN_OPEN, $this->provablyDecidedIds(),
            self::KNOWN_OPEN . ' is open -- a COD order can be marked Paid with no cash recorded and '
            . 'it credits the store wallet, awaiting a cash policy the owner has not given. The '
            . 'prover calls it decided, so it has gone PERMISSIVE and this whole assertion now '
            . 'passes vacuously. That is the dangerous direction: it would re-admit the H4 defect.');
    }

    #[Test]
    public function test_every_id_in_the_do_not_re_ask_section_is_decided_or_explicitly_excepted(): void
    {
        $decided = $this->provablyDecidedIds();
        $excepted = $this->excepedIds();
        $unproven = [];

        foreach ($this->idsNamedInSection() as $id) {
            if (! in_array($id, $decided, true) && ! in_array($id, $excepted, true)) {
                $unproven[] = $id;
            }
        }

        $this->assertSame([], $unproven,
            'The "Already decided -- do not re-ask" section names ' . count($unproven) . ' decision(s) '
            . 'that cannot be shown decided from this document and that it does not except: '
            . implode(', ', $unproven) . '. A reader trusting that heading stops asking. That is how '
            . 'H4 -- a cancel waypoint that restocks goods in transit and reverses a merchant '
            . 'entitlement, reachable on a third-party webhook -- was closed on 2026-11-25 without '
            . 'anybody answering it, and how J1..J9 (six of them money) were closed with it. Either '
            . 'record the decision in a dated DECIDED block, or say in the section that the id is '
            . 'NOT DECIDED and why it is named there.');
    }
}
