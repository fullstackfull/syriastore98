<?php

namespace Tests\Feature\Security;

use App\Models\Order;
use App\Models\Store;
use App\Services\SafeRemoteFetch;
use App\Services\SafeWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * P01-B1 / P01-B2 — THE STATUS-CHANGE WEBHOOK SINK IS CHOSEN BY THE ORDER'S STORE, NOT THE
 * CALLER'S.
 * =================================================================================================
 *
 * `P01-B1`'s next action names two things and this is the second: *"fix the webhook sink selection
 * to the order's store"*. `P01-B2`'s gap calls the same thing *"one operator-reachable cross-store
 * webhook disclosure"*.
 *
 * **HALF OF WHAT THOSE ROWS DESCRIBE IS ALREADY FIXED, and saying so is part of the fix.** The
 * in-file comment at the sink still warns about a caller posting *"the victim's id in the body"*,
 * and that half is CLOSED: `order_status_change()` takes `$orderId = $request->route('id')`,
 * calls `$this->authorize('updateStatus', $order)` on **that** order, and then sets
 * `$data['order_id'] = $orderId` — the route id, never the body's. `OrderNote::order_note_data()`
 * records the same correction beside it (P1-ORD-04). So the payload is the AUTHORIZED order.
 *
 * **WHAT REMAINED IS NARROWER AND IS REACHABLE ONLY BY THE PLATFORM OPERATOR.** The sink was
 * `Utility::webhook($module, Store::find(getCurrentStore())->id)` — the CALLER's currently selected
 * store — while the order belongs to `$d_order->store_id`. For a merchant those are the same store
 * and nothing is wrong. For the operator they are not: `OrderPolicy::allow()` short-circuits on
 * `isPlatformAdmin($actor)` **before** `sameStore()`, so an operator legitimately changes any
 * store's order status, and `getCurrentStore()` is whichever store they have selected — CLAUDE.md
 * records it answering the literal `1` when that is empty. So store B's full order detail —
 * customer name, street, city, country, postcode, email, phone, every line item and total — was
 * POSTed to **store A's** configured endpoint.
 *
 * **THE CORRECT VALUE IS NOT A JUDGEMENT CALL, AND THE PRECEDENT IS IN THE SAME CLASS.**
 * `Utility::paymentWebhook()` was given exactly this repair under P1-ORD-01: it takes
 * `$order->store_id` first and falls back to `getCurrentStore()` only when the order carries none.
 * The New Order webhook was fixed and the Status Change one beside it was missed.
 *
 * **WHY THE ASSERTION IS ON THE URL AND NOT ON "A CALL HAPPENED".** Both stores have a webhook row
 * here, so a test that only checked that something was sent would pass against the defect. The
 * captured destination is the whole question.
 */
class StatusChangeWebhookGoesToTheOrdersStoreTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 'https://hooks.example.test/store-a';

    private const STORE_B = 'https://hooks.example.test/store-b';

    /**
     * A status the vocabulary really accepts. `Order::order_status_change()` matches exactly
     * `cancel`, `pickedup`, `shipped`, `return`, `delivered` and (behind the PreOrder module)
     * `pre_order`; anything else returns *"That order status is not recognised."* and the handler
     * never reaches the webhook. The first form of this file posted `On The Way` and read a 302
     * with that message in the session, which is why the CONTROL assertions print the session.
     */
    private const STATUS = 'shipped';

    /** @var list<string> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->sent = [];

        /*
         * CLAUDE.md section 1: `XSS::handle()`'s updater gate sends a `super admin` to
         * `LaravelUpdater::welcome` under `RefreshDatabase`, so the operator case answered a 302
         * to `http://localhost` and nothing reached the handler. Measured here before it was
         * diagnosed, which is why the CONTROL assertion exists at all.
         */
        $this->satisfyUpdaterGate();

        /*
         * `Utility::webhook()` builds its `reference_url` from the `$_SERVER` SUPERGLOBAL
         * (`"https://$_SERVER[HTTP_HOST]$_SERVER[REQUEST_URI]"`), which PHPUnit's request does not
         * populate -- so the handler died with *Undefined array key "HTTP_HOST"* before reaching
         * the sink. A real HTTP request always carries both, so this is a harness detail and not a
         * product defect; it is set here rather than worked around, and restored in tearDown so no
         * other test inherits it. (That a model reads `$_SERVER` directly is a separate smell and
         * is not this file's to change.)
         */
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['REQUEST_URI'] = '/order-status-change';

        /*
         * THE TRANSPORT SEAM, so nothing leaves this container. `SafeWebhook::send()` judges the
         * address first, which is why both fixtures are ordinary public https URLs: a private or
         * loopback address would be refused by P1-SEC-33's own guard and the transport would never
         * be reached, and the test would then pass for the wrong reason.
         */
        /*
         * AND THE ADDRESS HAS TO RESOLVE TO A PUBLIC IP, or P1-SEC-33's own guard refuses it
         * before the transport is reached: the session read *"Order status changed. Webhook call
         * failed."* and nothing was captured. Same fixture shape as `WebhookSafetyTest`.
         */
        SafeRemoteFetch::resolveUsing(fn (string $host): array => match ($host) {
            'hooks.example.test' => ['93.184.216.34'],
            default => [],
        });

        SafeWebhook::transportUsing(function (string $url): string {
            $this->sent[] = $url;

            return '';
        });
    }

    protected function tearDown(): void
    {
        SafeWebhook::transportUsing(null);
        SafeRemoteFetch::resolveUsing(null);

        unset($_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI']);

        parent::tearDown();
    }

    private function webhookFor(int $storeId, string $url): void
    {
        DB::table('webhooks')->insert([
            'module' => 'Status Change',
            'url' => $url,
            'method' => 'POST',
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * An order belonging to one store.
     *
     * `SecurityTestCase::makeOrder()` rather than a hand-built `DB::table()` insert, and the
     * first form of this file WAS the hand-built insert — it died twice on columns `orders` does
     * not have (`delivery_status`, then `name`). The shared helper carries the column set that
     * really exists plus the `currency_code`/`currency_symbol` premise guard, which is exactly
     * the knowledge a per-file fixture re-invents badly.
     */
    private function orderIn(Store $store): Order
    {
        return $this->makeOrder($store, [
            'product_json' => json_encode([[
                'product_id' => 1, 'name' => 'Thing', 'variant_id' => 0, 'qty' => 1, 'final_price' => 100,
            ]]),
            'product_price' => 100.0,
            'final_price' => 100.0,
        ]);
    }

    #[Test]
    public function test_an_operator_changing_another_stores_order_does_not_post_it_to_their_own_stores_webhook(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $this->assertNotSame($storeA->id, $storeB->id, 'premise: two distinct stores.');

        $this->webhookFor((int) $storeA->id, self::STORE_A);
        $this->webhookFor((int) $storeB->id, self::STORE_B);

        $order = $this->orderIn($storeB);

        /*
         * THE OPERATOR IS THE ONLY PRINCIPAL THAT REACHES THIS. `OrderPolicy::allow()` returns
         * true on `isPlatformAdmin()` before it ever compares stores, so this is a legitimate
         * action on another store's order -- which is exactly why the SINK has to be chosen from
         * the order and not from the actor.
         */
        $operator = $this->makePlatformAdmin();
        $operator->current_store = $storeA->id;
        $operator->save();
        $operator->flushCache();

        $response = $this->actingAs($operator->fresh())
            ->post('/order-status-change/' . $order->id, ['delivered' => self::STATUS]);

        /* PREMISES. A refusal, a 404 or a 500 would satisfy every absence assertion below. */
        $this->assertNotSame(404, $response->status(), 'premise: the route exists.');
        $this->assertNotSame(500, $response->status(), 'premise: the handler did not throw.');

        $this->assertNotSame([], $this->sent,
            'CONTROL: a webhook really fired. If nothing was sent, the absence assertion below is '
            . 'satisfied by the handler never reaching the sink, which proves nothing. Status: '
            . $response->status() . ' -> ' . ($response->headers->get('Location') ?? '(no redirect)')
            . ' session: ' . json_encode($response->getSession()?->all() ?? []));

        $this->assertSame([self::STORE_B], $this->sent, sprintf(
            "The status-change webhook went to the wrong store's endpoint.\n  sent to: %s\n"
            . "  the order belongs to store %d, whose endpoint is %s\n"
            . 'An operator with another store selected had store %d\'s full order detail -- name, '
            . 'address, email, phone, line items and totals -- POSTed to a different tenant\'s '
            . 'configured URL. The sink must come from the ORDER, as '
            . '`Utility::paymentWebhook()` already does for New Order (P1-ORD-01).',
            json_encode($this->sent),
            $storeB->id,
            self::STORE_B,
            $storeB->id
        ));
    }

    /**
     * THE ORDINARY CASE MUST NOT CHANGE, which is the half that makes the fix safe to make. A
     * merchant acting on their own order still reaches their own webhook, and the two stores'
     * endpoints being distinct is what gives this case teeth.
     */
    #[Test]
    public function test_a_merchant_acting_on_their_own_order_still_reaches_their_own_webhook(): void
    {
        [$merchant, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $this->webhookFor((int) $storeA->id, self::STORE_A);
        $this->webhookFor((int) $storeB->id, self::STORE_B);

        $order = $this->orderIn($storeA);

        $permission = \App\Models\Permission::firstOrCreate(
            ['name' => 'Manage Order'],
            ['display_name' => 'Manage Order'],
        );

        /* Laratrust, not spatie: `permissions_as_gates` is false, so a Gate grant is invisible to
           `isAbleTo()` and the policy's second limb would refuse. */
        $role = \App\Models\Role::forceCreate([
            'name' => 'own-order-manager-' . $merchant->id,
            'display_name' => 'Own Order Manager',
            'guard_name' => 'web',
            'created_by' => $merchant->creatorId(),
            'store_id' => $storeA->id,
        ]);
        $role->givePermission($permission);
        $merchant->addRole($role);
        $merchant->flushCache();

        $response = $this->actingAs(\App\Models\User::findOrFail($merchant->id))
            ->post('/order-status-change/' . $order->id, ['delivered' => self::STATUS]);

        $this->assertNotSame(500, $response->status(), 'premise: the handler did not throw.');

        $this->assertNotSame([], $this->sent,
            'CONTROL: the merchant path reached the sink at all. Status ' . $response->status()
            . ' -> ' . ($response->headers->get('Location') ?? '(no redirect)'));

        $this->assertSame([self::STORE_A], $this->sent,
            'A merchant acting on their own order must still reach their own endpoint; this is '
            . 'the regression half of the sink change.');
    }
}
