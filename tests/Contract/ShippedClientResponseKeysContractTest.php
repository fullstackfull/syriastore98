<?php

namespace Tests\Contract;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderNote;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductLabel;
use App\Models\StoreNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE SERVER MAY NOT STOP SENDING A RESPONSE KEY A SHIPPED CLIENT RENDERS.
 * =================================================================================================
 *
 * The endpoint manifest protects PATHS. This protects the FIELDS on a path, and the gap between the
 * two is not hypothetical — it is a change that has already been written, next door to the one that
 * would break:
 *
 *   `Api\DashboardController::OrderList` paginates whole `Order` models with **no `select()`**, so
 *   `order_source` reaches the shipped app only as a side effect of that. Its sibling `Top_orders`,
 *   in the same controller and serving the same kind of list, **has** an explicit `select()` that
 *   omits the column. So the exact edit that would blank a merchant's order-source chip exists
 *   already, in the same file, written by somebody with no reason to know an installed app reads it.
 *
 * **IF IT HAPPENED, EVERY TEST IN BOTH REPOSITORIES WOULD STAY GREEN.** The Flutter app's tests
 * stub the response, so they never see the server stop sending the key. This repository's tests did
 * not know the app read it. The failure would land on an installed phone, which cannot be told the
 * server changed its mind.
 *
 * -------------------------------------------------------------------------------------------------
 * THE KEYS ARE READ FROM THE FLUTTER REPOSITORY, NEVER WRITTEN DOWN HERE
 * -------------------------------------------------------------------------------------------------
 *
 * **This file contains no list of response keys, and that is load-bearing rather than tidy.** The
 * authority is the Flutter repository's own published block —
 * `test/contract/client-endpoints.json` → `response_keys_read`, verified on its side by
 * `test/contract/response_keys_read_test.dart` — copied verbatim into
 * `tests/Support/ApiContract/manifests/flutter-response-keys-read.json` by
 * `generate-flutter-response-keys-read.php`.
 *
 * A second hand-written list of the same keys would be the duplicated-figure hazard this project
 * keeps hitting — eleven docblocks carrying a stale model-caching figure, a per-phase table stale by
 * 22 requirements — and it would be **worse** here, because the authority lives in a different
 * repository and **no ratchet in this one could ever notice it drifting**. So the only honest shape
 * is to read the published block and tell the reader how to read it again.
 *
 * -------------------------------------------------------------------------------------------------
 * DRIVEN, NOT GREPPED — AND WHAT THIS IS NOT
 * -------------------------------------------------------------------------------------------------
 *
 * Every assertion below goes through a real authenticated request to the real route and reads the
 * decoded JSON. A source census for `order_source` in the controller would be satisfied by the
 * docblock that explains the problem — the census-reads-prose trap CLAUDE.md records eight times —
 * and, worse, would say nothing about whether the key survives serialisation.
 *
 * **IT IS A CHECK, NOT A LICENCE.** If a key is genuinely absent on a surface, this test fails and
 * the failure says so; the answer is to report it, not to add the key to the response.
 *
 * **AND THAT SENTENCE USED TO END *"Adding keys to `vieworder` is already batched for the owner as
 * an API-compatibility decision, and this file must not pre-empt one surface of that decision while
 * the other waits"* — WHICH WENT STALE ON 2026-12-05, WHEN THE OWNER TOOK THE DECISION.**
 * `P04-FL-03` approved ten additive `cod_*` keys on that endpoint, so the batched question is
 * answered and the waiting is over. The RULE is unchanged and still binds: a key absent on a
 * surface is a thing to report, and a new key arrives through an owner decision and a declaration
 * in the Flutter manifest — never through an edit here. {@see \Tests\Contract\CodCollectionStateContractTest}
 * is where those ten are asserted.
 */
class ShippedClientResponseKeysContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const ARTIFACT = __DIR__ . '/../Support/ApiContract/manifests/flutter-response-keys-read.json';

    private const REGENERATE = 'php tests/Support/ApiContract/bin/generate-flutter-response-keys-read.php /path/to/StoreSyria_app98';

    /** @return array<string, mixed> */
    private function artifact(): array
    {
        $this->assertFileExists(self::ARTIFACT,
            'The committed copy of the Flutter repository\'s `response_keys_read` block is '
            . 'missing, so nothing here protects the fields a shipped client renders. Regenerate '
            . 'it: ' . self::REGENERATE);

        $decoded = json_decode((string) file_get_contents(self::ARTIFACT), true);

        $this->assertIsArray($decoded, 'the artifact did not decode');

        return $decoded;
    }

    /** @return array<string, list<string>> endpoint => the keys the client reads on it */
    private function published(): array
    {
        $keys = $this->artifact()['response_keys_read'] ?? null;

        $this->assertIsArray($keys, 'the artifact carries no `response_keys_read` block');
        $this->assertNotSame([], $keys,
            'the artifact\'s `response_keys_read` block is empty, so every assertion below would '
            . 'pass without reading anything. Regenerate it: ' . self::REGENERATE);

        return $keys;
    }

    /**
     * Every key NAME appearing anywhere in a decoded response, at any depth.
     *
     * BY NAME AND AT ANY DEPTH, deliberately. The published block names a key, not a path: the app
     * reads `order_source` on an order row inside a paginated envelope and `ledger` on a customer
     * row inside a list, and pinning the full path here would make this test fail on an envelope
     * change that breaks nothing the app renders. What it must detect is the key going AWAY.
     *
     * @return list<string>
     */
    private static function keyNamesIn(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $names = [];

        foreach ($value as $key => $child) {
            if (is_string($key)) {
                $names[] = $key;
            }

            foreach (self::keyNamesIn($child) as $nested) {
                $names[] = $nested;
            }
        }

        return array_values(array_unique($names));
    }

    private function token(User $merchant): string
    {
        return User::findOrFail($merchant->id)->createToken('auth_token')->plainTextToken;
    }

    /** @return array<string, mixed> */
    private function getJsonAs(User $merchant, string $uri): array
    {
        return $this->jsonAs($merchant, 'GET', $uri);
    }

    /**
     * THE SAME, FOR A ROUTE DECLARED `Route::post`.
     *
     * `dashboard` is the first published endpoint this file drives that is not a GET, and driving
     * it with `getJson()` answers **405 with the session intact** -- which the 200 assertion below
     * would report as "the endpoint did not answer 200" rather than "you used the wrong verb", so
     * the verb is read from `routes/api.php` per surface and not guessed.
     *
     * @return array<string, mixed>
     */
    private function postJsonAs(User $merchant, string $uri): array
    {
        return $this->jsonAs($merchant, 'POST', $uri);
    }

    /**
     * ONE 200 ASSERTION, NOT ONE PER VERB.
     *
     * A second copy of the status check would be the duplicated-figure hazard in miniature: the
     * two would drift, and the POST copy is the one no existing driver exercises, so it is the
     * copy that would rot unnoticed. Both helpers above delegate here.
     *
     * @return array<string, mixed>
     */
    private function jsonAs(User $merchant, string $method, string $uri): array
    {
        $request = $this->withHeader('Authorization', 'Bearer ' . $this->token($merchant));

        $response = $method === 'POST' ? $request->postJson($uri) : $request->getJson($uri);

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            "%s %s did not answer 200, so its payload cannot be compared. Body: %s",
            $method,
            $uri,
            substr((string) $response->getContent(), 0, 300)
        ));

        return (array) $response->json();
    }

    /**
     * THE SLICE OF A RESPONSE THE CLIENT ACTUALLY READS — and the reason this exists is a bite
     * test that SURVIVED.
     *
     * {@see keyNamesIn()} searches by NAME at any depth, which is right for `order_source` and
     * `ledger` and is documented as deliberate: the app reads them on rows inside envelopes whose
     * shape is not the contract. **But a generic key name is then satisfied by the ENVELOPE.**
     * Measured 2026-12-13: dropping `status` from `ProductBrandList`'s explicit
     * `get(['id','name','slug','logo','status','is_popular'])` — the precise edit this whole file
     * exists to catch, on a key the app publishes a dependency on — left this gate GREEN, because
     * `ApiResponser::success()` wraps every payload in `{status, message, data}` and the search
     * found the envelope's own `status`. Three of the ten endpoints publish keys in that class
     * (`id`, `name`, `status` on the two taxonomy lists), so the gate was reporting protection it
     * did not have.
     *
     * So each driver now returns the slice the client reads rather than the whole response. That
     * is ENDPOINT knowledge, which this file is allowed to hold and already does — it builds a
     * fixture and knows a route path per surface. It is not KEY knowledge, which stays in the
     * Flutter repository's published block where it belongs.
     *
     * Every segment is asserted to exist, so a path that goes stale fails loudly here instead of
     * widening the search back out to the envelope and passing.
     *
     * @param  array<string, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private function sliceOf(string $endpoint, array $payload, string ...$path): array
    {
        $slice = $payload;

        foreach ($path as $depth => $segment) {
            $this->assertIsArray($slice, sprintf(
                '`%s`: the payload is not an array at `%s`, so the client-read slice cannot be '
                . 'taken. The whole response would be searched instead, which is how the envelope '
                . 'came to satisfy a row key.',
                $endpoint,
                implode('.', array_slice($path, 0, $depth)) ?: '(root)'
            ));

            $this->assertArrayHasKey($segment, $slice, sprintf(
                '`%s`: the response carries no `%s`, so this file does not know where the rows the '
                . 'shipped client reads now live. Re-measure the payload shape and fix the path; do '
                . 'NOT widen it back to the whole response.',
                $endpoint,
                implode('.', array_slice($path, 0, $depth + 1))
            ));

            $slice = $slice[$segment];
        }

        $this->assertIsArray($slice, $endpoint . ': the client-read slice is not an array');

        return $slice;
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures — one merchant, one store, one order, one customer
    |--------------------------------------------------------------------------
    */

    private function productIn($store): Product
    {
        return Product::forceCreate([
            'name' => 'keys-' . $this->uniqueFixtureRef(),
            'slug' => 'keys-' . $this->uniqueFixtureRef(),
            'product_stock' => 10, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 100, 'sale_price' => 100, 'stock_status' => 'in_stock',
            'status' => 1, 'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function customerIn($store): Customer
    {
        $id = DB::table('customers')->insertGetId([
            'first_name' => 'Keys', 'last_name' => 'Shopper',
            'email' => 'keys-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Customer::withoutGlobalScopes()->findOrFail($id);
    }

    private function orderIn($store, int $customerId = 0, array $lineExtras = []): Order
    {
        $product = $this->productIn($store);

        return Order::create([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'order_date' => now(),
            'customer_id' => $customerId,
            'is_guest' => $customerId === 0 ? 1 : 0,
            'product_json' => json_encode([array_merge([
                'product_id' => $product->id, 'name' => $product->name,
                'quantity' => 1, 'price' => 100, 'variant_id' => 0,
            ], $lineExtras)]),
            'product_id' => (string) $product->id,
            'product_price' => 100, 'coupon_price' => 0, 'delivery_price' => 0,
            'tax_price' => 0, 'final_price' => 100,
            'payment_type' => 'cod', 'payment_status' => 'paid', 'delivered_status' => 0,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    /**
     * A note on an order, so `vieworder` serialises a `notes` row at all.
     *
     * `author_name` IS A KEY OF THE MAPPED NOTE ROW, so an order with no notes carries no such key
     * and the gate would report it missing against a handler that is perfectly correct. The fixture
     * therefore has to put a note there — and it sets a real `created_by`, so the key arrives
     * holding a NAME rather than the null an authorless note gets. Both are the same key to
     * {@see keyNamesIn()}; the name is the stronger premise and costs nothing.
     *
     * `created_by` IS DELIBERATELY UNFILLABLE on `OrderNote` (its own docblock: a system writer or a
     * future caller handed request data must not be able to set an author nobody authenticated), so
     * a raw insert is how a fixture records one — the same reason the sibling contract test inserts
     * raw. `customer_id` is NULL and not 0: the column is a foreign key with `ON DELETE CASCADE`,
     * so a 0 is a constraint violation rather than "no customer".
     */
    private function noteOn(Order $order, $store, User $author): void
    {
        DB::table('order_notes')->insert([
            'order_id' => $order->id,
            'customer_id' => null,
            'notes' => 'keys-' . $this->uniqueFixtureRef(),
            'note_type' => 'private_note',
            'status' => '',
            'store_id' => $store->id,
            'created_by' => $author->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /* `OrderNote` IS `Cachable`, and this write did not go through the model. */
        (new OrderNote)->flushCache();
    }

    /**
     * A bundle document on one order line, shaped the way the server's own reader admits one.
     *
     * `CartBundleSelection::decode()` requires a positive `parent`, a `selection` of positive id to
     * positive quantity, a `kind` of `fixed` or `flexible`, and a `group` of exactly 16 hexadecimal
     * characters — and `OrderBundleLine` in the Flutter app refuses the same shapes, deliberately,
     * so that a document shown on one surface is shown on the other. A fixture carrying an INVALID
     * document would still put the key on the wire (`Order::order_detail()` copies the line's value
     * when `isset()`), so this gate would pass over one — but a premise nobody can read back is
     * worth less than one that round-trips, and the group length is the part a hand-written
     * fixture gets wrong.
     *
     * @return array{bundle: array<string, mixed>}
     */
    private function bundleLineFor(int $parentProductId): array
    {
        return [
            'bundle' => [
                'parent' => $parentProductId,
                'group' => substr(hash('sha256', (string) $parentProductId), 0, 16),
                'kind' => 'fixed',
                'selection' => [(string) $parentProductId => 1],
            ],
        ];
    }

    /**
     * A personalisation on one order line, shaped as `CartCustomisationLine` writes it.
     *
     * `PRICE-003`. Four keys were the pre-surcharge shape and the fifth is the money: the amount
     * is recorded PER UNIT as a 2-decimal string on the answer row and copied onto the basket line,
     * so what the merchant's screen reads is a snapshot of what was quoted rather than whatever the
     * merchant charges today. A fixture that omitted it would still put `customisation` on the wire
     * -- `Order::order_detail()` copies the line's value when `isset()` -- so this gate would pass
     * over an entry with no charge in it, which is precisely the shape an order placed before the
     * column existed has. The charge is therefore part of the premise: the published list says this
     * client reads the key, and PRICE-003 is why losing it costs money rather than an instruction.
     *
     * @return array{customisation: list<array<string, mixed>>}
     */
    private function customisationLineFor(): array
    {
        return [
            \App\Support\Catalogue\CustomisationOrderLine::KEY => [[
                'label' => 'Engraving',
                'type' => 'text',
                'value' => 'keys-' . $this->uniqueFixtureRef(),
                'file_path' => '',
                \App\Support\Catalogue\CustomisationSurcharge::KEY => '7.50',
            ]],
        ];
    }

    private function notificationIn($store, string $type = 'order_created'): StoreNotification
    {
        return StoreNotification::forceCreate([
            'store_id' => $store->id,
            'type' => $type,
            'title' => 'keys-' . $this->uniqueFixtureRef(),
            'message' => 'keys fixture',
            'is_read' => false,
        ]);
    }

    private function brandIn($store): ProductBrand
    {
        return ProductBrand::forceCreate([
            'name' => 'keys-brand-' . $this->uniqueFixtureRef(),
            'slug' => 'keys-brand-' . $this->uniqueFixtureRef(),
            'logo' => 'uploads/' . $store->id . '/brand.png',
            'status' => 1, 'is_popular' => 0,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function labelIn($store): ProductLabel
    {
        return ProductLabel::forceCreate([
            'name' => 'keys-label-' . $this->uniqueFixtureRef(),
            'slug' => 'keys-label-' . $this->uniqueFixtureRef(),
            'status' => 1,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    /**
     * Put the merchant on a real plan, because `indexAllPlan` answers `current_plan: null` without
     * one and the four keys the app reads live INSIDE that object.
     *
     * So the fixture is the premise, not decoration: a merchant with `plan_id` pointing at nothing
     * gets a payload whose shape is correct and whose `plan_status` and `user_subscription` blocks
     * do not exist, and the gate would read that as the server having dropped four keys.
     *
     * Written through Eloquent so the `User` cache is flushed — `getJsonAs()` re-reads the merchant
     * by id to mint its token, and a raw `DB::table('users')->update()` here would leave that read
     * serving the pre-write row for the rest of the test (CLAUDE.md's model-caching trap, measured
     * three times).
     */
    private function planOn(User $merchant): Plan
    {
        $plan = Plan::create([
            'name' => 'Keys ' . $this->uniqueFixtureRef(),
            'price' => 25,
            'duration' => 'Month',
            'max_users' => '3',
            'max_stores' => 2,
            'max_products' => 10,
            'storage_limit' => 100,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ]);

        $merchant->plan_id = $plan->id;
        $merchant->plan_is_active = 1;
        $merchant->save();

        return $plan;
    }

    /**
     * How each published endpoint is driven.
     *
     * NAMING THE ENDPOINTS IS NOT RESTATING THE KEYS. Somebody has to know how to build a usable
     * fixture per surface, and these names are the server's own route paths. The KEYS — which is
     * what would drift — are never written here.
     *
     * **THIS LIST WAS FOUR AND THE PUBLISHED BLOCK WAS TEN, which is the exact failure the sibling
     * coverage case was written to catch and the one it caught.** Six endpoints had been published
     * by the Flutter lane and the artifact in this repository was three weeks stale, so nothing
     * here protected `unread_count`, `brand_id`, `label_id`, the brand and label list rows, or the
     * four subscription keys. The staleness is undetectable from this side by design — the
     * authority is in the other repository — so the regeneration and these six drivers land
     * together.
     *
     * **THE ELEVENTH, `dashboard`, ARRIVED THE OTHER WAY ROUND AND IS THE SHAPE TO COPY.** The
     * Flutter side published `figure_notes` and regenerated the artifact in the same change, so
     * this gate went RED on the next run with a named endpoint and a named fix, before anything
     * had shipped unprotected. That is the whole value of the coverage case: six endpoints went
     * three weeks unprotected because nobody regenerated; the eleventh was unprotected for one
     * test run.
     *
     * @return array<string, callable(User, mixed): array<string, mixed>>
     */
    private function drivers(): array
    {
        return [
            'orderlist' => function (User $merchant, $store): array {
                $this->orderIn($store);

                return $this->sliceOf('orderlist', $this->getJsonAs(
                    $merchant, '/api/admin/orderlist?store_id=' . $store->id
                ), 'data', 'data');
            },
            'vieworder' => function (User $merchant, $store): array {
                /* THREE OF THIS SURFACE'S KEYS ARE PER-ROW AND CONDITIONAL, so a bare order carries
                   none of them and the gate would blame the handler. `author_name` is a key of a
                   mapped `notes` row; `bundle` and `customisation` are keys of an order LINE, set
                   only when the line has one (`Order::order_detail()` is explicit that an
                   unconditional `=> null` would widen every line of every order, including the
                   storefront's). All three fixtures below are therefore part of the premise rather
                   than extra colour.

                   `customisation` JOINED THE PUBLISHED LIST ON 2026-12-16 AND HAD BEEN ON THE WIRE
                   SINCE `PRD-003`, which makes it the first entry this gate gained for a key that
                   was already shipped rather than for a new one. Until then a server-side
                   projection could have dropped it with every test in both repositories green --
                   and `availability`, its sibling in the very same `foreach`, really was dropped
                   that way for the whole life of its feature. `PRICE-003` put a charge inside each
                   entry, so the cost of losing it is now a merchant reading a smaller figure than
                   the customer was billed. */
                $product = $this->productIn($store);
                $order = $this->orderIn($store, 0, array_merge(
                    $this->bundleLineFor((int) $product->id),
                    $this->customisationLineFor()
                ));
                $this->noteOn($order, $store, $merchant);

                return $this->sliceOf('vieworder', $this->getJsonAs(
                    $merchant,
                    '/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id
                ), 'data');
            },
            'Top_orders' => function (User $merchant, $store): array {
                /* The handler's `select()` omits nothing the app reads today, but it IS the
                   explicit projection this whole file was written about: the edit that would blank
                   the order-source chip is one line in that `select()`. An order has to exist for
                   the list to hold a row to read a key off. */
                $this->orderIn($store);

                return $this->sliceOf('Top_orders', $this->getJsonAs(
                    $merchant, '/api/admin/Top_orders?store_id=' . $store->id
                ), 'data', 'top_orders');
            },
            'customerlist' => function (User $merchant, $store): array {
                $this->customerIn($store);

                return $this->sliceOf('customerlist', $this->getJsonAs(
                    $merchant, '/api/admin/customerlist?store_id=' . $store->id
                ), 'data', 'customers');
            },
            'customer/orders' => function (User $merchant, $store): array {
                $customer = $this->customerIn($store);
                $this->orderIn($store, (int) $customer->id);

                /* `id`, NOT `customer_id`: read from the handler
                   (`$request->query('id')`, validated `exists:customers,id,store_id,<store>`),
                   not guessed from the key the payload carries. A wrong param name would make
                   this 422 and the CONTROL assertion would be measuring a validation failure. */
                return $this->sliceOf('customer/orders', $this->getJsonAs(
                    $merchant,
                    '/api/admin/customer/orders?store_id=' . $store->id . '&id=' . $customer->id
                ), 'data');
            },
            'notification' => function (User $merchant, $store): array {
                /* NO `store_id` PARAMETER, and that is the handler's design rather than an
                   omission: `noti()` reads `$user->current_store` and scopes every one of its three
                   figures to it, so a caller cannot name someone else's store. `makeTenant()` sets
                   `current_store`, which is why the fixture store is the one answered about.
                   A row is created because `unread_count` is only worth reading when the scope can
                   resolve something; the key itself is unconditional and top-level. */
                $this->notificationIn($store);

                /* NO PATH: `unread_count` is a TOP-LEVEL key of this response, beside `count`
                   and `status`, so the slice IS the whole payload. Narrowing to `data` here would
                   search the paginator and report the key missing against a correct handler. */
                return $this->sliceOf('notification', $this->getJsonAs($merchant, '/api/admin/notification'));
            },
            'viewproduct' => function (User $merchant, $store): array {
                /* `brand_id` and `label_id` reach the wire through `$Products->toArray()`, so they
                   are present for any product row — which is exactly the shape that makes this
                   worth a gate: a `select()` or an API resource introduced here later would drop
                   them with nothing else failing. */
                $product = $this->productIn($store);

                return $this->sliceOf('viewproduct', $this->getJsonAs(
                    $merchant,
                    '/api/admin/viewproduct?store_id=' . $store->id . '&product_id=' . $product->id
                ), 'data');
            },
            'productbrandlist' => function (User $merchant, $store): array {
                /* The handler's `get(['id','name','slug','logo','status','is_popular'])` is an
                   explicit column list, and the app reads three of those six. An empty table
                   answers `[]`, which carries no keys at all, so the row is the premise. */
                $this->brandIn($store);

                return $this->sliceOf('productbrandlist', $this->getJsonAs(
                    $merchant, '/api/admin/productbrandlist?store_id=' . $store->id
                ), 'data');
            },
            'productlabellist' => function (User $merchant, $store): array {
                $this->labelIn($store);

                return $this->sliceOf('productlabellist', $this->getJsonAs(
                    $merchant, '/api/admin/productlabellist?store_id=' . $store->id
                ), 'data');
            },
            'indexAllPlan' => function (User $merchant, $store): array {
                $this->planOn($merchant);

                /* The merchant is re-read because `planOn()` wrote to the row and this closure's
                   own `$merchant` is the pre-write instance; `getJsonAs()` mints its token from
                   `User::findOrFail()` anyway, but the handler reads `Auth::user()`, which is the
                   token's owner. */
                return $this->sliceOf('indexAllPlan', $this->getJsonAs(
                    User::findOrFail($merchant->id),
                    '/api/admin/indexAllPlan?store_id=' . $store->id
                ), 'data');
            },
            'dashboard' => function (User $merchant, $store): array {
                /* A POST, AND NO `store_id` PARAMETER -- both read from `routes/api.php` and the
                   handler rather than carried over from the ten GETs above. `dashboard` resolves
                   its store from `$user->current_store`, exactly as `notification` does, so a
                   caller cannot name someone else's; `makeTenant()` sets it, and a `current_store`
                   pointing at no row is a 404 this handler answers deliberately.

                   WHAT THE ORDER IS FOR, because without it this driver would be vacuous in a way
                   no assertion here could see: `figure_notes` is assigned UNCONDITIONALLY at the
                   end of the handler, so its mere presence is satisfied by a principal permitted
                   nothing at all -- `forServedFigures()` would describe no figure, the value would
                   be `[]`, and the key would still be on the wire. The row below, with the loop's
                   `Manage Order` grant, makes `sales` and `order` served figures, so the slice
                   carries notes that describe something.

                   THE CONTENT of those notes -- the four fields, and the untouched scalar shape of
                   the figures beside them, which is the half that would CRASH an installed build
                   rather than blank a tile -- is
                   {@see \Tests\Contract\DashboardFigureNotesContractTest}. This file's job on
                   this surface is the same as on the other ten: that the key is still sent. */
                $this->orderIn($store);

                return $this->sliceOf('dashboard', $this->postJsonAs(
                    $merchant, '/api/admin/dashboard'
                ), 'data');
            },
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | The gate
    |--------------------------------------------------------------------------
    */

    /**
     * EVERY PUBLISHED ENDPOINT IS ONE THIS FILE DRIVES — the direction that would otherwise rot in
     * silence.
     *
     * If the Flutter side publishes ONE MORE endpoint, the loop below would simply not visit it
     * and this file would report success over a block it had partly ignored. That is the same
     * failure as a census keyed on spelling: it passes by not looking. So the two sets are
     * compared, and a new endpoint fails here with the instruction to add a driver for it.
     *
     * **NO COUNT IS WRITTEN IN THIS PARAGRAPH, and it used to say "a FIFTH endpoint" against a
     * published block of ten.** A number here is a second copy of something `published()` already
     * answers, with nothing checking it -- the hazard this whole file is shaped around, arriving
     * in the docblock of the case that guards against it.
     */

    /**
     * Why two endpoint sets do not cover each other, or null when they do.
     *
     * A PURE METHOD SO THE COMPARISON ITSELF CAN BE DRIVEN. A mutation weakening the in-line
     * version to a subset check SURVIVED, and not because the test was weak: today the published
     * set and the driven set are equal, so every weaker comparison still holds. An equality
     * assertion over two equal sets cannot be killed from outside. The positive control below
     * feeds a fifth endpoint and requires this method to object, which makes the comparison
     * mutable and therefore worth something.
     *
     * @param  list<string>  $published
     * @param  list<string>  $driven
     */
    private function coverageFailure(array $published, array $driven): ?string
    {
        sort($published);
        sort($driven);

        if ($published === $driven) {
            return null;
        }

        return sprintf(
            "published but not driven: %s; driven but not published: %s",
            json_encode(array_values(array_diff($published, $driven))),
            json_encode(array_values(array_diff($driven, $published)))
        );
    }

    #[Test]
    public function test_every_published_endpoint_has_a_driver_in_this_file(): void
    {
        $published = array_keys($this->published());
        $driven = array_keys($this->drivers());

        sort($published);
        sort($driven);

        $this->assertNull($this->coverageFailure($published, $driven), sprintf(
            "The published `response_keys_read` block and this file's drivers do not cover the "
            . "same endpoints.\n  published but not driven: %s\n  driven but not published: %s\n\n"
            . "An endpoint published and not driven is one whose keys NOTHING here protects, and "
            . "the loop would have reported success without visiting it. Add a driver that builds "
            . "a usable fixture and returns the decoded response. An endpoint driven and no longer "
            . "published means the app stopped reading it: regenerate the artifact (%s) and then "
            . "remove the driver deliberately.",
            json_encode(array_values(array_diff($published, $driven))),
            json_encode(array_values(array_diff($driven, $published))),
            self::REGENERATE
        ));
    }

    /**
     * THE POSITIVE CONTROL FOR THAT COMPARISON: a fifth published endpoint must be objected to.
     *
     * This is the case the survived mutation sent me to write. The scenario it stands in for is
     * real and is the one that would rot in silence — the Flutter side publishes a new key on a
     * new endpoint, nothing here drives it, and this file reports success over a block it had
     * partly ignored.
     */
    #[Test]
    public function test_the_coverage_comparison_objects_to_an_endpoint_nothing_drives(): void
    {
        $driven = array_keys($this->drivers());

        $this->assertNull($this->coverageFailure($driven, $driven),
            'premise: the comparison is satisfied when the two sets agree, so the objection below '
            . 'is caused by the extra endpoint and not by the method refusing everything.');

        $withAFifth = array_merge($driven, ['a-newly-published-endpoint']);

        $failure = $this->coverageFailure($withAFifth, $driven);

        $this->assertNotNull($failure,
            'The coverage comparison admitted a published endpoint that nothing in this file '
            . 'drives, so its keys would be protected by nothing while the suite stayed green.');

        $this->assertStringContainsString('a-newly-published-endpoint', (string) $failure,
            'the objection does not name the endpoint, so a reader cannot act on it');

        /* AND THE OTHER DIRECTION: a driver for an endpoint the app no longer reads is also a
           disagreement, because it means this file is still asserting about a surface the
           published block has dropped. */
        $this->assertNotNull($this->coverageFailure($driven, array_merge($driven, ['stale-driver'])),
            'a driver with no published endpoint behind it was admitted');
    }

    /**
     * AND EVERY PUBLISHED KEY IS REALLY IN THE RESPONSE THE ROUTE ANSWERS.
     *
     * One case over EVERY published endpoint rather than one case each, because each needs the
     * same tenant and the per-endpoint failure message carries the endpoint's name anyway — and
     * because a data-provider cannot build fixtures (it runs before the application boots). The
     * count is deliberately not stated: this sentence read "all four endpoints" against a
     * published block of ten.
     */
    #[Test]
    public function test_every_response_key_the_shipped_client_reads_is_still_sent(): void
    {
        $artifact = $this->artifact();
        $drivers = $this->drivers();

        foreach ($this->published() as $endpoint => $keys) {
            [$merchant, $store] = $this->makeTenant();

            /*
             * THE PERMISSIONS THE SURFACES GATE ON, read from the handlers rather than
             * guessed: `orderlist`, `vieworder` and `Top_orders` take `Manage Order` or
             * `Show Order` (`refuseWithoutPermission` / `MerchantPermissions::allowsAny`);
             * `customerlist` and `customer/orders` take `Manage Customer` (plus `Show Customer` on
             * the latter); `productbrandlist` and `productlabellist` take `Manage Product Brand`
             * and `Manage Product Label` through `callerMayActInStore()`. `notification` gates each
             * TYPE on its own name and the fixture's row is an order type, so `Manage Order` covers
             * it. `viewproduct` and `indexAllPlan` gate on store ownership alone — `Manage Products`
             * is asked there only for `cost_price`, which this app publishes no dependency on.
             * `dashboard` gates each FIGURE on its own name -- `products` on `Manage Products`,
             * `sales` and `order` on `Manage Order`/`Show Order` -- and OMITS rather than zeroes
             * what the caller may not read, so `Manage Order` is what makes its notes describe
             * anything. `Manage Products` is deliberately NOT granted: it would add `cost_price`
             * to `viewproduct` and make the sentence above untrue of this fixture.
             *
             * Without them every request is a **403 with the session intact**, and the CONTROL
             * assertion below would be measuring a refusal rather than a missing field. Measured:
             * the first run of this file read `{"status":0,"message":"Forbidden."}` on the very
             * first endpoint. Laratrust, not spatie -- `grantPermission()` makes the permission
             * row, a role that holds it and the assignment, because `permissions_as_gates` is
             * false and a Gate grant is invisible to `isAbleTo()`.
             */
            foreach ([
                'Manage Order',          // orderlist, vieworder, Top_orders, and the notification types
                'Manage Customer',       // customerlist, customer/orders
                'Manage Product Brand',  // productbrandlist
                'Manage Product Label',  // productlabellist
            ] as $permission) {
                $this->grantPermission(User::findOrFail($merchant->id), $permission);
            }

            $merchant = User::findOrFail($merchant->id);

            $this->assertArrayHasKey($endpoint, $drivers,
                "no driver for `{$endpoint}`; the sibling case names this as the failure to fix");

            $payload = $drivers[$endpoint]($merchant, $store);

            $present = self::keyNamesIn($payload);

            $this->assertNotSame([], $present, sprintf(
                'CONTROL: `%s` answered a payload with no string keys at all, so the assertions '
                . 'below would be measuring an empty response rather than a missing field.',
                $endpoint
            ));

            $missing = array_values(array_diff($keys, $present));

            $this->assertSame([], $missing, sprintf(
                "`/api/admin/%s` no longer sends %s, which the SHIPPED Flutter admin app reads and "
                . "renders.\n\n"
                . "A merchant with that app installed would see a blank tile. Nothing else would "
                . "fail: the app's own tests stub the response and this repository's other tests "
                . "do not know the app reads these fields -- which is why this file exists.\n\n"
                . "THE FIX IS NOT TO ADD THE KEY HERE. If the key was dropped by a `select()` or a "
                . "resource change, that change is the defect. If it was dropped deliberately, it "
                . "is a public API compatibility change and therefore an owner escalation "
                . "(CLAUDE.md section 2) -- and the client cannot be redeployed alongside the "
                . "server.\n\n"
                . "The published block was taken from %s at %s on %s. If the app has since stopped "
                . "reading the key, regenerate: %s",
                $endpoint,
                implode(', ', $missing),
                (string) ($artifact['_source'] ?? '(unrecorded)'),
                (string) ($artifact['_source_commit'] ?? '(no commit recorded)'),
                (string) ($artifact['_generated_at'] ?? '(no date recorded)'),
                self::REGENERATE
            ));
        }
    }

    /**
     * THE ARTIFACT SAYS WHERE AND WHEN IT WAS TAKEN, because its staleness is the UNSAFE direction.
     *
     * `flutter-order-status-handling.json` going stale makes its test merely stricter. This one is
     * the opposite: it records what the client READS, so an out-of-date copy leaves a newly-read key
     * unprotected and nothing in this repository can detect that — the sibling endpoint manifest
     * went stale by three endpoints exactly this way. Nothing here can fix that; what it can do is
     * refuse an artifact that does not say how old it is, so a reader can judge.
     */
    #[Test]
    public function test_the_artifact_records_its_provenance_so_its_age_can_be_judged(): void
    {
        $artifact = $this->artifact();

        foreach (['_source', '_generated_at', '_staleness_direction'] as $field) {
            $this->assertNotEmpty($artifact[$field] ?? null,
                "the artifact carries no `{$field}`, so a reader cannot tell how old its claim "
                . 'about the shipped client is. Regenerate it: ' . self::REGENERATE);
        }

        $this->assertNotEmpty($artifact['_source_commit'] ?? null,
            'the artifact records no source commit, so it cannot be traced to a Flutter checkout. '
            . 'Regenerate it from a real git checkout: ' . self::REGENERATE);

        $this->assertStringContainsString('UNSAFE', (string) $artifact['_staleness_direction'],
            'the artifact no longer states that its staleness is the unsafe direction. That '
            . 'sentence is the one thing standing between a reader and the assumption that this '
            . 'gate is complete.');
    }
}
