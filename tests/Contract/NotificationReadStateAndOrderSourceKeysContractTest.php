<?php

namespace Tests\Contract;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderNote;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P02-K12` / `P02-K8` — FOUR ADDITIVE KEYS THE SHIPPED FLUTTER ADMIN APP NOW READS.
 * =================================================================================================
 *
 * The client halves are already built and waiting, so until these land the app renders NOTHING for
 * them — no chip, no author line, no placeholder word, and a notification badge derived from a
 * device-local subtraction instead of a real count. The four, each on a response that already
 * existed:
 *
 *     GET  api/admin/notification      `unread_count`   top level, beside `count`
 *     GET  api/admin/vieworder         `order_source`   top level
 *     GET  api/admin/vieworder         `author_name`    on every `notes` row
 *     GET  api/admin/customer/orders   `order_source`   on every order row
 *     GET  api/admin/Top_orders        `order_source`   on every `data.top_orders` row
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A CONTRACT TEST AND NOT A SOURCE CENSUS
 * -------------------------------------------------------------------------------------------------
 *
 * Every assertion below goes through a real authenticated request to the real route and reads the
 * decoded JSON. A grep for `order_source` in the controller would be satisfied by the docblock that
 * explains the change — the census-reads-prose trap CLAUDE.md records eight instances of — and
 * would say nothing about whether the key survives serialisation. `Top_orders` is the case that
 * proves the point: its handler needs TWO edits, a column in the `select()` and a line in the
 * literal array it maps each row into, and a source census for the column name is satisfied by
 * either one alone while the wire still carries nothing.
 *
 * THIS FILE DOES NOT REPLACE `ShippedClientResponseKeysContractTest`, which reads the key list out
 * of the Flutter repository's own published block and must never have a list written into it. That
 * one asserts *"the keys the app says it reads are still sent"*; this one asserts *"the keys THIS
 * CHANGE added are sent, and with the right values"*, which is a claim about this repository's own
 * decision and belongs here. The published block in `StoreSyria_app98` grows in the Flutter lane's
 * own commit, and the committed artifact is regenerated when that lands — a cross-repo step, not
 * something this file can do or should imitate.
 *
 * -------------------------------------------------------------------------------------------------
 * ADDITIVE MEANS TWO THINGS AND BOTH ARE ASSERTED
 * -------------------------------------------------------------------------------------------------
 *
 *  1. NO EXISTING KEY MOVES. `test_not_one_long_standing_key_of_the_detail_payload_is_lost()` names
 *     the keys shipped clients already decode and requires every one of them; and the key SET is
 *     compared between an order that carries a source and one that does not, so the new key cannot
 *     be conditionally present — a typed Dart model whose field appears on some rows and not others
 *     is the failure that cannot be redeployed alongside the server.
 *  2. AN ABSENCE STAYS AN ABSENCE. `Order` declares no `SOURCE_UNKNOWN` deliberately: NULL means
 *     the order predates the column, and naming that absence would present a thing nobody
 *     established as a thing somebody recorded. Likewise `author_name` is null — never `""` —
 *     when it cannot be resolved, because the client renders an empty string as a dangling "by".
 *
 * AND `Order::order_detail()` MUST NOT LEARN THE KEY. That method also builds the STOREFRONT's
 * `api/{slug}/order-detail` payload and the merchant web order screen, so `order_source` is added
 * in each admin HANDLER instead. {@see test_the_shared_order_detail_builder_still_does_not_carry_the_key()}
 * is what stops a later "simplification" from moving one line into it and widening a shopper's
 * response by accident.
 */
class NotificationReadStateAndOrderSourceKeysContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    /*
    |--------------------------------------------------------------------------
    | `GET api/admin/notification` — `unread_count`
    |--------------------------------------------------------------------------
    */

    /**
     * `unread_count` IS THE UNREAD FIGURE AND `count` IS STILL THE TOTAL.
     *
     * The two must differ in the fixture or the case cannot tell them apart — the trap CLAUDE.md
     * records as *the test cannot tell the two readings apart*. Three rows, one already read: the
     * total is 3 and the unread figure is 2, so a handler that answered the total under the new
     * name fails here.
     */
    #[Test]
    public function test_the_notification_list_carries_the_real_unread_count_beside_the_total(): void
    {
        [$merchant, $store] = $this->permittedTenant();

        $read = $this->notificationIn($store);
        $this->notificationIn($store);
        $this->notificationIn($store);

        DB::table('store_notifications')->where('id', $read->id)->update(['is_read' => true]);

        $body = $this->getJsonAs($merchant, '/api/admin/notification');

        $this->assertArrayHasKey('unread_count', $body,
            'the app has no authoritative unread figure, so its badge stays a device-local '
            . 'subtraction that a second device can never agree with');

        $this->assertSame(2, $body['unread_count']);

        /* `count` KEEPS ITS MEANING, which is the compatibility half: the shipped app subtracts a
           stored previous total from it, so narrowing it would change that arithmetic inside an
           installed binary rather than add to it. */
        $this->assertSame(3, $body['count'], 'the TOTAL changed meaning, which breaks the badge '
            . 'arithmetic in the shipped release');

        /* The key is TOP LEVEL, beside `count` — `data` is the paginator. */
        $this->assertArrayHasKey('data', $body);
        $this->assertIsArray($body['data']);
    }

    /**
     * AND IT IS THE PERMITTED SET, not the table: the same predicate as the list and the total.
     *
     * A principal who may read `metric_threshold_breached` and not `order_created` must not be told
     * how many order notifications are unread — the figure would leak the existence of rows the
     * type gate withholds, and the badge would never reach zero however much they read.
     */
    #[Test]
    public function test_the_unread_count_is_scoped_to_the_types_the_caller_may_read(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission(User::findOrFail($merchant->id), 'Manage Reports');
        $merchant = User::findOrFail($merchant->id);

        $this->notificationIn($store, 'order_created');
        $this->notificationIn($store, 'order_created');
        $this->notificationIn($store, 'metric_threshold_breached');

        $body = $this->getJsonAs($merchant, '/api/admin/notification');

        $this->assertSame(1, $body['unread_count'],
            'the unread figure counted notification types this caller may not read');
        $this->assertSame(1, $body['count'],
            'the premise: the TOTAL is also the permitted set, so the figure above is the '
            . 'is_read predicate and not an accident of the type gate');
    }

    /*
    |--------------------------------------------------------------------------
    | `GET api/admin/vieworder` — `order_source` and `notes[].author_name`
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_the_order_detail_carries_the_creating_path(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, ['order_source' => Order::SOURCE_CHAT]);

        $detail = $this->viewOrder($merchant, $store, $order);

        $this->assertArrayHasKey('order_source', $detail,
            'the order detail screen has no creating path, so the chip the app already draws on '
            . 'the LIST card disappears when the merchant opens the same order');

        $this->assertSame(Order::SOURCE_CHAT, $detail['order_source'],
            'the value is not the column — a chip naming the wrong channel is worse than none');
    }

    /**
     * AN ORDER OLDER THAN THE COLUMN CARRIES NULL, AND THE KEY IS STILL THERE.
     *
     * Two assertions in one case because they are one fact: present always, invented never.
     * `Order`'s own docblock is explicit that there is deliberately no `SOURCE_UNKNOWN`.
     */
    #[Test]
    public function test_an_order_with_no_recorded_source_answers_null_and_not_a_word(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $legacy = $this->orderIn($store);

        DB::table('orders')->where('id', $legacy->id)->update(['order_source' => null]);

        $detail = $this->viewOrder($merchant, $store, $legacy);

        $this->assertArrayHasKey('order_source', $detail,
            'the key is conditionally present, so a typed client model sees a field that exists '
            . 'on some orders and not others');
        $this->assertNull($detail['order_source'],
            'an unrecorded provenance was given a name, which presents an absence as a record');
    }

    #[Test]
    public function test_every_note_on_the_order_detail_carries_its_resolved_author(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store);

        $staff = $this->makeStaff($merchant, ['current_store' => $store->id, 'name' => 'Lina Haddad']);

        $this->noteOn($order, $store, ['created_by' => $staff->id, 'notes' => 'written by staff']);

        $notes = $this->viewOrder($merchant, $store, $order)['notes'];

        $this->assertCount(1, $notes, 'premise: the note fixture did not land');
        $this->assertArrayHasKey('author_name', $notes[0],
            'the app cannot attribute a note at all, and the only attribution it could compute '
            . 'client-side is the name of whoever is READING the screen');
        $this->assertSame('Lina Haddad', $notes[0]['author_name']);
    }

    /**
     * AN UNRESOLVABLE AUTHOR IS NULL AND NEVER `""`.
     *
     * Three of the documented absences, driven: no `created_by` at all (every note written before
     * the column existed), a `created_by` naming a user who no longer exists, and an author whose
     * name is blank. The client treats `""` as null too, so neither side can render "by" with
     * nothing after it — but the server must not be the one relying on that.
     */
    #[Test]
    public function test_a_note_whose_author_cannot_be_resolved_carries_null_rather_than_an_empty_string(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store);

        $this->noteOn($order, $store, ['created_by' => null, 'notes' => 'legacy note']);

        $gone = $this->makeStaff($merchant, ['current_store' => $store->id]);
        $goneId = $gone->id;
        $this->noteOn($order, $store, ['created_by' => $goneId, 'notes' => 'author deleted']);
        DB::table('users')->where('id', $goneId)->delete();

        $blank = $this->makeStaff($merchant, ['current_store' => $store->id]);
        DB::table('users')->where('id', $blank->id)->update(['name' => '   ']);
        $this->noteOn($order, $store, ['created_by' => $blank->id, 'notes' => 'blank name']);

        $notes = $this->viewOrder($merchant, $store, $order)['notes'];

        $this->assertCount(3, $notes, 'premise: the three note fixtures did not all land');

        foreach ($notes as $note) {
            $this->assertArrayHasKey('author_name', $note);
            $this->assertNull($note['author_name'], sprintf(
                'the note "%s" carries %s where an absence was required',
                (string) $note['note'],
                var_export($note['author_name'], true)
            ));
        }
    }

    /**
     * A NOTE IS NOT ATTRIBUTED TO THE PERSON READING THE PAGE, which is the defect the web removed
     * and the one the client could not avoid on its own.
     *
     * The viewer is the AUTHENTICATED principal, so a note with no author stays unattributed even
     * though somebody with a name is looking at it.
     */
    #[Test]
    public function test_a_note_is_not_attributed_to_the_merchant_reading_the_order(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        DB::table('users')->where('id', $merchant->id)->update(['name' => 'The Reader']);
        $merchant = User::findOrFail($merchant->id);

        $order = $this->orderIn($store);
        $this->noteOn($order, $store, ['created_by' => null, 'notes' => 'nobody wrote this']);

        $notes = $this->viewOrder($merchant, $store, $order)['notes'];

        $this->assertNotSame('The Reader', $notes[0]['author_name'],
            'the note was attributed to whoever opened the screen');
        $this->assertNull($notes[0]['author_name']);
    }

    /*
    |--------------------------------------------------------------------------
    | `GET api/admin/customer/orders` — `order_source` per row
    |--------------------------------------------------------------------------
    */

    /**
     * ONE DECISION, TWO HANDLERS — and this case is why it could not be one line.
     *
     * These rows are built from `Order::order_detail()` as well, and that method deliberately does
     * not carry the key, so each handler adds it to its own payload. If somebody "deduplicates"
     * the two lines into the shared builder, {@see
     * test_the_shared_order_detail_builder_still_does_not_carry_the_key()} goes red and says why.
     */
    #[Test]
    public function test_each_row_of_a_customers_order_history_carries_the_creating_path(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $this->grantPermission(User::findOrFail($merchant->id), 'Manage Customer');
        $merchant = User::findOrFail($merchant->id);

        $customer = $this->customerIn($store);
        $this->orderIn($store, [
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'order_source' => Order::SOURCE_POS,
        ]);

        $body = $this->getJsonAs(
            $merchant,
            '/api/admin/customer/orders?store_id=' . $store->id . '&id=' . $customer->id
        );

        $rows = $body['data']['orders'];

        $this->assertCount(1, $rows, 'premise: the order fixture is not in this customer\'s history');
        $this->assertArrayHasKey('order_source', $rows[0]);
        $this->assertSame(Order::SOURCE_POS, $rows[0]['order_source']);
    }

    /*
    |--------------------------------------------------------------------------
    | `GET api/admin/Top_orders` — the one that needed two edits
    |--------------------------------------------------------------------------
    */

    /**
     * BOTH HALVES, OR THE WIRE CARRIES NOTHING.
     *
     * The handler has an explicit `select()` AND maps each row into a literal array. Adding the
     * column to the projection alone changes nothing a client can see; adding the mapped line
     * alone answers null for every order, because the model was hydrated without the column. So
     * this case asserts the VALUE and not the key's presence — the key would be present, holding
     * null, with half the change in place.
     */
    #[Test]
    public function test_each_top_order_row_carries_the_creating_path(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $this->orderIn($store, ['order_source' => Order::SOURCE_STOREFRONT, 'final_price' => 900]);

        $body = $this->getJsonAs($merchant, '/api/admin/Top_orders?store_id=' . $store->id);

        $rows = $body['data']['top_orders'];

        $this->assertCount(1, $rows, 'premise: the order fixture is not in the top-orders list');
        $this->assertArrayHasKey('order_source', $rows[0],
            'the mapped array has no `order_source` line, so a column added to the `select()` '
            . 'reaches nothing');
        $this->assertSame(Order::SOURCE_STOREFRONT, $rows[0]['order_source'],
            'the row carries the key and not the value, which is what a projection that omits the '
            . 'column looks like from here');
    }

    /*
    |--------------------------------------------------------------------------
    | Additive: nothing moved, nothing widened, and no path answers 401
    |--------------------------------------------------------------------------
    */

    /**
     * THE KEYS SHIPPED CLIENTS ALREADY DECODE ARE ALL STILL THERE.
     *
     * Named rather than hashed, so a failure says which one left. This is deliberately not the
     * WHOLE key list: other lanes add keys to this payload legitimately and a frozen list would
     * fail for them, which trains readers to edit the list instead of reading the failure.
     */
    #[Test]
    public function test_not_one_long_standing_key_of_the_detail_payload_is_lost(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, ['order_source' => Order::SOURCE_MANUAL]);
        $this->noteOn($order, $store, ['created_by' => null, 'notes' => 'a note']);

        $detail = $this->viewOrder($merchant, $store, $order);

        foreach ([
            'id', 'store_id', 'is_guest', 'order_id', 'order_status', 'order_status_text',
            'payment_status', 'product', 'final_price', 'notes', 'currency_code',
            'currency_symbol', 'fulfilment_stage', 'cod_collection_state', 'shipment_fulfilment',
            'return_window_state',
        ] as $key) {
            $this->assertArrayHasKey($key, $detail, '`' . $key . '` left the order-detail payload, '
                . 'and a typed Dart model whose field is suddenly absent fails to decode');
        }

        foreach (['id', 'order_id', 'customer_id', 'note', 'note_type', 'status', 'created_at',
            'updated_at'] as $key) {
            $this->assertArrayHasKey($key, $detail['notes'][0],
                '`' . $key . '` left the notes rows');
        }
    }

    /**
     * THE NEW KEY IS UNCONDITIONAL — the key SET is identical for an order with a source and one
     * without.
     *
     * The shape `Ord008StagedOrderIsUnchangedForOldClientsContractTest` established on this
     * endpoint, for its reason: a key that appears only when a column is populated is a field a
     * typed client model sees on some rows and not others.
     */
    #[Test]
    public function test_the_key_set_does_not_depend_on_whether_a_source_was_recorded(): void
    {
        [$merchant, $store] = $this->permittedTenant();

        $withSource = $this->orderIn($store, ['order_source' => Order::SOURCE_PHONE]);
        $withNone = $this->orderIn($store);
        DB::table('orders')->where('id', $withNone->id)->update(['order_source' => null]);

        $a = array_keys($this->viewOrder($merchant, $store, $withSource));
        $b = array_keys($this->viewOrder($merchant, $store, $withNone));

        sort($a);
        sort($b);

        $this->assertSame($a, $b, 'the order-detail key set depends on whether `order_source` is '
            . 'populated: ' . json_encode(array_values(array_diff($a, $b))) . ' / '
            . json_encode(array_values(array_diff($b, $a))));
    }

    /**
     * THE SHARED BUILDER STILL DOES NOT CARRY THE KEY, which is what keeps this additive to the
     * ADMIN API alone.
     *
     * `Order::order_detail()` builds the array `api/admin/vieworder` returns, the array the
     * STOREFRONT's `api/{slug}/order-detail` returns, and the array the merchant web order screen
     * renders. The two admin handlers add `order_source` to their OWN payloads for exactly that
     * reason; moving either line into this method would put the key on a shopper's response, which
     * is a different compatibility question and nobody's decision to take by refactoring.
     */
    #[Test]
    public function test_the_shared_order_detail_builder_still_does_not_carry_the_key(): void
    {
        [, $store] = $this->permittedTenant();
        $order = $this->orderIn($store, ['order_source' => Order::SOURCE_MANUAL]);

        $shared = Order::order_detail($order->id);

        $this->assertIsArray($shared);
        $this->assertArrayHasKey('order_status', $shared,
            'premise: the shared builder returned something else entirely, so the absence below '
            . 'is a statement about an error rather than about the key');

        $this->assertArrayNotHasKey('order_source', $shared,
            '`Order::order_detail()` has learned `order_source`, so the STOREFRONT\'s own '
            . 'order-detail response and the merchant web screen now carry it too. That is a '
            . 'wider change than the one that was authorised: add the key in the admin HANDLER, '
            . 'as `Api\DashboardController::ViewOrder()` and `::getCustomerOrdersApi()` do.');

        $this->assertArrayNotHasKey('author_name', $shared,
            '`Order::order_detail()` does not build the notes rows; if it now carries an author, '
            . 'the attribution has reached a surface nobody decided about.');
    }

    /**
     * NOT ONE OF THE FIVE PATHS ANSWERS 401 FOR AN AUTHENTICATED MERCHANT.
     *
     * The shipped app force-clears its session on any 401, so a 401 on a path it calls signs a
     * merchant out mid-task. Driven over all five rather than argued, because four of them are
     * pre-existing handlers this change touched.
     */
    #[Test]
    public function test_no_path_this_change_touches_answers_401_to_a_merchant(): void
    {
        [$merchant, $store] = $this->permittedTenant();
        $this->grantPermission(User::findOrFail($merchant->id), 'Manage Customer');
        $merchant = User::findOrFail($merchant->id);

        $customer = $this->customerIn($store);
        $order = $this->orderIn($store, ['customer_id' => $customer->id, 'is_guest' => 0]);
        $notification = $this->notificationIn($store);

        $gets = [
            '/api/admin/notification',
            '/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id,
            '/api/admin/customer/orders?store_id=' . $store->id . '&id=' . $customer->id,
            '/api/admin/Top_orders?store_id=' . $store->id,
        ];

        foreach ($gets as $uri) {
            $this->assertNotSame(401, $this->asUser($merchant)->getJson($uri)->getStatusCode(),
                $uri . ' answered 401 to a merchant holding a valid token');
        }

        foreach ([
            '/api/admin/notification/mark-as-read' => [
                'store_id' => (string) $store->id, 'notification_id' => $notification->id,
            ],
            '/api/admin/notification/mark-all-as-read' => ['store_id' => (string) $store->id],
        ] as $uri => $payload) {
            $this->assertNotSame(401, $this->asUser($merchant)->postJson($uri, $payload)->getStatusCode(),
                $uri . ' answered 401 to a merchant holding a valid token');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store} */
    private function permittedTenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        /* The permissions the four surfaces gate on, read from the handlers rather than guessed:
           `vieworder` and `Top_orders` take `Manage Order` or `Show Order`, and the notification
           list gates each TYPE on its own name (`Manage Order` for the order types). Laratrust,
           not spatie — a Gate grant would be invisible to `isAbleTo()`. */
        $this->grantPermission(User::findOrFail($merchant->id), 'Manage Order');

        return [User::findOrFail($merchant->id), $store];
    }

    private function notificationIn(Store $store, string $type = 'order_created'): StoreNotification
    {
        return StoreNotification::forceCreate([
            'store_id' => $store->id,
            'type' => $type,
            'title' => 'SS-K12 ' . $type,
            'message' => 'SS-K12 message',
            'is_read' => false,
        ]);
    }

    private function productIn(Store $store): Product
    {
        return Product::forceCreate([
            'name' => 'k8-' . $this->uniqueFixtureRef(),
            'slug' => 'k8-' . $this->uniqueFixtureRef(),
            'product_stock' => 10, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 100, 'sale_price' => 100, 'stock_status' => 'in_stock',
            'status' => 1, 'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function customerIn(Store $store): Customer
    {
        $id = DB::table('customers')->insertGetId([
            'first_name' => 'Key', 'last_name' => 'Shopper',
            'email' => 'k8-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /* `Customer` IS in `scoped_models` and really filters, so a plain `find()` here would
           answer against whichever tenant happens to be resolved rather than against the table. */
        return Customer::withoutGlobalScopes()->findOrFail($id);
    }

    private function orderIn(Store $store, array $attributes = []): Order
    {
        $product = $this->productIn($store);

        return Order::create(array_merge([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'order_date' => now(),
            'customer_id' => 0,
            'is_guest' => 1,
            'product_json' => json_encode([[
                'product_id' => $product->id, 'name' => $product->name,
                'quantity' => 1, 'price' => 100, 'variant_id' => 0,
            ]]),
            'product_id' => (string) $product->id,
            'product_price' => 100, 'coupon_price' => 0, 'delivery_price' => 0,
            'tax_price' => 0, 'final_price' => 100,
            'payment_type' => 'cod', 'payment_status' => 'paid', 'delivered_status' => 0,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ], $attributes));
    }

    private function noteOn(Order $order, Store $store, array $attributes = []): void
    {
        /* Raw, because `OrderNote` IS `Cachable` and IS in `scoped_models`: writing through the
           model here would be fine, but the fixture has no reason to go near either mechanism, and
           the handler's own read is what the case is about. */
        DB::table('order_notes')->insert(array_merge([
            'order_id' => $order->id,
            /* NULL, not 0: `order_notes.customer_id` carries a foreign key to `customers` with
               `ON DELETE CASCADE`, so a 0 is a constraint violation rather than "no customer" --
               measured, and it is what the writers in `OrderController` and this controller
               already do (`!empty(...) ? ... : null`). */
            'customer_id' => null,
            'notes' => 'a note',
            'note_type' => 'private_note',
            'status' => '',
            'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ], $attributes));

        /* The read goes through the cached model, so the write must be visible to it. */
        (new OrderNote)->flushCache();
    }

    /** @return array<string, mixed> */
    private function viewOrder(User $merchant, Store $store, Order $order): array
    {
        $body = $this->getJsonAs(
            $merchant,
            '/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id
        );

        $this->assertSame(1, (int) ($body['status'] ?? 0),
            'vieworder refused, so this case would be comparing a refusal: '
            . (string) ($body['data']['message'] ?? ''));

        return (array) $body['data'];
    }

    /** @return array<string, mixed> */
    private function getJsonAs(User $merchant, string $uri): array
    {
        $response = $this->asUser($merchant)->getJson($uri);

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            '%s did not answer 200, so its payload cannot be compared. Body: %s',
            $uri,
            substr((string) $response->getContent(), 0, 300)
        ));

        return (array) $response->json();
    }

    private function asUser(User $user)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . User::findOrFail($user->id)->createToken('auth_token')->plainTextToken
        );
    }
}
