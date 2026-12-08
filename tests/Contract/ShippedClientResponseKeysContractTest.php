<?php

namespace Tests\Contract;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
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
        $response = $this->withHeader('Authorization', 'Bearer ' . $this->token($merchant))
            ->getJson($uri);

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            "%s did not answer 200, so its payload cannot be compared. Body: %s",
            $uri,
            substr((string) $response->getContent(), 0, 300)
        ));

        return (array) $response->json();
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

    private function orderIn($store, int $customerId = 0): Order
    {
        $product = $this->productIn($store);

        return Order::create([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'order_date' => now(),
            'customer_id' => $customerId,
            'is_guest' => $customerId === 0 ? 1 : 0,
            'product_json' => json_encode([[
                'product_id' => $product->id, 'name' => $product->name,
                'quantity' => 1, 'price' => 100, 'variant_id' => 0,
            ]]),
            'product_id' => (string) $product->id,
            'product_price' => 100, 'coupon_price' => 0, 'delivery_price' => 0,
            'tax_price' => 0, 'final_price' => 100,
            'payment_type' => 'cod', 'payment_status' => 'paid', 'delivered_status' => 0,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    /**
     * How each published endpoint is driven.
     *
     * NAMING THE ENDPOINTS IS NOT RESTATING THE KEYS. Somebody has to know how to build a usable
     * fixture per surface, and these four names are the server's own route paths. The KEYS —
     * which is what would drift — are never written here.
     *
     * @return array<string, callable(User, mixed): array<string, mixed>>
     */
    private function drivers(): array
    {
        return [
            'orderlist' => function (User $merchant, $store): array {
                $this->orderIn($store);

                return $this->getJsonAs($merchant, '/api/admin/orderlist?store_id=' . $store->id);
            },
            'vieworder' => function (User $merchant, $store): array {
                $order = $this->orderIn($store);

                return $this->getJsonAs(
                    $merchant,
                    '/api/admin/vieworder?store_id=' . $store->id . '&order_id=' . $order->id
                );
            },
            'customerlist' => function (User $merchant, $store): array {
                $this->customerIn($store);

                return $this->getJsonAs($merchant, '/api/admin/customerlist?store_id=' . $store->id);
            },
            'customer/orders' => function (User $merchant, $store): array {
                $customer = $this->customerIn($store);
                $this->orderIn($store, (int) $customer->id);

                /* `id`, NOT `customer_id`: read from the handler
                   (`$request->query('id')`, validated `exists:customers,id,store_id,<store>`),
                   not guessed from the key the payload carries. A wrong param name would make
                   this 422 and the CONTROL assertion would be measuring a validation failure. */
                return $this->getJsonAs(
                    $merchant,
                    '/api/admin/customer/orders?store_id=' . $store->id . '&id=' . $customer->id
                );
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
     * If the Flutter side publishes a FIFTH endpoint, the loop below would simply not visit it and
     * this file would report success over a block it had partly ignored. That is the same failure
     * as a census keyed on spelling: it passes by not looking. So the two sets are compared, and a
     * new endpoint fails here with the instruction to add a driver for it.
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
     * One case over all four endpoints rather than four cases, because each needs the same tenant
     * and the per-endpoint failure message carries the endpoint's name anyway — and because a
     * data-provider cannot build fixtures (it runs before the application boots).
     */
    #[Test]
    public function test_every_response_key_the_shipped_client_reads_is_still_sent(): void
    {
        $artifact = $this->artifact();
        $drivers = $this->drivers();

        foreach ($this->published() as $endpoint => $keys) {
            [$merchant, $store] = $this->makeTenant();

            /*
             * THE PERMISSIONS THE FOUR SURFACES GATE ON, read from the handlers rather than
             * guessed: `orderlist` and `vieworder` take `Manage Order` or `Show Order`
             * (`refuseWithoutPermission` / `MerchantPermissions::allowsAny`), and `customerlist`
             * and `customer/orders` take `Manage Customer` (plus `Show Customer` on the latter).
             * Granting the two managing names covers all four.
             *
             * Without them every request is a **403 with the session intact**, and the CONTROL
             * assertion below would be measuring a refusal rather than a missing field. Measured:
             * the first run of this file read `{"status":0,"message":"Forbidden."}` on the very
             * first endpoint. Laratrust, not spatie -- `grantPermission()` makes the permission
             * row, a role that holds it and the assignment, because `permissions_as_gates` is
             * false and a Gate grant is invisible to `isAbleTo()`.
             */
            foreach (['Manage Order', 'Manage Customer'] as $permission) {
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
