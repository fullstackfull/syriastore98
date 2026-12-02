<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P04-COD-01 / P04-COD-02 — THE COD "PAID" GUARD IS ON THE CREATION DOOR ONLY.
 * =================================================================================================
 *
 * PINNED, NOT FIXED, AND THE PIN IS THE WRONG WAY ROUND ON PURPOSE — INVERT IT WHEN THE OWNER
 * DECIDES, DO NOT DELETE IT.
 *
 * THE OWNER'S DECISION OF 2026-10-24 IS QUOTED VERBATIM IN `CodCollectionService`: withdraw the
 * Delivered-based COD settlement trigger, and *"require a separate verified cash collection event,
 * recording the collector …, collection amount, time and supporting evidence"*. `P4-F126` put that
 * on the two CREATION doors and both refuse `cod` + `Paid` (`OrderController::store()` and
 * `Api\DashboardController`'s manual-order writer), with ten cases pinning them.
 *
 * **THE SECOND DOOR WAS NEVER GATED.** `OrderController::order_payment_status()` takes
 * `UpdateOrderPaymentStatusRequest`, whose rules are `payment_status => required|string|Rule::in
 * (PAYMENT_STATUSES)` — a VOCABULARY check and nothing about the payment type. So the combination
 * the creation door refuses is reachable one request later, on the same order, by the same
 * merchant. `P04-COD-02`'s own Gap line says so in words; this file is that sentence driven.
 *
 * WHY IT MATTERS MORE THAN A STATUS COLUMN: `$order->save()` reaches `OrderObserver::updated()` and
 * on a transition to `Paid` the financial side runs `OrderFinancialService::markFinancialAsPaid()`,
 * **which credits the store wallet**. The guards that method does carry are about CANCELLED and
 * already-SETTLED orders (`P4-F124`); none of them is about COD. So the money moves for a parcel
 * whose cash nobody has recorded collecting.
 *
 * WHY THIS FILE DOES NOT FIX IT. Two reasons, and both are standing rules rather than caution.
 * **(1) It changes WHEN A PAYMENT IS CONSIDERED RECEIVED**, which the owner's rules reserve and
 * which needs the independent financial reviewer. **(2) The remedy the owner already chose cannot
 * be built yet:** settlement is supposed to require a verified collection event, and
 * `cod_collection_events` HAS NO MIGRATION — it is still
 * `database/migrations/_gate_f_pending/0009_draft_create_cod_collection_events_table.php.draft`,
 * and the fifteen promoted GATE F migrations do not include it. `CodCollectionService` guards its
 * own reads with `Schema::hasTable()` and refuses, by design. So a gate here today could only
 * refuse the transition OUTRIGHT — there is no event it could require — and that would stop a
 * merchant recording a genuine collection at all, which is a worse product than the hole.
 *
 * THAT IS THE ESCALATION, AND IT IS SMALLER THAN "BUILD COD": the owner has already decided the
 * mechanism; what is missing is the table and the surface, and until they exist this door cannot be
 * closed without removing a legitimate action.
 *
 * =================================================================================================
 *  **INVERTED ON 2026-12-02 BY THE OWNER'S `J57` RULING. READ THIS BEFORE THE CASES BELOW.**
 * =================================================================================================
 *
 *     "COD payment settlement must not be represented as completed without authoritative
 *      cash-collection evidence. Complete the approved collection and settlement workflow rather
 *      than declaring the functionality complete through a disabled door alone. Prevent
 *      inappropriate wallet credit and stock restocking for goods still in transit. Do not invent
 *      the exact cash-collection event or accounting policy where it is not already approved.
 *      Present that narrow decision separately."
 *
 * The owner took the FIRST of the two options this file's docblock named, and REFUSED engineering's
 * recommendation (which was the second — "state that COD settlement stays unavailable").
 *
 * **THE MONEY HALF IS CLOSED AND THE COLUMN HALF IS DELIBERATELY NOT.** The two cases below are
 * inverted accordingly, and the split is not a compromise:
 *
 *   - `App\Services\CodSettlementRule`, read inside `OrderFinancialService::markFinancialAsPaid()`
 *     where BOTH callers of the credit inherit it, refuses the wallet credit for any COD order with
 *     no authoritative collection event. That needs no table — "there is no event" is exactly what
 *     an absent table means — so **it is live today**, and it is what this file's docblock above
 *     identified as the thing that "matters more than a status column".
 *   - the `payment_status` column still moves, because this file's own argument still holds:
 *     *"a gate here today could only refuse the transition OUTRIGHT ... and that would stop a
 *     merchant recording a genuine collection at all, which is a worse product than the hole."*
 *     That is also `J20`'s ruling on the adjacent question, quoted in `markFinancialAsPaid()`:
 *     *"NOTHING IS REFUSED AT THE DOOR ... What is withheld is the WALLET CREDIT."*
 *
 * **AND THE GATE COMPLETES ITSELF WITHOUT A FURTHER CODE CHANGE.** `refusalForAssertedSettlement()`
 * is keyed on whether `cod_collection_events` exists, so the moment the owner promotes the draft
 * migration — their single remaining act, and a persistent migration on a money path — the
 * recording surface (`CodCollectionController`) becomes functional and this door starts requiring
 * an event. `CodSettlementWorkflowTest` drives BOTH sides of that, by running the draft's own
 * `up()` inside the cases that need the table.
 *
 * SO WHAT IS LEFT HERE is the premise that the table is still absent (which is what keeps the
 * column half correct), the control that a non-COD order is untouched, and the two cases below
 * stating the halved behaviour. **If the migration is promoted, `test_premise_*_has_no_migration`
 * fails and this file should be re-read: the column half closes too, and
 * `CodSettlementWorkflowTest::test_once_the_mechanism_is_available_the_door_refuses_an_unevidenced_settlement`
 * becomes the live contract for this door.**
 *
 * @see \App\Services\CodSettlementRule
 * @see \Tests\Feature\Commerce\CodSettlementWorkflowTest  the workflow, driven end to end
 */
final class CodPaidAfterCreationTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    private function codOrder($store)
    {
        return $this->makeOrder($store, [
            'payment_status' => 'Unpaid',
            'payment_type' => 'cod',
        ]);
    }

    // =============================================================================================
    //  PREMISES — each case below is vacuous without these
    // =============================================================================================

    /**
     * THE COLLECTION TABLE REALLY IS ABSENT, which is what makes the remedy unbuildable rather than
     * merely unbuilt. If somebody promotes the migration, this premise fails and the whole file
     * should be re-read: the gate becomes buildable and this pin becomes the thing to invert.
     */
    #[Test]
    public function test_premise_the_collection_event_table_has_no_migration(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('cod_collection_events'),
            'PREMISE: `cod_collection_events` now exists. The owner-approved mechanism is therefore '
            . 'buildable, this pin should be INVERTED, and the gate on '
            . '`OrderController::order_payment_status()` should require a verified collection event '
            . 'rather than refusing the transition outright.');

        $this->assertFileExists(
            base_path('database/migrations/_gate_f_pending/0009_draft_create_cod_collection_events_table.php.draft'),
            'PREMISE: the draft migration is gone. If it was promoted, see above; if it was deleted, '
            . 'the owner decision of 2026-10-24 has lost its implementation path and that is a '
            . 'bigger finding than this one.'
        );
    }

    /**
     * AND THE CREATION DOOR REALLY IS GUARDED, so the asymmetry this file reports is an asymmetry
     * and not a uniform absence. Asserted on the guard's own marker rather than by driving the
     * creation door, which `CodAssertedPaidAtCreationTest` already does in ten cases.
     */
    #[Test]
    public function test_premise_the_creation_door_carries_the_guard_this_door_lacks(): void
    {
        $this->assertStringContainsString('P4-F126',
            (string) file_get_contents(base_path('app/Http/Controllers/OrderController.php')),
            'PREMISE: the creation guard is gone from OrderController, so there is no asymmetry to '
            . 'report -- there is a regression, and a bigger one.');

        $this->assertStringContainsString('P4-F126',
            (string) file_get_contents(base_path('app/Http/Controllers/Api/DashboardController.php')),
            'PREMISE: the creation guard is gone from the admin API writer.');
    }

    // =============================================================================================
    //  THE PIN
    // =============================================================================================

    /**
     * **INVERTED ON `J57`: THE COLUMN STILL MOVES AND THE MONEY NO LONGER DOES.**
     *
     * This case used to assert the column write alone, and passing meant the defect was live. It
     * now asserts BOTH halves, so neither can change without saying so:
     *
     *   - `payment_status` reaches `Paid`, which is deliberate while the approved mechanism has
     *     nowhere to write (this file's docblock derives it, and `J20` ruled the same way on the
     *     adjacent question);
     *   - **the store wallet does NOT move**, which is the defect the register row and the owner
     *     decision package both describe as the reason this was a money path and not a status
     *     column.
     *
     * The method name says "but credits nothing" rather than being deleted, because a reader
     * arriving from `GAP-400` or from `OWNER-DECISION-PACKAGE.md` needs to find this file and see
     * which half closed.
     */
    #[Test]
    public function test_a_cod_order_can_still_be_marked_paid_after_creation_but_credits_nothing(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        $order = $this->codOrder($store);

        $this->assertSame('Unpaid', (string) DB::table('orders')->where('id', $order->id)->value('payment_status'),
            'premise: the order starts unpaid.');

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('store_wallets'),
            'premise: the wallet table exists (GATE F closed 2026-11-02), so the money assertion '
            . 'below is not vacuous.');

        $before = (float) DB::table('store_wallets')->where('store_id', $store->id)->value('available_balance');

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ]);

        $after = (string) DB::table('orders')->where('id', $order->id)->value('payment_status');

        $this->assertSame('Paid', $after,
            'THE COLUMN WRITE IS NOW REFUSED TOO. That is only correct once a merchant has a route '
            . 'to record a collection -- i.e. once `cod_collection_events` exists. If the migration '
            . 'has been promoted, the premise case above should already have failed and this case '
            . 'should be inverted to expect `Unpaid`; `CodSettlementWorkflowTest::'
            . 'test_once_the_mechanism_is_available_the_door_refuses_an_unevidenced_settlement` '
            . 'already drives that contract. If the migration has NOT been promoted, this is a '
            . 'regression: refusing here removes a legitimate action and puts nothing in its place.');

        $this->assertEquals(
            $before,
            (float) DB::table('store_wallets')->where('store_id', $store->id)->value('available_balance'),
            'J57 IS REVERTED: a COD order with no authoritative cash-collection evidence credited '
            . 'the store wallet again. The owner ruled that COD settlement must not be represented '
            . 'as completed without such evidence, and the 2026-10-24 decision says Delivered '
            . '"must never, by itself, mark COD as Paid or credit a merchant wallet". The refusal '
            . 'lives in `OrderFinancialService::markFinancialAsPaid()`, where both callers of the '
            . 'credit inherit it; see `App\Services\CodSettlementRule`.'
        );
    }

    /**
     * AND THE SAME REQUEST ON A NON-COD ORDER MUST KEEP WORKING, which is the control that makes the
     * case above a statement about COD rather than about the door. A gate added later must not
     * refuse a bank transfer that really was received.
     */
    #[Test]
    public function test_control_a_non_cod_order_is_marked_paid_through_the_same_door(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        $order = $this->makeOrder($store, ['payment_status' => 'Unpaid', 'payment_type' => 'bank_transfer']);

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ]);

        $this->assertSame('Paid',
            (string) DB::table('orders')->where('id', $order->id)->value('payment_status'),
            'a non-COD order can no longer be marked Paid through this door. Whatever gate was '
            . 'added is too wide: the owner decision is about CASH ON DELIVERY, not about every '
            . 'payment type.');
    }

    /**
     * THE REQUEST'S OWN RULES, pinned because they are the reason the gap exists and the cheapest
     * place a future fix could live. If a payment-type rule appears here, this file's whole premise
     * changes.
     */
    #[Test]
    public function test_pinned_the_request_validates_a_vocabulary_and_says_nothing_about_payment_type(): void
    {
        $source = (string) file_get_contents(base_path('app/Http/Requests/UpdateOrderPaymentStatusRequest.php'));

        $this->assertStringContainsString('PAYMENT_STATUSES', $source,
            'premise: the request still validates against a declared vocabulary.');

        $this->assertStringNotContainsString('payment_type', $source,
            'THE REQUEST NOW KNOWS ABOUT THE PAYMENT TYPE. `J57`\'s gate deliberately did NOT go '
            . 'here: a FormRequest cannot see the ORDER, so it cannot ask whether a verified '
            . 'collection event exists -- it could only refuse COD outright, which is the option '
            . 'the owner refused. The rule lives in `App\Services\CodSettlementRule`, asked by '
            . 'the handler and by the credit. If a payment-type rule has appeared here, check it '
            . 'requires an EVENT and is not a blanket refusal.');
    }

    /**
     * **AND THE RULE REALLY IS ASKED, BY ALL THREE READERS.** `J57`.
     *
     * The 2026-10-24 decision's predicate, `PaymentVerificationService::codMayBeSettled()`, was
     * correct and complete and had **ZERO callers in `app/`** — which is how this whole row
     * survived. A published rule nothing consults is a comment, and that failure mode leaves no
     * behavioural trace to test, so it is asserted on the source.
     *
     * Scoped to the readers rather than counting call sites, because a count would go stale on the
     * next legitimate caller; and comments are stripped, because this project's censuses have been
     * satisfied by prose about the thing they measure eight times.
     */
    #[Test]
    public function test_the_settlement_rule_is_read_by_the_credit_and_by_both_payment_doors(): void
    {
        foreach ([
            'app/Services/OrderFinancialService.php' => 'refusalForCredit',
            'app/Http/Controllers/OrderController.php' => 'refusalForAssertedSettlement',
            'app/Http/Controllers/Api/DashboardController.php' => 'refusalForAssertedSettlement',
        ] as $file => $method) {
            $source = $this->sourceWithoutComments($file);

            $this->assertStringContainsString('CodSettlementRule::' . $method . '(', $source, sprintf(
                '%s no longer asks `CodSettlementRule::%s()`. That is the failure mode that let '
                . 'GAP-400 survive: the owner\'s 2026-10-24 predicate existed, was correct, and '
                . 'nothing called it. A rule with no reader cannot be caught by a behavioural '
                . 'test, because the behaviour it would change simply does not happen.',
                $file, $method
            ));
        }
    }
}
