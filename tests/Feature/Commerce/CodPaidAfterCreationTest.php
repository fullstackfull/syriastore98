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
 */
final class CodPaidAfterCreationTest extends SecurityTestCase
{
    use RefreshDatabase;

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
     * THE PRESENT BEHAVIOUR, asserted so the decision shows up as a failing test rather than as
     * silence. INVERT when the owner rules; do not delete.
     */
    #[Test]
    public function test_pinned_a_cod_order_can_be_marked_paid_after_creation_with_no_collection_event(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order');
        $order = $this->codOrder($store);

        $this->assertSame('Unpaid', (string) DB::table('orders')->where('id', $order->id)->value('payment_status'),
            'premise: the order starts unpaid.');

        $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ]);

        $after = (string) DB::table('orders')->where('id', $order->id)->value('payment_status');

        $this->assertSame('Paid', $after,
            'THE SECOND DOOR IS NOW GATED, WHICH IS THE FIX THIS PIN ASKS FOR -- so INVERT this case '
            . 'rather than deleting it: assert that a COD order without a verified collection event '
            . 'is REFUSED here, and that a genuine recorded collection still settles. '
            . '`CodStateMachineTest` already owns the second half of that pair. An inverted pin is '
            . 'what stops the gate being reverted silently.');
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
            'THE REQUEST NOW KNOWS ABOUT THE PAYMENT TYPE. That is where a COD rule would naturally '
            . 'go, so this pin and the one above should be inverted together -- and check that the '
            . 'rule requires a verified collection event rather than refusing COD outright, which '
            . 'would remove a legitimate action while `cod_collection_events` does not exist.');
    }
}
