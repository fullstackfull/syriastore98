<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\MerchantNotificationController;
use App\Models\Customer;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P4-F093` — A SHOPPER ASKS FOR A REFUND AND NOTHING TELLS THE MERCHANT.
 * =================================================================================================
 *
 * A refund request submitted from the storefront writes an `order_refunds` row with
 * `refund_status = 'Processing'` and produces **no merchant signal of any kind**: no
 * `store_notifications` row, no bell entry, no push, no menu badge. A merchant discovers it only by
 * opening the refund list on their own initiative.
 *
 * THE INCONSISTENCY IS INSIDE THE SAME SERVICE, which is what makes this a gap rather than a
 * missing feature: `StoreNotificationService::orderCreated()` notifies on the comparable
 * shopper-initiated event — a shopper does something, the merchant is told — and a refund request
 * is the same shape and more urgent, because it is a claim on money the merchant already has.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * THE FINDING'S OWN REVIEWER CUT IT DOWN, AND THIS FILE IS SCOPED TO WHAT SURVIVED
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Two parts of the original claim did NOT hold, and a third was reclassified. Written down here
 * because the next reader's instinct will be to "finish the job", and two thirds of the job is not
 * this project's to do:
 *
 *   - **The merchant is NOT unsignalled on `Accept`, `Cancel` or `Refunded`.** The merchant is the
 *     actor on those transitions and the refund screen shows the controller's own message as a
 *     toast. Nothing is missing.
 *   - **The contrast the original claim cited was false.** It pointed at an `event(` call in
 *     `Order.php` that is not there, and `OrderPaymentStatus` is registered with **no listeners by
 *     deliberate decision**, so the path it held up as the good example notifies nobody either.
 *   - **The shopper-facing half is a new platform capability, not a defect.** This codebase has no
 *     customer notification channel for ANY order transition — `StoreNotification` is keyed to the
 *     store owner — so telling shoppers about refund outcomes is an owner and product decision.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT THIS DELIBERATELY DOES NOT DO, because `GAP-398` / `J49` is an OPEN OWNER DECISION
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * This changes **no amount, no refund state, no entitlement, no cap, and nothing
 * `RefundIntegrityService` computes.** It adds a row to `store_notifications` and nothing else.
 *
 * AND THE NOTIFICATION CARRIES NO MONEY FIGURE AT ALL, which is a choice and not an oversight.
 * `orderCreated()` carries `final_price`, so carrying the requested subtotal would have matched the
 * local pattern — but what a refund request is *worth* is precisely the question `GAP-398`/`J49`
 * has in front of the owner, and `RefundIntegrityService` is the only thing allowed to answer it.
 * A figure in a bell notification would be a second, un-reviewed answer to a reserved question,
 * read by a merchant as what they owe. The notification carries the order's own reference so the
 * merchant can open the refund screen, where every figure is computed server-side by the reviewed
 * path. {@see test_the_notification_carries_no_money_figure()} asserts that, so a later edit cannot
 * add one without someone reading this paragraph.
 */
class RefundRequestNotifiesMerchantTest extends SecurityTestCase
{
    use RefreshDatabase;

    /*
    |--------------------------------------------------------------------------
    | PREMISES — four ways a refund test in this project has passed for the wrong reason
    |--------------------------------------------------------------------------
    */

    /**
     * THE FEED IS EMPTY BEFORE ANYTHING HAPPENS.
     *
     * Without this, "exactly one row" could be satisfied by a fixture that already wrote one, and
     * "store B has none" by a store that never had any.
     */
    public function test_premise_the_merchant_feed_starts_empty(): void
    {
        [, $store] = $this->tenant();

        $this->assertSame(
            0,
            (int) DB::table('store_notifications')->where('store_id', $store->id)->count(),
            'PREMISE: a fresh store has no notifications, or every count below is measuring a '
            . 'fixture rather than the change.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | THE GAP
    |--------------------------------------------------------------------------
    */

    /**
     * A SHOPPER'S REFUND REQUEST PUTS EXACTLY ONE NOTIFICATION IN THE MERCHANT'S FEED.
     *
     * KEYED ON THE REFUND ROW, NOT ON HTTP 200, and that is this project's rule rather than
     * caution: the storefront path REDIRECTS on success, and refusals elsewhere in this family
     * answer 200 with `status: 0`, so a status assertion would pass for a request that wrote
     * nothing. The premise is that the writer was reached — `refund_status = 'Processing'` —
     * before anything is asserted about the feed.
     *
     * READ RAW, through `DB::table()`. `StoreNotification` is a `Cachable` model and the suite runs
     * with `CACHE_STORE=array`; reading it back through Eloquent in the same test that wrote it has
     * produced three measured false readings in this repository.
     */
    public function test_a_shopper_refund_request_notifies_the_merchant(): void
    {
        [$owner, $store] = $this->tenant();

        /* The four ids must differ before anything is asserted about which one was written. */
        $this->pushTheSequencesApart($store);

        $customer = $this->aCustomerOf($store);
        $order = $this->refundableOrder($store, $customer);

        $this->assertSame(0, (int) DB::table('store_notifications')->where('store_id', $store->id)->count(),
            'PREMISE: nothing in the feed yet.');

        $this->requestARefund($customer, $store, $order);

        $refund = DB::table('order_refunds')->where('order_id', $order->id)->first();

        $this->assertNotNull($refund,
            'PREMISE: the storefront writer was REACHED. The route redirects on success and this '
            . 'family answers 200 with status 0 on a refusal, so a status assertion proves '
            . 'nothing — the refund row is what says the request landed.');
        $this->assertSame('Processing', (string) $refund->refund_status,
            'PREMISE: and it is the shopper-initiated state this finding is about.');

        $rows = DB::table('store_notifications')->where('store_id', $store->id)->get();

        $this->assertCount(1, $rows,
            'A SHOPPER ASKED FOR A REFUND AND NOTHING TOLD THE MERCHANT. `P4-F093`: the request '
            . 'writes an order_refunds row and no store_notifications row, so the merchant finds '
            . 'out by opening the refund list on their own initiative — while '
            . 'StoreNotificationService::orderCreated() notifies on the comparable '
            . 'shopper-initiated event in the same service.');

        $row = $rows->first();

        $this->assertTheIdsAreDistinguishable(
            (int) $owner->id,
            (int) $customer->id,
            (int) $order->id,
            (int) $refund->id
        );

        $this->assertSame('refund_requested', (string) $row->type);
        $this->assertSame((int) $owner->id, (int) $row->user_id,
            'the notification is addressed to the STORE OWNER, which is who StoreNotification is '
            . 'keyed to — the same resolution orderCreated() uses');
        $this->assertSame('order_refund', (string) $row->reference_type);
        $this->assertSame((int) $refund->id, (int) $row->reference_id,
            'and it points at the REFUND, not the order: the merchant has to be able to open the '
            . 'request that was made, and a refund id is what identifies it');
        $this->assertSame(0, (int) $row->is_read, 'it arrives unread, or the bell will not show it');
    }

    /**
     * ONE REQUEST, ONE NOTIFICATION — no second row from the attachment pass.
     *
     * The handler saves the refund, then saves it AGAIN once per uploaded attachment. A
     * notification placed inside that loop, or hung off a model event, would produce one bell entry
     * per file. This drives the attachment path to show it does not.
     */
    public function test_a_refund_request_with_attachments_still_notifies_once(): void
    {
        [, $store] = $this->tenant();
        $customer = $this->aCustomerOf($store);
        $order = $this->refundableOrder($store, $customer);

        /*
         * THREE REAL FILES. The first version of this case sent NONE, so the attachment loop never
         * ran and the mutation that moves the notification INTO that loop survived — the test's
         * own name was the only thing claiming attachments. Three rather than one, because the
         * loop saves the refund once per file: one file cannot tell "once per request" from "once
         * per file".
         */
        /*
         * THE STORE HAS TO ACCEPT ATTACHMENTS, or the handler logs a warning and stores nothing --
         * `RefundPolicy::allows(ATTACHMENT, ...)` reads `order_refund_settings` and defaults to
         * REFUSING. Measured: without this row the premise below failed on an empty
         * `attachments` column, which is the loop not running.
         */
        DB::table('order_refund_settings')->insert([
            'store_id' => $store->id,
            'name' => \App\Services\RefundPolicy::ATTACHMENT,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $files = [
            $this->upload('proof-a.png', $this->png()),
            $this->upload('proof-b.png', $this->png()),
            $this->upload('proof-c.png', $this->png()),
        ];

        $this->requestARefund($customer, $store, $order, $files);

        $refund = DB::table('order_refunds')->where('order_id', $order->id)->first();

        $this->assertNotNull($refund, 'PREMISE: the writer was reached.');

        $this->assertNotEmpty((string) $refund->attachments,
            'PREMISE: the attachment loop RAN — the refund records what was uploaded. Without '
            . 'this, "notified once" is satisfied by a loop that never executed, which is exactly '
            . 'how the mutation that moves the call into it survived.');

        $this->assertSame(
            1,
            (int) DB::table('store_notifications')->where('store_id', $store->id)->count(),
            'one refund request must produce ONE notification. Three files went up; more than one '
            . 'row means it is being written per attachment save or per model event rather than '
            . 'once per request.'
        );
    }

    /**
     * ANOTHER STORE'S MERCHANT IS NOT TOLD, AND THIS IS THE LOAD-BEARING CASE.
     *
     * `StoreNotification` is **NOT** in `config/tenancy.php`'s `scoped_models` — checked, not
     * assumed — so the global scope adds no predicate for it, and `null_tenant => 'open'` means
     * there would be none even if it were registered and no tenant resolved. The `store_id` has to
     * be written at the call site, from the ORDER's store, and nothing else is protecting this.
     */
    public function test_another_stores_merchant_is_not_notified(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $this->assertNotSame((int) $storeA->id, (int) $storeB->id, 'PREMISE: two distinct stores.');

        $customer = $this->aCustomerOf($storeA);
        $order = $this->refundableOrder($storeA, $customer);

        /*
         * THE BODY NAMES STORE B, which is the shape that matters. The first version of this case
         * posted nothing of the sort, so a mutation taking the notification's `store_id` from
         * caller input survived it: with no `store_id` in the body there was nothing for the
         * caller to steer with, and store B stayed empty either way. CLAUDE.md records that a
         * predicate built from caller-supplied input is not a tenant check and has produced four
         * separate defects — so the caller is given exactly that input, and the row must still
         * land in store A.
         */
        $this->requestARefund($customer, $storeA, $order, [], ['store_id' => $storeB->id]);

        $this->assertNotNull(DB::table('order_refunds')->where('order_id', $order->id)->first(),
            'PREMISE: the writer was reached.');

        $this->assertSame(
            0,
            (int) DB::table('store_notifications')->where('store_id', $storeB->id)->count(),
            'STORE B WAS TOLD ABOUT STORE A\'S REFUND REQUEST, and the request body asked for it. StoreNotification carries no '
            . 'global scope, so the store_id must come from the ORDER at the call site. A '
            . 'predicate built from anything the caller supplied would not be a tenant check at '
            . 'all — that pattern has produced four separate defects in this codebase.'
        );

        $this->assertSame(
            1,
            (int) DB::table('store_notifications')->where('store_id', $storeA->id)->count(),
            'and store A -- the order\'s own store -- DID get it. Without this half, "store B has '
            . 'none" is satisfied by a notification that was never written at all.'
        );
    }

    /**
     * THE TYPE NAMES A PERMISSION, OR THE MERCHANT NEVER SEES IT.
     *
     * `MerchantNotificationController::TYPE_PERMISSIONS` gates what the bell and
     * `Api\DashboardController` will render. An unregistered type is **silently dropped by both**,
     * so a notification could be written on every refund request and seen by nobody — which is the
     * same outcome as the gap, with more code.
     *
     * The existing ratchet `MerchantNotificationAuthorizationTest::
     * test_every_type_the_service_writes_names_a_permission` catches a missing entry by scanning
     * the service. This asserts the PAIRING, which that one cannot: the permission has to be the
     * refund one. `Manage Order` would let staff who may not act on refunds read a claim against
     * the merchant's money.
     */
    public function test_the_notification_type_is_gated_on_the_refund_permission(): void
    {
        $this->assertArrayHasKey('refund_requested', MerchantNotificationController::TYPE_PERMISSIONS,
            'an unregistered type is dropped by the web bell AND by the API feed, so a '
            . 'notification written on every refund request would be seen by nobody');

        $this->assertSame(
            'Manage Order Refund Request',
            MerchantNotificationController::TYPE_PERMISSIONS['refund_requested'],
            'and it is gated on the REFUND permission, not on `Manage Order`: the notification is '
            . 'a claim against the merchant\'s money, so a staff member who may not open the '
            . 'refund list must not read it through the bell. That is the same reasoning '
            . '`payment_needs_attention` records for choosing its own gate.'
        );
    }

    /**
     * THE NOTIFICATION CARRIES NO MONEY FIGURE — a boundary, asserted so it cannot be crossed by
     * accident.
     *
     * `GAP-398` / `J49` is an OPEN OWNER DECISION about what a refund is worth on this very path.
     * `RefundIntegrityService` is the only thing allowed to answer that, and its answers are what
     * the independent reviews looked at. A figure in a bell notification would be a second,
     * un-reviewed answer to a reserved question — and a merchant would read it as what they owe.
     *
     * So the row names the order and the refund, and no amount. `orderCreated()` does carry
     * `final_price`, so this is a deliberate DEPARTURE from the local pattern rather than an
     * omission, and the reason is that an order total is a settled fact while a requested refund
     * amount is the open question.
     */
    public function test_the_notification_carries_no_money_figure(): void
    {
        [, $store] = $this->tenant();
        $customer = $this->aCustomerOf($store);
        $order = $this->refundableOrder($store, $customer);

        $this->requestARefund($customer, $store, $order);

        $row = DB::table('store_notifications')->where('store_id', $store->id)->first();

        $this->assertNotNull($row, 'PREMISE: a notification was written.');

        $payload = (array) json_decode((string) $row->data, true);

        foreach (['product_refund_price', 'refund_amount', 'final_price', 'amount', 'product_price'] as $money) {
            $this->assertArrayNotHasKey($money, $payload,
                'THE NOTIFICATION CARRIES A MONEY FIGURE (' . $money . '). What a refund request '
                . 'is worth is the open owner decision GAP-398 / J49, answered only by '
                . 'RefundIntegrityService on the reviewed path. A figure here is a second answer '
                . 'to a reserved question, and the merchant reads it as what they owe. Link to '
                . 'the refund screen instead, where the figures are computed server-side.');
        }

        /* The other direction: it must still identify the request, or "no money" is satisfied by
           an empty payload that tells the merchant nothing. */
        $this->assertArrayHasKey('refund_id', $payload);
        $this->assertArrayHasKey('order_id', $payload);
        $this->assertSame(
            (string) $order->product_order_id,
            (string) ($payload['product_order_id'] ?? ''),
            'and it names the order the way the merchant sees it, which is how they find it'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: \App\Models\User, 1: Store} */
    private function tenant(): array
    {
        [$owner, $store] = $this->makeTenant();

        /*
         * `getStoreOwnerId()` resolves the recipient from `Store.created_by`, so the fixture has to
         * be a tenant whose store really records its owner — which `makeTenant()` provides. The
         * premise is asserted rather than assumed because a notification addressed to a null user
         * would still be a row, and the count assertions would pass.
         */
        $this->assertSame((int) $owner->id, (int) $store->created_by,
            'PREMISE: the store records this owner, or the recipient resolution is measuring '
            . 'something else.');

        return [$owner, $store];
    }

    /**
     * MAKE THE IDS DIFFER, AND ASSERT THAT THEY DO.
     *
     * TWO MUTATIONS SURVIVED FOR WANT OF THIS, and both were addressing defects: writing
     * `user_id` from the SHOPPER rather than the store owner, and `reference_id` from the ORDER
     * rather than the refund. Both passed because the fixture's autoincrements collided — a fresh
     * `users` row, a fresh `customers` row, a fresh `orders` row and a fresh `order_refunds` row
     * are all id 1 or 2 in a `RefreshDatabase` database, so `$owner->id`, `$customer->id`,
     * `$order->id` and `$refund->id` were the SAME NUMBER and every assertion held whichever one
     * the code used.
     *
     * That is a false pass of exactly the kind this project keeps recording, and it cannot be
     * fixed by a better assertion — the numbers have to diverge. Each table's sequence is pushed
     * on by a throwaway row, and {@see assertTheIdsAreDistinguishable()} refuses to proceed if
     * they ever line up again.
     */
    private function pushTheSequencesApart(Store $store): void
    {
        /* `customers` gets two extra rows, `orders` four, `order_refunds` six, so no two of the
           four ids below can coincide by accident. */
        for ($i = 0; $i < 2; $i++) {
            $this->aCustomerOf($store);
        }

        $spacerOrder = null;

        for ($i = 0; $i < 4; $i++) {
            $spacerOrder = DB::table('orders')->insertGetId([
                'product_order_id' => 'SPACER-' . uniqid(),
                'store_id' => $store->id,
                'customer_id' => 0,
                'final_price' => 1,
                'product_json' => json_encode([]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        /* `order_refunds.order_id` carries a FOREIGN KEY -- measured, by the insert failing -- so
           the spacers hang off a real spacer order rather than id 0. */
        for ($i = 0; $i < 6; $i++) {
            DB::table('order_refunds')->insert([
                'order_id' => $spacerOrder,
                'store_id' => $store->id,
                'refund_status' => 'Cancel',
                'refund_reason' => 'spacer',
                'product_refund_id' => json_encode([]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * No two of the four ids this file asserts on may be equal, or the assertions cannot tell the
     * code's choice from any other.
     */
    private function assertTheIdsAreDistinguishable(int $ownerId, int $customerId, int $orderId, int $refundId): void
    {
        $ids = ['owner' => $ownerId, 'customer' => $customerId, 'order' => $orderId, 'refund' => $refundId];

        $this->assertCount(4, array_unique($ids),
            'PREMISE: these four ids must all DIFFER, or an assertion on user_id or reference_id '
            . 'passes whichever of them the code wrote — which is how two addressing mutations '
            . 'survived this file\'s first run. Ids: ' . json_encode($ids));
    }

    /**
     * A shopper of this store.
     *
     * The same columns `PlatformUploaderDoorsTest::aCustomerOf()` uses — `first_name`/`last_name`
     * rather than a single `name`, plus `mobile`, `status` and `register_type` — because that is
     * the fixture known to reach this door. My first version wrote a `name` column and the insert
     * threw a `QueryException`, which is a fixture failure wearing the costume of the finding.
     */
    private function aCustomerOf(Store $store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Refund',
            'last_name' => 'Shopper',
            'email' => 'refund-' . uniqid() . '@example.test',
            'mobile' => '0900' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id,
            'status' => 1,
            'register_type' => 'email',
        ]);
    }

    /**
     * A delivered order with parseable lines, which is what the storefront writer needs.
     *
     * The same shape `PlatformUploaderDoorsTest` drives this door with — two lines carrying `qty`
     * and `final_price` — because that one is known to reach the writer.
     */
    private function refundableOrder(Store $store, Customer $customer)
    {
        return $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'delivered_status' => 1,
            'product_price' => 500,
            'delivery_price' => 20,
            'tax_price' => 20,
            'coupon_price' => 0,
            'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ]);
    }

    /**
     * The real storefront route, as the shopper's own browser posts it.
     *
     * `$extra` exists so a case can hand the caller the fields an attacker would choose — a
     * `store_id` naming another tenant, for instance. The handler must ignore them.
     *
     * @param  array<int, UploadedFile>  $files
     * @param  array<string, mixed>  $extra
     */
    private function requestARefund(Customer $as, Store $store, $order, array $files = [], array $extra = [])
    {
        $body = array_merge([
            'order_id' => $order->id,
            'product_refund_id' => [501],
            'quantity' => [1, 0],
            'return_price' => ['P', 'P'],
            'product_sub_total' => 100,
            'refund_reason' => 'Other',
            'custom_refund_reason' => 'it arrived damaged',
        ], $extra);

        if ($files !== []) {
            $body['attachments'] = $files;
        }

        return $this->actingAs($as, 'customers')
            ->post('/' . $store->slug . '/order-refund-request/' . $order->id, $body);
    }

    /** @var list<string> temp files to clean up */
    private array $temporary = [];

    private function upload(string $clientName, string $bytes): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ssrf');
        file_put_contents($path, $bytes);
        $this->temporary[] = $path;

        return new UploadedFile($path, $clientName, null, null, true);
    }

    /** The smallest valid PNG, so the uploader's type check passes on real bytes. */
    private function png(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8AAAwAB/AF+8pGpAAAAAElFTkSuQmCC'
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }
}
