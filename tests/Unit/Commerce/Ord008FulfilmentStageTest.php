<?php

namespace Tests\Unit\Commerce;

use App\Support\Api\OrderStatusContract;
use App\Support\Orders\FulfilmentStage;
use App\Support\Orders\FulfilmentStateMachine;
use Tests\TestCase;

/**
 * `ORD-008` — THE PICKED AND PACKED FULFILMENT STAGES, AS A SEPARATE DIMENSION.
 * =================================================================================================
 *
 * The owner's decision of 2026-11-29, verbatim:
 *
 *     ORD-008 — Approve Add stages, additively.
 *     Implement picked and packed fulfilment stages as required by the Master Product Plan.
 *     ... Preserve every existing API status value and its meaning. Prove compatibility with
 *     existing Flutter clients. Do not assume unknown values are safely ignored. If extending the
 *     existing delivered_status column cannot preserve compatibility and clear state semantics,
 *     use a backward-compatible additive fulfilment representation ...
 *
 * THIS FILE PINS THE PURE MACHINE. The service, the door, the screen and the wire are pinned
 * elsewhere; what is here needs no database and no container, so a transition rule cannot pass for
 * a fixture's reason.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ONE INVARIANT EVERY CASE BELOW EXISTS TO PROTECT
 * -------------------------------------------------------------------------------------------------
 *
 *     `orders.delivered_status` is never written by this workflow, and
 *     `OrderStatusContract::KEYS` is not extended.
 *
 * So no client — shipped or future — can see a value it does not already understand, because no
 * new value exists. That is asserted in BOTH directions by
 * {@see test_the_published_status_vocabulary_is_unchanged_in_both_directions}: the nine pairs are
 * written out here as literals, so adding a tenth OR renaming one of the nine fails this test.
 */
class Ord008FulfilmentStageTest extends TestCase
{
    /*
     * `Tests\TestCase` rather than a bare PHPUnit case, matching `FulfilmentStateMachineTest`'s
     * own note: the refusals go through `__()`, which needs the container's translator. No
     * `RefreshDatabase` — nothing here touches a row, so a transition rule cannot pass for a
     * fixture's reason.
     */

    /*
    |--------------------------------------------------------------------------
    | The vocabulary, and what it is NOT
    |--------------------------------------------------------------------------
    */

    public function test_the_published_status_vocabulary_is_unchanged_in_both_directions(): void
    {
        /*
         * WRITTEN OUT AS LITERALS, not derived from the class under test, which would make this
         * tautological. `OrderStatusContract::KEYS` is the integer contract the shipped Flutter
         * admin app branches on (`order_status_badge.dart`'s `getOrderLabel`, whose `default:`
         * renders `status_unrecognised`), so a tenth value would put real orders behind that
         * branch — which is exactly the assumption the owner refused.
         */
        $this->assertSame([
            0 => 'pending',
            1 => 'delivered',
            2 => 'cancelled',
            3 => 'return',
            4 => 'confirmed',
            5 => 'picked_up',
            6 => 'shipped',
            7 => 'partially_paid',
            8 => 'pre_order',
        ], OrderStatusContract::allKeys());
    }

    public function test_no_fulfilment_stage_is_a_delivered_status_key(): void
    {
        /*
         * THE SEPARATION, STATED AS AN ASSERTION. If a later change ever put `picked` or `packed`
         * into the integer column's vocabulary, this fails — and it is the assertion that would
         * notice the two representations being quietly merged.
         *
         * `picked_up` (5) is NOT warehouse picking and must not be mistaken for it: it is the
         * COURIER collecting the parcel, measured in `PackingSlip`'s docblock and recorded in
         * `OrderStateDimensions::DIMENSION_OF_STATUS`, which files 5 under SHIPPING.
         */
        foreach (FulfilmentStage::SEQUENCE as $stage) {
            $this->assertNotContains(
                $stage,
                OrderStatusContract::allKeys(),
                $stage . ' must not be a delivered_status key: the whole point is that it is not'
            );
        }

        $this->assertNotSame(
            FulfilmentStage::PICKED,
            OrderStatusContract::key(FulfilmentStateMachine::STATE_PICKED_UP),
            'picked_up is the courier collecting the parcel, not warehouse picking'
        );
    }

    public function test_the_sequence_is_exactly_three_stages_in_order(): void
    {
        $this->assertSame(
            ['not_started', 'picked', 'packed'],
            FulfilmentStage::SEQUENCE,
            'the plan names two stages ("Picking وPacking"); the third is their absence'
        );

        $this->assertSame(['picked', 'packed'], FulfilmentStage::RECORDED);
        $this->assertSame('not_started', FulfilmentStage::NOT_STARTED);
    }

    /*
    |--------------------------------------------------------------------------
    | Reading a stored value
    |--------------------------------------------------------------------------
    */

    public function test_an_absent_stage_reads_as_not_started(): void
    {
        $this->assertSame(FulfilmentStage::NOT_STARTED, FulfilmentStage::stageOf(null));
        $this->assertSame(FulfilmentStage::NOT_STARTED, FulfilmentStage::stageOf(''));
        $this->assertSame(FulfilmentStage::NOT_STARTED, FulfilmentStage::stageOf('   '));
        $this->assertSame(FulfilmentStage::NOT_STARTED, FulfilmentStage::stageOf('not_started'));
    }

    public function test_an_unrecognised_stored_stage_reads_as_null_and_is_not_guessed_at(): void
    {
        foreach (['Picked', 'PACKED', 'picked ', 'picking', 'ready', 5, true, ['picked']] as $raw) {
            $this->assertNull(
                FulfilmentStage::stageOf($raw),
                'an unrecognised stage must not be coerced into a real one'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The transitions a merchant may make
    |--------------------------------------------------------------------------
    */

    public function test_the_two_forward_steps_are_permitted(): void
    {
        $this->assertNull(FulfilmentStage::refusalFor(
            FulfilmentStage::NOT_STARTED, FulfilmentStage::PICKED, FulfilmentStateMachine::PENDING
        ));

        $this->assertNull(FulfilmentStage::refusalFor(
            FulfilmentStage::PICKED, FulfilmentStage::PACKED, FulfilmentStateMachine::STATE_CONFIRMED
        ));
    }

    public function test_the_two_backward_steps_are_permitted(): void
    {
        /*
         * A REOPENED PARCEL AND AN UNDONE PICK ARE BOTH REAL. The owner's instruction says "and
         * back where that is legitimate": a merchant who packed the wrong item reopens the parcel,
         * and one who recorded a pick against the wrong order takes it back. Neither moves money,
         * neither touches stock, and refusing them would leave a mis-click permanently on the
         * record — which is the same argument `FulfilmentStateMachine`'s own docblock makes for
         * keeping backwards moves among the in-flight states.
         */
        $this->assertNull(FulfilmentStage::refusalFor(
            FulfilmentStage::PACKED, FulfilmentStage::PICKED, FulfilmentStateMachine::STATE_CONFIRMED
        ));

        $this->assertNull(FulfilmentStage::refusalFor(
            FulfilmentStage::PICKED, FulfilmentStage::NOT_STARTED, FulfilmentStateMachine::PENDING
        ));
    }

    public function test_a_skipped_stage_is_refused_and_the_reason_says_so(): void
    {
        /*
         * SINGLE STEPS ONLY, IN BOTH DIRECTIONS, and this is the one judgement call in the machine.
         * `not_started -> packed` would record a packing that no picking preceded, which makes the
         * picking record meaningless — the plan names the two stages in sequence and a record that
         * can skip one cannot say what was checked. The screen offers one button per legitimate
         * step, so a merchant who picks and packs in one motion presses two, and nothing about the
         * workflow is harder.
         */
        $this->assertSame(
            FulfilmentStage::MESSAGE_NOT_ADJACENT,
            FulfilmentStage::refusalFor(
                FulfilmentStage::NOT_STARTED, FulfilmentStage::PACKED, FulfilmentStateMachine::PENDING
            )
        );

        $this->assertSame(
            FulfilmentStage::MESSAGE_NOT_ADJACENT,
            FulfilmentStage::refusalFor(
                FulfilmentStage::PACKED, FulfilmentStage::NOT_STARTED, FulfilmentStateMachine::PENDING
            )
        );
    }

    public function test_moving_to_the_stage_the_order_is_already_in_is_refused_by_name(): void
    {
        /*
         * KEYED ON THE REASON, which CLAUDE.md requires: "a refusal asserted without its reason"
         * is satisfied by a crash, by an earlier rule, or by a gate that refuses everything. A
         * no-op would be friendlier and is deliberately not what happens — an accepted no-op
         * writes an audit entry claiming a change that did not occur.
         */
        foreach (FulfilmentStage::SEQUENCE as $stage) {
            $this->assertSame(
                FulfilmentStage::MESSAGE_ALREADY_AT_STAGE,
                FulfilmentStage::refusalFor($stage, $stage, FulfilmentStateMachine::PENDING)
            );
        }
    }

    public function test_a_target_outside_the_vocabulary_is_refused_by_name(): void
    {
        foreach (['picking', 'PACKED', 'shipped', '', null, 5] as $target) {
            $this->assertSame(
                FulfilmentStage::MESSAGE_UNKNOWN_STAGE,
                FulfilmentStage::refusalFor(
                    FulfilmentStage::NOT_STARTED, $target, FulfilmentStateMachine::PENDING
                ),
                'a target this machine does not know must be refused, never coerced'
            );
        }
    }

    public function test_an_unrecognised_from_stage_is_refused_rather_than_guessed_at(): void
    {
        /*
         * DEFAULT-DENY, AND THE OPPOSITE OF `FulfilmentStateMachine::stateOf()`'s POSTURE, FOR A
         * MEASURED REASON. That machine leaves an unrecognised `delivered_status` as movable as it
         * is today because SHIPPED CODE writes the literal `'-'` into that column
         * (`Api\ApiController`), so stranding such a row would be a new defect in place of a fix.
         * This table has no such history: it is new, `App\Services\OrderFulfilment` is its only
         * writer, and that writer refuses anything outside the vocabulary. So a row holding
         * something else was written by hand, and guessing which stage a human meant is how a
         * workflow invents a state it was never told about.
         */
        $this->assertSame(
            FulfilmentStage::MESSAGE_UNKNOWN_STAGE,
            FulfilmentStage::refusalFor('ready-ish', FulfilmentStage::PICKED, FulfilmentStateMachine::PENDING)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | What the order's own lifecycle has to say about it
    |--------------------------------------------------------------------------
    */

    public function test_a_settled_or_delivered_order_accepts_no_stage_change(): void
    {
        /*
         * THE SET IS `FulfilmentStateMachine::FORWARD_ONLY` AND IS NOT INVENTED HERE. Those three
         * states — DELIVERED, CANCELLED, RETURN — are the ones that machine already publishes as
         * states nothing goes back from, under owner decision H2. Recording that a merchant
         * prepared a parcel for goods that are delivered, cancelled or returned is a false record
         * about a settled order, and reusing the published set means the two cannot drift.
         */
        foreach (FulfilmentStateMachine::FORWARD_ONLY as $settled) {
            $this->assertSame(
                FulfilmentStage::MESSAGE_ORDER_SETTLED,
                FulfilmentStage::refusalFor(FulfilmentStage::NOT_STARTED, FulfilmentStage::PICKED, $settled),
                'delivered_status ' . $settled . ' must accept no stage change'
            );
        }
    }

    public function test_every_in_flight_and_ungoverned_status_accepts_a_stage_change(): void
    {
        /*
         * THE CONTROL FOR THE CASE ABOVE. A gate that refused every status would pass that test
         * and break the product — the whole workflow happens while an order is in flight. 7
         * (Partially Paid, a PAYMENT state) and 8 (Pre Order, an order TYPE) are included because
         * they occupy the same column and an order carrying either is still a parcel somebody has
         * to pick; `'-'`, the literal one shipped handler writes, is included for the same reason
         * `FulfilmentStateMachine` keeps such a row movable.
         */
        foreach ([
            FulfilmentStateMachine::PENDING,
            FulfilmentStateMachine::STATE_CONFIRMED,
            FulfilmentStateMachine::STATE_PICKED_UP,
            FulfilmentStateMachine::STATE_SHIPPED,
            FulfilmentStateMachine::STATE_PARTIALLY_PAID,
            FulfilmentStateMachine::STATE_PRE_ORDER,
            '-',
            null,
        ] as $status) {
            $this->assertNull(
                FulfilmentStage::refusalFor(FulfilmentStage::NOT_STARTED, FulfilmentStage::PICKED, $status),
                'delivered_status ' . var_export($status, true) . ' must still accept a pick'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The affordances a screen may draw
    |--------------------------------------------------------------------------
    */

    public function test_the_permitted_targets_are_derived_from_the_same_rules_the_door_applies(): void
    {
        /*
         * ONE DEFINITION. `order/view.blade.php` draws a button per entry of this list, so the
         * screen cannot offer a move the door then refuses — the defect `P4-F033` found on this
         * very screen, where four status controls were drawn and every one answered with a refusal.
         */
        $this->assertSame(
            [FulfilmentStage::PICKED],
            FulfilmentStage::targetsFrom(FulfilmentStage::NOT_STARTED, FulfilmentStateMachine::PENDING)
        );

        $this->assertSame(
            [FulfilmentStage::NOT_STARTED, FulfilmentStage::PACKED],
            FulfilmentStage::targetsFrom(FulfilmentStage::PICKED, FulfilmentStateMachine::STATE_CONFIRMED)
        );

        $this->assertSame(
            [FulfilmentStage::PICKED],
            FulfilmentStage::targetsFrom(FulfilmentStage::PACKED, FulfilmentStateMachine::STATE_SHIPPED)
        );

        $this->assertSame(
            [],
            FulfilmentStage::targetsFrom(FulfilmentStage::NOT_STARTED, FulfilmentStateMachine::STATE_DELIVERED),
            'a settled order offers nothing, so the screen draws no control at all'
        );

        $this->assertSame(
            [],
            FulfilmentStage::targetsFrom('ready-ish', FulfilmentStateMachine::PENDING),
            'an unrecognised stored stage offers nothing: see the default-deny case above'
        );
    }

    public function test_every_offered_target_is_one_the_machine_permits(): void
    {
        /*
         * THE TWO HALVES CANNOT DISAGREE. Driven over every (from x status) pair rather than the
         * handful above, so a change to either side that breaks the agreement fails here.
         */
        $froms = array_merge(FulfilmentStage::SEQUENCE, ['ready-ish']);
        $statuses = array_merge(array_keys(OrderStatusContract::allKeys()), ['-', null]);

        foreach ($froms as $from) {
            foreach ($statuses as $status) {
                foreach (FulfilmentStage::targetsFrom($from, $status) as $target) {
                    $this->assertNull(
                        FulfilmentStage::refusalFor($from, $target, $status),
                        'offered ' . $target . ' from ' . $from . ' at status ' . var_export($status, true)
                    );
                }
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Labels
    |--------------------------------------------------------------------------
    */

    public function test_every_sentence_and_phrase_this_machine_returns_is_in_both_catalogues(): void
    {
        /*
         * ARABIC AND ENGLISH, BOTH, AND MEASURED IN THE FILES. The sibling machine shipped
         * `MESSAGE_SETTLED` and `MESSAGE_NOT_PERMITTED` through `__()` with entries in NEITHER
         * catalogue, so they reached an Arabic merchant in English, and an independent review of
         * owner decision H2 is what caught it. Every string this class can return is a key a
         * merchant can trigger from a button, so all seven are asserted in both files — and
         * asserted against the FILES rather than against `__()`, because `trans()` answers with
         * the key itself when a locale has no entry, which is indistinguishable from a correct
         * English answer.
         */
        $strings = array_merge([
            FulfilmentStage::MESSAGE_UNKNOWN_STAGE,
            FulfilmentStage::MESSAGE_NOT_ADJACENT,
            FulfilmentStage::MESSAGE_ALREADY_AT_STAGE,
            FulfilmentStage::MESSAGE_ORDER_SETTLED,
        ], array_map(
            static fn (string $stage): string => FulfilmentStage::phraseOf($stage),
            FulfilmentStage::SEQUENCE
        ));

        foreach (['resources/lang/en.json', 'resources/lang/ar.json'] as $catalogue) {
            $keys = json_decode((string) file_get_contents(base_path($catalogue)), true);

            $this->assertIsArray($keys, $catalogue . ' did not decode');

            foreach ($strings as $string) {
                $this->assertArrayHasKey(
                    $string,
                    $keys,
                    'a string this machine returns is not a key in ' . $catalogue
                    . ', so it reaches a merchant untranslated: ' . $string
                );
                $this->assertNotSame('', trim((string) $keys[$string]), $string . ' is empty in ' . $catalogue);
            }
        }

        /* And the Arabic is Arabic rather than a copy of the English. */
        $ar = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        foreach ($strings as $string) {
            $this->assertMatchesRegularExpression(
                '/\p{Arabic}/u',
                (string) $ar[$string],
                'ar.json carries the English for: ' . $string
            );
        }
    }

    public function test_every_stage_has_a_label_phrase_and_none_of_them_is_the_key(): void
    {
        /*
         * THE PHRASE IS SEPARATE FROM THE KEY, which is the rule `OrderStatusContract` states in as
         * many words: the key is a contract and must never move, the phrase is copy and may be
         * reworded. And the keys are NOT derived from the language files — the owner's standing
         * instruction after `GuardsPlanActivation` derived a replay guard's lookup set by globbing
         * `resources/lang/` and removing 32 entries silently narrowed it.
         */
        foreach (FulfilmentStage::SEQUENCE as $stage) {
            $phrase = FulfilmentStage::phraseOf($stage);

            $this->assertNotSame('', $phrase);
            $this->assertNotSame($stage, $phrase, 'the display phrase is not the stable key');
        }

        $this->assertSame('', FulfilmentStage::phraseOf('ready-ish'));
    }
}
