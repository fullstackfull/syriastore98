<?php

namespace Tests\Feature\Security;

use App\Models\AddOnManager;
use App\Models\Store;
use App\Services\SafeRemoteFetch;
use App\Services\SafeWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

/**
 * S39-6 / P1-INV-?? / issue #62 — ONE ID, TWO TABLES: THE AUCTION STATUS CHANGE WEBHOOKED ANOTHER
 * TENANT'S HOST ORDER.
 * =================================================================================================
 *
 * `AuctionOrdersController::order_status_change()` is reached as `POST auction-order-status-change/
 * {id}`, where `{id}` names an `auction_product_orders` row. Every other read in that handler uses
 * the AUCTION model — `AuctionProductOrder::order_status_change()`, `::order_detail()`, `::find()`
 * — and then the webhook block reads the HOST one:
 *
 *     $webhook = Utility::webhook('Status Change', $store->id);   // the CALLER'S store
 *     if ($webhook) {
 *         $order = Order::order_detail($request->id);             // the HOST orders table
 *         $parameter = json_encode($order);
 *         Utility::WebhookCall($webhook['url'], $parameter, $webhook['method']);
 *     }
 *
 * The two tables have independent id sequences, so `orders.id = {id}` is USUALLY a different
 * tenant's row. `App\Models\Order` carries no global scope (CLAUDE.md §1: it is absent from
 * `config/tenancy.php`'s `scoped_models`, and `Order` has no `StoreScope` registered at all), so
 * the read succeeds, and `Order::order_detail()` returns billing and delivery name, address,
 * email and phone. The destination is the caller's own `webhooks` row, which
 * `WebhookController::store()` lets any merchant create for their own store.
 *
 * **THIS IS NOT THE P1-ORD-04 SHAPE AND THE P1-ORD-04 FIX DOES NOT TRANSFER.**
 * `StatusChangeWebhookGoesToTheOrdersStoreTest` beside this file records the HOST route's two
 * repairs: pin the payload to the ROUTE id rather than the posted one, and choose the sink from
 * the ORDER's store rather than the caller's. Neither helps here. Pinning is already the case —
 * `$request->id` IS the route segment — and the sink is already the caller's own store, which for
 * a merchant is correct. **The defect is that the payload is read out of the wrong TABLE with a
 * right-looking id**, so there is no value of `{id}` that makes the read correct.
 *
 * **AND IT IS NOT CLOSABLE BY WIDENING THE ROUTE GUARD**, which is what the work queue says and
 * why this row stayed open for weeks. `ModuleOrderMutationGuard` already authorises `{id}` against
 * `auction_product_orders` with a permission limb; requiring the same integer to name an OWN-STORE
 * row in `orders` as well would refuse a legitimate auction status change on every id collision
 * between two independent sequences — which is most of them. Refusing the request is the wrong
 * answer; refusing the EGRESS is the right one.
 *
 * **SO THE CONTAINMENT IS A SUPPRESSION, AND IT IS HOST-SIDE BY NECESSITY.**
 * `packages/workdo/` is vendored and must not be edited, so the faulty line stays. What changes is
 * that `App\Support\Webhooks\ForeignOrderWebhookSuppression` is armed by the guard that already
 * runs on this route, and `Utility::webhook()` — host code, the function the vendored handler asks
 * *"is a webhook configured"* — answers `false` while it is armed. The handler then skips its own
 * block. **The status change itself is untouched**, which is the whole point: the merchant's action
 * succeeds and only the leak is withheld.
 *
 * **WHAT THE MERCHANT LOSES, STATED RATHER THAN GLOSSED.** A webhook describing an order that was
 * never theirs. Even when the host row happens to be the caller's own, it is still not the order
 * whose status changed — that is a vendored correctness bug and is not repaired here. The safe set
 * is therefore "the host row exists AND is this caller's store", and everything else is suppressed
 * by default, which is CLAUDE.md §3's rule about enumerating the safe set rather than the dangerous
 * spellings.
 *
 * **WHY THE ASSERTION IS ON THE PAYLOAD AND NOT ON "A CALL HAPPENED".** The caller legitimately has
 * a webhook row, so a test that only counted calls would pass against the defect. The captured
 * bytes are the question. And the control below asserts that a caller whose OWN host order sits at
 * that id still gets their call, so the suppression cannot be satisfied by refusing everything.
 */
class AuctionStatusChangeWebhookPayloadTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const HOOK_URL = 'https://hooks.example.test/auction-caller';

    /** The victim's details, chosen so a substring search cannot match anything else in the payload. */
    private const VICTIM_EMAIL = 'victim-s39-6@example.test';

    private const VICTIM_PHONE = '555000111222';

    /** @var list<array{url: string, payload: mixed}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->sent = [];

        // CLAUDE.md §1: XSS::handle()'s updater gate sends a `super admin` to LaravelUpdater under
        // RefreshDatabase. The merchant cases do not need it; the operator control does.
        $this->satisfyUpdaterGate();

        // `Utility::webhook()` composes `reference_url` from the $_SERVER superglobal, which
        // PHPUnit does not populate -- an undefined-key warning before the sink is reached. A real
        // request always carries both. Same harness detail the sibling file records.
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['REQUEST_URI'] = '/auction-order-status-change';

        // P1-SEC-33's own guard judges the address before the transport, so the fixture host has
        // to resolve to a public IP or the call is refused and the test passes for the wrong
        // reason.
        SafeRemoteFetch::resolveUsing(fn (string $host): array => match ($host) {
            'hooks.example.test' => ['93.184.216.34'],
            default => [],
        });

        SafeWebhook::transportUsing(function (string $url, array $options) {
            $this->sent[] = [
                'url' => $url,
                'payload' => $options[CURLOPT_POSTFIELDS] ?? '',
            ];

            return '';
        });

        $this->enableAuctionModule();
        $this->migrateAuctionTables();
    }

    protected function tearDown(): void
    {
        SafeWebhook::transportUsing(null);
        SafeRemoteFetch::resolveUsing(null);

        unset($_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI']);

        parent::tearDown();
    }

    // ------------------------------------------------------------------ the finding

    #[Test]
    public function test_the_auction_status_change_does_not_webhook_another_tenants_host_order(): void
    {
        [$caller, $callerStore] = $this->makeTenant();
        [, $victimStore] = $this->makeTenant();

        $this->grantPermission($caller, 'Manage Auction Product Order');
        $this->webhookFor((int) $callerStore->id);

        $auctionId = $this->auctionOrderIn($callerStore);
        $victim = $this->hostOrderIn($victimStore, $auctionId);

        $this->assertSame($auctionId, (int) $victim->id,
            'PREMISE: the two tables must collide at this id, or the handler reads nothing and '
            . 'the case measures an empty payload instead of a withheld one.');
        $this->assertSame((int) $victimStore->id, (int) $victim->store_id,
            'PREMISE: and the host row must belong to the OTHER store.');

        $response = $this->actingAs($caller)
            ->postJson('/auction-order-status-change/' . $auctionId, ['delivered' => 'cancel']);

        // The harm first and the status second. A 200 here is the handler reporting success, and
        // it reports success whether or not the payload left -- so the assertion that names the
        // leak has to be the one that fails first.
        $this->assertStringNotContainsString(self::VICTIM_EMAIL, $this->payloads(),
            'ANOTHER TENANT\'S CUSTOMER E-MAIL WAS POSTED TO THIS MERCHANT\'S WEBHOOK. '
            . '`Order::order_detail($request->id)` read the HOST orders table with an '
            . '`auction_product_orders` id; the two sequences are independent, so the row it '
            . 'found belongs to whoever happens to hold that integer.');
        $this->assertStringNotContainsString(self::VICTIM_PHONE, $this->payloads(),
            'And the phone with it: the payload is the whole of `Order::order_detail()`.');

        $response->assertOk();
    }

    /**
     * THE STATUS CHANGE STILL HAPPENS. A suppression that refused the request would also pass the
     * assertion above, so this is the half that says the merchant's own action was not taken away.
     */
    #[Test]
    public function test_the_merchants_own_status_change_still_succeeds_while_the_payload_is_withheld(): void
    {
        [$caller, $callerStore] = $this->makeTenant();
        [, $victimStore] = $this->makeTenant();

        $this->grantPermission($caller, 'Manage Auction Product Order');
        $this->webhookFor((int) $callerStore->id);

        $auctionId = $this->auctionOrderIn($callerStore);
        $this->hostOrderIn($victimStore, $auctionId);

        $this->actingAs($caller)
            ->postJson('/auction-order-status-change/' . $auctionId, ['delivered' => 'cancel']);

        $this->assertSame(2, (int) DB::table('auction_product_orders')->where('id', $auctionId)->value('delivered_status'),
            'The auction order was NOT cancelled. The containment must withhold the webhook and '
            . 'nothing else -- `AuctionProductOrder::order_status_change()` runs before the sink '
            . 'and is not this change\'s to touch.');
    }

    /**
     * THE CONTROL THAT STOPS "SUPPRESS EVERYTHING" PASSING. When the host row at that id really is
     * the caller's own, the webhook is still sent -- so the predicate is the ownership and not the
     * mere existence of a collision.
     */
    #[Test]
    public function test_the_control_a_caller_whose_own_host_order_sits_at_that_id_still_gets_their_webhook(): void
    {
        [$caller, $callerStore] = $this->makeTenant();

        $this->grantPermission($caller, 'Manage Auction Product Order');
        $this->webhookFor((int) $callerStore->id);

        $auctionId = $this->auctionOrderIn($callerStore);
        $own = $this->hostOrderIn($callerStore, $auctionId);

        $this->assertSame($auctionId, (int) $own->id, 'PREMISE: the collision is with the caller\'s OWN row.');

        $this->actingAs($caller)
            ->postJson('/auction-order-status-change/' . $auctionId, ['delivered' => 'cancel']);

        $this->assertNotSame([], $this->sent,
            'The caller\'s own host order was withheld too. The containment is keyed on the host '
            . 'row\'s store, not on the existence of a webhook or of a collision -- a suppression '
            . 'that refused everything would satisfy the finding\'s own case and quietly remove a '
            . 'shipped integration.');
        $this->assertSame(self::HOOK_URL, $this->sent[0]['url']);
    }

    /**
     * AND WHEN THERE IS NO HOST ROW AT ALL, NOTHING IS SENT. `Order::order_detail()` answers an
     * absent id with no order, so the payload would be empty or a fault; suppressing is both
     * harmless and the default the safe set implies. Asserted so that "suppress unless own-store"
     * cannot be narrowed to "suppress only when foreign" without this case saying so.
     */
    #[Test]
    public function test_no_host_order_at_that_id_sends_nothing(): void
    {
        [$caller, $callerStore] = $this->makeTenant();

        $this->grantPermission($caller, 'Manage Auction Product Order');
        $this->webhookFor((int) $callerStore->id);

        $auctionId = $this->auctionOrderIn($callerStore);

        $this->assertNull(DB::table('orders')->where('id', $auctionId)->value('id'),
            'PREMISE: no host order holds this id.');

        $this->actingAs($caller)
            ->postJson('/auction-order-status-change/' . $auctionId, ['delivered' => 'cancel']);

        $this->assertSame([], $this->sent);
    }

    /**
     * THE SUPPRESSION DIES WITH THE REQUEST THAT ARMED IT, AND THE ASSERTION HAD TO BE REWRITTEN TO
     * SAY SO HONESTLY.
     *
     * `Utility::webhook()` serves nine call sites across the host and two modules, so a flag that
     * outlived its request would silently stop New Order, New User and New Product webhooks that
     * have nothing to do with this finding. That is the property worth pinning.
     *
     * **THE FIRST FORM OF THIS CASE ASSERTED `ForeignOrderWebhookSuppression::isArmed() === false`
     * AFTER THE REQUEST AND FAILED — AGAINST A CORRECT IMPLEMENTATION.** Laravel's test client
     * binds each request into the container (`$app->instance('request', …)`) and LEAVES IT THERE
     * when the response comes back, so a static read taken from a test BODY is a read of the last
     * request's attribute bag, not of "no request". It was asserting the harness.
     *
     * So the question is asked the way the product answers it: drive a SECOND request and show
     * that it sends. Two requests in one process, the flag armed by the first, and the second
     * reaching the transport is the whole statement. The no-request case — a queue job, a console
     * command — is pinned separately below, where `forgetInstance` makes it real rather than
     * assumed.
     */
    #[Test]
    public function test_the_suppression_does_not_leak_into_another_request(): void
    {
        [$caller, $callerStore] = $this->makeTenant();
        [, $victimStore] = $this->makeTenant();

        $this->grantPermission($caller, 'Manage Auction Product Order');
        $this->webhookFor((int) $callerStore->id);

        $suppressed = $this->auctionOrderIn($callerStore);
        $this->hostOrderIn($victimStore, $suppressed);

        $this->actingAs($caller)
            ->postJson('/auction-order-status-change/' . $suppressed, ['delivered' => 'cancel']);

        $this->assertSame([], $this->sent, 'premise: the first request was suppressed.');

        // A SECOND request in the SAME process, whose host order at that id is the caller's own.
        $allowed = $this->auctionOrderIn($callerStore);
        $this->hostOrderIn($callerStore, $allowed);

        $this->actingAs($caller)
            ->postJson('/auction-order-status-change/' . $allowed, ['delivered' => 'cancel']);

        $this->assertNotSame([], $this->sent,
            'The suppression armed by the FIRST request withheld the second one too. The flag is '
            . 'request-scoped by construction -- the current request\'s attribute bag and nowhere '
            . 'else -- so this failing means it was stored statically, and every webhook in the '
            . 'process after one foreign payload would be silently dropped.');
    }

    /**
     * AND WITH NO REQUEST AT ALL THE ANSWER IS `false`.
     *
     * A queue job and a console command resolve `Utility::webhook()` through the same static, and
     * neither can be the request a guard examined. `ForeignOrderWebhookSuppression` asks
     * `app()->bound('request')` before resolving, so this is the `bound()` limb.
     *
     * **THE MECHANISM THIS CASE ORIGINALLY NAMED WAS WRONG, AND THE CORRECTION IS THE REASON THE
     * CASE IS WORTH KEEPING.** The first version said resolving an unbound `request` *"would
     * MANUFACTURE an empty one"*, so the `bound()` check merely avoided a side effect, and its last
     * assertion read *"Reading the flag BOUND a request into the container"* — an assertion that
     * CANNOT FAIL, because nothing in this container binds `request` as a side effect of a read.
     * Measured in `vendor/`: `Application::registerCoreContainerAliases()` registers `'request'` as
     * the ABSTRACT and `Container::alias()` writes `aliases[$alias] = $abstract`, the other
     * direction, so `app('request')` with nothing bound reaches `Container::build('request')` and
     * finds no such class. The guard prevents the attempt. The last assertion is kept — it is
     * still true and still cheap — but it no longer claims a mechanism.
     *
     * **AND THE THIRD CORRECTION, 2026-12-16, WHICH IS THE ONE THAT COST A RED RUN: WHAT THAT
     * ATTEMPT *DOES* IS NOT A CONSTANT, SO IT MUST NOT BE ASSERTED.** This case used to assert the
     * exception CLASS — `app('request')` inside a `try`, `$this->fail()` after it, and a
     * `catch (BindingResolutionException)` — and that assertion is ORDER-DEPENDENT, which no run of
     * this file alone can show. Three outcomes, measured on one tree in one afternoon, all with
     * nothing bound:
     *
     *   this file alone                            `BindingResolutionException`
     *   after `AdminLayoutColourStoredXssTest`     a bare `\Error` — probed with a reflected
     *                                              container: bindings, instances and resolved all
     *                                              clean, aliases exactly as `vendor/` says
     *   inside `tests/Feature/Security` entire     it RESOLVED, and the `fail()` fired
     *
     * `AnonymousAdministrativeModuleRoutesTest` is a second, independent polluter; both pre-date
     * this file, both were bisected to a single file against this one case, and neither is a defect
     * in the product. What an unbound resolve DOES is a property of the PROCESS, not of the
     * application — which is exactly why `currentRequest()` asks `bound()` rather than catching
     * something. **So the assertion below is the INVARIANT and not the mechanism:** whatever this
     * container does with an unbound `request`, the suppression must still answer `false`. That
     * holds in all three states, and it is not satisfied by deleting the guard — the sibling cases
     * above drive real requests through it.
     *
     * A SECOND MEASURED CORRECTION, in the opposite direction: a console command or queue worker
     * does NOT reach the `bound()` limb at all. `Illuminate\Foundation\Console\Kernel` bootstraps
     * `SetRequestForConsole`, which binds a synthetic `Request::create(config('app.url'))` — so
     * `request` IS bound there and the `false` comes from the EMPTY ATTRIBUTE BAG. Both halves are
     * asserted below so neither claim can decay into prose again.
     */
    #[Test]
    public function test_outside_a_request_nothing_is_suppressed(): void
    {
        app()->forgetInstance('request');

        $this->assertFalse(app()->bound('request'), 'premise: no request is bound.');
        $this->assertFalse(\App\Support\Webhooks\ForeignOrderWebhookSuppression::isArmed());
        $this->assertNull(\App\Support\Webhooks\ForeignOrderWebhookSuppression::reason());
        $this->assertFalse(app()->bound('request'),
            'Reading the flag bound a request into the container. A read must stay a read.');

        /*
         * THE INVARIANT, NOT THE MECHANISM. Attempting the very resolve the guard exists to avoid
         * must not change the answer, whichever of the three measured outcomes this process is in.
         * The `\Throwable` is swallowed deliberately: the point is not that it throws -- it does
         * not always -- but that the suppression answers `false` either way.
         */
        try {
            app('request');
        } catch (\Throwable $e) {
            // Measured as BindingResolutionException alone, and as a bare Error after one polluter.
        }

        $this->assertFalse(\App\Support\Webhooks\ForeignOrderWebhookSuppression::isArmed(),
            'THE SUPPRESSION ANSWERED `true` AFTER A BARE `app(\'request\')`. Whatever this process '
            . 'lets the container do with an unbound `request`, `currentRequest()` asks `bound()` '
            . 'first, so the answer must not depend on it.');
        $this->assertNull(\App\Support\Webhooks\ForeignOrderWebhookSuppression::reason());

        app()->forgetInstance('request');

        // AND THE CONSOLE HALF: `request` is bound there, so the `false` is the bag's doing.
        $synthetic = \Illuminate\Http\Request::create(config('app.url', 'http://localhost'));
        app()->instance('request', $synthetic);

        $this->assertTrue(app()->bound('request'),
            'premise: this is the state SetRequestForConsole leaves an Artisan command in.');
        $this->assertFalse(\App\Support\Webhooks\ForeignOrderWebhookSuppression::isArmed(),
            'A SYNTHETIC CONSOLE REQUEST ARMED THE SUPPRESSION. The answer must come from the '
            . 'empty attribute bag, which is the only reason a queue worker is safe -- `request` '
            . 'IS bound there.');
    }

    /**
     * THE PLATFORM OPERATOR IS NOT EXEMPT FROM THE EGRESS RULE, AND THE FIRST ROUND MADE THEM SO.
     *
     * `ModuleOrderMutationGuard::handle()` short-circuits for a `super admin` before any ownership
     * limb — right for *may this principal act*, wrong for *is this payload the destination's to
     * receive*, because the destination is resolved by the vendored handler as
     * `Store::find(getCurrentStore())`: the `webhooks` row of whichever MERCHANT'S store the
     * operator is parked in. So an operator parked in store A, changing an auction order there,
     * posted store B's host order to store A's endpoint. Found by the independent tenancy review of
     * the first round, not by a test; this is that test.
     */
    #[Test]
    public function test_the_platform_operator_does_not_webhook_another_tenants_host_order_either(): void
    {
        [, $callerStore] = $this->makeTenant();
        [, $victimStore] = $this->makeTenant();

        $operator = $this->makePlatformAdmin();
        $operator->current_store = $callerStore->id;
        $operator->save();
        (new \App\Models\User)->flushCache();

        $this->webhookFor((int) $callerStore->id);

        $auctionId = $this->auctionOrderIn($callerStore);
        $victim = $this->hostOrderIn($victimStore, $auctionId);

        $this->assertSame('super admin', strtolower(trim((string) \App\Models\User::find($operator->id)->type)),
            'PREMISE: the acting principal must take the guard\'s operator short-circuit, or this '
            . 'case measures the merchant path the case above already covers.');
        $this->assertSame((int) $victimStore->id, (int) $victim->store_id,
            'PREMISE: and the host row must belong to a store that is not the parked one.');

        $response = $this->actingAs(\App\Models\User::find($operator->id))
            ->postJson('/auction-order-status-change/' . $auctionId, ['delivered' => 'cancel']);

        $this->assertStringNotContainsString(self::VICTIM_EMAIL, $this->payloads(),
            'THE PLATFORM OPERATOR\'S STATUS CHANGE POSTED ANOTHER TENANT\'S CUSTOMER E-MAIL TO A '
            . 'MERCHANT\'S WEBHOOK. The guard\'s operator short-circuit returned before the '
            . 'suppression was armed, so the one principal who may act in every store was the one '
            . 'principal the containment did not cover.');
        $this->assertStringNotContainsString(self::VICTIM_PHONE, $this->payloads(),
            'And the phone with it.');

        $response->assertOk();
    }

    /**
     * THE OPERATOR CONTROL: parked in a store whose host order IS that store's, the webhook still
     * goes. `storeMatches()` carries no operator exemption — it compares
     * `getCurrentStore($user->id)` to the row's `store_id` and nothing else — so the operator is
     * held to the same rule as a merchant, not to a stricter one.
     */
    #[Test]
    public function test_the_control_the_operator_parked_in_a_store_still_gets_that_stores_own_webhook(): void
    {
        [, $callerStore] = $this->makeTenant();

        $operator = $this->makePlatformAdmin();
        $operator->current_store = $callerStore->id;
        $operator->save();
        (new \App\Models\User)->flushCache();

        $this->webhookFor((int) $callerStore->id);

        $auctionId = $this->auctionOrderIn($callerStore);
        $this->hostOrderIn($callerStore, $auctionId);

        $this->actingAs(\App\Models\User::find($operator->id))
            ->postJson('/auction-order-status-change/' . $auctionId, ['delivered' => 'cancel']);

        $this->assertNotSame('', $this->payloads(),
            'THE OPERATOR WAS SUPPRESSED ON A STORE WHOSE HOST ORDER IS ITS OWN. Arming for the '
            . 'operator must follow the same predicate as for a merchant; this case fails if the '
            . 'new limb arms unconditionally.');
    }

    // ------------------------------------------------------------------ fixtures

    /** @return string every captured payload, concatenated, so a substring search covers all of them. */
    private function payloads(): string
    {
        return implode("\n", array_map(
            static fn (array $call): string => is_string($call['payload']) ? $call['payload'] : json_encode($call['payload']),
            $this->sent
        ));
    }

    private function webhookFor(int $storeId): void
    {
        DB::table('webhooks')->insert([
            'module' => 'Status Change',
            'url' => self::HOOK_URL,
            'method' => 'POST',
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * An auction order in one store.
     *
     * `product_json` is an empty array on purpose: `AuctionProductOrder::order_detail()` guards it
     * with `if (! empty($products))`, so this exercises the handler without depending on the
     * single-object shape that S39-3 records as faulting the restock loop. This case is about the
     * webhook, not about `product_return()`.
     */
    private function auctionOrderIn(Store $store): int
    {
        return (int) DB::table('auction_product_orders')->insertGetId([
            'store_id' => $store->id,
            'product_json' => '[]',
            'delivered_status' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * A HOST order forced to a chosen id, with real billing and delivery rows behind it.
     *
     * The id is forced rather than hoped for: two independent sequences collide in production all
     * the time, and a test that waited for them to collide by luck would be a test of SQLite's
     * autoincrement.
     */
    private function hostOrderIn(Store $store, int $id): \App\Models\Order
    {
        $order = $this->makeOrder($store, [
            'product_json' => json_encode([[
                'product_id' => 1, 'name' => 'Thing', 'variant_id' => 0, 'qty' => 1, 'final_price' => 100,
            ]]),
            'product_price' => 100.0,
            'final_price' => 100.0,
        ]);

        DB::table('orders')->where('id', $order->id)->update(['id' => $id]);
        (new \App\Models\Order)->flushCache();

        // CLAUDE.md §1: a raw write leaves Eloquent reads serving the pre-write row, so the id is
        // re-read from the table rather than from the model that was saved.
        $this->seedOrderContactRows($id);

        return \App\Models\Order::withoutGlobalScopes()->findOrFail($id);
    }

    /**
     * The name, address, e-mail and phone `Order::order_detail()` publishes.
     *
     * ONE TABLE, NOT TWO. `order_billing_details` carries both halves — the billing columns plus
     * `delivery_address`, `delivery_city`, `delivery_postcode`, `delivery_country`,
     * `delivery_state` — and `Order::order_detail()` fills BOTH `billing_informations` and
     * `delivery_informations` from that single row, reading the SAME `email` and `telephone` for
     * each. The first form of this fixture wrote to a non-existent `order_delivery_details`; the
     * column names are read off the migration (`telephone`, not `phone`) rather than guessed,
     * because a fixture that writes a column the payload never reads asserts the absence of a
     * string nothing ever wrote — a case that passes for the wrong reason.
     *
     * Written with `DB::table()` against the live schema, and every column it depends on is
     * asserted present first, so a schema change surfaces as a failing premise.
     */
    private function seedOrderContactRows(int $orderId): void
    {
        $this->assertTrue(Schema::hasTable('order_billing_details'),
            '`order_billing_details` is absent; the payload premise cannot be built.');

        foreach (['order_id', 'first_name', 'last_name', 'email', 'telephone', 'address', 'delivery_address'] as $column) {
            $this->assertTrue(Schema::hasColumn('order_billing_details', $column),
                "`order_billing_details.{$column}` is absent, so this fixture would not put the "
                . 'victim\'s details where `Order::order_detail()` reads them.');
        }

        DB::table('order_billing_details')->insert([
            'order_id' => $orderId,
            'first_name' => 'Victim',
            'last_name' => 'Buyer',
            'email' => self::VICTIM_EMAIL,
            'telephone' => self::VICTIM_PHONE,
            'address' => '1 Victim Street',
            'delivery_address' => '1 Victim Street',
            'postcode' => '00000',
            'delivery_postcode' => '00000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The add-on registry row plus a real provider load, or the module's routes do not exist. */
    private function enableAuctionModule(): void
    {
        AddOnManager::updateOrCreate(['module' => 'AuctionProduct'], [
            'name' => 'Auction Product',
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_enable' => 1,
            'package_name' => 'auction-product',
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['AuctionProduct']);
    }

    /**
     * The module tables, which RefreshDatabase does not create.
     *
     * `Artisan::call('migrate', ['--path' => ...])` does NOT work here: `satisfyUpdaterGate()`
     * inserts the name of every on-disk migration into the `migrations` table, so the migrator
     * reads the module's as already run and creates nothing, with exit code 0. The migration
     * objects are invoked directly instead. `ModuleOrderMutationGuardTest` records the same trap;
     * the duplication is deliberate — each fixture asserts the schema it depends on, so the two
     * cannot silently drift apart about it.
     */
    private function migrateAuctionTables(): void
    {
        $files = glob(base_path('packages/workdo/AuctionProduct/src/database/migrations/*.php')) ?: [];

        $this->assertNotEmpty($files,
            'No AuctionProduct migrations on disk; this fixture would build nothing while '
            . 'reporting success.');

        foreach ($files as $file) {
            $migration = require $file;
            $migration->up();
        }

        $this->assertTrue(Schema::hasTable('auction_product_orders'),
            'The auction order table was not built, so every case here would answer from the '
            . 'guard\'s fail-closed limb rather than from the webhook sink.');
        $this->assertTrue(Schema::hasColumn('auction_product_orders', 'store_id'),
            '`auction_product_orders` has no store_id column -- the guard\'s predicate rests on it.');
    }
}
