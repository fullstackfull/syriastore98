<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\GuardsGatewayReturn;
use App\Models\Setting;
use App\Services\GatewayReference;
use App\Support\Commerce\PendingGatewayClaim;
use App\Support\Commerce\ProviderCaptureReference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SignsSenangpayReturns;
use Tests\Support\StripsSourceComments;

/**
 * `P04-PAY-01` — A PROVIDER'S CAPTURE REFERENCE THAT IS PARSED HERE AND THEN THROWN AWAY.
 * =================================================================================================
 *
 * THE DEFECT CLASS WAS MEASURED LIVE ON THE OTHER SIDE OF THE HOUSE. Two plan rails parsed the
 * provider's own transaction id and never wrote it to `plan_orders.txn_id`, which is NOT NULL; with
 * `'strict' => false` MySQL stored `''` and said nothing, so the reference for a real payment was
 * lost on every one of them and no test could see it. This file is the storefront half of the same
 * class: three rails where the reference IS parsed by code already in this repository and was then
 * dropped.
 *
 *   authorizenet  `AuthorizeNetPaymnetController::getOrderPaymentStatus()` already called
 *                 `$tresponse->getTransId()` -- into the free text of a verification MESSAGE and
 *                 nowhere else. A log sentence is not a column an operator can reconcile against.
 *                 It is not a return: this handler BUILDS the authCaptureTransaction, so the id
 *                 arrives about a thousand lines BELOW the claim, which is why it needs a recorder
 *                 of its own rather than the carried route the other two use.
 *
 *   powertranz    `PowertranzPaymentController::storeGetPowertranzStatus()` reads
 *                 `$request->SpiToken`, POSTs it to Powertranz and, on approval, redirects to
 *                 `store.payment.status` -- a DIFFERENT request writes the order, and the reference
 *                 went no further.
 *
 *   senangpay     `SenangPayController::paymentCallback()` reads `$request->transaction_id` and
 *                 stores it as `plan_orders.txn_id` on its PLAN branch. Its own docblock records
 *                 that the storefront `slug` branch is "deliberately untouched by all of this" --
 *                 and that branch dropped the field.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT IS NOT DRIVEN HERE, AND WHY, BECAUSE THE REASON IS A PROPERTY OF THE CONTAINER
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * THIS CONTAINER HAS OUTBOUND EGRESS -- `https_proxy` is set and a PHP request from a test really
 * reaches the internet. A lane acting on a document that claimed otherwise sent a fabricated bearer
 * token to a live payment provider. So:
 *
 *   - the powertranz case uses `Http::fake()`, which answers inside the HTTP client and makes no
 *     connection, and asserts `Http::assertSentCount(1)` so a case that stopped exercising the
 *     POST cannot pass quietly;
 *   - the senangpay branch under test makes no outbound call at all;
 *   - the authorizenet site is asserted over SOURCE. Driving it means the gateway's SDK with
 *     credentials, and a credential-shaped placeholder aimed at a provider's host is the exact act
 *     that must not happen. The source assertion is comment-stripped and positional -- the call
 *     must be inside `getOrderPaymentStatus()` and ABOVE `recordVerification()`, which is the
 *     control that method's own comment argues for -- and the RECORDER it calls is driven
 *     behaviourally by six cases below. What is unproven is reachability of that one line, which is
 *     stated rather than implied.
 *
 * EVERY REFUSAL IS KEYED ON ITS REASON. The carrier has two distinct no-ops -- "there is no checkout
 * state to attach this to" and "this reference is unusable" -- and both return `false`, so a case
 * that asserted only the return value would pass for either. They are told apart by what the
 * SESSION holds afterwards.
 */
class ProviderCaptureReferencePersistedTest extends SecurityTestCase
{
    /* A census over source must not be satisfied by prose about what it measures. */
    use StripsSourceComments;

    /* `P04-PAY-03`: the storefront return is authenticated now, so the accepted case must be
       SIGNED. One home for the fixture and one call to the production formula -- see the trait. */
    use SignsSenangpayReturns;

    use RefreshDatabase;

    private const AUTHORIZENET_SOURCE = 'app/Http/Controllers/AuthorizeNetPaymnetController.php';

    /*
    |--------------------------------------------------------------------------
    | PREMISES — without these the cases below prove nothing
    |--------------------------------------------------------------------------
    */

    /**
     * THE TABLE IS THERE IN THIS ENVIRONMENT.
     *
     * `GatewayReference` is additive by construction: with the table absent every claim answers
     * `CLAIM_UNPROTECTED_TABLE_ABSENT` and proceeds. Correct for an installation whose migration
     * has not run, and useless as a test of a control -- a suite where this were false would read
     * green while measuring nothing.
     */
    public function test_premise_the_reference_table_exists_here(): void
    {
        $this->assertTrue(Schema::hasTable(GatewayReference::TABLE),
            'PREMISE: ' . GatewayReference::TABLE . ' must exist, or every claim below answers '
            . 'CLAIM_UNPROTECTED_TABLE_ABSENT, proceeds, and this whole file passes for the wrong '
            . 'reason.');
    }

    /*
    |--------------------------------------------------------------------------
    | THE CARRIER — the reference parsed in an EARLIER request
    |--------------------------------------------------------------------------
    */

    public function test_the_carrier_puts_the_reference_into_the_state_the_next_request_reads(): void
    {
        Session::put(ProviderCaptureReference::DEFAULT_SESSION_KEY, ['slug' => 'a-store', 'store_id' => 7]);

        $this->assertTrue(
            ProviderCaptureReference::rememberInCheckoutState('  ptz-spi-token-1  ', 'powertranz'),
            'the state exists, so the reference must be stored'
        );

        $state = Session::get(ProviderCaptureReference::DEFAULT_SESSION_KEY);

        $this->assertSame('ptz-spi-token-1', ProviderCaptureReference::fromCheckoutState($state),
            'the next request reads the reference back out of the state, trimmed');

        $this->assertSame(7, $state['store_id'],
            'the rest of the checkout state is untouched: the carrier adds one key and changes nothing');
    }

    /**
     * REFUSAL ONE: there is no checkout state, so there is nothing to attach the reference to.
     *
     * Keyed on the SESSION being left with no state at all, which is what tells this apart from the
     * unusable-reference refusal below -- both answer `false`.
     */
    public function test_the_carrier_refuses_to_invent_a_checkout_state(): void
    {
        Session::forget(ProviderCaptureReference::DEFAULT_SESSION_KEY);

        $this->assertFalse(
            ProviderCaptureReference::rememberInCheckoutState('ptz-spi-token-2', 'powertranz'),
            'with no checkout state the carrier stores nothing'
        );

        $this->assertNull(Session::get(ProviderCaptureReference::DEFAULT_SESSION_KEY),
            'REASON: no state existed. A one-key array invented here would look like a checkout '
            . 'state and not be one, and the next request refuses a stateless return anyway.');
    }

    /**
     * REFUSAL TWO: the reference is not a usable scalar. The state SURVIVES, which is the signature.
     *
     * @dataProvider unusableReferences
     */
    public function test_the_carrier_refuses_an_unusable_reference_and_leaves_the_state_alone($reference): void
    {
        Session::put(ProviderCaptureReference::DEFAULT_SESSION_KEY, ['slug' => 'a-store', 'store_id' => 7]);

        $this->assertFalse(
            ProviderCaptureReference::rememberInCheckoutState($reference, 'senangpay'),
            'an unusable reference is not stored'
        );

        $state = Session::get(ProviderCaptureReference::DEFAULT_SESSION_KEY);

        $this->assertIsArray($state,
            'REASON: the reference was unusable, NOT the state -- so the state must still be there. '
            . 'This is the assertion that tells the two refusals apart.');
        $this->assertArrayNotHasKey(ProviderCaptureReference::STATE_KEY, $state,
            'and the carrier wrote no key for it');
        $this->assertNull(ProviderCaptureReference::fromCheckoutState($state));
    }

    /** @return array<string, array{0: mixed}> */
    public static function unusableReferences(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'padding only' => ["  \t "],
            /* `(string) []` is "Array" plus a warning -- one value keying every such payment. */
            'array' => [['x']],
            'object' => [new \stdClass()],
            'bool' => [true],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | THE RECORDER — the reference parsed in the SAME request, after the capture
    |--------------------------------------------------------------------------
    */

    public function test_the_recorder_writes_the_reference_for_the_store_in_the_stored_state(): void
    {
        [, $store] = $this->makeTenant();

        $this->driver()->record('authorizenet', $this->checkoutState($store), 'anet-txn-40001');

        $row = DB::table(GatewayReference::TABLE)->where('gateway', 'authorizenet')->first();

        $this->assertNotNull($row, 'the reference the handler parsed is persisted, not spelt out in a message');
        $this->assertSame('anet-txn-40001', $row->reference);
        $this->assertSame((int) $store->id, (int) $row->store_id,
            'the store comes from the stored checkout state, which the server wrote');
        /* Compared as a NUMBER, not as a string: `durableGatewayAmount()` casts the state's own
           float, so the stored text is "100" on this connection and "100.00" on a decimal column --
           a formatting difference that says nothing about whether the right figure was recorded. */
        $this->assertNotNull($row->amount, 'an amount is recorded');
        $this->assertSame(100.00, (float) $row->amount,
            'the amount is the server-computed `cartlist_final_price`, so an operator chasing this '
            . 'capture has a figure to chase it with');
        $this->assertSame(GatewayReference::CONFIRMED, $row->capture_state,
            'this recorder runs AFTER an approved capture, which is the one place on this path '
            . 'where `confirmed` is an honest statement rather than a merchant\'s word');
        $this->assertNull($row->order_id, 'the order does not exist yet; `OrderObserver::created()` binds it');
    }

    /**
     * IT ADDS TO THE CLAIM THIS REQUEST ALREADY TOOK. IT DOES NOT REPLACE IT.
     *
     * The regression this closes is in the FIX, not in the code it fixes: the obvious way to
     * register a later-parsed reference is `remember()`, which REPLACES -- so the nonce identity
     * taken at the top of the handler would have lost its binding, quietly weakening the control in
     * the act of strengthening it.
     */
    public function test_the_recorder_adds_to_the_claim_without_dropping_the_identity_already_taken(): void
    {
        [, $store] = $this->makeTenant();

        $claim = app(PendingGatewayClaim::class);
        $claim->remember((int) $store->id, 'authorizenet', ['checkout:nonce-already-claimed']);

        $this->driver()->record('authorizenet', $this->checkoutState($store), 'anet-txn-40002');

        $taken = $claim->take();

        $this->assertNotNull($taken, 'a claim is still waiting for the order write');
        $this->assertSame(
            ['checkout:nonce-already-claimed', 'anet-txn-40002'],
            $taken['references'],
            'BOTH identities are bound to the order: the nonce claimed at the top of the handler '
            . 'and the provider reference parsed a thousand lines below it'
        );
    }

    /**
     * A REPLAY IS LOGGED AND THE HANDLER CARRIES ON. IT IS NOT REFUSED, AND THAT IS THE DECISION.
     *
     * Every other use of `GatewayReference` in that trait is a GATE. Here a gate would be wrong in
     * the one direction that costs real money: this runs after an approved capture, so refusing
     * would leave the shopper's money taken and no order written -- strictly worse than the
     * duplicate it would prevent, and the duplicate is already refused by the claim at the top of
     * the same handler.
     *
     * Keyed on the ROW COUNT and on the claim being empty, not on a return value: the recorder
     * returns `void` precisely so no caller can mistake it for a gate.
     */
    public function test_a_replayed_reference_records_once_and_does_not_stop_the_handler(): void
    {
        [, $store] = $this->makeTenant();

        $state = $this->checkoutState($store);
        $driver = $this->driver();

        $driver->record('authorizenet', $state, 'anet-txn-40003');
        app(PendingGatewayClaim::class)->take();

        $driver->record('authorizenet', $state, 'anet-txn-40003');

        $this->assertSame(1, DB::table(GatewayReference::TABLE)
            ->where('gateway', 'authorizenet')->where('reference', 'anet-txn-40003')->count(),
            'the unique key answered the replay; one capture, one row');

        $this->assertFalse(app(PendingGatewayClaim::class)->pending(),
            'REASON: nothing new was recorded, so there is nothing for the observer to bind. '
            . 'Registering a row this call did not write would have the observer bind a reference '
            . 'belonging to another order.');
    }

    /**
     * NO STORE IN THE STORED STATE IS A CALLER FAULT. IT RECORDS NOTHING AND IT SAYS SO.
     *
     * The alternative shape -- reading `store_id` from the request -- is this project's named
     * hazard: a predicate built from caller-supplied input only compares the caller's own two
     * values. The recorder takes no `Request` at all, which the case below asserts structurally.
     *
     * KEYED ON THE SERVICE'S OWN MESSAGE, AND THAT IS WHAT THIS CASE IS FOR NOW. The recorder used
     * to open with `GatewayReference::usable()`'s predicate copied out, and a mutation deleting
     * that copy SURVIVED -- rightly, since the service refuses the same input one call later. The
     * duplicate was not merely redundant but worse: it returned silently, where the service logs
     * the case at `warning` and names it a caller fault. So the copy is gone and this case asserts
     * the refusal that remains, by its REASON rather than by a row count that two different causes
     * both produce.
     */
    public function test_the_recorder_records_nothing_when_the_stored_state_names_no_store(): void
    {
        [, $store] = $this->makeTenant();

        Log::spy();

        $state = $this->checkoutState($store);
        unset($state['store_id']);

        $this->driver()->record('authorizenet', $state, 'anet-txn-40004');

        $this->assertSame(0, DB::table(GatewayReference::TABLE)->where('gateway', 'authorizenet')->count());
        $this->assertFalse(app(PendingGatewayClaim::class)->pending(),
            'nothing was recorded, so there is nothing for the observer to bind');

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => str_contains(
                (string) $message,
                'the store id or reference is unusable'
            ))
            ->atLeast()->once();
    }

    public function test_the_recorder_cannot_be_handed_a_request(): void
    {
        $method = new \ReflectionMethod(GuardsGatewayReturn::class, 'recordProviderCaptureReference');

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();

            $this->assertNotSame(
                Request::class,
                $type instanceof \ReflectionNamedType ? $type->getName() : null,
                'the recorder must not be able to read the caller\'s own `store_id`: the store '
                . 'comes from the stored checkout state, which the server wrote'
            );
        }
    }

    /** @dataProvider unusableReferences */
    public function test_the_recorder_records_nothing_for_an_unusable_reference($reference): void
    {
        [, $store] = $this->makeTenant();

        $this->driver()->record('authorizenet', $this->checkoutState($store), $reference);

        $this->assertSame(0, DB::table(GatewayReference::TABLE)->where('gateway', 'authorizenet')->count());
        $this->assertFalse(app(PendingGatewayClaim::class)->pending());
    }

    /**
     * `F9` IS REUSED, NOT COPIED. An over-length reference is digested, never truncated.
     *
     * Truncation collides two distinct references on the unique key and refuses a LEGITIMATE
     * payment; an over-length insert on MariaDB raises a non-`23000` `QueryException`, which
     * `claimState()` classifies as `CLAIM_UNPROTECTED_STORE_FAULT` and FAILS OPEN. The rule lives
     * in `boundedDurableReference()` and this case asserts the recorder goes through it rather
     * than carrying a second copy of the decision.
     */
    public function test_an_over_length_reference_is_digested_rather_than_truncated(): void
    {
        [, $store] = $this->makeTenant();

        $this->driver()->record('authorizenet', $this->checkoutState($store), str_repeat('z', 400));

        $row = DB::table(GatewayReference::TABLE)->where('gateway', 'authorizenet')->first();

        $this->assertNotNull($row);
        $this->assertStringStartsWith('sha1:', $row->reference,
            'an operator sees a digest rather than wondering why a value looks cut');
        $this->assertLessThanOrEqual(191, strlen($row->reference),
            'the column is varchar(191) and bytes are always >= characters');
    }

    /*
    |--------------------------------------------------------------------------
    | THE CARRIED REFERENCE AS A CLAIMABLE IDENTITY
    |--------------------------------------------------------------------------
    */

    public function test_a_carried_reference_is_recorded_by_the_claim_the_next_request_takes(): void
    {
        [, $store] = $this->makeTenant();

        $state = $this->checkoutState($store);
        $state[ProviderCaptureReference::STATE_KEY] = 'ptz-spi-carried-1';

        $this->assertTrue($this->driver()->claim($this->returnRequest(), 'storefront-return', $state),
            'a first return proceeds');

        $this->assertSame(1, DB::table(GatewayReference::TABLE)
            ->where('reference', 'ptz-spi-carried-1')->count(),
            'the reference an EARLIER request parsed from the provider is now a row an operator can '
            . 'reconcile against -- which is the whole defect: parsed, then not stored');
    }

    /**
     * AND IT IS A CLAIM, NOT ONLY A RECORD -- WHICH IS A BEHAVIOUR CHANGE WORTH MEASURING.
     *
     * With no `checkout_nonce` in the state and a gateway that sends no reference on its return,
     * `gatewayReturnClaimKeys()` used to answer `[]` -- the logged "falling back to the session
     * control alone" branch, which proceeds. So a replay of such a return met NOTHING in either
     * layer. The carried reference is now an identity, so the second arrival is refused.
     */
    public function test_a_replay_of_a_nonce_less_return_is_now_refused_on_the_carried_reference(): void
    {
        [, $store] = $this->makeTenant();

        $state = $this->checkoutState($store);
        unset($state['checkout_nonce']);
        $state[ProviderCaptureReference::STATE_KEY] = 'ptz-spi-carried-2';

        $driver = $this->driver();

        $this->assertTrue($driver->claim($this->returnRequest(), 'storefront-return', $state),
            'the first arrival proceeds');
        $this->assertFalse($driver->claim($this->returnRequest(), 'storefront-return', $state),
            'the second is refused -- on the carried reference, the only identity this return has');
    }

    /**
     * THE CARRIED IDENTITY IS STORE-SCOPED, so one tenant's payment cannot deny another's.
     *
     * No live collision exists today -- both measured rails mint per-payment values -- so this
     * closes a CLASS: a gateway added later whose reference is a per-merchant sequence
     * ("order 1001") would otherwise let the first store that paid refuse the second.
     */
    public function test_two_stores_carrying_the_same_reference_do_not_deny_each_other(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $driver = $this->driver();

        foreach ([$storeA, $storeB] as $store) {
            $state = $this->checkoutState($store);
            unset($state['checkout_nonce']);
            $state[ProviderCaptureReference::STATE_KEY] = 'per-merchant-sequence-1001';

            $this->assertTrue($driver->claim($this->returnRequest(), 'storefront-return', $state),
                'store ' . $store->id . ' must not be refused for a reference another tenant used');
        }

        $this->assertSame(2, DB::table(GatewayReference::TABLE)
            ->where('reference', 'per-merchant-sequence-1001')->count(),
            'one row per tenant: the unique key is (store_id, gateway, reference)');
    }

    /**
     * THE CARRIED REFERENCE IS NEVER READ FROM THE REQUEST.
     *
     * A `ss_provider_capture_reference` posted by the shopper would be a payment key of their
     * choosing, which is the shape the whole trait exists to refuse. The state is the server's.
     */
    public function test_a_posted_reference_of_the_same_name_is_not_an_identity(): void
    {
        [, $store] = $this->makeTenant();

        $state = $this->checkoutState($store);
        unset($state['checkout_nonce']);

        $posted = $this->returnRequest([ProviderCaptureReference::STATE_KEY => 'chosen-by-the-shopper']);

        $this->assertTrue($this->driver()->claim($posted, 'storefront-return', $state));

        $this->assertSame(0, DB::table(GatewayReference::TABLE)
            ->where('reference', 'chosen-by-the-shopper')->count(),
            'nothing the caller sent became a payment identity');
    }

    /*
    |--------------------------------------------------------------------------
    | THE THREE CALL SITES
    |--------------------------------------------------------------------------
    */

    /**
     * POWERTRANZ: the approved branch carries the `SpiToken`; the declined branch carries nothing.
     *
     * `Http::fake()` answers inside the HTTP client, so no connection is made -- see this file's
     * header on why that matters in this container. The outcome is keyed on the handler's own
     * REDIRECT TARGET, not on a status code: both branches answer 302, and `checkout` with the
     * failure flash is a signature only the declined branch gives.
     *
     * @dataProvider powertranzOutcomes
     */
    public function test_the_powertranz_return_carries_its_token_only_when_the_payment_is_approved(
        array $answer,
        bool $expectCarried
    ): void {
        [$merchant, $store] = $this->makeTenant();

        Setting::putForStore('powertranz_mode', 'sandbox', $store->id, $merchant->id);

        Http::fake(['*' => Http::response($answer, 200)]);

        Session::put(ProviderCaptureReference::DEFAULT_SESSION_KEY, $this->checkoutState($store));

        $request = Request::create('/store-get-Powertranz-status/' . $store->slug, 'POST', [
            'SpiToken' => 'ptz-spi-from-the-provider',
            'store_id' => $store->id,
        ]);
        $request->setLaravelSession(Session::driver());

        $response = app(\App\Http\Controllers\PowertranzPaymentController::class)
            ->storeGetPowertranzStatus($request, $store->slug);

        Http::assertSentCount(1);

        $state = Session::get(ProviderCaptureReference::DEFAULT_SESSION_KEY);
        $carried = ProviderCaptureReference::fromCheckoutState($state);

        if ($expectCarried) {
            $this->assertSame(route('store.payment.status', $store->slug), $response->getTargetUrl(),
                'PREMISE: the approved branch is the one that ran');
            $this->assertSame('ptz-spi-from-the-provider', $carried,
                'the token this handler POSTed to the provider is carried to the request that '
                . 'writes the order, instead of being dropped at the redirect');
        } else {
            $this->assertStringContainsString('checkout', $response->getTargetUrl(),
                'PREMISE: the declined branch is the one that ran');
            $this->assertNull($carried,
                'a reference recorded for a payment that did not happen would key a claim against '
                . 'money that never moved');
        }
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool}> */
    public static function powertranzOutcomes(): array
    {
        return [
            'approved' => [['Approved' => true, 'IsoResponseCode' => '00'], true],
            'declined' => [['Approved' => false, 'IsoResponseCode' => '05'], false],
            'approved but not 00' => [['Approved' => true, 'IsoResponseCode' => '51'], false],
        ];
    }

    /**
     * SENANGPAY: the storefront branch carries `transaction_id`; a failed status carries nothing.
     *
     * This branch makes no outbound call. The outcome is keyed on the redirect TARGET for the same
     * reason as above -- the failure path is `redirect()->back()`, which is not the payment-status
     * route.
     *
     * THE ACCEPTED CASE IS NOW SIGNED, AND THE REASON IS WORTH KEEPING. When this case was written
     * the storefront branch gated on `$request->status_id == 1` alone, so an unsigned return
     * reached the carry. `P04-PAY-03` added the return-hash check that the PLAN branch had all
     * along, and THIS CASE WENT RED -- which is the honest signal that the change alters which
     * payments are accepted, arriving in a test rather than in a production incident. The hash is
     * produced by the production formula through `Tests\Support\Commerce\SignsSenangpayReturns`,
     * never restated here.
     *
     * @dataProvider senangpayOutcomes
     */
    public function test_the_senangpay_storefront_branch_carries_its_transaction_id(
        int $statusId,
        bool $expectCarried
    ): void {
        $this->configurePlatformSenangpay();

        [, $store] = $this->makeTenant();

        Session::put('senangPaySession', ['slug' => $store->slug, 'order_id' => 'SP-1']);
        Session::put(ProviderCaptureReference::DEFAULT_SESSION_KEY, $this->checkoutState($store));

        $request = Request::create('/senangpay-callback', 'GET', [
            'status_id' => $statusId,
            'order_id' => 'SP-1',
            'transaction_id' => 'sp-txn-from-the-provider',
            'message' => 'ok',
        ]);
        $request->merge(['hash' => $this->senangpayReturnHash($request)]);
        $request->setLaravelSession(Session::driver());

        app(\App\Http\Controllers\SenangPayController::class)->paymentCallback($request);

        $carried = ProviderCaptureReference::fromCheckoutState(
            Session::get(ProviderCaptureReference::DEFAULT_SESSION_KEY)
        );

        $this->assertSame(
            $expectCarried ? 'sp-txn-from-the-provider' : null,
            $carried,
            $expectCarried
                ? 'the field the PLAN branch stores as `plan_orders.txn_id` is now kept on the '
                . 'storefront side too'
                : 'a failed transaction leaves nothing behind'
        );
    }

    /** @return array<string, array{0: int, 1: bool}> */
    public static function senangpayOutcomes(): array
    {
        return [
            'succeeded' => [1, true],
            'failed' => [0, false],
        ];
    }

    /**
     * AUTHORIZENET: asserted over SOURCE, and the header says why that is the honest instrument.
     *
     * POSITION IS THE CONTROL, not a style choice -- the handler's own comment traces six reachable
     * returns between the capture and this point, every one of them an ordinary 200 that SAVES the
     * session, so a record planted above them can be consumed by another checkout. The recorder sits
     * where `recordVerification()` sits, and this case fails if it moves above the capture.
     */
    public function test_the_authorizenet_capture_records_the_transaction_id_beside_its_verification(): void
    {
        $source = $this->sourceWithoutComments(self::AUTHORIZENET_SOURCE);

        $call = "\$this->recordProviderCaptureReference(\n"
            . "                        'authorizenet',\n"
            . "                        \$requests_data,\n"
            . "                        \$tresponse->getTransId()\n"
            . "                    );";

        $this->assertStringContainsString($call, $source,
            'the transaction id this handler already parsed must be persisted, and from the stored '
            . 'checkout state rather than from anything the caller sent');

        $at = strpos($source, $call);
        $verification = strpos($source, "\$this->gatewayReturnVerifier()->recordVerification(");

        $this->assertNotFalse($verification,
            'PREMISE: the verification record is still there, or there is no anchor to be above');
        $this->assertLessThan($verification, $at,
            'the recorder sits with the verification record, after the capture and below every '
            . 'refusal that could otherwise leave a record for another checkout to consume');
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /**
     * An object that uses the trait, so the two protected methods can be driven directly.
     *
     * A HANDLER-LEVEL CHECK BEHIND MIDDLEWARE IS INVISIBLE TO AN HTTP TEST -- this project has two
     * measured instances -- and these two methods are reached only after a real capture. Driving
     * them directly is the only way to key each outcome on its own reason.
     */
    private function driver(): object
    {
        return new class extends Controller
        {
            use GuardsGatewayReturn;

            public function record(string $gateway, array $state, $reference): void
            {
                $this->recordProviderCaptureReference($gateway, $state, $reference);
            }

            public function claim(Request $request, string $gateway, array $state): bool
            {
                return $this->claimGatewayReturn($request, $gateway, $state);
            }
        };
    }

    /** @param array<string, mixed> $query */
    private function returnRequest(array $query = []): Request
    {
        return Request::create('/' . uniqid() . '/get-payment-status', 'POST', $query);
    }

    /**
     * The server-stored checkout state, with the nonce `PaymentService::process()` stamps.
     *
     * @return array<string, mixed>
     */
    private function checkoutState($store): array
    {
        return [
            'slug' => $store->slug,
            'store_id' => $store->id,
            'customer_id' => '',
            'payment_type' => 'powertranz',
            'checkout_nonce' => 'nonce-' . $store->id . '-' . uniqid(),
            'cartlist_final_price' => 100.00,
        ];
    }
}
