<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use App\Services\PaymentVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-COD-01` — SCREEN TO DOOR: A MERCHANT CAN ACTUALLY RECORD A CASH COLLECTION.
 * =================================================================================================
 *
 * THE OWNER'S AUTHORISATION OF 2026-12-04 — *"recording and settlement must become available
 * coherently"* — is the thing this file measures, and it is the half that was missing. The rule,
 * the door, the policy and the table were all built and tested. What nobody had driven is the
 * sentence a merchant actually lives through:
 *
 *      open the order  ->  read why `Paid` is refused  ->  record the collection  ->  mark it paid
 *
 * Measured before this slice: step 3 was unreachable. `POST order/cod-collection` existed with its
 * own tests, and a search of the whole of `resources/views/` for its route name returned the
 * declaration and nothing else — so the merchant was refused the status and offered no way to earn
 * it. That is ruling `J57`'s locked door one layer out, and a unit test of the door cannot see it,
 * because the door was never the broken part.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE SCREEN AND THE DOOR ARE DRIVEN IN ONE FILE
 * -------------------------------------------------------------------------------------------------
 *
 * A screen test and a door test can both pass while the pair is broken, and the way they do is
 * specific here: every rule of `CodCollectionController::store()`'s validator is `['present', …]`,
 * so a form missing ONE key gets 422 for the WHOLE submission and the merchant reads a validation
 * error about a field the screen never showed them. `CodCollectionCardTest` reads the key names out
 * of the controller and asserts the markup carries each; this file closes the other half by POSTING
 * WHAT THE RENDERED FORM ACTUALLY CONTAINS, parsed out of the real page, rather than a hand-written
 * body that could agree with neither.
 *
 * @see \App\Http\Controllers\CodCollectionController::store()
 * @see \Tests\Unit\Ui\CodCollectionCardTest                     the five states and both languages
 */
class CodCollectionScreenToDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        $this->grantPermission(User::find($this->merchant->id), 'Show Order');
        $this->grantPermission(User::find($this->merchant->id), 'Manage Order');
        $this->merchant = User::find($this->merchant->id);
    }

    /* ══════════════════════════ (1) THE PREMISE, SO NOTHING BELOW PASSES VACUOUSLY */

    public function test_premise_the_table_exists_and_the_rule_refuses_paid_without_an_event(): void
    {
        /*
         * BOTH HALVES, because each alone makes this whole file meaningless in a different way.
         * If the table were absent, `mechanismIsAvailable()` would be false, the card would draw
         * its unavailability sentence and every "the form is there" assertion below would fail for
         * the right reason — but `refusalForAssertedSettlement()` returns NULL in that state by
         * design, so a test that only checked the refusal would read "nothing to satisfy" as
         * "nothing is wrong".
         */
        $this->assertTrue(
            Schema::hasTable(CodCollectionService::TABLE),
            'cod_collection_events is absent, so this whole file is measuring an unavailable '
            . 'mechanism rather than the merchant workflow.'
        );
        $this->assertTrue(CodSettlementRule::mechanismIsAvailable());

        $order = $this->codOrder();

        $this->assertNotNull(
            CodSettlementRule::refusalForAssertedSettlement($order, PaymentVerificationService::STATUS_PAID),
            'the rule does not refuse `Paid` on a COD order with no collection, so there is no '
            . 'refusal for this card to answer and the slice has no subject.'
        );
    }

    /* ═══════════════════════════════════ (2) IT WORKS, OVER THE REAL ROUTES */

    public function test_the_order_screen_offers_the_recording_form_on_a_cod_order(): void
    {
        $html = $this->openOrderScreen($this->codOrder());

        $this->assertStringContainsString('id="ss-cod-collection-card"', $html);
        $this->assertStringContainsString('id="ss-cod-collection-form"', $html);
        $this->assertStringContainsString(route('cod.collection.store'), $html);

        /*
         * AND THE REFUSAL IS ON THE SAME SCREEN. This is the whole point of the slice: the sentence
         * the payment control answers, printed beside the form that satisfies it.
         */
        $this->assertStringContainsString(
            __(CodSettlementRule::MESSAGE_EVIDENCE_REQUIRED),
            $html
        );
    }

    public function test_the_screen_draws_no_card_on_an_order_that_is_not_cash_on_delivery(): void
    {
        $html = $this->openOrderScreen($this->codOrder(['payment_type' => 'stripe']));

        $this->assertStringNotContainsString('id="ss-cod-collection-card"', $html);
    }

    /* ══════════════ (3) THE AGREEMENT: WHAT THE SCREEN RENDERS IS WHAT THE DOOR TAKES */

    public function test_posting_the_fields_the_rendered_form_carries_records_the_collection(): void
    {
        $order = $this->codOrder();

        $names = $this->formFieldNames($this->openOrderScreen($order));

        /*
         * READ OUT OF THE PAGE, not written here. The door's rules are all `present`, so a body
         * assembled from a hand-written list could satisfy the door while the real form omitted a
         * field — which is exactly the failure a merchant would hit and no test would.
         */
        $this->assertContains('order_id', $names);
        $this->assertContains('collector_type', $names);
        $this->assertContains('collector_id', $names);
        $this->assertContains('amount', $names);
        $this->assertContains('collected_at', $names);
        $this->assertContains('evidence', $names);

        $body = [];

        foreach ($names as $name) {
            $body[$name] = $this->plausibleValueFor($name, $order);
        }

        $response = $this->actingAs($this->merchant)
            ->postJson(route('cod.collection.store'), $body);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(
            (bool) $response->json('status'),
            'the door refused a submission built from the fields its own screen renders: '
            . (string) $response->json('message')
        );

        /*
         * AND THE ROW IS REALLY THERE, read raw and with BOTH keys. `cod_collection_events` has no
         * model and no global scope, so a bare count would answer against the whole table; and the
         * store must be the ORDER's, never the caller's — a posted `store_id` is ignored by design.
         */
        $event = DB::table(CodCollectionService::TABLE)
            ->where('order_id', $order->id)
            ->where('store_id', $order->store_id)
            ->first();

        $this->assertNotNull($event, 'no collection event was written for this order and store');
        $this->assertSame('merchant', $event->collector_type);
        $this->assertNotSame('', (string) $event->evidence, 'the evidence was not stored');
        $this->assertSame(
            (int) $this->merchant->id,
            (int) $event->recorded_by,
            'the recorder must be the authenticated principal, never a posted value'
        );
    }

    public function test_once_recorded_the_screen_shows_the_record_and_withdraws_the_form(): void
    {
        $order = $this->codOrder();

        $this->recordACollection($order);

        $html = $this->openOrderScreen($order);

        $this->assertStringContainsString('id="ss-cod-collection-card"', $html);
        $this->assertStringContainsString(__('A cash collection is recorded for this order.'), $html);

        /*
         * THE FORM MUST BE GONE, and the reason is at the engine rather than on the screen:
         * `order_id` is UNIQUE on that table, so a second submission is refused whatever the page
         * offers. An offered control that can only refuse is the `P4-F033` defect found on this
         * very screen.
         */
        $this->assertStringNotContainsString('id="ss-cod-collection-form"', $html);
    }

    public function test_a_merchant_without_manage_order_sees_the_state_and_no_form(): void
    {
        $order = $this->codOrder();

        /* `Show Order` alone: they may open the screen and must not be offered the control. A
           reader who may not act is one of the five states the card distinguishes, and a blank
           card would make it look like an order with nothing outstanding. */
        $reader = $this->makeStaff(User::find($this->merchant->id), [
            'current_store' => $this->store->id,
        ]);
        $this->grantPermission(User::find($reader->id), 'Show Order');
        $reader = User::find($reader->id);

        $response = $this->actingAs($reader)->get(route('order.view', Crypt::encrypt($order->id)));

        $this->assertSame(200, $response->getStatusCode());

        $html = (string) $response->getContent();

        $this->assertStringContainsString(__('No cash collection is recorded for this order yet.'), $html);
        $this->assertStringNotContainsString('id="ss-cod-collection-form"', $html);
        $this->assertStringContainsString(
            __('You do not have permission to record a cash collection on this order.'),
            $html
        );
    }

    /* ══════════════════════════════════════════════ (4) THE TENANT BOUNDARY */

    public function test_another_stores_merchant_cannot_record_against_this_order(): void
    {
        $order = $this->codOrder();

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger, ['default_language' => 'en']);
        $stranger->current_store = $strangerStore->id;
        $stranger->save();
        $this->grantPermission(User::find($stranger->id), 'Manage Order');
        $stranger = User::find($stranger->id);

        $response = $this->actingAs($stranger)->postJson(route('cod.collection.store'), [
            'order_id' => $order->id,
            // A hostile `store_id`, which the handler ignores by design: the policy compares the
            // ORDER's store against the authenticated principal's, never two caller-supplied values.
            'store_id' => $strangerStore->id,
            'collector_type' => 'merchant',
            'collector_id' => $stranger->id,
            'amount' => '10.00',
            'collected_at' => '2026-12-04 12:00:00',
            'evidence' => 'receipt from another store',
        ]);

        /*
         * KEYED ON THE ABSENCE OF THE ROW AND NOT ONLY ON THE STATUS. `ApiResponser`-shaped doors
         * in this codebase answer HTTP 200 for refusals, and this one is a policy `authorize()`, so
         * reading the status alone would not tell a refusal from a write.
         */
        $this->assertNull(
            DB::table(CodCollectionService::TABLE)->where('order_id', $order->id)->first(),
            'a merchant of another store wrote a cash collection against this order. The handler '
            . 'must take the store from the ORDER row after OrderPolicy::recordCashCollection() '
            . 'has compared it with the authenticated principal\'s own store.'
        );
        $this->assertNotSame(200, $response->getStatusCode());
    }

    public function test_another_stores_merchant_is_not_shown_an_existing_collection(): void
    {
        $order = $this->codOrder();
        $this->recordACollection($order);

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger, ['default_language' => 'en']);
        $stranger->current_store = $strangerStore->id;
        $stranger->save();
        $this->grantPermission(User::find($stranger->id), 'Show Order');
        $this->grantPermission(User::find($stranger->id), 'Manage Order');
        $stranger = User::find($stranger->id);

        $response = $this->actingAs($stranger)->get(route('order.view', Crypt::encrypt($order->id)));

        $this->assertStringNotContainsString(
            'receipt SY-TEST-0042',
            (string) $response->getContent(),
            'another store\'s merchant read this order\'s collection evidence off the order screen'
        );
    }

    /* ═══════════════════════════════════════════════════════════ FIXTURES */

    private function codOrder(array $extra = []): Order
    {
        return $this->makeOrder($this->store, array_merge([
            'payment_type' => 'cod',
            'payment_status' => 'Pending',
            'final_price' => 10,
            'product_json' => json_encode([[
                'product_id' => 1,
                'name' => 'Lamp as recorded at checkout',
                'qty' => 1,
                'quantity' => 1,
                'price' => 10,
                'orignal_price' => 10,
                'final_price' => 10,
            ]]),
            'product_id' => 1,
        ], $extra));
    }

    private function openOrderScreen(Order $order): string
    {
        $response = $this->actingAs($this->merchant)
            ->get(route('order.view', Crypt::encrypt($order->id)));

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'the order screen did not render, so no assertion about its contents means anything.'
        );

        return (string) $response->getContent();
    }

    /** Every `name="x"` inside the collection form, as the page really renders it. */
    private function formFieldNames(string $html): array
    {
        $start = strpos($html, 'id="ss-cod-collection-form"');

        $this->assertNotFalse($start, 'the collection form is not on the page at all');

        $end = strpos($html, '</form>', $start);

        $this->assertNotFalse($end, 'the collection form is never closed');

        preg_match_all('/name="([a-z_]+)"/', substr($html, $start, $end - $start), $m);

        /* `_token` is the framework's and is not one of the door's fields. */
        return array_values(array_diff(array_unique($m[1]), ['_token']));
    }

    private function plausibleValueFor(string $name, Order $order): string
    {
        return match ($name) {
            'order_id' => (string) $order->id,
            'collector_type' => 'merchant',
            'collector_id' => (string) $this->merchant->id,
            'amount' => '10.00',
            'collected_at' => '2026-12-04T12:00',
            'evidence' => 'receipt SY-TEST-0042',
            default => '1',
        };
    }

    private function recordACollection(Order $order): void
    {
        $response = $this->actingAs($this->merchant)->postJson(route('cod.collection.store'), [
            'order_id' => $order->id,
            'collector_type' => 'merchant',
            'collector_id' => $this->merchant->id,
            'amount' => '10.00',
            'collected_at' => '2026-12-04 12:00:00',
            'evidence' => 'receipt SY-TEST-0042',
        ]);

        $this->assertTrue(
            (bool) $response->json('status'),
            'the fixture could not record a collection, so the case below would measure the wrong '
            . 'state: ' . (string) $response->json('message')
        );
    }
}
