<?php

namespace Tests\Unit\Commerce;

use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `J410` LIMB 2, THE REMAINING HALF — THE EVIDENCE POLICY'S *SUBJECT* IS NO LONGER THE CALLER'S.
 * =================================================================================================
 *
 * OWNER RULING, 2026-12-04:
 *
 *     "Collector identity and type must be derived from authoritative authenticated identity,
 *      assignment and authorized collection context. Caller-selected strings must not determine
 *      which security or evidence policy applies. Complete the remaining limb consistently with
 *      `J270`. Preserve legitimate merchant-side pending collection recording without treating it
 *      as confirmed settlement."
 *
 * WHAT WAS LEFT OPEN, AND WHY A GUARD ON THE CONFIGURATION WAS NOT ENOUGH. Option D (2026-12-03)
 * closed the AUTHORITY half: naming a collector type cannot grant that type's authority, because
 * {@see CodSettlementRule::collectorAuthorityRefusal()} reads the stored type and asks the ORDER
 * who the assigned courier is. The type also SELECTS WHICH EVIDENCE RULE APPLIES, and at the
 * merchant door it is request input — so a filled `courier` cell beside an empty or lower
 * `merchant` one required nothing of anybody, because the same collection can be labelled
 * `merchant`. On 2026-12-04 that was reported by {@see CodSettlementRule::evidencePolicyAsymmetry()}
 * and failed the build; a REPORT on a committed file is a hygiene signal, not the rule the ruling
 * asks for, and it says nothing about an event already in the table under a configuration that has
 * since changed.
 *
 * THE RULE THIS FILE MEASURES. The governing policy is selected from
 * {@see CodSettlementRule::evidencePolicySubjects()}, which answers with ONE collector type when
 * the event's type was derived from authenticated context, and with the WHOLE self-selectable set
 * when it was claimed by the caller. So:
 *
 *   - a claimed type gets the strictest self-selectable reference floor (the MAX) and must match a
 *     kind from the UNION of the self-selectable vocabularies — identical for every claim, so the
 *     string the caller typed cannot change which policy is applied;
 *   - a DERIVED type keeps its own cell, which is what preserves `J270`'s own reasoning that
 *     "the three collectors are not alike". The courier confirmation surface
 *     ({@see \App\Http\Controllers\Api\CodCourierConfirmationController}) takes no type from its
 *     caller, so a courier's own confirmation is judged by the courier cell and nothing else.
 *
 * WHY THE UNION AND NOT THE INTERSECTION, measured rather than assumed. Requiring every filled
 * self-selectable vocabulary at once is unsatisfiable the moment two cells name disjoint
 * vocabularies — `courier: ['waybill']` beside `merchant: ['till receipt']` would refuse every
 * self-recorded collection for ever, which is the closure-by-disablement `J57` refused in terms.
 * The union requires evidence the owner has declared authoritative for SOME collector they
 * authorise, and is caller-independent, which is the whole of the ruling's second sentence.
 *
 * WHAT IT COSTS TODAY: NOTHING, AND THAT IS DELIBERATE. All three `authoritative_evidence` cells
 * ship empty and all three `evidence_reference_digits` cells ship at 1, so the union is empty and
 * the max is 1 — byte-identical behaviour to before. The rule bites only on the owner's own first
 * asymmetric edit, which is precisely what they asked for, so no restriction is invented on a money
 * path today. `test_the_shipped_configuration_is_unchanged_by_this_rule` is that claim.
 *
 * AND THE MERCHANT WORKFLOW IS PRESERVED. Nothing here refuses to RECORD a merchant-entered
 * courier collection: the row is written and sits in the collector-liability trail as pending. What
 * changed is which evidence rule that row must clear before it is represented as settled.
 *
 * @see \App\Services\CodSettlementRule::evidencePolicySubjects()
 * @see \App\Services\CodCollectionService::DERIVED_COLLECTOR_TYPE_BY_RECORDER
 * @see \Tests\Unit\Commerce\CodEvidencePolicyAsymmetryTest for the configuration-hygiene half
 */
class CodEvidencePolicySubjectTest extends TestCase
{
    /**
     * A merchant-door event: the recorder kind is the literal `CodCollectionController::store()`
     * writes, and the collector type is whatever the caller asked for.
     */
    private function claimed(string $collectorType, string $evidence = 'receipt 7'): object
    {
        return (object) [
            'order_id' => 1,
            'store_id' => 11,
            'collector_type' => $collectorType,
            'collector_id' => 5,
            'amount' => 250.00,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => $evidence,
            'recorded_by' => 5,
            'recorded_by_type' => 'user',
        ];
    }

    /**
     * A courier-door event: both literals come from
     * `Api\CodCourierConfirmationController::confirm()`, which reads neither from its caller.
     */
    private function derived(string $evidence = 'receipt 7'): object
    {
        return (object) [
            'order_id' => 1,
            'store_id' => 11,
            'collector_type' => 'courier',
            'collector_id' => 9,
            'amount' => 250.00,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => $evidence,
            'recorded_by' => 9,
            'recorded_by_type' => 'deliveryboy',
        ];
    }

    // =============================================================================================
    //  THE SUBJECT: ONE TYPE WHEN IT WAS DERIVED, THE WHOLE SELECTABLE SET WHEN IT WAS CLAIMED
    // =============================================================================================

    #[Test]
    public function test_a_claimed_collector_type_is_judged_against_every_type_it_could_have_claimed(): void
    {
        foreach (CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES as $claimed) {
            $this->assertSame(
                CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES,
                CodSettlementRule::evidencePolicySubjects($this->claimed($claimed)),
                sprintf('an event labelled `%s` by its own recorder was judged against one cell. '
                    . 'The caller chose that label, so the cell it names is the caller\'s choice of '
                    . 'policy — which is what the 2026-12-04 ruling forbids.', $claimed)
            );
        }
    }

    #[Test]
    public function test_a_derived_collector_type_keeps_its_own_cell(): void
    {
        $this->assertSame(
            ['courier'],
            CodSettlementRule::evidencePolicySubjects($this->derived()),
            'a courier\'s own confirmation was judged against the whole selectable set. Nothing '
            . 'about that event came from its caller, so collapsing it would discard `J270`\'s own '
            . 'reasoning that the three collectors are not alike — and would let a merchant cell '
            . 'govern a courier.'
        );
    }

    /**
     * THE DERIVED SET IS A PAIR, NOT A RECORDER KIND ALONE. A `deliveryboy` recorder on any type
     * but `courier` is not something any shipped door writes, so it is treated as claimed: the
     * safe set is enumerated and anything outside it falls to the strictest rule.
     */
    #[Test]
    public function test_an_unrecognised_recorder_and_type_pair_is_treated_as_claimed(): void
    {
        foreach ([
            ['deliveryboy', 'merchant'],
            ['deliveryboy', 'delivery_company'],
            ['user', 'courier'],
            ['', 'courier'],
            ['warehouse_clerk', 'courier'],
        ] as [$recorder, $type]) {
            $event = $this->claimed($type);
            $event->recorded_by_type = $recorder;

            $this->assertSame(
                CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES,
                CodSettlementRule::evidencePolicySubjects($event),
                sprintf('the pair (%s, %s) was treated as derived from authenticated context. No '
                    . 'shipped door writes it, so it must fall to the strictest rule rather than '
                    . 'to the cell it names.', var_export($recorder, true), var_export($type, true))
            );
        }
    }

    // =============================================================================================
    //  THE REFERENCE FLOOR: A CLAIM CANNOT REACH FOR A LOWER ONE
    // =============================================================================================

    #[Test]
    public function test_a_claim_cannot_escape_a_raised_floor_by_naming_another_collector(): void
    {
        config(['cod.evidence_reference_digits.courier' => 6]);

        foreach (CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES as $claimed) {
            $this->assertFalse(
                CodSettlementRule::evidenceCarriesATraceableReference($this->claimed($claimed, 'receipt 7')),
                sprintf('a one-digit reference cleared the floor on an event labelled `%s` while '
                    . 'the courier floor is six. Six digits are then required of nobody, because '
                    . 'the same collection can be labelled either way.', $claimed)
            );

            $this->assertTrue(
                CodSettlementRule::evidenceCarriesATraceableReference(
                    $this->claimed($claimed, 'waybill 883201')
                ),
                sprintf('a six-digit reference was refused on an event labelled `%s`, so the rule '
                    . 'refuses more than the strictest cell asks for.', $claimed)
            );
        }
    }

    #[Test]
    public function test_a_couriers_own_confirmation_is_judged_by_the_courier_floor_alone(): void
    {
        config(['cod.evidence_reference_digits.courier' => 6]);
        config(['cod.evidence_reference_digits.merchant' => 1]);

        $this->assertFalse(
            CodSettlementRule::evidenceCarriesATraceableReference($this->derived('receipt 7')),
            'premise: the courier floor is in force on a courier\'s own confirmation.'
        );

        config(['cod.evidence_reference_digits.courier' => 1]);
        config(['cod.evidence_reference_digits.merchant' => 6]);

        $this->assertTrue(
            CodSettlementRule::evidenceCarriesATraceableReference($this->derived('receipt 7')),
            'the MERCHANT floor governed a courier\'s own confirmation. Nothing about that event '
            . 'is caller-chosen, so the merchant cell must not reach it — that would be the '
            . 'global floor `J270` decided against.'
        );
    }

    /**
     * `0` STILL EXEMPTS, and it now has to be said across the self-selectable set — which is the
     * honest consequence of the rule and is documented at the key. Exempting one cell while another
     * requires digits is exactly the asymmetry a caller could have reached for.
     */
    #[Test]
    public function test_zero_across_the_selectable_set_still_exempts_a_store(): void
    {
        foreach (CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES as $type) {
            config(['cod.evidence_reference_digits.' . $type => 0]);
        }

        $this->assertTrue(
            CodSettlementRule::evidenceCarriesATraceableReference($this->claimed('merchant', 'paid in cash')),
            '`0` across every self-selectable cell did not disable the floor, so the key\'s own '
            . 'documented escape hatch no longer exists.'
        );
    }

    // =============================================================================================
    //  THE KINDS VOCABULARY: A CLAIM MUST MATCH THE UNION, NOT ITS OWN EMPTY CELL
    // =============================================================================================

    #[Test]
    public function test_a_claim_cannot_escape_a_filled_vocabulary_by_naming_an_empty_cell(): void
    {
        config(['cod.authoritative_evidence.courier' => ['signed delivery note']]);

        foreach (CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES as $claimed) {
            $this->assertFalse(
                CodSettlementRule::evidenceIsAuthoritative($this->claimed($claimed, 'cash box count 4')),
                sprintf('evidence outside the only configured vocabulary was authoritative on an '
                    . 'event labelled `%s`. The courier rule is then escapable by relabelling, '
                    . 'which is `J410` limb 2 exactly.', $claimed)
            );

            $this->assertTrue(
                CodSettlementRule::evidenceIsAuthoritative(
                    $this->claimed($claimed, 'Signed Delivery Note 4471')
                ),
                sprintf('a configured kind was not matched on an event labelled `%s`.', $claimed)
            );
        }
    }

    /**
     * AND THE UNION IS A UNION, NOT AN INTERSECTION. Two disjoint vocabularies must both remain
     * satisfiable, or the first pair of cells the owner fills closes the workflow for ever.
     */
    #[Test]
    public function test_two_filled_vocabularies_are_both_satisfiable(): void
    {
        config(['cod.authoritative_evidence.courier' => ['waybill']]);
        config(['cod.authoritative_evidence.merchant' => ['till receipt']]);

        foreach (['waybill 883201', 'till receipt 4471'] as $evidence) {
            $this->assertTrue(
                CodSettlementRule::evidenceIsAuthoritative($this->claimed('merchant', $evidence)),
                sprintf('%s was refused although the owner declared it authoritative for a '
                    . 'collector they authorise. Requiring every vocabulary at once is '
                    . 'unsatisfiable and closes the workflow — the disablement J57 refused.',
                    var_export($evidence, true))
            );
        }

        $this->assertFalse(
            CodSettlementRule::evidenceIsAuthoritative($this->claimed('merchant', 'cash box count 4')),
            'evidence outside both vocabularies was authoritative, so the union requires nothing.'
        );
    }

    #[Test]
    public function test_a_couriers_own_confirmation_is_judged_by_the_courier_vocabulary_alone(): void
    {
        config(['cod.authoritative_evidence.merchant' => ['till receipt']]);

        $this->assertTrue(
            CodSettlementRule::evidenceIsAuthoritative($this->derived('waybill 883201')),
            'the MERCHANT vocabulary governed a courier\'s own confirmation and refused a waybill. '
            . 'The courier cell is empty, which means the approved minimum for that collector.'
        );

        config(['cod.authoritative_evidence.courier' => ['waybill']]);

        $this->assertFalse(
            CodSettlementRule::evidenceIsAuthoritative($this->derived('till receipt 4471')),
            'premise: a filled courier cell does bind a courier\'s own confirmation.'
        );
    }

    // =============================================================================================
    //  THE WRITE DOOR APPLIES THE SAME DEFINITION, so a merchant is told rather than stranded
    // =============================================================================================

    /**
     * ONE DEFINITION, BOTH SIDES. `CodCollectionService::rejectionReason()` has its own floor check
     * because the draft's `unique('order_id')` means a junk event occupies the order's only slot
     * for ever. If that door read the CLAIMED cell while the settlement read used the strictest, a
     * merchant could write a row that can never settle and never be replaced — so the write door
     * reads the same subjects.
     */
    #[Test]
    public function test_the_write_door_applies_the_same_strictest_floor(): void
    {
        config(['cod.evidence_reference_digits.courier' => 6]);

        $service = app(CodCollectionService::class);

        $reason = $service->rejectionReason([
            'order_id' => 1,
            'store_id' => 11,
            'collector_type' => 'merchant',
            'collector_id' => 5,
            'amount' => 250.00,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'receipt 7',
            'recorded_by' => 5,
            'recorded_by_type' => 'user',
        ]);

        $this->assertNotNull($reason,
            'the write door accepted a one-digit reference while the settlement read requires six. '
            . 'That row would occupy the order\'s one slot and could never settle, so the merchant '
            . 'is stranded with no way to correct their own entry.');

        $this->assertStringContainsString('6', (string) $reason,
            'the refusal does not name the number of digits actually required, so the merchant '
            . 'cannot fix their entry: ' . (string) $reason);
    }

    // =============================================================================================
    //  AND IT CHANGES NOTHING TODAY
    // =============================================================================================

    /**
     * THE SHIPPED CONFIGURATION IS UNTOUCHED BY THIS RULE. Every cell empty and every floor at 1
     * means the union is empty and the max is 1, so no collection that settled before this change
     * stops settling because of it. A rule on a money path that changed today's behaviour would be
     * the invented restriction the owner's standing instructions forbid.
     */
    #[Test]
    public function test_the_shipped_configuration_is_unchanged_by_this_rule(): void
    {
        foreach (CodCollectionService::COLLECTOR_TYPES as $type) {
            $this->assertTrue(
                CodSettlementRule::evidenceIsAuthoritative($this->claimed($type, 'receipt 91')),
                sprintf('present evidence on a `%s` event was refused under the SHIPPED '
                    . 'configuration, so this rule withholds a credit the 2026-10-24 decision '
                    . 'authorises.', $type)
            );

            $this->assertTrue(
                CodSettlementRule::evidenceCarriesATraceableReference($this->claimed($type, 'receipt 9')),
                sprintf('a one-digit reference on a `%s` event was refused under the SHIPPED '
                    . 'floors, which are all 1.', $type)
            );
        }
    }

    /**
     * AND THE SUBJECT RULE IS KEYED ON THE DOOR FACTS, NOT ON A SECOND COPY OF THEM. If a future
     * change narrowed `CodCollectionController::store()` to one literal type, the selectable set
     * shrinks and this rule relaxes by itself — which is the same property
     * `evidencePolicyAsymmetry()` has and the reason both read the same constant.
     */
    #[Test]
    public function test_the_subjects_are_the_declared_selectable_set_and_not_a_second_list(): void
    {
        $source = file_get_contents(base_path('app/Services/CodSettlementRule.php'));

        $this->assertStringContainsString('SELF_SELECTABLE_COLLECTOR_TYPES', (string) $source,
            'the policy subjects are not read from `CodCollectionService::'
            . 'SELF_SELECTABLE_COLLECTOR_TYPES`. A second hand-written list of the types a caller '
            . 'may name is the duplicated-figure hazard CLAUDE.md records: it would go stale the '
            . 'day a door is narrowed, in the direction that re-opens the hole.');
    }
}
