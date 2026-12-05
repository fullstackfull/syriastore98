<?php

namespace Tests\Unit\Commerce;

use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `J270` — WHO MAY ATTEST A CASH COLLECTION, AND WHAT MAKES THE EVIDENCE A REFERENCE.
 * =================================================================================================
 *
 * OWNER RULING, 2026-12-03:
 *
 *     "Collector identity: approve option D as the target policy, using the actual assigned courier
 *      or delivery company as part of identity resolution. ... Never trust a caller-selected
 *      collector type as authority. An assigned deliveryboy_id establishes expected assignment, not
 *      proof that cash has been collected. ... An unconfirmed collection may remain pending, but
 *      must not be represented as settled. No wallet credit or financial settlement without
 *      authoritative evidence. Prevent replay, duplicate collection, cross-tenant attribution and
 *      collector-type substitution. ... Do not treat arbitrary non-empty text as sufficient proof
 *      of settlement."
 *
 * This file is the instrument on {@see CodSettlementRule::collectorAuthorityRefusal()} and
 * {@see CodSettlementRule::evidenceCarriesATraceableReference()}. The door-level half — a real
 * courier's token against a real assigned order — is `Tests\Feature\Commerce\
 * CodCourierConfirmationTest`; this one drives the rules directly so each refusal can be asserted
 * BY NAME.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY EVERY CASE ASSERTS THE REASON AND NOT MERELY "IT REFUSED"
 * -------------------------------------------------------------------------------------------------
 * There are now five refusals on this path and they are five different remedies — type a real
 * reference, reassign and re-confirm, ask the courier to confirm, record it merchant-side instead,
 * or wait for a provider contract. A mutant that changes WHICH rule refuses rather than whether is
 * invisible to a test that reads only truthiness, which is this project's fourteenth recorded way a
 * test passes for the wrong reason. So is a test that asserts a refusal without a passing control,
 * which is why the two premises come first: if the authoritative shapes did not pass, every refusal
 * below would hold whatever the rule did.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE CONFIGURATION IS DRIVEN AS CONFIGURATION, NOT ASSUMED
 * -------------------------------------------------------------------------------------------------
 * `settling_collectors.delivery_company` ships **false** and the reason is that this schema has no
 * delivery-company registry and no provider contract — not that the collector is unwanted. A test
 * that only asserted the refusal would be indistinguishable from one measuring a hardcoded
 * `if ($type === 'delivery_company') return ...`, so the cell is driven as configuration in its own
 * cases.
 *
 * **BUT NOT BY FLIPPING `delivery_company` TO TRUE AND EXPECTING A SETTLEMENT, WHICH IS WHAT THIS
 * FILE ASSERTED UNTIL AN INDEPENDENT REVIEW REFUTED IT (F3, 2026-12-03).** The claim came from
 * `config/cod.php`'s own header -- *"`true` here plus a filled `authoritative_evidence`
 * .delivery_company` is the whole change"* -- and that sentence was the defect: the authority
 * method fell THROUGH to its merchant arm, so a cell flip alone would have let a merchant type
 * `collector_type = delivery_company` at their own door and credit their own wallet on evidence
 * the ruling requires *"from the verified company or approved integration"*. The arm is enumerated
 * now, the config header says what actually has to happen, and this file asserts the two-gate
 * design: the cell is necessary, the enumerated arm is necessary, and neither substitutes.
 *
 * SO THE "configuration, not a hardcoded refusal" PROOF MOVED TO THE `merchant` CELL, which has an
 * implemented arm — flipping it to false refuses a merchant collection that otherwise settles. That
 * demonstrates the same thing about the same key without asserting a settlement this platform has
 * no way to justify.
 *
 * @see \App\Services\CodSettlementRule::collectorAuthorityRefusal()
 * @see \Tests\Feature\Commerce\CodCourierConfirmationTest  the same rule through the courier's door
 * @see \Tests\Unit\Commerce\CodEvidenceDecisionTest        the narrower KINDS question
 */
final class CodCollectorAuthorityTest extends TestCase
{
    use StripsSourceComments;

    /** An order in the shape the rule reads: an assignment and nothing else. */
    private function order(?int $assignedCourierId): object
    {
        return (object) [
            'id' => 1,
            'store_id' => 11,
            'payment_type' => 'cod',
            'final_price' => 250.00,
            'deliveryboy_id' => $assignedCourierId,
        ];
    }

    /** A stored event in the shape `DB::table()->first()` hands back. */
    private function event(array $overrides = []): object
    {
        return (object) array_merge([
            'order_id' => 1,
            'store_id' => 11,
            'collector_type' => 'merchant',
            'collector_id' => 5,
            'amount' => 250.00,
            'collected_at' => '2026-12-01 09:00:00',
            'evidence' => 'cash receipt 4471',
            'recorded_by' => 5,
            'recorded_by_type' => 'user',
        ], $overrides);
    }

    // =============================================================================================
    //  PREMISES — the authoritative shapes PASS
    // =============================================================================================

    /**
     * PREMISE: *"authorized merchant-side collection confirmation with traceable evidence
     * reference"* is authoritative. Without this every refusal below would be vacuous.
     */
    #[Test]
    public function test_premise_a_merchant_panel_confirmation_is_authoritative(): void
    {
        $this->assertNull(
            CodSettlementRule::collectorAuthorityRefusal($this->event(), $this->order(null)),
            'a merchant-side collection entered from the merchant panel was refused. That is the '
            . 'shape the owner authorises in terms, and refusing it would make the whole workflow '
            . 'inert — the closure-by-disablement `J57` refused.'
        );
    }

    /**
     * PREMISE: *"confirmation attributable to the authenticated and authorized courier actually
     * assigned to the order"* is authoritative — the recorder is the collector, and the collector is
     * the assigned courier.
     */
    #[Test]
    public function test_premise_a_courier_self_confirmation_on_their_own_order_is_authoritative(): void
    {
        $event = $this->event([
            'collector_type' => 'courier',
            'collector_id' => 9,
            'recorded_by' => 9,
            'recorded_by_type' => 'deliveryboy',
            'evidence' => 'signed delivery note 4471',
        ]);

        $this->assertNull(
            CodSettlementRule::collectorAuthorityRefusal($event, $this->order(9)),
            'the courier\'s own confirmation of their own assigned order was refused, so the '
            . 'surface the ruling asked for would exist and settle nothing.'
        );
    }

    // =============================================================================================
    //  THE COURIER ARM — three conditions, two refusals
    // =============================================================================================

    /**
     * A MERCHANT CANNOT SELF-ATTEST A COURIER'S COLLECTION. This is the substitution `J410` reported
     * and this ruling answers, and it is the behaviour change the ruling actually makes: before it,
     * such an event settled.
     */
    #[Test]
    public function test_a_courier_collection_entered_by_a_merchant_does_not_settle(): void
    {
        $event = $this->event([
            'collector_type' => 'courier',
            'collector_id' => 9,
            'recorded_by' => 5,
            'recorded_by_type' => 'user',
        ]);

        $this->assertSame(
            CodSettlementRule::REASON_COURIER_NOT_SELF_CONFIRMED,
            CodSettlementRule::collectorAuthorityRefusal($event, $this->order(9)),
            'a merchant\'s word for a courier\'s collection settled the order. The ruling requires '
            . 'the confirmation to be attributable to the courier themselves.'
        );
    }

    /**
     * AND NEITHER CAN A *DIFFERENT* COURIER. `recorded_by` must BE the collector, not merely be a
     * courier — otherwise courier A confirms courier B's collection.
     */
    #[Test]
    public function test_a_courier_cannot_confirm_another_couriers_collection(): void
    {
        $event = $this->event([
            'collector_type' => 'courier',
            'collector_id' => 9,
            'recorded_by' => 10,
            'recorded_by_type' => 'deliveryboy',
        ]);

        $this->assertSame(
            CodSettlementRule::REASON_COURIER_NOT_SELF_CONFIRMED,
            CodSettlementRule::collectorAuthorityRefusal($event, $this->order(9)),
            'courier 10 confirmed courier 9\'s collection and it settled.'
        );
    }

    /**
     * A SELF-CONFIRMATION STILL NEEDS THE ASSIGNMENT. *"using the actual assigned courier ... as
     * part of identity resolution"* — a courier who was never given this order cannot settle it by
     * asserting that they collected it.
     */
    #[Test]
    public function test_a_courier_self_confirmation_on_somebody_elses_order_does_not_settle(): void
    {
        $event = $this->event([
            'collector_type' => 'courier',
            'collector_id' => 9,
            'recorded_by' => 9,
            'recorded_by_type' => 'deliveryboy',
        ]);

        $this->assertSame(
            CodSettlementRule::REASON_COURIER_NOT_ASSIGNED,
            CodSettlementRule::collectorAuthorityRefusal($event, $this->order(10)),
            'a courier settled an order assigned to a different courier.'
        );
    }

    /**
     * AND AN UNASSIGNED ORDER RESOLVES FOR NOBODY — both spellings of "unassigned", because
     * `orders.deliveryboy_id` is written as `0` by some doors and left NULL by others.
     */
    #[Test]
    public function test_an_unassigned_order_resolves_for_no_courier(): void
    {
        $event = $this->event([
            'collector_type' => 'courier',
            'collector_id' => 9,
            'recorded_by' => 9,
            'recorded_by_type' => 'deliveryboy',
        ]);

        foreach ([null, 0] as $unassigned) {
            $this->assertSame(
                CodSettlementRule::REASON_COURIER_NOT_ASSIGNED,
                CodSettlementRule::collectorAuthorityRefusal($event, $this->order($unassigned)),
                sprintf('an order whose deliveryboy_id is %s settled a courier collection. There '
                    . 'is no assigned courier to confirm anything.', var_export($unassigned, true))
            );
        }
    }

    /**
     * AND A ZERO COLLECTOR CANNOT MATCH A ZERO ASSIGNMENT INTO A SETTLEMENT, which is the arithmetic
     * trap in a rule built on integer equality: `0 === 0` would have read as "the assigned courier
     * confirmed it" for an order assigned to nobody by a collector who is nobody.
     */
    #[Test]
    public function test_a_zero_collector_does_not_match_a_zero_assignment(): void
    {
        $event = $this->event([
            'collector_type' => 'courier',
            'collector_id' => 0,
            'recorded_by' => 0,
            'recorded_by_type' => 'deliveryboy',
        ]);

        $this->assertSame(
            CodSettlementRule::REASON_COURIER_NOT_SELF_CONFIRMED,
            CodSettlementRule::collectorAuthorityRefusal($event, $this->order(0)),
            'collector 0 confirming order-assigned-to-0 settled the order. Two absences compared '
            . 'equal and were read as an attribution.'
        );
    }

    // =============================================================================================
    //  THE MERCHANT ARM, AND THE RECORDER KIND
    // =============================================================================================

    /**
     * A COURIER CANNOT ENTER A *MERCHANT* COLLECTION, and the refusal says so rather than borrowing
     * the courier sentence — which would be a false statement about an event that is not a courier
     * collection.
     */
    #[Test]
    public function test_a_merchant_collection_entered_by_a_courier_does_not_settle(): void
    {
        $event = $this->event(['recorded_by_type' => 'deliveryboy', 'recorded_by' => 9]);

        $this->assertSame(
            CodSettlementRule::REASON_MERCHANT_NOT_PANEL_CONFIRMED,
            CodSettlementRule::collectorAuthorityRefusal($event, $this->order(9)),
            'a courier attested a merchant-side collection, or the refusal named the wrong rule.'
        );
    }

    /**
     * AN EVENT THAT DOES NOT SAY WHAT KIND OF PRINCIPAL ENTERED IT IS ATTRIBUTABLE TO NOBODY.
     *
     * BOTH SPELLINGS, because the column is nullable and a legacy row written before the ruling
     * carries NULL while a malformed one could carry anything. Neither may settle: the whole reason
     * the kind is STORED is that the `users` and `delivery_boys` id spaces collide, so a missing
     * kind cannot be guessed from `recorded_by` in either direction.
     */
    #[Test]
    public function test_an_event_with_no_recorder_kind_settles_nothing(): void
    {
        /*
         * EVERY VALUE HERE MUST REALLY BE UNRECOGNISED, WHICH IS NOT THE SAME AS "oddly spelled".
         * `'DeliveryBoy '` was in this list until the first run and it is a VALID kind: the rule
         * reads `strtolower(trim(...))`, so it normalises to `deliveryboy` and the event then goes
         * on to the courier arm. The case asserted a refusal reason the code had no business
         * giving, and the test was wrong rather than the code -- {@see
         * self::test_the_recorder_kind_is_normalised_on_the_read()} asserts that normalisation
         * deliberately. `'delivery boy'` has a space INSIDE it, which no amount of trimming fixes.
         */
        foreach ([null, '', '   ', 'merchant', 'admin', 'customer', 'delivery boy'] as $kind) {
            $event = $this->event(['recorded_by_type' => $kind]);

            $this->assertSame(
                CodSettlementRule::REASON_RECORDER_UNKNOWN,
                CodSettlementRule::collectorAuthorityRefusal($event, $this->order(null)),
                sprintf('a recorder kind of %s settled a collection. Only %s are attributable.',
                    var_export($kind, true), implode(' / ', CodCollectionService::RECORDER_TYPES))
            );
        }
    }

    /**
     * AND THE TWO KNOWN KINDS ARE CASE- AND WHITESPACE-NORMALISED, so a door writing `'User'` is not
     * silently unattributable. The write path lower-cases too; this asserts the READ does not depend
     * on it, because the column is a plain string and a direct insert is possible.
     */
    #[Test]
    public function test_the_recorder_kind_is_normalised_on_the_read(): void
    {
        $this->assertNull(
            CodSettlementRule::collectorAuthorityRefusal(
                $this->event(['recorded_by_type' => '  USER  ']),
                $this->order(null)
            ),
            'a recorder kind of "  USER  " was treated as unknown.'
        );
    }

    // =============================================================================================
    //  WHICH COLLECTORS MAY SETTLE AT ALL — driven as configuration
    // =============================================================================================

    /**
     * A DELIVERY COMPANY CANNOT SETTLE TODAY, because there is no verified company to attribute
     * evidence to: no `delivery_companies` table and no provider contract. The event still RECORDS
     * — that half is `CodSettlementWorkflowTest` — which is the difference between this and the
     * closure-by-disablement `J57` refused.
     */
    #[Test]
    public function test_a_delivery_company_collection_does_not_settle_while_the_cell_is_false(): void
    {
        $this->assertFalse(
            (bool) config('cod.settling_collectors.delivery_company'),
            'premise: the shipped cell is false. If the owner has since flipped it, invert this '
            . 'case naming the decision rather than deleting it.'
        );

        $event = $this->event([
            'collector_type' => 'delivery_company',
            'collector_id' => 3,
            'recorded_by' => 5,
            'recorded_by_type' => 'user',
        ]);

        $this->assertSame(
            CodSettlementRule::REASON_COLLECTOR_CANNOT_SETTLE,
            CodSettlementRule::collectorAuthorityRefusal($event, $this->order(null)),
            'a delivery-company collection settled an order while this platform has no verified '
            . 'company and no integration to attribute the evidence to.'
        );
    }

    /**
     * AND FLIPPING THE CELL IS NOT ENOUGH, WHICH IS THE WHOLE OF F3. The owner permitting a
     * collector to settle does not create a way to tell that collector's attestation from somebody
     * else's — for a delivery company that needs a verified-company identity to resolve against and
     * a provider contract to read a reference from, and this schema has neither.
     *
     * THIS CASE ASSERTED THE OPPOSITE UNTIL 2026-12-03 and it was the config header's sentence that
     * put it there. Had it stayed, a reader flipping one boolean on the strength of that sentence
     * would have let a merchant credit their own wallet on a `delivery_company` event: the authority
     * method fell through to its merchant arm, which asks only whether a panel principal entered the
     * event, and at the merchant door `collector_type` is request input.
     *
     * THE REFUSAL AND ITS REASON ARE BOTH PINNED, because the same reason now comes from two places
     * — the cell being false, and the arm not existing — and a reader needs to know the second one
     * is still there once they have changed the first.
     */
    #[Test]
    public function test_flipping_the_cell_alone_does_not_let_a_delivery_company_collection_settle(): void
    {
        config(['cod.settling_collectors.delivery_company' => true]);

        $this->assertTrue((bool) config('cod.settling_collectors.delivery_company'),
            'premise: the cell really is true for this case. Without that this would be measuring '
            . 'the shipped refusal again and would pass for the wrong reason.');

        $event = $this->event([
            'collector_type' => 'delivery_company',
            'collector_id' => 3,
            'recorded_by' => 5,
            'recorded_by_type' => 'user',
        ]);

        $this->assertSame(
            CodSettlementRule::REASON_COLLECTOR_CANNOT_SETTLE,
            CodSettlementRule::collectorAuthorityRefusal($event, $this->order(null)),
            'a delivery-company collection settled on a config flip alone. There is no verified '
            . 'company to attribute the evidence to and no arm in collectorAuthorityRefusal() that '
            . 'could judge one, so this would be representing an unconfirmed collection as settled '
            . '-- and the merchant door takes `collector_type` from request input, so the principal '
            . 'who benefits is the one who typed it. Write the arm; do not widen the fall-through.'
        );
    }

    /**
     * AND THE CELL IS STILL REAL CONFIGURATION RATHER THAN A HARDCODED REFUSAL — proved on the
     * `merchant` cell, which is the one with an implemented arm. Flipping it to false refuses a
     * collection that settles with it true, so `settling_collectors` is genuinely consulted and the
     * case above is not measuring a disablement wearing a configuration key's name.
     *
     * WHY THIS HAD TO MOVE OFF `delivery_company`: there the two gates are both shut, so no flip of
     * either one alone can demonstrate that the OTHER is consulted. On `merchant` both gates are
     * open, so the cell is the only variable.
     */
    #[Test]
    public function test_the_settling_collectors_cell_is_consulted_and_not_decoration(): void
    {
        $event = $this->event([
            'collector_type' => 'merchant',
            'collector_id' => 5,
            'recorded_by' => 5,
            'recorded_by_type' => 'user',
        ]);

        $this->assertNull(
            CodSettlementRule::collectorAuthorityRefusal($event, $this->order(null)),
            'premise: this merchant event settles with the shipped configuration. Without that the '
            . 'refusal below would not be attributable to the cell.'
        );

        config(['cod.settling_collectors.merchant' => false]);

        $this->assertSame(
            CodSettlementRule::REASON_COLLECTOR_CANNOT_SETTLE,
            CodSettlementRule::collectorAuthorityRefusal($event, $this->order(null)),
            'the same event settled with `settling_collectors.merchant` false, so the cell is not '
            . 'consulted at all and the owner has no instrument here.'
        );
    }

    /**
     * AN UNRECOGNISED COLLECTOR TYPE SETTLES NOTHING, which is the safe-set direction: a fourth
     * collector added to `COLLECTOR_TYPES` tomorrow is refused until somebody gives it a cell, rather
     * than falling through to whichever arm happens to be last.
     */
    #[Test]
    public function test_an_unrecognised_collector_type_settles_nothing(): void
    {
        foreach (['', 'store', 'bank_transfer', 'MERCHANT_X'] as $type) {
            $this->assertSame(
                CodSettlementRule::REASON_COLLECTOR_CANNOT_SETTLE,
                CodSettlementRule::collectorAuthorityRefusal(
                    $this->event(['collector_type' => $type]),
                    $this->order(null)
                ),
                sprintf('collector type %s settled a collection with no cell of its own.',
                    var_export($type, true))
            );
        }
    }

    // =============================================================================================
    //  THE TRACEABLE-REFERENCE FLOOR
    // =============================================================================================

    /**
     * *"Do not treat arbitrary non-empty text as sufficient proof of settlement."* The floor refuses
     * evidence carrying no reference at all and admits every reference.
     *
     * THE PAIRS ARE THE POINT. A test that only refused `paid in cash` would pass against a rule
     * that refused everything, which would close the workflow; a test that only accepted
     * `receipt 7` would pass against no rule at all.
     */
    #[Test]
    public function test_the_floor_refuses_text_with_no_reference_and_admits_a_reference(): void
    {
        foreach (['paid in cash', 'collected', 'ok', 'done', 'تم التحصيل', ''] as $arbitrary) {
            $this->assertFalse(
                CodSettlementRule::evidenceCarriesATraceableReference(
                    $this->event(['evidence' => $arbitrary])
                ),
                sprintf('%s was accepted as proof a collection happened.', var_export($arbitrary, true))
            );
        }

        foreach (['receipt 7', 'signed delivery note 4471', 'waybill WB-883201', 'photo id 12',
                  'إيصال 4471'] as $reference) {
            $this->assertTrue(
                CodSettlementRule::evidenceCarriesATraceableReference(
                    $this->event(['evidence' => $reference])
                ),
                sprintf('%s was refused, so a merchant with a real receipt cannot settle.',
                    var_export($reference, true))
            );
        }
    }

    /**
     * THE FLOOR IS CONFIGURABLE PER COLLECTOR, which is the ruling's own word — *"explicit,
     * configurable collector-specific evidence validation"*. Raised, a short reference stops
     * settling; at `0` the floor is gone entirely, which is how an owner exempts a store.
     */
    #[Test]
    public function test_the_floor_is_configurable_and_zero_disables_it(): void
    {
        $short = $this->event(['evidence' => 'receipt 7']);

        $this->assertTrue(CodSettlementRule::evidenceCarriesATraceableReference($short),
            'premise: a one-digit reference passes the shipped floor of 1.');

        config(['cod.evidence_reference_digits.merchant' => 4]);

        $this->assertFalse(CodSettlementRule::evidenceCarriesATraceableReference($short),
            'the floor is not read from configuration: raising it to 4 did not refuse a one-digit '
            . 'reference, so the key is decoration.');

        /*
         * AND `0` STILL EXEMPTS -- SAID ACROSS THE SELF-SELECTABLE SET. **CHANGED 2026-12-04**:
         * this used to zero the `merchant` cell alone, which is exactly the asymmetry `J410` limb 2
         * closed. A caller who may label their own event cannot be exempted by one cell while
         * another still requires digits, because the label is their choice -- so the escape hatch
         * is stated for the set the caller could name. The hatch itself is unchanged and still
         * exists, which is what this half measures.
         */
        foreach (CodCollectionService::SELF_SELECTABLE_COLLECTOR_TYPES as $selectable) {
            config(['cod.evidence_reference_digits.' . $selectable => 0]);
        }

        $this->assertTrue(
            CodSettlementRule::evidenceCarriesATraceableReference($this->event(['evidence' => 'paid in cash'])),
            '`0` did not disable the floor, so an owner cannot exempt a store and the key\'s own '
            . 'documented escape hatch does not exist.'
        );
    }

    /**
     * RAISING ONE FLOOR BINDS EVERY LABEL A CALLER COULD CHOOSE. **INVERTED 2026-12-04, NAMING THE
     * RULING; THE OLD CASE IS QUOTED SO THE CHANGE IS LEGIBLE.**
     *
     * IT USED TO ASSERT *"raising the courier floor does not bind a merchant ... keying it globally
     * would have been the easy mistake"*. The global floor really would have been a mistake, and so
     * was the other end: at the merchant door the collector type IS request input, so a six-digit
     * courier floor beside a one-digit merchant one required six digits of nobody. That is `J410`
     * limb 2, ruled on 2026-12-04 -- *"Caller-selected strings must not determine which security or
     * evidence policy applies."*
     *
     * IT IS STILL NOT A GLOBAL FLOOR, and that is the distinction this case now draws: a courier's
     * own confirmation, whose type came from no caller, is judged by the courier cell alone
     * (`CodEvidencePolicySubjectTest::test_a_couriers_own_confirmation_is_judged_by_the_courier_floor_alone`).
     * Per-collector keying survives exactly where the type is trustworthy.
     */
    #[Test]
    public function test_raising_one_floor_binds_every_label_a_caller_could_choose(): void
    {
        config(['cod.evidence_reference_digits.courier' => 6]);

        $this->assertFalse(
            CodSettlementRule::evidenceCarriesATraceableReference($this->event(['evidence' => 'receipt 7'])),
            'a one-digit reference cleared the floor on an event the caller labelled `merchant` '
            . 'while the courier floor is six. The courier floor then binds nobody, because the '
            . 'same collection can be labelled either way.'
        );

        $this->assertTrue(
            CodSettlementRule::evidenceCarriesATraceableReference(
                $this->event(['evidence' => 'waybill 883201'])
            ),
            'a six-digit reference was refused on a merchant-labelled event, so the rule refuses '
            . 'more than the strictest configured cell asks for.'
        );

        $this->assertFalse(
            CodSettlementRule::evidenceCarriesATraceableReference($this->event([
                'collector_type' => 'courier',
                'evidence' => 'receipt 7',
            ])),
            'the courier floor was not applied to a courier event.'
        );
    }

    // =============================================================================================
    //  THE TWO DOORS WRITE THE KIND AS A LITERAL
    // =============================================================================================

    /**
     * **NEITHER WRITER MAY TAKE THE RECORDER KIND FROM ITS CALLER**, and this is asserted on the
     * SOURCE because it is the one property no behavioural test can prove absent: a door that read
     * `$request->recorded_by_type` would pass every case above while handing a merchant the courier
     * path. *"Never trust a caller-selected collector type as authority."*
     *
     * COMMENTS ARE STRIPPED FIRST. Both doors' docblocks discuss `recorded_by_type` at length and
     * one of them quotes the attack — a census satisfied by prose about the thing it measures is
     * this project's most-repeated instrument failure, eight times in three syntaxes.
     */
    #[Test]
    public function test_neither_door_reads_the_recorder_kind_from_request_input(): void
    {
        $doors = [
            'app/Http/Controllers/CodCollectionController.php' => "'recorded_by_type' => 'user',",
            'app/Http/Controllers/Api/CodCourierConfirmationController.php' => "'recorded_by_type' => 'deliveryboy',",
        ];

        foreach ($doors as $relative => $literal) {
            $source = $this->sourceWithoutComments($relative);

            $this->assertStringContainsString($literal, $source, sprintf(
                '%s no longer writes the recorder kind as a literal. Whatever it writes instead, '
                . 'the kind must not be derivable from the request.', $relative
            ));

            /*
             * THE SAFE SET IS "A LITERAL", SO WHAT IS ENUMERATED HERE IS BELT AND BRACES RATHER
             * THAN THE GUARD. A dangerous-spellings list is always short by the one nobody thought
             * of -- this project's own census discipline -- which is why the assertion above, that
             * the value IS the literal, is the one that bears the weight: the field is written
             * once per door, so a literal being present means no other expression supplies it.
             * These five are the spellings that have actually appeared in this codebase.
             */
            foreach (['$request->recorded_by_type', '$request["recorded_by_type"]',
                      "\$request['recorded_by_type']", "input('recorded_by_type')",
                      "\$validated['recorded_by_type']"] as $fromInput) {
                $this->assertStringNotContainsString($fromInput, $source, sprintf(
                    '%s takes the recorder kind from caller input via %s. That hands back the '
                    . 'collector-type substitution `J410` reported.', $relative, $fromInput
                ));
            }
        }
    }

    /**
     * AND THE VOCABULARY IS EXACTLY TWO VALUES. A third would mean a new kind of principal can
     * attest a collection, which is a decision rather than a constant.
     */
    #[Test]
    public function test_the_recorder_vocabulary_is_the_two_principals_this_platform_has(): void
    {
        $this->assertSame(['user', 'deliveryboy'], CodCollectionService::RECORDER_TYPES,
            'the recorder vocabulary changed. A third principal that may attest a cash collection '
            . 'is an owner decision, not a constant — and both arms of '
            . '`collectorAuthorityRefusal()` enumerate these two by name.');
    }

    /**
     * THE TWO NEW CONFIGURATION ARRAYS ARE KEYED BY THE THREE COLLECTORS AND NOTHING ELSE, in both
     * directions — a missing key reads as the code's own default and would silently un-apply the
     * owner's decision for that collector.
     */
    #[Test]
    public function test_both_new_configuration_arrays_are_keyed_by_the_three_collectors(): void
    {
        foreach (['cod.evidence_reference_digits', 'cod.settling_collectors'] as $key) {
            $this->assertSame(
                CodCollectionService::COLLECTOR_TYPES,
                array_keys((array) config($key)),
                sprintf('%s is not keyed by exactly the three collectors the owner\'s decision '
                    . 'names. A fourth key is a mistake rather than a new collector, and a missing '
                    . 'one falls back to a code default nobody reviewed.', $key)
            );
        }
    }

    /**
     * THE DOOR'S SENTENCE FOLLOWS THE REASON, AND THE ENUMERATION IS ASSERTED IN BOTH DIRECTIONS.
     *
     * WHY THIS NEEDED A TEST AT ALL. `refusalForAssertedSettlement()` collapsed every reason into
     * {@see CodSettlementRule::MESSAGE_EVIDENCE_REQUIRED} -- *"Record the cash collection before
     * marking this order paid."* -- which was true while the only refusals meant "there is nothing
     * recorded". This ruling added six reasons that can only arise once an event EXISTS, so for
     * those the sentence told a merchant to do the thing they had just done. A refusal a merchant
     * cannot act on is the same defect as no refusal at all.
     *
     * AND NOTHING ELSE ASSERTS IT: measured 2026-12-03, no test in this repository asserts either
     * message string. `CodPaidAfterCreationTest` asserts only that the two doors CALL this method,
     * so the wording could have been wrong at both doors with the suite green.
     *
     * THE SECOND DIRECTION IS THE LOAD-BEARING ONE. Every member must be a real `REASON_*` constant
     * of the class, because the selection is `in_array($reason, …, true)` against the returned
     * STRING: a typo'd entry would match nothing, fail silently, and give the vague sentence back
     * for that reason -- the exact defect this fixes, reintroduced invisibly.
     */
    #[Test]
    public function test_the_recorded_but_not_authoritative_reasons_are_real_constants_and_exactly_the_new_six(): void
    {
        $reflection = new \ReflectionClass(CodSettlementRule::class);
        $reasons = [];

        foreach ($reflection->getConstants() as $name => $value) {
            if (str_starts_with($name, 'REASON_')) {
                $reasons[$name] = $value;
            }
        }

        $this->assertNotSame([], $reasons, 'no REASON_ constants were found, so this test is '
            . 'asserting nothing. The naming convention changed.');

        foreach (CodSettlementRule::RECORDED_BUT_NOT_AUTHORITATIVE as $member) {
            $this->assertContains($member, $reasons, sprintf(
                'RECORDED_BUT_NOT_AUTHORITATIVE carries a string that is not any REASON_ constant '
                . 'of CodSettlementRule: "%s". The selection is in_array(..., true) against the '
                . 'returned string, so such an entry matches nothing and silently hands back the '
                . '"Record the cash collection" sentence for a collection that IS recorded.',
                $member
            ));
        }

        $this->assertSame([
            CodSettlementRule::REASON_EVIDENCE_NOT_TRACEABLE,
            CodSettlementRule::REASON_COURIER_NOT_SELF_CONFIRMED,
            CodSettlementRule::REASON_COURIER_NOT_ASSIGNED,
            CodSettlementRule::REASON_MERCHANT_NOT_PANEL_CONFIRMED,
            CodSettlementRule::REASON_COLLECTOR_CANNOT_SETTLE,
            CodSettlementRule::REASON_RECORDER_UNKNOWN,
        ], CodSettlementRule::RECORDED_BUT_NOT_AUTHORITATIVE,
            'the set of reasons meaning "recorded but not yet authoritative" changed. Adding a '
            . 'reason that can only arise WITH an event present, without adding it here, tells the '
            . 'merchant to record something they already recorded; adding one that arises with no '
            . 'event present tells them a collection is pending when none exists.');
    }

    /**
     * AND THE TWO OLDER REASONS ARE DELIBERATELY OUTSIDE THE SET, which is a judgement recorded as
     * one rather than an oversight -- see the constant's own docblock. Both also arise only with an
     * event present, so the older sentence is imprecise for them too; they predate this ruling,
     * their wording was reviewed as it stands, and the owner's instruction on this work was *"Do
     * not absorb unrelated defects into a single closed row."* Pinned so that moving them later is
     * a deliberate edit with this reasoning in front of whoever makes it.
     */
    #[Test]
    public function test_the_two_pre_ruling_reasons_are_left_outside_the_set_on_purpose(): void
    {
        foreach ([
            'REASON_EVENT_DOES_NOT_SETTLE' => CodSettlementRule::REASON_EVENT_DOES_NOT_SETTLE,
            'REASON_EVIDENCE_NOT_AUTHORITATIVE' => CodSettlementRule::REASON_EVIDENCE_NOT_AUTHORITATIVE,
        ] as $name => $value) {
            $this->assertNotContains($value, CodSettlementRule::RECORDED_BUT_NOT_AUTHORITATIVE,
                $name . ' was moved into RECORDED_BUT_NOT_AUTHORITATIVE. That may well be right -- '
                . 'both reasons do require an event to exist -- but it changes the sentence two '
                . 'shipped doors show, so it belongs in a change that says so rather than arriving '
                . 'with something else.');
        }
    }

    /**
     * THE NO-EVENT REASON MUST STAY OUTSIDE IT TOO, and this is the direction that would be wrong
     * in the opposite way: `REASON_NO_EVENT` means nothing is recorded, so the pending sentence
     * would claim a collection exists.
     */
    #[Test]
    public function test_the_no_event_reason_keeps_the_record_it_sentence(): void
    {
        $this->assertNotContains(CodSettlementRule::REASON_NO_EVENT,
            CodSettlementRule::RECORDED_BUT_NOT_AUTHORITATIVE,
            'REASON_NO_EVENT means no collection is recorded at all. Behind the pending sentence it '
            . 'would tell a merchant their collection is awaiting confirmation when they have not '
            . 'recorded one, which is worse than the vague sentence it replaced.');
    }

    /**
     * AND THE TWO SENTENCES ARE NOT THE SAME STRING -- the whole point of the change. A refactor
     * that collapsed them back (or pointed one constant at the other) would leave every assertion
     * above passing.
     */
    #[Test]
    public function test_the_two_door_sentences_are_distinct_and_the_pending_one_does_not_ask_for_a_recording(): void
    {
        $this->assertNotSame(CodSettlementRule::MESSAGE_EVIDENCE_REQUIRED,
            CodSettlementRule::MESSAGE_CONFIRMATION_PENDING,
            'the two door sentences are identical again, so selecting between them does nothing.');

        $this->assertStringNotContainsStringIgnoringCase('record the cash collection',
            CodSettlementRule::MESSAGE_CONFIRMATION_PENDING,
            'the pending sentence asks the merchant to record a collection that is already '
            . 'recorded, which is the defect this message exists to remove.');
    }
}
