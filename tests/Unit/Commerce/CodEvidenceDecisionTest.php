<?php

namespace Tests\Unit\Commerce;

use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `J270` — WHAT COUNTS AS *AUTHORITATIVE* CASH-COLLECTION EVIDENCE STILL SHIPS UNSET, AND SINCE
 * 2026-12-03 THAT IS AN ANSWER RATHER THAN AN ABSENCE.
 * =================================================================================================
 *
 * OWNER RULING `J57`: *"Do not invent the exact cash-collection event or accounting policy where it
 * is not already approved. Present that narrow decision separately."*
 *
 * This file is the instrument on that boundary. It asserts, in BOTH directions:
 *
 *   - the three collector cells exist and are **all empty**, so engineering has invented nothing;
 *   - an empty cell means **the approved minimum** — evidence present and non-empty, the
 *     2026-10-24 wording — and NOT default-deny, because defaulting to deny would make the whole
 *     workflow inert, which is the closure-by-disablement `J57` refused;
 *   - a cell the owner FILLS actually tightens the rule, so the decision will have an effect when
 *     it is taken rather than landing on a key nothing reads.
 *
 * THE THIRD BULLET IS THE ONE THAT MATTERS. `config('kyc.document_kinds')` shipped empty for weeks
 * and `KycDocumentKindsDecisionTest` exists because an unread configuration key is indistinguishable
 * from a decision nobody implemented. The same hazard applies here and the same shape answers it.
 *
 * -------------------------------------------------------------------------------------------------
 *  `J270` IS ANSWERED (2026-12-03) AND THE CELLS ARE STILL EMPTY — DELIBERATELY
 * -------------------------------------------------------------------------------------------------
 * The first case below used to say *"when the owner answers `J270`, this case is what tells the
 * next reader the answer landed — invert it, naming the decision"*. The owner has answered, and the
 * case is **not** inverted, because the ruling did not fill these cells. It said:
 *
 *     "Do not treat arbitrary non-empty text as sufficient proof of settlement. Use existing
 *      authoritative evidence types where they exist. ... Do not invent provider-specific evidence
 *      identifiers without the actual provider contract."
 *
 * So *"arbitrary text is not sufficient"* became a traceable-reference floor
 * (`config('cod.evidence_reference_digits')`) and an attribution rule
 * (`CodSettlementRule::collectorAuthorityRefusal()`), both measured by
 * `Tests\Unit\Commerce\CodCollectorAuthorityTest`. Naming evidence KINDS is still the owner's,
 * and still blocked on a provider contract, which is why the cells are empty and why filling one
 * here would be the invention the ruling forbids.
 *
 * **THIS FILE IS THEREFORE STILL THE RIGHT INSTRUMENT, MEASURING A NARROWER CLAIM THAN ITS NAME
 * SUGGESTS**: that an empty cell means the approved minimum, and that a filled one would tighten.
 * It is no longer the instrument on "is `J270` open".
 *
 * -------------------------------------------------------------------------------------------------
 *  THE DIFFERENCE FROM `kyc.document_kinds`, STATED BECAUSE IT IS THE OPPOSITE DEFAULT
 * -------------------------------------------------------------------------------------------------
 * There, empty means DENY: no owner decision existed about collecting identity documents at all, so
 * collecting none was the safe reading. Here a decision DOES exist — 2026-10-24 approves evidence
 * that is recorded and present — so denying would withhold something already authorised. The
 * default-deny on this workflow is on the MONEY instead, and it is not configurable:
 * `CodSettlementRule::refusalForCredit()` refuses the wallet credit for any COD order with no
 * verified collection event, and `CodSettlementWorkflowTest` drives that through the real door.
 *
 * @see \App\Services\CodSettlementRule
 * @see \Tests\Unit\Kyc\KycDocumentKindsDecisionTest  the shape this follows
 */
final class CodEvidenceDecisionTest extends TestCase
{
    /** A verified event in the shape `DB::table()->first()` hands back. */
    private function event(string $collectorType, string $evidence): object
    {
        return (object) [
            'order_id' => 1,
            'store_id' => 11,
            'collector_type' => $collectorType,
            'collector_id' => 7,
            'amount' => 250.00,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => $evidence,
        ];
    }

    // =============================================================================================
    //  THE DECISION IS OPEN
    // =============================================================================================

    /**
     * EVERY CELL SHIPS EMPTY, AND AFTER THE 2026-12-03 RULING THAT IS STILL CORRECT — see the class
     * docblock for why the ruling deliberately named no kinds. **If the owner later fills a cell
     * with an actual provider contract in hand, invert this case naming that contract; do not
     * delete it.**
     */
    #[Test]
    public function test_the_authoritative_evidence_decision_ships_unset(): void
    {
        $configured = config('cod.authoritative_evidence');

        $this->assertIsArray($configured,
            '`config/cod.php` is gone or no longer declares `authoritative_evidence`, so '
            . 'CodSettlementRule::evidenceIsAuthoritative() reads null for every collector and the '
            . 'owner has nowhere to record J270.');

        foreach (CodCollectionService::COLLECTOR_TYPES as $collectorType) {
            $this->assertArrayHasKey($collectorType, $configured,
                sprintf('the `%s` cell is missing. All three collector types the owner named must '
                    . 'have a home, or the decision can only be taken for some of them.',
                    $collectorType));

            $this->assertSame([], (array) $configured[$collectorType], sprintf(
                'the `%s` cell has been FILLED. If the owner answered J270, INVERT this case and '
                . 'record which decision did it. If engineering filled it, that is inventing '
                . 'collection policy, which J57 forbids in terms: "Do not invent the exact '
                . 'cash-collection event or accounting policy where it is not already approved."',
                $collectorType
            ));
        }
    }

    /**
     * AND NO FOURTH COLLECTOR. The owner's decision names exactly three; an unrecognised fourth is
     * a mistake rather than a new kind of collector, and a cell keyed on one would be configuration
     * nothing can ever read.
     */
    #[Test]
    public function test_the_cells_are_exactly_the_collector_types_the_decision_names(): void
    {
        $this->assertSame(
            CodCollectionService::COLLECTOR_TYPES,
            array_keys((array) config('cod.authoritative_evidence')),
            'the configured cells and `CodCollectionService::COLLECTOR_TYPES` disagree. The '
            . 'constant is what `rejectionReason()` enforces on the write, so a cell outside it is '
            . 'unreachable and a collector type outside the cells would silently fall back to the '
            . 'approved minimum.'
        );
    }

    // =============================================================================================
    //  WHILE IT IS UNSET: THE APPROVED MINIMUM, AND NOT DEFAULT-DENY
    // =============================================================================================

    /**
     * AN EMPTY CELL ADMITS ANY PRESENT EVIDENCE — which is exactly the 2026-10-24 wording
     * ("supporting evidence") and not one word more.
     */
    #[Test]
    public function test_while_unset_any_present_evidence_is_authoritative(): void
    {
        foreach (CodCollectionService::COLLECTOR_TYPES as $collectorType) {
            $this->assertTrue(
                CodSettlementRule::evidenceIsAuthoritative($this->event($collectorType, 'receipt 91')),
                sprintf('with the `%s` cell empty, present evidence was refused. That makes the '
                    . 'workflow inert and withholds a credit the 2026-10-24 decision authorises — '
                    . 'the closure-by-disablement J57 refused.', $collectorType)
            );
        }
    }

    // =============================================================================================
    //  WHEN IT IS SET: IT ACTUALLY TIGHTENS. The half that stops the key being decorative.
    // =============================================================================================

    #[Test]
    public function test_a_filled_cell_refuses_evidence_of_another_kind(): void
    {
        config(['cod.authoritative_evidence.courier' => ['signed delivery note', 'courier receipt']]);

        $this->assertFalse(
            CodSettlementRule::evidenceIsAuthoritative($this->event('courier', 'the driver said so')),
            'a filled cell did not tighten anything, so answering J270 would change no behaviour '
            . 'and the key is decorative.'
        );

        $this->assertTrue(
            CodSettlementRule::evidenceIsAuthoritative($this->event('courier', 'Signed Delivery Note 4471')),
            'a configured kind was not matched. The comparison is case-folded and by substring on '
            . 'purpose: the evidence column is free text by the draft schema\'s own design, so an '
            . 'exact-equality rule would refuse every real value and the owner\'s decision would '
            . 'arrive already broken.'
        );
    }

    /**
     * A FILLED CELL BINDS EVERY COLLECTOR TYPE A CALLER COULD HAVE NAMED. **INVERTED 2026-12-04,
     * NAMING THE RULING, AND THE OLD CASE IS QUOTED BELOW SO THE CHANGE IS LEGIBLE.**
     *
     * THIS CASE USED TO ASSERT THE OPPOSITE: *"a filled cell binds only its own collector ... so a
     * rule for couriers must not silently govern a merchant's own collection."* That reasoning is
     * still right about a collector type the platform DERIVES, and it was the defect for one the
     * CALLER NAMES -- the second limb of `J410`, reported by
     * `CodSettlementRule::evidencePolicyAsymmetry()` and open until the owner ruled on 2026-12-04:
     *
     *     "Caller-selected strings must not determine which security or evidence policy applies."
     *
     * So a filled `courier` cell now also governs an event a merchant LABELLED `merchant`, because
     * that label was their choice and the courier vocabulary would otherwise be escapable by
     * relabelling. The keying survives where it means something:
     * `CodEvidencePolicySubjectTest::test_a_couriers_own_confirmation_is_judged_by_the_courier_vocabulary_alone`
     * asserts that a courier's own confirmation -- whose type no caller chose -- is still judged by
     * the courier cell and nothing else, which is the half of the old reasoning that was true.
     *
     * @see \App\Services\CodSettlementRule::evidencePolicySubjects() for the single definition
     * @see \Tests\Unit\Commerce\CodEvidencePolicySubjectTest for the whole limb, both directions
     */
    #[Test]
    public function test_a_filled_cell_binds_every_collector_a_caller_could_name(): void
    {
        config(['cod.authoritative_evidence.courier' => ['signed delivery note']]);

        $this->assertFalse(
            CodSettlementRule::evidenceIsAuthoritative($this->event('courier', 'cash box count')),
            'premise: the courier rule is in force.'
        );

        $this->assertFalse(
            CodSettlementRule::evidenceIsAuthoritative($this->event('merchant', 'cash box count')),
            'the courier vocabulary was escaped by labelling the same collection `merchant`, so '
            . 'the owner\'s only filled cell requires nothing of anybody. That is `J410` limb 2, '
            . 'ruled on 2026-12-04: a caller-selected string must not determine which evidence '
            . 'policy applies.'
        );

        $this->assertTrue(
            CodSettlementRule::evidenceIsAuthoritative(
                $this->event('merchant', 'Signed Delivery Note 4471')
            ),
            'evidence the owner declared authoritative for a collector they authorise was refused '
            . 'on a merchant-labelled event. The union of the self-selectable vocabularies is what '
            . 'keeps this workflow satisfiable; requiring every cell at once would close it, which '
            . 'is the disablement J57 refused.'
        );
    }

    /**
     * AND AN EMPTY `evidence` IS STILL REFUSED UNDER A FILLED CELL, so the tightening cannot be
     * satisfied by nothing. The write side refuses it too (`rejectionReason()`), and both matter:
     * rows can predate a rule.
     */
    #[Test]
    public function test_a_filled_cell_refuses_empty_evidence(): void
    {
        config(['cod.authoritative_evidence.merchant' => ['till receipt']]);

        $this->assertFalse(
            CodSettlementRule::evidenceIsAuthoritative($this->event('merchant', '   ')),
            'empty evidence satisfied a configured kind.'
        );
    }

    /**
     * A COLLECTOR TYPE WITH NO CELL FALLS BACK TO THE APPROVED MINIMUM rather than to deny.
     *
     * Unreachable through the write path — `rejectionReason()` refuses an unrecognised type before
     * a row exists — but the rule also reads rows, and a row can predate a rule. Failing closed on
     * an unknown type would withhold a credit on the strength of a value the platform wrote.
     */
    #[Test]
    public function test_an_unconfigured_collector_type_falls_back_to_the_approved_minimum(): void
    {
        $this->assertTrue(
            CodSettlementRule::evidenceIsAuthoritative($this->event('warehouse', 'receipt 91')),
            'an unrecognised collector type was treated as deny. The write path already refuses '
            . 'such a type, so this only governs rows that predate a rule — and failing closed '
            . 'there withholds money on the strength of a value the platform itself wrote.'
        );
    }
}
