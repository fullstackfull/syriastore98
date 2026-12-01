<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Product;
use App\Services\GatewayReference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P01-D2` / `GAP-009` — THE DURABLE GATEWAY-RETURN CLAIM, AND THE WINDOW THE CACHE CLAIM LEAVES OPEN.
 * =================================================================================================
 *
 * D2's criterion is *"Replay of a gateway return cannot produce a second order or a second
 * charge"*, and the row names `app/Services/GatewayReference.php` as its own implementation. The
 * census established that the service was **wired into no order writer at all** — every caller of
 * `claim()`, `claimState()` and `bind()` was a test — so the control actually in force was
 * `GuardsGatewayReturn::claimGatewayReturn()`'s **cache** claim.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHY A CACHE CLAIM IS NOT THE CRITERION, STATED AS THE THING THIS TEST MEASURES
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The cache claim is a real control and this slice leaves it exactly where it is — it is FIRST, and
 * it is what protects the one case the durable claim cannot (see
 * {@see test_the_durable_claim_does_not_displace_the_cache_claim()}). But it has a lifetime:
 * `GATEWAY_RETURN_CLAIM_TTL`, 48 hours, in a store that `CACHE_STORE` can flush, redeploy or
 * evict. When the key is gone the claim is gone, and a return replayed afterwards met **nothing**.
 *
 * That is not a theoretical window. The stored checkout state is consumed by `Session::forget()`,
 * so an ordinary browser replay is already refused by the state guard — but a return supplied with
 * its state again (a gateway's own webhook re-delivery, an operator re-driving a stuck return, a
 * restored session) reached the writer. MEASURED in
 * {@see test_a_return_replayed_after_the_cache_claim_has_lapsed_writes_no_second_order()}: before
 * this slice the second return wrote a **second order**.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT THE SLICE DOES, AND WHAT IT DELIBERATELY DOES NOT
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `claimGatewayReturn()` now takes the durable claim **after** the cache claim, and refuses a
 * replay the database recognises. The identity is the one the cache claim already uses — so this
 * makes an existing control durable rather than inventing a second one — and the row is bound to
 * the order by `OrderObserver::created()`, which is the one place every branch of every handler
 * passes through.
 *
 * It sets no `payment_status`, moves no stock, releases no claim and declares no capture
 * successful: owner decision **D-29.4** forbids each of those, and `GatewayReference` has no
 * method for any of them.
 *
 * NOT TOUCHED, DELIBERATELY: the refund paths (`GAP-398` / `J49` is an open owner decision over
 * them) and `PayUPaymentController::getProductStatus`, which is the census's one UNGUARDED writer
 * and is another lane's to guard. Neither appears in this slice's diff.
 */
class GatewayReturnDurableClaimTest extends SecurityTestCase
{
    /* A census over source must not be satisfied by prose about what it measures. */
    use StripsSourceComments;

    use RefreshDatabase;

    /** `GuardsGatewayReturn::gatewayReturnReplayRefusal()`'s sentence. */
    private const REPLAY_REFUSAL = 'This payment has already been recorded against an order';

    /**
     * The OTHER refusal `claimGatewayReturn()` can give, added by `B2` of the fourth review: this
     * gateway sends a transaction reference and this delivery carried none that can be used as a
     * key. A separate wording because it is a separate fact -- telling a shopper whose payment was
     * never confirmed that they "already have an order" is false, and a test that accepted either
     * string could not tell the two refusals apart.
     */
    private const UNUSABLE_IDENTITY_REFUSAL = 'We could not confirm this payment with the payment provider';

    /**
     * The returns whose ORDER WRITER is reachable in this environment, via the guest cart cookie.
     *
     * The same four, and for the same reasons, as
     * `GatewayReturnTrustBoundaryTest::guestWriterRoutes()`: the guest branch reads its basket
     * from `Cart::cart_list_cookie()`, so a seeded row plus the matching cookie drives a genuine
     * checkout all the way to `new Order()`. `authorizenet` fatals before the writer here (its SDK
     * setup throws into an empty catch) and `storefront-return` never had the state defect, so
     * neither is in this provider — exactly as that file records.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function reachableReturns(): array
    {
        return [
            'khalti' => ['{slug}/order-khalti', 'post', 'khalti'],
            'paiementpro' => ['{slug}/get-payment-paiementpro', 'post', 'paiementpro'],
            'cinetpay' => ['{slug}/get-payment-cinetPay', 'post', 'cinetpay'],
            'easebuzz' => ['{slug}/get-payment-easebuzz', 'post', 'easebuzz'],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | PREMISES — without these the cases below prove nothing
    |--------------------------------------------------------------------------
    */

    /**
     * THE TABLE IS THERE IN THIS ENVIRONMENT.
     *
     * `GatewayReference` is additive by construction: with the table absent every claim answers
     * `CLAIM_UNPROTECTED_TABLE_ABSENT` and proceeds, which is correct for an installation whose
     * migration has not run and useless as a test of a control. So the premise is asserted rather
     * than assumed — a suite where this were false would read green while measuring nothing.
     */
    public function test_premise_the_durable_reference_table_exists_here(): void
    {
        $this->assertTrue(Schema::hasTable(GatewayReference::TABLE),
            'PREMISE: ' . GatewayReference::TABLE . ' must exist, or every claim below returns '
            . 'CLAIM_UNPROTECTED_TABLE_ABSENT, proceeds, and this whole file passes for the wrong '
            . 'reason.');
        $this->assertTrue(GatewayReference::available());
    }

    /**
     * `F5` OF THE THIRD INDEPENDENT FINANCIAL REVIEW — THE HOLDER IS REGISTERED `scoped`, AND
     * NOTHING PINNED IT.
     *
     * MEASURED by the review: changing `scoped` to `singleton` left both new files at **31
     * passed**. So the one thing standing between this design and a cross-customer financial
     * record was a word in a provider that no test read.
     *
     * WHY IT MATTERS HERE AND NOT FOR AN ORDINARY BINDING. A `singleton` survives between requests
     * in a worker that keeps the application alive — Octane, a queue worker. `PendingGatewayClaim`
     * carries a capture from `GuardsGatewayReturn` (which must claim BEFORE the order exists) to
     * `OrderObserver::created()` (which can only bind AFTER). Shared between requests, one
     * shopper's capture could be bound to the NEXT shopper's order: a cross-customer financial
     * record, and worse than the replay the claim exists to refuse.
     *
     * `take()` IS SINGLE-USE ON TOP OF THAT, which is a second line of defence and not a
     * substitute: it stops a second order in the same request inheriting the claim, but a
     * singleton that has never been consumed still leaks into the next request.
     *
     * ASSERTED THROUGH THE CONTAINER, not by reading the provider's source. A source census would
     * pass on `$this->app->scoped(...)` appearing anywhere in the file; what matters is the
     * binding the container actually holds.
     */
    public function test_the_pending_claim_holder_is_request_scoped_and_not_a_singleton(): void
    {
        $abstract = \App\Support\Commerce\PendingGatewayClaim::class;

        $this->assertTrue($this->app->bound($abstract),
            'PREMISE: the holder is registered at all. Unbound, the container would hand out a '
            . 'fresh instance per resolve and the claim would never reach the observer.');

        /*
         * `scoped` IS `singleton` PLUS MEMBERSHIP OF `scopedInstances`, which is how Laravel
         * implements it -- so `isShared()` alone cannot tell them apart and asserting only that
         * would pass for the dangerous one. The discriminator is the list.
         */
        $this->assertTrue($this->app->isShared($abstract),
            'the holder must be SHARED within a request, or the claim taken in the trait is not '
            . 'the one the observer reads and nothing is ever bound.');

        /*
         * BY REFLECTION, because `scopedInstances` is PROTECTED: `$this->app->scopedInstances`
         * reads null from a test, so `?? []` made the first version of this assertion fail against
         * a correctly-scoped binding. Measured -- the container really does list it.
         */
        $scoped = new \ReflectionProperty($this->app, 'scopedInstances');
        $scoped->setAccessible(true);

        $this->assertContains($abstract, (array) $scoped->getValue($this->app),
            'THE HOLDER IS A `singleton` RATHER THAN `scoped`. It survives between requests in a '
            . 'worker that keeps the application alive, so one shopper\'s capture can be bound to '
            . 'the NEXT shopper\'s order -- a cross-customer financial record, and worse than the '
            . 'replay this claim exists to refuse. `take()` being single-use does not cover it: an '
            . 'unconsumed claim still leaks. Register it with `$this->app->scoped()`.');
    }

    /**
     * `F9` OF THE THIRD INDEPENDENT FINANCIAL REVIEW — A REQUEST-DERIVED REFERENCE WITH NO LENGTH
     * BOUND, IN A `varchar(191)` COLUMN.
     * ============================================================================================
     *
     * `order_gateway_references.reference` is `varchar(191)` and the value comes from the
     * REQUEST: `cpm_trans_id`, `payload.token`, `tap_id`. Nothing capped it. The review called
     * this the worst shape in its report and chose not to execute it; the coordinator asked that
     * it be executed, so it is.
     *
     * WHAT THE ENGINE DOES WITH AN OVER-LENGTH VALUE, AND IT DIFFERS BY CONNECTION:
     *
     *   - `mysql` (`strict => false`): it TRUNCATES. Two distinct references that share their
     *     first 191 characters then collide on the unique key, and a LEGITIMATE payment is refused
     *     as a replay.
     *   - `mariadb` (`strict => true`, **and production is MariaDB**): the insert raises a
     *     `QueryException` whose SQLSTATE is not `23000`, so `claimState()` classifies it as
     *     `CLAIM_UNPROTECTED_STORE_FAULT` and **fails open**. A shopper could switch the durable
     *     claim off for their own return by sending a long `cpm_trans_id`.
     *
     * THE CACHE CLAIM HAS NEITHER PROPERTY because it `sha1()`s its input — so, again, the backstop
     * was weaker than the control it backs up, this time at the caller's choosing.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * THE FIX KEEPS THE REFERENCE READABLE, WHICH IS WHY IT IS NOT A HASH
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * Hashing every reference would close this and destroy the operator's ability to reconcile a
     * capture against the gateway's own dashboard — `StoreFinanceController` SHOWS this column. So
     * a reference that fits is stored verbatim, and only one that does not is replaced by a
     * `sha1:`-prefixed digest: deterministic, so a replay of the same long reference still
     * collides correctly, and collision-resistant, so two different long references do not.
     *
     * BOUNDED IN BYTES, NOT CHARACTERS, deliberately. `varchar(191)` counts CHARACTERS under
     * utf8mb4 while `strlen()` counts BYTES, and bytes are always ≥ characters — so a byte-length
     * within the limit guarantees the value fits whatever the column's charset turns out to be.
     * It may digest an exotic multi-byte reference that would have fitted; that costs readability
     * for a value no gateway sends and never truncates or throws.
     *
     * WHAT THIS CASE CAN AND CANNOT SEE. SQLite does not enforce `varchar` lengths — type affinity,
     * the same reason `P01-SEC-13` survived — so **neither the truncation nor the exception is
     * reproducible here**. What is asserted is that the BOUND IS APPLIED and that two distinct
     * over-length references stay distinct. The engine behaviour is measured on a real server by
     * `tests/Support/Security/bin/verify-gateway-reference-length-on-mysql.php`, which states its
     * own preconditions.
     */
    public function test_an_over_length_gateway_reference_is_bounded_and_does_not_collide(): void
    {
        [, $store] = $this->tenant();
        $this->bindConfirmingKhalti();
        $product = $this->productIn($store);

        $path = '/' . $store->slug . '/get-payment-cinetPay';

        /* Two references sharing their first 191 characters and differing after it -- the pair that
           collides under truncation. 400 characters each. */
        $shared = str_repeat('A', 240);
        $first = $shared . str_repeat('B', 160);
        $second = $shared . str_repeat('C', 160);

        $this->assertSame(
            substr($first, 0, 191),
            substr($second, 0, 191),
            'PREMISE: the two references are identical for the first 191 characters, or truncation '
            . 'would not have collided them and this case measures nothing.'
        );
        $this->assertNotSame($first, $second, 'PREMISE: and they really are different references.');

        $orders = [];

        foreach ([$first, $second] as $i => $reference) {
            $this->seedGuestCart($store, $product, $sid = 'cookie-' . uniqid());

            /*
             * A SEPARATE CHECKOUT EACH, which the first version of this case did not do -- it
             * reused one `$state` and so one `checkout_nonce`, and the second delivery was
             * correctly refused by the NONCE identity. That is `B2`'s fix working, not a
             * truncation collision, and it would have made this case pass for the wrong reason in
             * the other direction. Two distinct payments from two checkouts is the shape that
             * isolates the reference.
             */
            $state = $this->checkoutState($store, 'cinetpay');
            $state['checkout_nonce'] = 'nonce-' . uniqid() . '-long-ref-' . $i;

            session()->forget('error');
            $this->withCookie('cart', $sid)
                ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
                ->post($path, ['responsecode' => 0, 'status' => 'success', 'cpm_trans_id' => $reference]);

            $orders[$i] = $this->orderCount();
        }

        /* (1) EVERY stored reference fits the column. */
        $stored = DB::table(GatewayReference::TABLE)->where('store_id', $store->id)->pluck('reference');

        $this->assertNotEmpty($stored, 'PREMISE: references were recorded at all.');

        foreach ($stored as $value) {
            $this->assertLessThanOrEqual(191, strlen((string) $value),
                'A REFERENCE LONGER THAN THE COLUMN REACHED THE INSERT. `reference` is '
                . 'varchar(191) and this value is request-derived, so on `mysql` '
                . '(strict => false) it TRUNCATES -- colliding two distinct references and '
                . 'refusing a legitimate payment -- and on `mariadb` (strict => true, which is '
                . 'production) it THROWS, which claimState() classifies as a store fault and '
                . 'FAILS OPEN. A shopper can then switch the durable claim off for their own '
                . 'return by sending a long cpm_trans_id. Measured length: '
                . strlen((string) $value));
        }

        /* (2) and the two long references did NOT collide: both checkouts wrote their order. */
        $this->assertGreaterThan($orders[0] - 1, $orders[0], 'PREMISE: the first checkout ran.');
        $this->assertSame($orders[0] + 1, $orders[1],
            'THE SECOND LONG REFERENCE WAS REFUSED AS A REPLAY OF THE FIRST. They differ only '
            . 'after the 191st character, so a bound that TRUNCATES collides them and a legitimate '
            . 'payment is lost. The bound must be collision-resistant, not a cut.');

        $this->assertSame(
            2,
            DB::table(GatewayReference::TABLE)->where('store_id', $store->id)
                ->where('reference', 'like', 'sha1:%')->count(),
            'and each over-length reference is recorded as its own `sha1:`-prefixed digest, so an '
            . 'operator reading the queue can see the value was digested rather than wonder why it '
            . 'looks truncated.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | THE DEFECT
    |--------------------------------------------------------------------------
    */

    /**
     * THE WINDOW THE CACHE CLAIM LEAVES OPEN: A REPLAY AFTER THE CLAIM HAS LAPSED.
     *
     * Request 1 is a genuine return and writes its order. The cache is then cleared — which is
     * what a 48-hour TTL expiring, a cache flush, a redeploy or an eviction does — and the SAME
     * return is delivered again **with its state**, which is the shape a gateway webhook
     * re-delivery or an operator re-driving a stuck return takes.
     *
     * MEASURED BEFORE THE FIX: the second return wrote a second order. The durable row is what
     * refuses it, and the refusal is keyed on its REASON, because this handler family redirects
     * for at least three different facts and "it redirected" is not one of them.
     *
     * ONLY THE CACHE IS CLEARED. The durable row must survive it — if the fix stored its claim in
     * the cache too, this case would still pass while delivering nothing, so the row count is
     * asserted as well.
     *
     * @dataProvider reachableReturns
     */
    public function test_a_return_replayed_after_the_cache_claim_has_lapsed_writes_no_second_order(
        string $uri,
        string $method,
        string $gateway
    ): void {
        [, $store] = $this->tenant();
        $this->bindConfirmingKhalti();
        $product = $this->productIn($store);

        $sid = 'cookie-' . uniqid();
        $this->seedGuestCart($store, $product, $sid);

        $path = '/' . str_replace('{slug}', $store->slug, $uri);
        $state = $this->checkoutState($store, $gateway);
        $body = $this->returnBody($gateway);

        /* ---- request 1: the genuine return ---- */
        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
            ->{$method}($path, $body);

        $afterFirst = $this->orderCount();

        $this->assertGreaterThan(0, $afterFirst,
            $gateway . ': PREMISE — the first return must WRITE an order, or the replay below has '
            . 'nothing to duplicate and this case is vacuous. Session error was: '
            . json_encode(session('error')));

        /* ---- the claim lapses: a TTL expiring, a flush, a redeploy ---- */
        Cache::flush();

        /* ---- request 2: the same return, state supplied again ---- */
        $this->seedGuestCart($store, $product, $sid);

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
            ->{$method}($path, $body);

        $this->assertSame($afterFirst, $this->orderCount(),
            $gateway . ': A REPLAYED GATEWAY RETURN WROTE A SECOND ORDER once the cache claim had '
            . 'lapsed. That is `P01-D2` — "replay of a gateway return cannot produce a second '
            . 'order or a second charge" — and the cache claim alone cannot deliver it, because a '
            . 'claim with a lifetime stops protecting anything when the lifetime ends.');

        $this->assertStringContainsString(self::REPLAY_REFUSAL, (string) session('error'),
            $gateway . ': the order count held, but the refusal must be ATTRIBUTABLE. This family '
            . 'redirects for a missing state, a replay and an internal fault alike, so a count '
            . 'that happens not to move is not evidence of a control. Session error was: '
            . json_encode(session('error')));
    }

    /**
     * AND THE REFUSAL IS THE DATABASE'S, NOT THE CACHE'S — so the row is what did it.
     *
     * The case above clears the cache and observes a refusal. This one asserts the mechanism: a
     * durable row exists for this return, and it is the only claim left after the flush. Without
     * it, "the cache claim was somehow still there" is an untested alternative explanation.
     *
     * @dataProvider reachableReturns
     */
    public function test_the_claim_that_survives_the_flush_is_a_database_row(
        string $uri,
        string $method,
        string $gateway
    ): void {
        [, $store] = $this->tenant();
        $this->bindConfirmingKhalti();
        $product = $this->productIn($store);

        $sid = 'cookie-' . uniqid();
        $this->seedGuestCart($store, $product, $sid);

        $path = '/' . str_replace('{slug}', $store->slug, $uri);

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession([
                'request_data' => $this->checkoutState($store, $gateway),
                'easebuzz_request_data' => $this->checkoutState($store, $gateway),
            ])
            ->{$method}($path, $this->returnBody($gateway));

        $rows = DB::table(GatewayReference::TABLE)->where('store_id', $store->id)->get();

        /*
         * ONE ROW PER IDENTITY, which is `B2`'s invariant and is STRONGER than the "exactly one"
         * this asserted before. Every identity a return can be known by is claimed, because no
         * single row covers all three replay shapes — so cinetpay (which sends `cpm_trans_id`)
         * writes TWO, and the four gateways that send no reference write ONE. A count that did not
         * track the identities would pass with an identity silently dropped, which is the defect
         * `B2` found.
         */
        $expected = count($this->expectedIdentities($gateway));

        $this->assertCount($expected, $rows,
            $gateway . ': one durable claim PER IDENTITY — ' . $expected . ' expected. Fewer means '
            . 'an identity is not being claimed, which is how a delivery that omits a field '
            . 'escaped the backstop (B2). More means the trait is claiming on identities it does '
            . 'not refuse on, and the extras would sit in the operator review queue for ever.');

        Cache::flush();

        $this->assertSame($expected, (int) DB::table(GatewayReference::TABLE)->where('store_id', $store->id)->count(),
            $gateway . ': the rows must SURVIVE a cache flush — that is the whole difference '
            . 'between them and the claim they back up.');
    }

    /**
     * THE ROW IS BOUND TO THE ORDER IT PRODUCED, so the operator review queue stays honest.
     *
     * `GatewayReference::unreconciled()` is the review queue owner decision **D-29.4** requires:
     * *captures in this store that produced no order.* It selects on `order_id IS NULL`. So a
     * slice that claimed and never bound would put EVERY successful checkout into that queue —
     * a working control that breaks a different surface, which is why binding is part of the
     * slice and not a follow-up.
     *
     * @dataProvider reachableReturns
     */
    public function test_a_successful_return_leaves_nothing_in_the_operator_review_queue(
        string $uri,
        string $method,
        string $gateway
    ): void {
        [, $store] = $this->tenant();
        $this->bindConfirmingKhalti();
        $product = $this->productIn($store);

        $sid = 'cookie-' . uniqid();
        $this->seedGuestCart($store, $product, $sid);

        $path = '/' . str_replace('{slug}', $store->slug, $uri);

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession([
                'request_data' => $this->checkoutState($store, $gateway),
                'easebuzz_request_data' => $this->checkoutState($store, $gateway),
            ])
            ->{$method}($path, $this->returnBody($gateway));

        $orderId = (int) DB::table('orders')->where('store_id', $store->id)->max('id');

        $this->assertGreaterThan(0, $orderId,
            $gateway . ': PREMISE — an order was written, or "the queue is empty" is satisfied by '
            . 'the checkout having failed.');

        $row = DB::table(GatewayReference::TABLE)->where('store_id', $store->id)->first();

        $this->assertNotNull($row, $gateway . ': PREMISE — a durable claim was taken.');
        $this->assertSame($orderId, (int) $row->order_id,
            $gateway . ': the claim is not bound to the order it produced. Unbound, it sits in '
            . 'GatewayReference::unreconciled() — the D-29.4 review queue for captures that '
            . 'produced NO order — and a queue that lists every successful checkout is a queue '
            . 'nobody reads.');

        $this->assertCount(0, GatewayReference::unreconciled($store->id),
            $gateway . ': the review queue must be EMPTY after a successful checkout. This is the '
            . 'regression a claim-without-bind would introduce on the merchant finance screen.');
    }

    /**
     * THE CACHE CLAIM IS NOT DISPLACED, AND IT PROTECTS THE CASE THE DURABLE ONE CANNOT.
     *
     * These handlers mostly run **outside** a database transaction, but the writer region is
     * compensated and `PaymentService` does open transactions. A durable row written inside a
     * transaction that later rolls back is GONE — and the cache claim, which `Cache::add()` takes
     * outside any transaction, is what still refuses the replay in that window.
     *
     * So the ordering matters and is asserted: the cache claim is taken FIRST and is still taken.
     * A rewrite that replaced it with the durable claim would pass every case above and lose this.
     *
     * DRIVEN, NOT READ: the durable row is deleted (the rollback's effect) and the replay is still
     * refused, which can only be the cache claim.
     *
     * @dataProvider reachableReturns
     */
    public function test_the_durable_claim_does_not_displace_the_cache_claim(
        string $uri,
        string $method,
        string $gateway
    ): void {
        [, $store] = $this->tenant();
        $this->bindConfirmingKhalti();
        $product = $this->productIn($store);

        $sid = 'cookie-' . uniqid();
        $this->seedGuestCart($store, $product, $sid);

        $path = '/' . str_replace('{slug}', $store->slug, $uri);
        $state = $this->checkoutState($store, $gateway);
        $body = $this->returnBody($gateway);

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
            ->{$method}($path, $body);

        $afterFirst = $this->orderCount();
        $this->assertGreaterThan(0, $afterFirst, $gateway . ': PREMISE — the first return wrote an order.');

        /* The rollback's effect on the durable claim: the row is not there. The cache is. */
        DB::table(GatewayReference::TABLE)->where('store_id', $store->id)->delete();

        $this->seedGuestCart($store, $product, $sid);

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
            ->{$method}($path, $body);

        $this->assertSame($afterFirst, $this->orderCount(),
            $gateway . ': with the durable row gone, the CACHE claim must still refuse the replay. '
            . 'If this fails, the slice replaced one control with another instead of adding to it '
            . '— and the window between them is a transaction rollback, which is exactly when a '
            . 'replay is most likely.');
        $this->assertStringContainsString(self::REPLAY_REFUSAL, (string) session('error'),
            $gateway . ': and the refusal is still the replay refusal.');
    }

    /**
     * `B2` OF THE THIRD INDEPENDENT FINANCIAL REVIEW — ONE ROW KEYED ON A *PREFERENCE* IS BYPASSED
     * BY OMITTING A FIELD.
     * ============================================================================================
     *
     * The cache claim takes **both** identities as **separate keys**: the checkout nonce AND the
     * gateway's transaction reference. The durable claim took **one row** keyed on whichever was
     * available, preferring the gateway reference. So two deliveries of the same return that differ
     * only in whether that field is present key on DIFFERENT values, and neither recognises the
     * other.
     *
     * MEASURED through the real cinetpay route with the cache flushed: a delivery WITH
     * `cpm_trans_id` followed by one WITHOUT wrote a **second order**, and the reverse order
     * likewise. Both same-shape pairs refuse correctly — which is why the first version of this
     * file missed it entirely: every case it drove used one shape twice.
     *
     * **THE TRAIT'S OWN DOCBLOCK ARGUES AGAINST WHAT I BUILT.** It says the two keys *"answer
     * different questions"* and that the payment key is *"the one the nonce cannot answer"* — a
     * shopper who completes checkout A, starts checkout B and replays A's return arrives with a
     * FRESH nonce, and only the payment reference ties the two returns together. One row keyed on a
     * preference trades away a dimension that same file says is not interchangeable.
     *
     * WORSE, IT FAILED IN EXACTLY THE WINDOW IT EXISTS FOR: the cache claim refuses the thinner
     * delivery while it has not lapsed, so the backstop was strictly weaker than the control it
     * backs up. Affects khalti (`payload.token`), cinetpay (`cpm_trans_id`) and the multi-rail
     * `tap_id`.
     *
     * THE FIX: before claiming, ASK whether the OTHER identity is already recorded
     * (`GatewayReference::orderFor()`) and refuse if it is. Two reads, one row, no schema change —
     * and one row per return, so the operator review queue does not double-count.
     *
     * ---------------------------------------------------------------------------------------------
     * TOUCHED BY `B2` OF THE *FOURTH* REVIEW AND THEN PUT BACK, which is worth recording because
     * the round trip is the evidence.
     *
     * The B2 fix first treated an ABSENT reference field on cinetpay as *"this return is not this
     * gateway's"* and refused it, which made the thinner delivery here unable to write an order at
     * all and this case unrepresentable. Measuring that against the suite found the reason it is
     * wrong: `self::MULTI_RAIL_RETURN` is a RAIL serving PhonePe, toyyibpay, Tap and benefit, and
     * only the last two carry `tap_id` -- so refusing on absence would have refused every PhonePe
     * and toyyibpay payment in production. Absence is admitted again, this case behaves as it
     * always did, and the omission bypass is PINNED separately rather than closed. See
     * `GuardsGatewayReturn::gatewayTransactionIdentity()`'s docblock for the measurement.
     *
     * @dataProvider mixedShapeDeliveries
     */
    public function test_a_replay_that_changes_which_identity_it_carries_is_still_refused(
        string $label,
        bool $firstCarriesReference
    ): void {
        [, $store] = $this->tenant();
        $this->bindConfirmingKhalti();
        $product = $this->productIn($store);

        $path = '/' . $store->slug . '/get-payment-cinetPay';
        $state = $this->checkoutState($store, 'cinetpay');

        $withReference = ['responsecode' => 0, 'status' => 'success', 'cpm_trans_id' => 'cinetpay-txn-fixed'];
        $withoutReference = ['responsecode' => 0, 'status' => 'success'];

        $first = $firstCarriesReference ? $withReference : $withoutReference;
        $second = $firstCarriesReference ? $withoutReference : $withReference;

        $sid = 'cookie-' . uniqid();
        $this->seedGuestCart($store, $product, $sid);

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
            ->post($path, $first);

        $afterFirst = $this->orderCount();

        $this->assertGreaterThan(0, $afterFirst,
            $label . ': PREMISE — the first delivery wrote an order, or there is nothing to '
            . 'duplicate. Session error was: ' . json_encode(session('error')));

        /* The cache claim lapses. This is the window the durable claim exists for. */
        Cache::flush();

        $this->seedGuestCart($store, $product, $sid);

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
            ->post($path, $second);

        $this->assertSame($afterFirst, $this->orderCount(),
            $label . ': A REPLAY WROTE A SECOND ORDER BY CHANGING WHICH IDENTITY IT CARRIED. The '
            . 'durable claim keyed ONE row on a PREFERENCE — the gateway reference if present, '
            . 'else the checkout nonce — so two deliveries differing only in that field keyed on '
            . 'different values and neither recognised the other. The cache claim takes BOTH as '
            . 'separate keys and refuses this, so the backstop was strictly weaker than the '
            . 'control it backs up, in exactly the window it exists for.');

        $this->assertStringContainsString(self::REPLAY_REFUSAL, (string) session('error'),
            $label . ': and the refusal must be the replay refusal, not a count that happened not '
            . 'to move.');
    }

    /**
     * FINDING 4 OF THE FOURTH REVIEW — A REFUSED REPLAY MUST LEAVE NOTHING BEHIND.
     * ============================================================================================
     *
     * **THE B2 FIX INTRODUCED THIS, which is why the case is here and not in a separate file.**
     * Claiming every identity in one pass inserted a row for each identity BEFORE the replay it
     * then refused on — and the refusal discards `$recorded`, so `remember()` never ran,
     * `OrderObserver` had nothing to bind, and the row stayed unbound in
     * `GatewayReference::unreconciled()`. There is no `settle()` by owner decision **D-29.4** and
     * no release, so nothing could ever clear it: one permanent row in the merchant's
     * reconciliation screen PER ATTEMPT, each displaying an attacker-chosen string.
     *
     * It is the same shape as `B3` (owner decision `J67`) and not the same cause: B3 comes from one
     * legitimate partial-payment branch and is bounded by it, while this was shopper-driven and
     * unbounded — any shopper who can complete one checkout could mint rows with N distinct
     * `cpm_trans_id` values.
     *
     * THE ORACLE IS THE UNBOUND COUNT, not the total. A genuine checkout legitimately leaves one
     * BOUND row per identity; the defect is an UNBINDABLE one. Asserting the total would pass the
     * day the binding broke, and asserting zero rows would fail on the correct behaviour.
     *
     * DRIVEN TEN TIMES, because "unbounded, one per attempt" is the claim: a single replay would
     * leave one row and a reader could not tell a leak from an off-by-one.
     *
     * THE SHAPE MATTERS AND THE FIRST VERSION OF THIS CASE HAD THE WRONG ONE. **A MUTATION RUN
     * FOUND IT:** `Q1`, `Q2` and `Q3` of `mutate-b2-identity-and-finding4.py` all SURVIVED against
     * a replay that carried the SAME `cpm_trans_id` as the genuine return, because the gateway
     * reference is the FIRST identity claimed -- so the replay was detected on identity zero and
     * nothing had been inserted yet. The orphan needs the replay to be detected on a LATER
     * identity than the first, which is the attacker's cheapest shape anyway: replay the SAME
     * checkout (so the nonce collides) with a FRESH invented reference each time (so identity zero
     * does not). Without the pre-pass each attempt inserts a row for the invented reference and
     * then refuses on the nonce, and that row -- displaying a string the attacker chose -- can
     * never be bound or cleared.
     */
    public function test_a_refused_replay_leaves_no_unbindable_row_in_the_review_queue(): void
    {
        [, $store] = $this->tenant();
        $this->bindConfirmingKhalti();
        $product = $this->productIn($store);

        $path = '/' . $store->slug . '/get-payment-cinetPay';
        $sid = 'cookie-' . uniqid();

        /* ---- the genuine checkout ---- */
        $stateA = $this->checkoutState($store, 'cinetpay');
        $this->seedGuestCart($store, $product, $sid);

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $stateA, 'easebuzz_request_data' => $stateA])
            ->post($path, $this->returnBody('cinetpay'));

        $afterFirst = $this->orderCount();

        $this->assertGreaterThan(0, $afterFirst,
            'PREMISE: the genuine checkout wrote its order. Session error was: ' . json_encode(session('error')));

        $unboundAfterGenuine = $this->unboundReferenceRows($store);

        $this->assertSame(0, $unboundAfterGenuine,
            'PREMISE: a SUCCESSFUL return leaves nothing unbound, or the oracle below is measuring '
            . 'the wrong thing. Every identity claimed must have been bound by OrderObserver.');

        $boundAfterGenuine = (int) DB::table(GatewayReference::TABLE)->where('store_id', $store->id)->count();

        /*
         * ---- ten refused replays of the SAME checkout, each with a FRESH invented reference ----
         * The nonce collides (identity one) and the reference does not (identity zero), so the
         * refusal is reached only AFTER a row would have been written for the invented value.
         */
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            Cache::flush();

            $this->seedGuestCart($store, $product, $sid);

            session()->forget('error');
            $this->withCookie('cart', $sid)
                ->withSession(['request_data' => $stateA, 'easebuzz_request_data' => $stateA])
                ->post($path, ['responsecode' => 0, 'status' => 'success',
                    'cpm_trans_id' => 'attacker-chosen-' . $attempt . '-' . uniqid()]);

            $this->assertSame($afterFirst, $this->orderCount(),
                "attempt {$attempt}: the replay wrote an order, so this case is no longer measuring "
                . 'what a REFUSED replay leaves behind. Session error was: '
                . json_encode(session('error')));
        }

        $this->assertSame(0, $this->unboundReferenceRows($store),
            'A REFUSED REPLAY LEFT AN UNBINDABLE ROW IN THE OPERATOR REVIEW QUEUE, once per '
            . 'attempt. Every identity must be READ before any is written: a refusal that has '
            . 'already inserted a row can never bind it (no order exists), and D-29.4 leaves no '
            . 'settle() and no release, so the row is permanent.');

        $this->assertSame($boundAfterGenuine,
            (int) DB::table(GatewayReference::TABLE)->where('store_id', $store->id)->count(),
            'ten refused replays changed the number of reference rows at all. A refusal writes '
            . 'nothing.');
    }

    /** Rows for this store that no order claims — what `GatewayReference::unreconciled()` surfaces. */
    private function unboundReferenceRows($store): int
    {
        return (int) DB::table(GatewayReference::TABLE)
            ->where('store_id', $store->id)
            ->whereNull('order_id')
            ->count();
    }

    /**
     * THE THIRD REPLAY SHAPE: A FRESH CHECKOUT REPLAYING AN OLD RETURN'S PAYMENT.
     *
     * **A MUTATION SURVIVOR WROTE THIS CASE.** `B2b` claims only the LAST identity — the checkout
     * nonce — and it passed every other case in this file, because a mixed-shape replay shares the
     * nonce. So "claim the nonce alone" looks sufficient, and it is not: this trait's own docblock
     * says the payment key is *"the one the nonce cannot answer"*, and this is the shape it means.
     *
     * A shopper completes checkout A, STARTS CHECKOUT B — a fresh `checkout_nonce` — and replays
     * A's return, which carries A's `cpm_trans_id`. The nonce is new, so a nonce-only claim admits
     * it. Only the gateway reference ties the two returns together.
     *
     * That is why every identity is claimed rather than a chosen one: the three shapes
     * (same-shape, mixed-shape, and this) are not covered by any single row.
     */
    public function test_a_fresh_checkout_replaying_an_old_payment_is_refused(): void
    {
        [, $store] = $this->tenant();
        $this->bindConfirmingKhalti();
        $product = $this->productIn($store);

        $path = '/' . $store->slug . '/get-payment-cinetPay';
        $body = $this->returnBody('cinetpay');

        /* ---- checkout A: the genuine return ---- */
        $sid = 'cookie-' . uniqid();
        $this->seedGuestCart($store, $product, $sid);

        $stateA = $this->checkoutState($store, 'cinetpay');

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $stateA, 'easebuzz_request_data' => $stateA])
            ->post($path, $body);

        $afterFirst = $this->orderCount();

        $this->assertGreaterThan(0, $afterFirst,
            'PREMISE: checkout A wrote its order. Session error was: ' . json_encode(session('error')));

        Cache::flush();

        /* ---- checkout B: a FRESH nonce, replaying A's payment reference ---- */
        $stateB = $this->checkoutState($store, 'cinetpay');
        $stateB['checkout_nonce'] = 'nonce-' . uniqid() . '-second-checkout';

        $this->assertNotSame($stateA['checkout_nonce'], $stateB['checkout_nonce'],
            'PREMISE: the second checkout really carries a DIFFERENT nonce, or this is the '
            . 'same-shape case again and the payment identity is never exercised.');

        $this->seedGuestCart($store, $product, $sid);

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $stateB, 'easebuzz_request_data' => $stateB])
            ->post($path, $body);

        $this->assertSame($afterFirst, $this->orderCount(),
            'A FRESH CHECKOUT REPLAYED AN OLD RETURN\'S PAYMENT AND WROTE A SECOND ORDER. The '
            . 'nonce is new, so a claim keyed on the nonce alone admits this — only the gateway '
            . 'reference ties the two returns together, which is what this trait\'s own docblock '
            . 'means by the payment key being "the one the nonce cannot answer". Every identity '
            . 'has to be claimed.');

        $this->assertStringContainsString(self::REPLAY_REFUSAL, (string) session('error'),
            'and the refusal is the replay refusal.');
    }

    /**
     * `B2` OF THE FOURTH INDEPENDENT FINANCIAL REVIEW — THE SAME PAYMENT, RESPELLED.
     *
     * The case above is the control: a fresh checkout replaying checkout A's payment is refused
     * because the gateway reference ties the two returns together. This is that case with ONE
     * change — the second delivery respells, or omits, the field the reference is read from.
     *
     * `cpm_trans_id` is the right field to attack and that is not an accident: on the RETURN path
     * `CinetPayController::getProductStatus()` never reads it for anything (only `notify_url`, the
     * server-to-server half, does), so it exists on this request solely to feed the replay claim
     * and nothing re-verifies it.
     *
     * TWO SHAPES, AND THEY FAIL FOR DIFFERENT REASONS:
     *
     *   A RESPELLING. `gatewayTransactionReference()` trimmed `" \t\n\r\0\x0B"` — PHP's default
     *   set — and `durableGatewayIdentities()` then stored the result VERBATIM as the unique key
     *   and hashed it for the cache key. A FORM FEED is not in that set; neither is a non-breaking
     *   space nor a zero-width space. So the respelling keyed on a different value, matched
     *   nothing, and both layers answered CLAIM_RECORDED.
     *
     *   A TYPE. `is_string`/`is_int` are both false for an array, and an absent field is null, so
     *   either made the method answer `null` — "this return carries no payment identity" — and the
     *   claim fell back to the fresh nonce alone. That is the `$withoutReference` fixture moved to
     *   the SECOND post, and this file already proves that fixture writes an order.
     *
     * The root cause the fix addresses is one sentence: the guard refused only when the attacker
     * VOLUNTEERED the identity that incriminates them, and it read "the field is absent or oddly
     * typed" as "this return has no identity, proceed" rather than "this return is not this
     * gateway's, refuse".
     *
     * KEYED ON A FORM FEED, NOT ON LETTER CASE. The `reference` unique index is case-INSENSITIVE on
     * MariaDB (production) and case-SENSITIVE on SQLite (this suite), so a case-variation case
     * would read the opposite way here from the way it behaves in production. A form feed, an NBSP
     * and a ZWSP are byte-distinct on both.
     *
     * (`@dataProvider` and not `#[DataProvider]`: this file does not import the attribute class, so
     * an attribute here resolves to `Tests\Feature\Commerce\DataProvider`, is SILENTLY IGNORED,
     * and the case runs once with no data. It was caught only by an ArgumentCountError -- a test
     * taking no arguments would have run once and passed for the wrong reason.)
     *
     * @dataProvider respelledPaymentIdentities
     *
     * @param  mixed  $respelling  the second delivery's `cpm_trans_id`, or self::OMIT_THE_FIELD
     * @param  string  $refusal  the wording this shape must be refused with
     */
    public function test_a_fresh_checkout_cannot_escape_the_payment_identity_by_respelling_it(string $label, $respelling, string $refusal): void
    {
        [, $store] = $this->tenant();
        $this->bindConfirmingKhalti();
        $product = $this->productIn($store);

        $path = '/' . $store->slug . '/get-payment-cinetPay';

        /* ---- checkout A: the genuine return, carrying the reference verbatim ---- */
        $sid = 'cookie-' . uniqid();
        $this->seedGuestCart($store, $product, $sid);
        $stateA = $this->checkoutState($store, 'cinetpay');

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $stateA, 'easebuzz_request_data' => $stateA])
            ->post($path, $this->returnBody('cinetpay'));

        $afterFirst = $this->orderCount();

        $this->assertGreaterThan(0, $afterFirst,
            'PREMISE: checkout A wrote its order. Session error was: ' . json_encode(session('error')));

        Cache::flush();

        /* ---- checkout B: a fresh nonce, and A's payment identity RESPELLED ---- */
        $second = $this->returnBody('cinetpay');

        if ($respelling === self::OMIT_THE_FIELD) {
            unset($second['cpm_trans_id']);
        } else {
            $second['cpm_trans_id'] = $respelling;
        }

        $this->assertNotSame($this->returnBody('cinetpay'), $second,
            'PREMISE: the second delivery really differs from the first, or this is the plain '
            . 'fresh-checkout case again under another name.');

        $stateB = $this->checkoutState($store, 'cinetpay');
        $stateB['checkout_nonce'] = 'nonce-' . uniqid() . '-second-checkout';

        $this->seedGuestCart($store, $product, $sid);

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $stateB, 'easebuzz_request_data' => $stateB])
            ->post($path, $second);

        $this->assertSame($afterFirst, $this->orderCount(),
            $label . ': A FRESH CHECKOUT REPLAYED CHECKOUT A\'S PAYMENT AND WROTE A SECOND ORDER by '
            . 'respelling or dropping the one field that ties the two returns together. The '
            . 'identity the claim is keyed on must be NORMALISED before it is used as a key, and a '
            . 'field that is present but unusable must refuse the return rather than be read as '
            . '"this return has no identity".');

        $this->assertStringContainsString($refusal, (string) session('error'),
            $label . ': refused, but with the WRONG refusal -- a count that happened not to move is '
            . 'not evidence, and the two refusals state opposite facts to the shopper. Session '
            . 'error was: ' . json_encode(session('error')));
    }

    /**
     * The sentinel for "the second delivery omits the field entirely", which no value can express.
     * Used by the PIN below rather than by the guard's provider -- see that case for why.
     */
    private const OMIT_THE_FIELD = '__own_sentinel_omit_the_field__';

    /**
     * THE EXPECTED REFUSAL IS PART OF EACH CASE, not a single string every case accepts.
     *
     * The five PADDED respellings normalise to the reference checkout A already claimed, so they
     * are REPLAYS and get the replay wording. The two UNUSABLE ones never produce a key at all, so
     * they get the unusable wording. A test that accepted either string would pass if the two
     * refusals were ever swapped -- which would tell a shopper whose payment was never confirmed
     * that they already have an order, or the reverse.
     *
     * @return array<string, array{0: string, 1: mixed, 2: string}>
     */
    public static function respelledPaymentIdentities(): array
    {
        return [
            'a trailing form feed' => ['a trailing form feed', "cinetpay-txn-fixed\x0C", self::REPLAY_REFUSAL],
            'a leading form feed' => ['a leading form feed', "\x0Ccinetpay-txn-fixed", self::REPLAY_REFUSAL],
            'a trailing non-breaking space' => ['a trailing non-breaking space', "cinetpay-txn-fixed\u{00A0}", self::REPLAY_REFUSAL],
            'a trailing zero-width space' => ['a trailing zero-width space', "cinetpay-txn-fixed\u{200B}", self::REPLAY_REFUSAL],
            'a leading byte-order mark' => ['a leading byte-order mark', "\u{FEFF}cinetpay-txn-fixed", self::REPLAY_REFUSAL],
            'an array where a string belongs' => ['an array where a string belongs', ['cinetpay-txn-fixed'], self::UNUSABLE_IDENTITY_REFUSAL],
            /*
             * NEITHER `the field omitted entirely` NOR A BLANK VALUE IS HERE, and that is a
             * disposition with two measurements behind it rather than an oversight. An ABSENT or
             * BLANK field is admitted -- refusing either would refuse live payments on the shared
             * `storefront-return` label, which serves PhonePe, toyyibpay, Tap and benefit and
             * whose blank case `BenefitChargeClaimTest::test_a_blank_charge_id_is_treated_as_absent`
             * already pinned. (That parenthesis used to carry "twenty-odd rails reach this handler
             * without a `tap_id`" as a quotation from that test. It is in no test; the figure is
             * measured at 26 of 28 by
             * `GatewayIdentityNormalisationTest::test_the_shared_return_label_serves_many_rails_and_most_send_no_reference`.)
             * So those
             * shapes still write a second order, and
             * test_pin_a_fresh_checkout_that_omits_the_payment_identity_is_still_admitted PINS
             * that rather than hiding it. The ONE shape this guard refuses is a reference field
             * that is PRESENT and NOT A SCALAR -- a delivery no gateway makes.
             */
        ];
    }

    /**
     * A PIN, NOT A GUARD — `B2`'S REMAINING BYPASS, LEFT OPEN DELIBERATELY AND MEASURED.
     * ============================================================================================
     *
     * A fresh checkout replaying an old payment with the reference field **omitted entirely** is
     * still admitted: the claim rests on the fresh checkout nonce, and nothing ties the delivery to
     * the payment it is replaying.
     *
     * WHY THIS IS NOT CLOSED HERE, and the reason is measured rather than cautious. Refusing a
     * return for lacking its reference field was implemented first and then withdrawn:
     * `self::MULTI_RAIL_RETURN` is a RAIL, not a gateway -- `PaymentController::getProductStatus()`
     * claims under the one label `storefront-return` and serves PhonePe, toyyibpay, Tap and
     * benefit, and only the last two carry `tap_id`. So refusing on absence would have refused
     * **every PhonePe and toyyibpay payment in production**. The handler's own docblock had warned
     * against exactly this, on the grounds that the reader is keyed on the GATEWAY and not the
     * payment type.
     *
     * AND ON cinetpay, THE ONE LABEL WHERE ABSENCE IS ANOMALOUS, refusing buys nothing the caller
     * does not already have: that handler asks no gateway whether money moved, so the same caller
     * can mint an order on a fresh checkout without replaying anything. That is the
     * unverified-payment exposure already carried as an owner blocker, and it subsumes this.
     *
     * WHAT WOULD CLOSE IT is not a key: store the reference this platform mints at initiation
     * (`PaymentService::process()`'s cinetpay branch) in the checkout state and compare it on
     * return. That binds a return to its own checkout, costs nothing on a rail that sends no
     * reference, and is a change to the INITIATION path.
     *
     * **IF THIS CASE FAILS, INVERT IT — DO NOT RESYNC IT.** A pin records what IS. A failure means
     * the omission has been closed, which is the outcome to want: delete this case and move the
     * `the field omitted entirely` row back into `respelledPaymentIdentities()`.
     */
    public function test_pin_a_fresh_checkout_that_omits_the_payment_identity_is_still_admitted(): void
    {
        [, $store] = $this->tenant();
        $this->bindConfirmingKhalti();
        $product = $this->productIn($store);

        $path = '/' . $store->slug . '/get-payment-cinetPay';
        $sid = 'cookie-' . uniqid();

        $stateA = $this->checkoutState($store, 'cinetpay');
        $this->seedGuestCart($store, $product, $sid);

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $stateA, 'easebuzz_request_data' => $stateA])
            ->post($path, $this->returnBody('cinetpay'));

        $afterFirst = $this->orderCount();

        $this->assertGreaterThan(0, $afterFirst,
            'PREMISE: checkout A wrote its order. Session error was: ' . json_encode(session('error')));

        Cache::flush();

        $stateB = $this->checkoutState($store, 'cinetpay');
        $stateB['checkout_nonce'] = 'nonce-' . uniqid() . '-second-checkout';

        $this->seedGuestCart($store, $product, $sid);

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $stateB, 'easebuzz_request_data' => $stateB])
            ->post($path, ['responsecode' => 0, 'status' => 'success']);   // no `cpm_trans_id`

        /* A BLANK value is the same shape under another spelling, and is admitted for the same
           reason -- BenefitChargeClaimTest pinned it for the shared rail. */

        $this->assertGreaterThan($afterFirst, $this->orderCount(),
            'THE OMISSION BYPASS IS CLOSED — which is the outcome to want. INVERT this pin rather '
            . 'than resyncing it: delete this case and move the `the field omitted entirely` row '
            . 'back into respelledPaymentIdentities(), where it belongs once absence refuses. '
            . 'Check first that the shared `storefront-return` rail still admits a delivery with '
            . 'no `tap_id`, because PhonePe and toyyibpay payments arrive that way.');
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function mixedShapeDeliveries(): array
    {
        return [
            'reference first, then the thinner delivery' => ['reference then nonce', true],
            'the thinner delivery first, then the reference' => ['nonce then reference', false],
        ];
    }

    /**
     * THE STORED ROW SAYS WHAT IT KNOWS AND NO MORE: `unknown`, and a `checkout:`-prefixed key.
     *
     * BOTH HALVES AROSE AS MUTATION SURVIVORS, which is why they are a case rather than a sentence
     * in a docblock. `M14` swapped `UNKNOWN` for `CONFIRMED` and every behaviour case still passed:
     * nothing read the column, so the row could have asserted that a capture SUCCEEDED when all
     * this path knows is that a return ARRIVED. Owner decision **D-29.4** — *"a merchant's
     * statement alone is not payment proof"* — is exactly that distinction, and it was unasserted.
     * `M5` dropped the `checkout:` prefix and also survived: a row keyed on OUR nonce then becomes
     * indistinguishable from one keyed on a gateway's reference, in a table an operator reads to
     * chase unreconciled money.
     *
     * `paiementpro` is the gateway driven here because it sends no transaction reference of its
     * own, so the nonce path is the one taken. `cinetpay` is the control in the next assertion: it
     * DOES send one, so its row must carry the gateway's value and no prefix — without that half,
     * "the reference starts with checkout:" could be satisfied by prefixing everything.
     */
    public function test_the_stored_row_records_an_unverified_capture_and_says_whose_key_it_is(): void
    {
        /* ---- the nonce path: paiementpro sends no reference of its own ---- */
        [, $store] = $this->tenant();
        $this->bindConfirmingKhalti();
        $product = $this->productIn($store);

        $sid = 'cookie-' . uniqid();
        $this->seedGuestCart($store, $product, $sid);

        $state = $this->checkoutState($store, 'paiementpro');

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
            ->post('/' . $store->slug . '/get-payment-paiementpro', $this->returnBody('paiementpro'));

        $row = DB::table(GatewayReference::TABLE)->where('store_id', $store->id)->first();

        $this->assertNotNull($row, 'PREMISE: a durable claim was taken.');

        $this->assertSame(GatewayReference::UNKNOWN, (string) $row->capture_state,
            'THE ROW MUST NOT CLAIM THE CAPTURE SUCCEEDED. This path knows a return ARRIVED; '
            . 'whether money was captured is the verification path\'s judgement, and D-29.4 '
            . 'reserves it. `confirmed` here would be a payment proof manufactured from a redirect.');

        $this->assertStringStartsWith('checkout:', (string) $row->reference,
            'paiementpro sends no transaction reference, so the key is the SERVER\'s checkout '
            . 'nonce — and it must say so. Unprefixed, an operator reading this table cannot tell '
            . 'a gateway\'s reference from one of ours.');

        /* ---- the control: cinetpay DOES send one, so its row carries the gateway's value ---- */
        [, $other] = $this->tenant();
        $this->bindConfirmingKhalti();
        $otherProduct = $this->productIn($other);
        $otherSid = 'cookie-' . uniqid();
        $this->seedGuestCart($other, $otherProduct, $otherSid);

        $otherState = $this->checkoutState($other, 'cinetpay');

        session()->forget('error');
        $this->withCookie('cart', $otherSid)
            ->withSession(['request_data' => $otherState, 'easebuzz_request_data' => $otherState])
            ->post('/' . $other->slug . '/get-payment-cinetPay', $this->returnBody('cinetpay'));

        $otherRow = DB::table(GatewayReference::TABLE)->where('store_id', $other->id)->first();

        $this->assertNotNull($otherRow, 'PREMISE: cinetpay took a claim too.');
        $this->assertSame('cinetpay-txn-fixed', (string) $otherRow->reference,
            'THE OTHER DIRECTION. cinetpay sends `cpm_trans_id`, which is what the table is FOR, so '
            . 'that row carries the GATEWAY\'s value with no prefix. Without this half, prefixing '
            . 'every reference would satisfy the assertion above.');
    }

    /**
     * A CHECKOUT WITH NO IDENTITY AT ALL STILL WRITES ITS ORDER.
     *
     * A MUTATION SURVIVOR (`M12`) and a deploy-safety property. A checkout initiated before the
     * nonce existed carries none, and four of the seven guarded returns send no transaction
     * reference — so there is nothing either claim can key on. Refusing those would turn a deploy
     * into a wave of failed returns **on real payments already taken**, which is a far worse
     * outcome than the replay window the claim closes. The cache claim already fails open here and
     * logs it; the durable claim must do the same, and nothing asserted that.
     *
     * The state below is the real shape: `checkout_nonce` absent, on a gateway that sends no
     * reference. The order must be written and NO durable row may exist, because there is no honest
     * key to write one under — a row keyed on something invented would collide with the next such
     * checkout and refuse it as a replay.
     */
    public function test_a_checkout_with_no_claimable_identity_still_writes_its_order(): void
    {
        [, $store] = $this->tenant();
        $this->bindConfirmingKhalti();
        $product = $this->productIn($store);

        $sid = 'cookie-' . uniqid();
        $this->seedGuestCart($store, $product, $sid);

        $state = $this->checkoutState($store, 'paiementpro');
        unset($state['checkout_nonce']);

        $this->assertArrayNotHasKey('checkout_nonce', $state,
            'PREMISE: the state really carries no nonce, or this case drives the ordinary path.');

        $before = $this->orderCount();

        session()->forget('error');
        $this->withCookie('cart', $sid)
            ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
            ->post('/' . $store->slug . '/get-payment-paiementpro', $this->returnBody('paiementpro'));

        $this->assertSame($before + 1, $this->orderCount(),
            'A RETURN WITH NO CLAIMABLE IDENTITY MUST STILL BE SERVED. This is a real payment on a '
            . 'checkout that predates the nonce; refusing it loses the order for money already '
            . 'taken. Session error was: ' . json_encode(session('error')));

        $this->assertSame(0, (int) DB::table(GatewayReference::TABLE)->where('store_id', $store->id)->count(),
            'and NO durable row may be written, because there is no honest key for one. A row '
            . 'keyed on an invented value would collide with the next identity-less checkout and '
            . 'refuse that one as a replay.');
    }

    /**
     * TWO STORES, THE SAME GATEWAY REFERENCE, BOTH LEGITIMATE — **OVER THE REAL ROUTE**.
     *
     * The unique key is `(store_id, gateway, reference)` because, in the owner's words on the
     * migration, *"another order in the same store is not evidence that this operation
     * succeeded"* — and neither is another store's. A claim keyed without the tenant turns one
     * store's checkout into a replay refusal for another's: a cross-tenant denial of service
     * rather than a control.
     *
     * **THE FIRST VERSION OF THIS CASE CALLED `GatewayReference::claimState()` DIRECTLY AND THE
     * MUTATION SURVIVED.** `M4` replaced the trait's `(int) $storeId` argument with a literal `1`
     * — the defect itself — and the case passed, because it was testing the SERVICE's key rather
     * than the key the gateway-return path hands it. That is this project's most-recorded failure
     * mode in one line: a test that proves a dependency and not the caller. It now drives two real
     * stores through the real cinetpay route with the SAME `cpm_trans_id`, which is the shape two
     * merchants on a shared gateway account actually produce.
     *
     * KEYED ON THE ORDER COUNT AND THE ROWS, not on a message: the second store's checkout must
     * SUCCEED, so the refusal that would prove the defect is an absence of an order.
     */
    public function test_two_stores_sharing_a_gateway_reference_do_not_refuse_each_other(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $this->assertNotSame((int) $storeA->id, (int) $storeB->id, 'PREMISE: two distinct stores.');

        $counts = [];

        foreach ([$storeA, $storeB] as $i => $store) {
            $this->bindConfirmingKhalti();
            $product = $this->productIn($store);
            $sid = 'cookie-' . uniqid();
            $this->seedGuestCart($store, $product, $sid);

            $state = $this->checkoutState($store, 'cinetpay');

            session()->forget('error');
            $this->withCookie('cart', $sid)
                ->withSession(['request_data' => $state, 'easebuzz_request_data' => $state])
                /* THE SAME REFERENCE BOTH TIMES -- returnBody() sends a fixed `cpm_trans_id`. */
                ->post('/' . $store->slug . '/get-payment-cinetPay', $this->returnBody('cinetpay'));

            $counts[$i] = (int) DB::table('orders')->where('store_id', $store->id)->count();
        }

        $this->assertSame(1, $counts[0], 'PREMISE: store A\'s checkout wrote its order.');

        $this->assertSame(1, $counts[1],
            'STORE B\'S CHECKOUT WAS REFUSED BECAUSE STORE A HAD ALREADY USED THAT GATEWAY '
            . 'REFERENCE. The tenant is missing from the durable key, which makes this control a '
            . 'cross-tenant denial of service: two merchants on a shared gateway account routinely '
            . 'see the same transaction id space. Session error was: ' . json_encode(session('error')));

        /*
         * TWO STORES, and each claims BOTH its identities since `B2` — so four rows, not two.
         * The figure that matters is that the two stores do not collide, which the per-store
         * counts below say directly rather than through a total.
         */
        foreach ([$storeA, $storeB] as $store) {
            $this->assertSame(
                count($this->expectedIdentities('cinetpay')),
                (int) DB::table(GatewayReference::TABLE)->where('store_id', $store->id)->count(),
                'each store holds its own claims for the one shared reference — which is what the '
                . 'composite unique key exists to allow.'
            );
        }
    }

    /**
     * A CAPTURE IS NEVER BOUND TO AN ORDER IN ANOTHER STORE.
     *
     * FROM REVIEWING MY OWN CHANGE, not from a failure. The claim's `store_id` comes from the
     * stored checkout state; the order's comes from whatever its handler wrote. Today they cannot
     * diverge — each handler writes the order for the store it read the state for — but *"today
     * they cannot"* is not a control, and `GatewayReference::bind()` predicates on the CLAIM's
     * store, so it could not refuse a mismatch if one ever arrived. What would be written is a
     * **cross-tenant financial record**: one store's capture pointing at another store's order,
     * silently and permanently, since `bind()` never moves an existing binding.
     *
     * DRIVEN DIRECTLY, because the mismatch is not reachable through a handler — which is the
     * point. The holder is filled as the trait fills it, and an order belonging to a DIFFERENT
     * store is created; the observer must refuse to bind and leave the capture in the queue an
     * operator reads.
     *
     * AND THE POSITIVE CONTROL IS IN THE SAME CASE: the matching store binds. Without it, "nothing
     * was bound" is satisfied by an observer that binds nothing at all.
     */
    public function test_a_capture_is_not_bound_to_an_order_in_another_store(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $reference = 'cross-store-' . uniqid();

        $this->assertSame(
            GatewayReference::CLAIM_RECORDED,
            GatewayReference::claimState($storeA->id, 'cinetpay', $reference),
            'PREMISE: store A holds the capture.'
        );

        /* The holder, filled exactly as the trait fills it — for store A. */
        app(\App\Support\Commerce\PendingGatewayClaim::class)
            ->remember((int) $storeA->id, 'cinetpay', [$reference]);

        /* An order in store B. The observer fires on create. */
        $foreign = $this->orderIn($storeB);

        $this->assertSame(
            (int) $storeB->id,
            (int) DB::table('orders')->where('id', $foreign)->value('store_id'),
            'PREMISE: the order really is in the other store.'
        );

        $this->assertNull(
            DB::table(GatewayReference::TABLE)->where('reference', $reference)->value('order_id'),
            'STORE A\'S CAPTURE WAS BOUND TO STORE B\'S ORDER. bind() predicates on the CLAIM\'s '
            . 'store, so it cannot refuse this — the observer has to, and it must fail CLOSED: an '
            . 'unbound capture is visible in GatewayReference::unreconciled(), a wrongly bound one '
            . 'is silent and permanent.'
        );

        /* ---- the positive control: the right store DOES bind ---- */
        app(\App\Support\Commerce\PendingGatewayClaim::class)
            ->remember((int) $storeA->id, 'cinetpay', [$reference]);

        $own = $this->orderIn($storeA);

        $this->assertSame(
            $own,
            (int) DB::table(GatewayReference::TABLE)->where('reference', $reference)->value('order_id'),
            'and an order in the claim\'s OWN store still binds — without this half, the '
            . 'assertion above passes for an observer that binds nothing at all.'
        );
    }

    /**
     * `F8` — THE OPERATOR-FACING SURFACES DO NOT CALL EVERY REFERENCE THE GATEWAY'S.
     *
     * Three shapes reach `order_gateway_references.reference`: the gateway's own id, the server's
     * `checkout:<uuid>` where the gateway sends none, and `sha1:<digest>` where the gateway's is
     * too long for the column. **The reviewer judged the prefix the right call and said so** — the
     * finding was the LABEL and the JUSTIFICATION, not the value.
     *
     * Two surfaces asserted the old meaning: the review screen's column header read *"Provider
     * Reference"*, in both language files, and `StoreFinanceController`'s own no-secrets argument
     * said `reference` *"is the gateway's own public transaction id"*. Both were false for two of
     * the three shapes — and the header is the worse one, because it sends a merchant to look for
     * a value on the gateway's dashboard that is not there.
     *
     * ASSERTED, so the label cannot drift back while the prefix stays. The no-secrets CONCLUSION
     * is unchanged and is not re-litigated here: a server-generated checkout UUID authorises
     * nothing and a digest discloses less than the value it stands for.
     */
    public function test_the_review_surfaces_do_not_claim_every_reference_is_the_gateways(): void
    {
        $view = (string) file_get_contents(
            base_path('resources/views/finance/unreconciled-captures.blade.php')
        );

        /* Blade comments stripped: this view's own note explains the correction and names the old
           label, which is CLAUDE.md's prose-satisfies-a-census trap in its Blade spelling. */
        $markup = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $view);

        $this->assertStringNotContainsString("__('Provider Reference')", $markup,
            'THE REVIEW SCREEN STILL CALLS THE COLUMN "Provider Reference". Two of the three '
            . 'shapes that reach it are NOT the provider\'s: `checkout:<uuid>` is the server\'s '
            . 'own checkout id, and `sha1:<digest>` stands in for an over-length one. That label '
            . 'sends a merchant to the gateway\'s dashboard for a value that is not there.');

        $this->assertStringContainsString("__('Payment reference')", $markup,
            'and it names something true of all three while still saying what the column is for');

        /*
         * THE RAW SOURCE FOR THIS HALF, AND THE TWO HALVES NEED OPPOSITE TREATMENT -- which I got
         * wrong first and a mutation caught. The LABEL lives in markup, so its assertion strips
         * Blade comments (the view's own note names the old label). The JUSTIFICATION *is* a
         * docblock, so stripping PHP comments removed the very thing being asserted and the
         * mutation that restored the false claim SURVIVED.
         *
         * A census over prose has to read prose. The rule is not "always strip" -- it is "strip
         * when the prose would satisfy a census about CODE", and invert it when the prose is the
         * subject.
         */
        $controller = (string) file_get_contents(
            base_path('app/Http/Controllers/StoreFinanceController.php')
        );

        $this->assertStringNotContainsString(
            "`reference` is the gateway's own public transaction id",
            $controller,
            'the no-secrets argument must not rest on every reference being the gateway\'s. Two '
            . 'of the three shapes that reach this screen are not -- `checkout:<uuid>` is the '
            . 'server\'s own checkout id and `sha1:<digest>` stands in for an over-length one. '
            . 'The CONCLUSION holds for all three; the REASON given for it did not.'
        );

        $this->assertStringContainsString('NO LONGER ALWAYS', $controller,
            'and the correction is recorded where the argument is, so the next reader of that '
            . 'docblock is not told something false about the column it projects');
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'gw-plan-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();

        /* `admin_details` is a `Cache::remember` several handlers read; a stale one answers for
           the pre-fixture platform admin. CLAUDE.md records this as a measured false reading. */
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return [$merchant, $store];
    }

    /**
     * Khalti's verifier, answering success.
     *
     * Without it the handler answers *"Transaction has been failed"* and writes no order, so every
     * replay case above would pass with no control at all — the vacuous-premise shape this file
     * asserts against rather than hopes about. The same stub `GatewayReturnTrustBoundaryTest`
     * uses, for the same reason.
     */
    private function bindConfirmingKhalti(): void
    {
        $this->app->instance(\App\Khalti\Khalti::class, new class extends \App\Khalti\Khalti {
            public function __construct()
            {
            }

            public function verifyPayment($secret, $token, $amount)
            {
                return ['status_code' => 200, 'data' => ['idx' => 'durable-claim-khalti']];
            }
        });
    }

    private function productIn($store, float $price = 100.00, int $stock = 50): Product
    {
        return Product::forceCreate([
            'name' => 'gw-' . uniqid(), 'slug' => 'gw-' . uniqid(),
            'product_stock' => $stock, 'track_stock' => 1, 'variant_product' => 0,
            'price' => $price, 'sale_price' => $price,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    /**
     * A guest basket the return's own cart read will find.
     *
     * Re-seeded before each replay because the handler CONSUMES the cart (`clearCartLines()`), and
     * an empty cart is refused by `getCartData()` for a reason that is not the control under test.
     * Leaving it empty would make every replay case pass without any claim at all — this project
     * has a measured false reading of exactly that shape.
     */
    private function seedGuestCart($store, Product $product, string $sid): void
    {
        Cart::forceCreate([
            'customer_id' => 0, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 100.00, 'store_id' => $store->id,
            'cookie_session_id' => $sid,
        ]);
    }

    /**
     * The server-stored checkout state, with the nonce the server stamps at payment initiation.
     *
     * `PaymentService::process()` stamps `checkout_nonce` once per checkout, and every branch
     * inherits it. The nonce is carried here because it is the identity BOTH claims key on — the
     * cache one already, and the durable one as of this slice.
     *
     * @return array<string, mixed>
     */
    private function checkoutState($store, string $gateway): array
    {
        return [
            'slug' => $store->slug,
            'store_id' => $store->id,
            'customer_id' => '',
            'payment_type' => $gateway,
            'checkout_nonce' => 'nonce-' . $store->id . '-' . $gateway,
            'shipping_final_price' => 0,
            'tax_price' => 0,
            'cartlist_final_price' => 100.00,
            'coupon_info' => null,
            'billing_info' => [
                'firstname' => 'A', 'lastname' => 'B', 'email' => 'a@b.test',
                'billing_user_telephone' => '123', 'billing_address' => 'x',
                'billing_postecode' => '1', 'billing_country' => '101',
                'billing_state' => '1', 'billing_city' => '1', 'billing_company_name' => '',
                'delivery_address' => 'x', 'delivery_postcode' => '1',
                'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
        ];
    }

    /**
     * What each gateway posts on its return.
     *
     * `responsecode`/`status` are what the handlers branch on. `cpm_trans_id` is CinetPay's own
     * transaction reference, which `gatewayTransactionReference()` already reads — included so the
     * reference-keyed path is driven as well as the nonce-keyed one.
     *
     * @return array<string, mixed>
     */
    private function returnBody(string $gateway): array
    {
        $body = ['responsecode' => 0, 'status' => 'success'];

        if ($gateway === 'cinetpay') {
            $body['cpm_trans_id'] = 'cinetpay-txn-fixed';
        }

        /*
         * KHALTI'S REFERENCE IS ITS `payload.token`, and omitting it made this fixture claim ONE
         * identity where the real gateway gives two -- so the per-identity count disagreed for
         * khalti and the mixed-shape bypass would have gone undriven on that gateway. The body is
         * made faithful rather than the expectation weakened.
         */
        if ($gateway === 'khalti') {
            $body['payload'] = ['token' => 'khalti-token-fixed'];
        }

        return $body;
    }

    /**
     * A minimal order row in a given store, created through Eloquent so `OrderObserver` fires.
     *
     * `Order::forceCreate` and not a raw insert, deliberately: the observer is the thing under
     * test, and `DB::table()->insert()` fires no model event — this project has three measured
     * false readings from exactly that substitution.
     */
    private function orderIn($store): int
    {
        $order = \App\Models\Order::forceCreate([
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'store_id' => $store->id,
            'customer_id' => 0,
            'payment_type' => 'cod',
            'payment_status' => 'Pending',
            'product_price' => 100.00,
            'delivery_price' => 0,
            'tax_price' => 0,
            'coupon_price' => 0,
            'final_price' => 100.00,
            'product_json' => json_encode([]),
            'created_by' => $store->created_by,
        ]);

        return (int) $order->getKey();
    }

    /**
     * The identities a return on this gateway can be known by, which is how many rows it claims.
     *
     * `gatewayTransactionReference()` reads a reference for khalti, cinetpay and the multi-rail
     * return only; the rest have the server's `checkout_nonce` alone. Driven from the gateway name
     * rather than hard-coded per case, so adding a reference source to the trait without extending
     * this list reddens the row-count assertions instead of passing quietly.
     *
     * @return array<int, string>
     */
    private function expectedIdentities(string $gateway): array
    {
        $sendsAReference = in_array($gateway, ['khalti', 'cinetpay'], true);

        return $sendsAReference
            ? ['the gateway reference', 'the checkout nonce']
            : ['the checkout nonce'];
    }

    private function orderCount(): int
    {
        return (int) DB::table('orders')->count();
    }
}
