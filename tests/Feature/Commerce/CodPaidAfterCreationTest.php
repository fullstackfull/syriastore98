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
 * =================================================================================================
 *  **THE SECOND HALF CLOSED ON 2026-12-04. `P04-COD-01`. READ THIS BEFORE THE CASES BELOW.**
 * =================================================================================================
 *
 * The paragraph above said what would happen, and it happened. The owner authorised, on 2026-12-04:
 * *"Development and test preparation of the COD collection-evidence table and surface is
 * authorized. No production execution is authorized."* So `cod_collection_events` now has a real,
 * discoverable migration -- `database/migrations/2026_12_04_000100_create_cod_collection_events_table.php`,
 * whose structure is measured rather than inferred ({@see \App\Support\Database\CodCollectionEventSchema})
 * -- and the three conditions this file named as the reason the gate could not be built are met:
 * the table exists, `CodCollectionController` can write it, and a merchant therefore HAS a route to
 * record a collection.
 *
 * **NOT ONE LINE OF HANDLER CODE CHANGED TO CLOSE THIS.** `refusalForAssertedSettlement()` was
 * already keyed on `CodSettlementRule::mechanismIsAvailable()`, which asks whether the table
 * exists, so promoting the migration flipped the door from "nothing is refused" to "an event is
 * required" by itself. That is what the docblock above predicted in the words *"the gate completes
 * itself without a further code change"*, and it is the reason this file's two cases could be
 * inverted rather than rewritten.
 *
 * **WHAT THAT MEANS FOR THE TWO HALVES.** Both are now closed:
 *
 *   - the WALLET credit was already refused (`J57`, live since 2026-12-02) and still is;
 *   - the `payment_status` COLUMN no longer reaches `Paid` on a COD order with no authoritative
 *     collection event. The argument that used to keep it open -- *"that would stop a merchant
 *     recording a genuine collection at all, which is a worse product than the hole"* -- has
 *     expired, because recording a genuine collection is now exactly what a merchant can do.
 *
 * **AND THE REFUSAL IS A 200, NOT A 401 OR A 409.** `OrderController::order_payment_status()`
 * answers `{status: false, message: ...}` with HTTP 200, which is the envelope the order detail
 * page's AJAX already reads; CLAUDE.md records that the shipped Flutter admin app force-clears its
 * session on any 401, so a 401 here would log merchants out for a refusal.
 *
 * **IN PRODUCTION THE MIGRATION HAS NOT BEEN EXECUTED, SO PRODUCTION IS STILL IN THE EARLIER
 * STATE** -- the column still moves there and the wallet still does not. That is the authorisation
 * boundary and not an oversight; `CodSettlementWorkflowTest` and `CodCourierConfirmationTest` each
 * keep a case that DROPS the table to measure that environment, rather than deleting the coverage.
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
     * **INVERTED ON 2026-12-04: THE COLLECTION TABLE IS MIGRATED, which is what makes every case
     * below a statement about a BUILT mechanism rather than about an unbuildable one.**
     *
     * The case this replaces asserted the opposite and said so in its own message: *"If somebody
     * promotes the migration, this premise fails and the whole file should be re-read: the gate
     * becomes buildable and this pin becomes the thing to invert."* That is what happened, so the
     * premise is inverted rather than deleted -- a reader arriving from `GAP-1409` or from
     * `OWNER-DECISION-PACKAGE.md` needs to find the sentence that changed.
     *
     * KEYED ON THE MIGRATION AND NOT ONLY ON THE TABLE. `Schema::hasTable()` alone would also be
     * satisfied by a `Schema::create()` somebody typed in a test helper -- the fabricated-schema
     * failure mode `SecurityTestCase::assertCurrencyRatesIsMigrated()` exists to catch. So the
     * discoverable migration file is asserted too, by name.
     */
    #[Test]
    public function test_premise_the_collection_event_table_is_migrated(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('cod_collection_events'),
            'PREMISE: `cod_collection_events` is absent again. If the migration was reverted, the '
            . 'gate on `OrderController::order_payment_status()` silently re-opens -- '
            . '`refusalForAssertedSettlement()` answers null while the mechanism is unavailable -- '
            . 'and the two cases below are then asserting the wrong half. That is a regression on a '
            . 'money path, not a test fault.');

        $this->assertFileExists(
            base_path('database/migrations/2026_12_04_000100_create_cod_collection_events_table.php'),
            'PREMISE: the migration is gone. The table existing without it means somebody built the '
            . 'table by hand, which is the fabricated-schema failure mode: a suite green against a '
            . 'hand-typed table is worse than a red one, because the columns it proves the workflow '
            . 'against are not the columns production would get.'
        );

        /*
         * AND THE SUPERSEDED DRAFT IS STILL PARKED, because it is the historical record of what the
         * owner reconciled in the GATE F round and the thing the new migration had to be checked
         * against. It is in `_gate_f_pending/` with a `.draft` suffix, which Laravel's
         * non-recursive `glob($path . '/*_*.php')` discovery cannot reach -- the mechanical trap
         * that created `GAP-1409` in the first place, kept here as a fact rather than as a risk.
         */
        $this->assertFileExists(
            base_path('database/migrations/_gate_f_pending/0009_draft_create_cod_collection_events_table.php.draft'),
            'the superseded draft is gone. Deleting it loses the record of what the GATE F round '
            . 'reconciled, which is what the 2026-12-04 migration was derived from and reconciled '
            . 'against.'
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
     * **INVERTED AGAIN ON 2026-12-04 (`P04-COD-01`): BOTH HALVES ARE NOW CLOSED.**
     *
     * THE HISTORY MATTERS AND IS KEPT, because this one case has carried three different
     * assertions and each change was a decision:
     *
     *   - ORIGINALLY it asserted the column write LANDED and the wallet moved, and passing meant
     *     the defect was live. It was named `test_a_cod_order_can_still_be_marked_paid_after_creation`.
     *   - ON `J57` (2026-12-02) the money half closed. The case became
     *     `..._but_credits_nothing`: `payment_status` still reached `Paid`, the wallet did not
     *     move. The column half was left open on this file's own argument, quoted in the docblock:
     *     refusing it *"would stop a merchant recording a genuine collection at all, which is a
     *     worse product than the hole."*
     *   - NOW the table and the recording surface exist, so that argument has expired and the
     *     column half closes too. **The merchant's remedy is no longer nothing; it is
     *     `CodCollectionController`.**
     *
     * WHAT IS ASSERTED, AND WHY EACH ONE IS HERE:
     *
     *   1. the column stays `Unpaid` -- the half that just closed;
     *   2. the wallet still does not move -- the `J57` half, re-asserted rather than assumed,
     *      because a door refusal that ALSO silently re-opened the credit would look like progress;
     *   3. the response is HTTP 200 with `status: false` -- the envelope, which is a contract fact:
     *      the order detail page's AJAX reads `data.status`, and a 401 force-logs-out the shipped
     *      Flutter admin app;
     *   4. the SENTENCE is the evidence-required one and not the mechanism-unavailable one. That is
     *      the difference between *"record the collection"* (actionable) and *"this is held behind
     *      GATE F"* (not), and getting it wrong would tell a merchant to wait for the owner when
     *      the thing they need to do is available to them. Keyed on the reason, not the status --
     *      CLAUDE.md: a missing row and a gate both give the same status and opposite facts.
     */
    #[Test]
    public function test_a_cod_order_can_no_longer_be_marked_paid_without_a_collection_event(): void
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

        $response = $this->actingAs($merchant)->post('/order-payment-status', [
            'order_id' => $order->id,
            'payment_status' => 'Paid',
        ]);

        $response->assertOk();

        $this->assertFalse((bool) $response->json('status'),
            'the door reported SUCCESS for a settlement it refused. The order detail page reads '
            . '`data.status` to decide between a green and a red toast, so a true here shows the '
            . 'merchant a confirmation of something that did not happen -- which is worse than the '
            . 'refusal being wrong.');

        $this->assertSame(
            (string) __(\App\Services\CodSettlementRule::MESSAGE_EVIDENCE_REQUIRED),
            (string) $response->json('message'),
            'the refusal named the wrong cause. `MESSAGE_EVIDENCE_REQUIRED` tells the merchant to '
            . 'record the collection, which they CAN now do; `MESSAGE_MECHANISM_UNAVAILABLE` tells '
            . 'them to wait for the owner, which was true until 2026-12-04 and is not any more. '
            . 'Asserting the sentence and not the status is deliberate: this handler also answers '
            . '200 with `status: false` for a not-found order, so a status assertion would pass on '
            . 'a fixture fault.'
        );

        $this->assertSame('Unpaid',
            (string) DB::table('orders')->where('id', $order->id)->value('payment_status'),
            'A COD ORDER REACHED `Paid` WITH NO AUTHORITATIVE COLLECTION EVENT. The owner ruled '
            . '(`J57`) that COD settlement must not be represented as completed without such '
            . 'evidence, and since 2026-12-04 there is a recording surface, so the refusal has '
            . 'somewhere to send the merchant. If `cod_collection_events` has been dropped, the '
            . 'premise case above should already have failed -- `refusalForAssertedSettlement()` '
            . 'answers null while the mechanism is unavailable, which is `J20` and not a weakened '
            . 'rule.');

        $this->assertEquals(
            $before,
            (float) DB::table('store_wallets')->where('store_id', $store->id)->value('available_balance'),
            'J57 IS REVERTED: a COD order with no authoritative cash-collection evidence credited '
            . 'the store wallet again. The refusal lives in '
            . '`OrderFinancialService::markFinancialAsPaid()`, where both callers of the credit '
            . 'inherit it, and it is asserted here as well as at the column because the two are '
            . 'separate guards -- the door refusing is not what keeps the money still.'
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
