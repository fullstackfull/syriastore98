<?php

namespace Tests\Contract;

use App\Http\Controllers\StocktakeController;
use App\Models\DeliveryBoy;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\StockCorrections;
use App\Support\Commerce\StocktakeOutcomes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-003` — THE SHAPE REPO B WILL PARSE FOR A STOCKTAKE, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/stocktake`, `POST api/admin/stocktake/count` and `POST api/admin/stocktake/adjust`
 * are new, so nothing is installed against them yet — which is exactly when the contract is worth
 * writing down. The admin app reads keys through helpers that do not throw on a missing one: a
 * server-side rename yields a FALSE, a ZERO or a NULL rather than an error, so a merchant is told
 * their count was recorded when nothing was written and nobody is told anything.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS PINNED, AND WHY EACH WOULD BE INVISIBLE WITHOUT THIS FILE
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **`recorded` ON THE READ IS WHAT THE WRITE WANTS BACK AS `shown`, AND THAT ROUND TRIP IS THE
 *      WHOLE OPTIMISTIC PREDICATE.** `ProductStockService::applyCountedStock()` writes only while the
 *      column still holds the figure the merchant was looking at. Pinned as a round trip rather than
 *      as two field names, because the failure it guards is not a missing key: it is a client that
 *      sends its own idea of the figure and silently overwrites a sale.
 *
 *   2. **`outcome` TRAVELS ON SUCCESS AS WELL AS ON REFUSAL, AND TWO OF THE THREE SUCCESSES WROTE
 *      NOTHING.** `UNCHANGED` is a count that agreed; `COUNTED` and `ADJUSTED` moved the column. A
 *      client branching on `status` alone would tell a merchant their figure had been updated when
 *      it had not needed to be — true-sounding and the opposite of what the screen should say.
 *
 *   3. **A REFUSAL THAT HAS A LINE CARRIES THE LINE, AND ONE THAT HAS NO LINE CARRIES ONLY
 *      `outcome`.** Two shapes, deliberately: `FIGURE_MOVED` means *the figure moved, here is the new
 *      one, count again*, so withholding it would force a second request to learn what the first
 *      already knew. `UNKNOWN_PRODUCT` has no line to send.
 *
 *   4. **THE TYPES.** `may_write`, `record_installed`, `variant_product`, `tracked`, `exists`,
 *      `reserved_agrees` and `held_agrees` are JSON BOOLEANS; the figures, the ids, `page`,
 *      `per_page`, `total` and `last_page` are JSON INTEGERS; `over_committed_sentence` is
 *      STRING-OR-NULL. `result.dart` records the measurement behind this: 132 of 353 rows red across
 *      25 of 32 response models from a server sending a type the model did not expect — and `"0"` is
 *      TRUTHY in both languages.
 *
 *   5. **`products`, `variants` AND `adjustment_reasons` ARE JSON ARRAYS AND NEVER OBJECTS.**
 *      `ShipmentPayload::forOrder()` measured that hazard: a PHP array keyed `'0','2'` emits an
 *      OBJECT and one keyed `'0','1'` emits an array, so one endpoint handed a client two different
 *      JSON types and the Dart `as List` cast threw on the second.
 *
 *   6. **THE REFUSAL IS A 200 WITH `status: 0` AND NEVER A 401.** CLAUDE.md: the shipped app FORCES A
 *      LOGOUT on any 401, so *"the refusal is not a 401"* is a contract property and not an
 *      implementation detail. Driven with a driver's token, which passes `custom.auth` because the
 *      middleware matches the TOKENABLE CLASS.
 *
 *   7. **`line` IS `INV-002`'s OWN SERIALISER AND ITS KEY SET IS PINNED HERE TOO.** Not duplication:
 *      {@see \App\Support\Api\StockHoldPayload::line()} now has two callers, and a key added for one
 *      arrives on the other. The reserved-stock contract pins the same sixteen for the same reason,
 *      and the two files going red together is the signal that the shared shape moved rather than
 *      this door's.
 *
 *   8. **NO MONEY TRAVELS IN `data`**, pinned as an ABSENCE and scoped the way the warehouse contract
 *      had to be corrected into: the five money spellings are absent from the whole raw body, and
 *      `ApiResponser::success()`'s own constant `max_price: 0` is pinned AT the envelope, because
 *      that trait defaults the parameter to `0` and gates it on `isset()` — so every success envelope
 *      on this whole API carries it and the door cannot omit it.
 *
 *   9. **`adjustment_reasons` IS THE SERVER'S OWN SET**, so the app's picker cannot offer a reason the
 *      write door will refuse. Pinned against the constant rather than against a literal list, which
 *      is the difference between a contract and a transcription.
 *
 * @see \App\Http\Controllers\Api\StocktakeApiController
 * @see \App\Http\Controllers\StocktakeController  the web twin whose URIs these mirror one for one
 */
class Inv003StocktakeApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const READ_URI = '/api/admin/stocktake';

    private const COUNT_URI = '/api/admin/stocktake/count';

    private const ADJUST_URI = '/api/admin/stocktake/adjust';

    /** The read envelope's keys, exactly. A new one is additive; a RENAMED one empties a screen. */
    private const READ_ENVELOPE = [
        'store_id', 'may_write', 'adjustment_reasons', 'record_installed',
        'products', 'page', 'per_page', 'total', 'last_page',
    ];

    /** One product row's keys, exactly. */
    private const PRODUCT = ['product_id', 'name', 'variant_product', 'line', 'variants'];

    /** One variant row's keys, exactly. */
    private const VARIANT = ['variant_id', 'label', 'line'];

    /**
     * ONE LINE'S KEYS, EXACTLY — AND THIS IS `INV-002`'s SHARED SERIALISER, NOT THIS DOOR'S.
     *
     * Pinned here as well as in `Inv002StockHoldsApiContractTest` on purpose: the serialiser has two
     * callers now, so a key added for the reserved-stock screen arrives on the stocktake screen
     * unannounced. Both files going red at once says the SHARED shape moved; one file alone says a
     * door did.
     */
    private const LINE = [
        'line_key', 'product_id', 'variant_id', 'name',
        'recorded', 'available', 'held', 'over_committed', 'reserved', 'on_hand',
        'undetermined_orders', 'tracked', 'exists',
        'reserved_agrees', 'held_agrees', 'over_committed_sentence',
    ];

    /**
     * THE WRITE ENVELOPE'S KEYS, EXACTLY, AND IT IS ONE SHAPE FOR BOTH DOORS AND FOR MOST REFUSALS.
     *
     * A phone has nowhere to be redirected, so where the web twin sends the merchant back to a screen
     * that re-renders, these doors hand back the post-write state and the app repaints from it. One
     * shape rather than two because the app has one repaint path: a count and an adjustment both
     * answer *"here is the figure now"*, and a client that had to branch on which door it called
     * would be reading the envelope's shape instead of its fields.
     */
    private const WRITE_ENVELOPE = [
        'store_id', 'outcome', 'message', 'product_id', 'variant_id', 'line',
    ];

    /** A refusal with no line to speak of carries the reason alone. */
    private const BARE_REFUSAL = ['outcome'];

    /** @return array{merchant: User, store: Store, product: Product} */
    private function scenario(int $stock = 9): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();

        $user = User::find($merchant->id);
        $this->grantPermission($user, StocktakeController::READ_PERMISSION);
        $this->grantPermission($user, StocktakeController::WRITE_PERMISSION);
        Cache::forget('admin_details');

        return [
            'merchant' => User::find($merchant->id),
            'store' => $store,
            'product' => $this->makeProduct($store, 'Olive soap', $stock),
        ];
    }

    public function test_the_read_envelope_carries_exactly_these_keys(): void
    {
        $f = $this->scenario();

        $response = $this->bearer($f['merchant'])
            ->getJson(self::READ_URI . '?store_id=' . $f['store']->id);

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $payload = $response->json('data');

        $this->assertSame(self::READ_ENVELOPE, array_keys($payload));
        $this->assertSame(self::PRODUCT, array_keys($payload['products'][0]));
        $this->assertSame(self::LINE, array_keys($payload['products'][0]['line']));
    }

    public function test_the_read_types_are_the_ones_the_app_casts(): void
    {
        $f = $this->scenario(9);

        $payload = $this->bearer($f['merchant'])
            ->getJson(self::READ_URI . '?store_id=' . $f['store']->id)
            ->json('data');

        $this->assertIsInt($payload['store_id']);
        $this->assertIsBool($payload['may_write']);
        $this->assertIsBool($payload['record_installed']);
        $this->assertIsArray($payload['adjustment_reasons']);
        $this->assertIsInt($payload['page']);
        $this->assertIsInt($payload['per_page']);
        $this->assertIsInt($payload['total']);
        $this->assertIsInt($payload['last_page']);

        $row = $payload['products'][0];

        $this->assertIsInt($row['product_id']);
        $this->assertIsString($row['name']);
        $this->assertIsBool($row['variant_product']);
        $this->assertIsArray($row['variants']);

        $line = $row['line'];

        $this->assertIsInt($line['recorded']);
        $this->assertIsInt($line['available']);
        $this->assertIsInt($line['held']);
        $this->assertIsInt($line['reserved']);
        $this->assertIsInt($line['on_hand']);
        $this->assertIsBool($line['tracked']);
        $this->assertIsBool($line['exists']);
        $this->assertIsBool($line['reserved_agrees']);
        $this->assertIsBool($line['held_agrees']);
        $this->assertNull($line['over_committed_sentence']);
        $this->assertSame(9, $line['recorded']);
    }

    /**
     * THE ROUND TRIP, PINNED AS A ROUND TRIP.
     *
     * The read's `recorded` is posted back verbatim as `shown` and the count applies. This is the
     * only case in the file that proves the two doors agree about which field carries the figure; a
     * rename on either side passes every key-set assertion above and fails here.
     */
    public function test_the_read_figure_is_what_the_count_door_accepts_as_shown(): void
    {
        $f = $this->scenario(9);

        $recorded = $this->bearer($f['merchant'])
            ->getJson(self::READ_URI . '?store_id=' . $f['store']->id)
            ->json('data.products.0.line.recorded');

        $this->assertSame(9, $recorded);

        $response = $this->bearer($f['merchant'])->postJson(self::COUNT_URI . $this->store($f), [
            'product_id' => $f['product']->id,
            'counted' => 7,
            'shown' => $recorded,
        ]);

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));
        $this->assertSame(StocktakeOutcomes::COUNTED, $response->json('data.outcome'));
        $this->assertSame(7, $response->json('data.line.recorded'));
        $this->assertSame(7, (int) DB::table('products')->where('id', $f['product']->id)->value('product_stock'));
    }

    public function test_the_write_envelope_carries_exactly_these_keys(): void
    {
        $f = $this->scenario(9);

        $payload = $this->bearer($f['merchant'])->postJson(self::COUNT_URI . $this->store($f), [
            'product_id' => $f['product']->id,
            'counted' => 7,
            'shown' => 9,
        ])->json('data');

        $this->assertSame(self::WRITE_ENVELOPE, array_keys($payload));
        $this->assertSame(self::LINE, array_keys($payload['line']));
        $this->assertIsString($payload['message']);
        $this->assertNotSame('', $payload['message']);
    }

    /**
     * AN ADJUSTMENT ANSWERS THE SAME SHAPE AS A COUNT, which is what lets the app keep one repaint
     * path. A negative delta is the ordinary case — three were damaged.
     */
    public function test_an_adjustment_answers_the_same_envelope_as_a_count(): void
    {
        $f = $this->scenario(9);

        $response = $this->bearer($f['merchant'])->postJson(self::ADJUST_URI . $this->store($f), [
            'product_id' => $f['product']->id,
            'delta' => -3,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_DAMAGED,
        ]);

        $response->assertStatus(200);
        $this->assertSame(1, $response->json('status'));

        $payload = $response->json('data');

        $this->assertSame(self::WRITE_ENVELOPE, array_keys($payload));
        $this->assertSame(StocktakeOutcomes::ADJUSTED, $payload['outcome']);
        $this->assertSame(6, $payload['line']['recorded']);
    }

    /**
     * A COUNT THAT AGREED IS A SUCCESS THAT WROTE NOTHING, AND SAYS SO IN `outcome`.
     *
     * This is the case item 2 of the docblock exists for: `status` is 1, the stock column did not
     * move, and only `outcome` distinguishes it from the count above.
     */
    public function test_a_count_that_agreed_is_a_success_whose_outcome_says_nothing_changed(): void
    {
        $f = $this->scenario(9);

        $response = $this->bearer($f['merchant'])->postJson(self::COUNT_URI . $this->store($f), [
            'product_id' => $f['product']->id,
            'counted' => 9,
            'shown' => 9,
        ]);

        $this->assertSame(1, $response->json('status'));
        $this->assertSame(StocktakeOutcomes::UNCHANGED, $response->json('data.outcome'));
        $this->assertSame(9, (int) DB::table('products')->where('id', $f['product']->id)->value('product_stock'));
    }

    /**
     * A COUNT AGAINST A FIGURE THAT HAS MOVED IS REFUSED AND HANDS BACK THE NEW FIGURE.
     *
     * The refusal carries the full write envelope precisely because the merchant's next action is to
     * count again against the figure in it.
     */
    public function test_a_stale_count_is_refused_and_carries_the_figure_it_found(): void
    {
        $f = $this->scenario(9);

        /* A sale between the read and the submission. Raw, because what matters is that the COLUMN
           moved; the door reads it back through the service's own conditional predicate. */
        DB::table('products')->where('id', $f['product']->id)->update(['product_stock' => 8]);

        $response = $this->bearer($f['merchant'])->postJson(self::COUNT_URI . $this->store($f), [
            'product_id' => $f['product']->id,
            'counted' => 7,
            'shown' => 9,
        ]);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));

        $payload = $response->json('data');

        $this->assertSame(self::WRITE_ENVELOPE, array_keys($payload));
        $this->assertSame(StocktakeOutcomes::FIGURE_MOVED, $payload['outcome']);
        $this->assertSame(8, $payload['line']['recorded']);
        $this->assertSame(8, (int) DB::table('products')->where('id', $f['product']->id)->value('product_stock'));
    }

    /** A refusal with no line to speak of carries the reason alone. */
    public function test_a_refusal_with_no_line_carries_only_the_outcome(): void
    {
        $f = $this->scenario();

        $response = $this->bearer($f['merchant'])->postJson(self::COUNT_URI . $this->store($f), [
            'product_id' => 9999999,
            'counted' => 7,
            'shown' => 9,
        ]);

        $response->assertStatus(200);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(self::BARE_REFUSAL, array_keys($response->json('data')));
        $this->assertSame(StocktakeOutcomes::UNKNOWN_PRODUCT, $response->json('data.outcome'));
    }

    /** The server's own vocabulary travels, so the app cannot offer a reason the door refuses. */
    public function test_the_adjustment_reasons_are_the_servers_own_set(): void
    {
        $f = $this->scenario();

        $reasons = $this->bearer($f['merchant'])
            ->getJson(self::READ_URI . '?store_id=' . $f['store']->id)
            ->json('data.adjustment_reasons');

        $this->assertSame(array_values(StockCorrections::ADJUSTMENT_EVENTS), $reasons);
        $this->assertSame(array_keys($reasons), range(0, count($reasons) - 1), 'a JSON array, not an object');

        foreach ($reasons as $reason) {
            $this->assertNotSame(
                StockCorrections::EVENT_PRODUCT_UPDATE,
                $reason,
                'the product form\'s own event must not be offerable as an adjustment reason'
            );
        }
    }

    /**
     * A VARIANT LINE IS REACHABLE AND CARRIES THE SAME SHAPE.
     *
     * A matrix product sells from `product_variants.stock`, so a screen that could only count the
     * parent would be unable to correct the figure a merchant actually sells from.
     */
    public function test_a_variant_line_carries_the_same_shape_and_is_countable(): void
    {
        $f = $this->scenario();

        $product = $this->makeProduct($f['store'], 'Soap box', 0);
        DB::table('products')->where('id', $product->id)->update(['variant_product' => 1]);

        /* `sku` IS NOT NULL UNDER THE SUITE'S SCHEMA — measured, by omitting it. */
        $variantId = DB::table('product_variants')->insertGetId([
            'product_id' => $product->id,
            'store_id' => $f['store']->id,
            'variant' => 'Large',
            'sku' => 'SOAP-L',
            'price' => 10,
            'stock' => 12,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $rows = collect(
            $this->bearer($f['merchant'])
                ->getJson(self::READ_URI . '?store_id=' . $f['store']->id)
                ->json('data.products')
        )->firstWhere('product_id', (int) $product->id);

        $this->assertTrue($rows['variant_product']);
        $this->assertSame(self::VARIANT, array_keys($rows['variants'][0]));
        $this->assertSame(self::LINE, array_keys($rows['variants'][0]['line']));
        $this->assertSame(12, $rows['variants'][0]['line']['recorded']);
        $this->assertSame((int) $variantId, $rows['variants'][0]['variant_id']);

        $response = $this->bearer($f['merchant'])->postJson(self::COUNT_URI . $this->store($f), [
            'product_id' => $product->id,
            'variant_id' => $variantId,
            'counted' => 10,
            'shown' => 12,
        ]);

        $this->assertSame(1, $response->json('status'));
        $this->assertSame(StocktakeOutcomes::COUNTED, $response->json('data.outcome'));
        $this->assertSame((int) $variantId, $response->json('data.variant_id'));
        $this->assertSame(10, (int) DB::table('product_variants')->where('id', $variantId)->value('stock'));
    }

    /**
     * NEVER A 401 ON ANY OF THE THREE, driven with a DRIVER's token.
     *
     * `custom.auth` logs a token's owner into the guard matching the TOKENABLE CLASS, so a
     * `DeliveryBoy`'s token passes the middleware while `auth('web')` stays null — the shape that
     * produced thirty-one measured defects in this codebase. The shipped app force-clears its session
     * on any 401, so a 401 here would log every driver out of the admin app.
     */
    public function test_no_door_answers_401_for_a_driver_token(): void
    {
        $f = $this->scenario();

        $driver = new DeliveryBoy();
        $driver->name = 'Driver';
        $driver->email = 'driver-' . Str::random(6) . '@example.com';
        $driver->password = bcrypt('secret-password');
        $driver->store_id = $f['store']->id;
        $driver->created_by = $f['store']->created_by;
        $driver->save();

        $read = $this->bearer($driver)->getJson(self::READ_URI . '?store_id=' . $f['store']->id);
        $read->assertStatus(200);
        $this->assertSame(0, $read->json('status'));
        $this->assertSame(StocktakeOutcomes::NOT_AUTHORISED, $read->json('data.outcome'));

        foreach ([self::COUNT_URI, self::ADJUST_URI] as $uri) {
            $response = $this->bearer($driver)->postJson($uri . $this->store($f), [
                'product_id' => $f['product']->id,
                'counted' => 1,
                'shown' => 9,
                'delta' => 1,
                'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST,
            ]);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri);
            $this->assertSame(StocktakeOutcomes::NOT_AUTHORISED, $response->json('data.outcome'), $uri);
        }

        $this->assertSame(
            9,
            (int) DB::table('products')->where('id', $f['product']->id)->value('product_stock'),
            'a driver token must not have moved the figure'
        );
    }

    /**
     * A REFUSAL ANSWERS IN THE MERCHANT'S OWN LANGUAGE, AND THE `outcome` DOES NOT MOVE WITH IT.
     *
     * THE PREMISE IS ASSERTED RATHER THAN ASSUMED: with an `en` application locale the wrapper is a
     * no-op, and this case would pass against a door that never translated anything. `api` routes run
     * the `api` middleware group and `SetLocate` is appended to `web` only, so `__()` on an API
     * controller resolves against `config('app.locale')` — the measured defect the warehouse write
     * doors shipped with and had fixed the same day.
     */
    public function test_a_refusal_answers_in_the_merchants_own_language(): void
    {
        $this->assertSame(
            'en',
            config('app.locale'),
            'PREMISE: the application locale is English, so an Arabic sentence can only come from the '
            . 'door resolving the merchant\'s own locale'
        );

        $f = $this->scenario();

        $english = $this->bearer($f['merchant'])->postJson(self::ADJUST_URI . $this->store($f), [
            'product_id' => $f['product']->id,
            'delta' => 0,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST,
        ]);

        $arabic = $this->bearer($f['merchant'])->postJson(self::ADJUST_URI . $this->store($f) . '&lang=ar', [
            'product_id' => $f['product']->id,
            'delta' => 0,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST,
        ]);

        $this->assertSame(StocktakeOutcomes::NO_DELTA, $english->json('data.outcome'));
        $this->assertSame(
            StocktakeOutcomes::NO_DELTA,
            $arabic->json('data.outcome'),
            'the CONSTANT is the protocol and must not move with the language'
        );

        $this->assertNotSame(
            $english->json('message'),
            $arabic->json('message'),
            'lang query: the sentence came back in English for a merchant who asked for Arabic'
        );
        $this->assertSame($english->json('data.message'), $english->json('message'));
        $this->assertSame($arabic->json('data.message'), $arabic->json('message'));

        /*
         * AND THE SAME THING THROUGH `users.language`, which is the field the app does not have to
         * send. `AdminApiStore::locale()` reads `?lang=` FIRST and then this.
         *
         * **ELOQUENT AND THEN AN EXPLICIT FLUSH, AND THE RAW FORM IS WHAT THIS CASE FIRST CAUGHT.**
         * The first draft wrote the column with `DB::table('users')->update(...)` and the case failed
         * against a door that was correct: `User` is `Cachable`, a raw write never reaches the model
         * layer, and `custom.auth` then resolved the token's owner from the PRE-WRITE row — so the
         * door read `language = ''` and answered in English, exactly as CLAUDE.md's three measured
         * false readings describe. `Model::query()->update()` invalidates on its own write methods;
         * the `flushCache()` beside it is belt and braces for the instance the token already holds.
         */
        User::where('id', $f['merchant']->id)->update(['language' => 'ar']);
        (new User)->flushCache();

        $stored = $this->bearer(User::find($f['merchant']->id))->postJson(self::ADJUST_URI . $this->store($f), [
            'product_id' => $f['product']->id,
            'delta' => 0,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST,
        ]);

        $this->assertSame($arabic->json('message'), $stored->json('message'));
    }

    /**
     * NO MONEY IN `data`, AND THE PLATFORM'S OWN `max_price` PINNED AT THE ENVELOPE.
     *
     * The scoping is the warehouse contract's correction applied in advance: `ApiResponser::success()`
     * defaults `max_price` to `0` and gates it on `isset()`, which is true for `0`, so EVERY success
     * envelope on this API carries `"max_price":0` and no door can omit it without changing a trait
     * 100+ handlers share. The value is a constant zero and discloses nothing; pinning it means the
     * day it starts carrying a real figure is a red test rather than a silent second price source.
     */
    public function test_no_price_travels_on_any_of_the_three_doors(): void
    {
        $f = $this->scenario();

        $responses = [
            self::READ_URI => $this->bearer($f['merchant'])
                ->getJson(self::READ_URI . '?store_id=' . $f['store']->id),
            self::COUNT_URI => $this->bearer($f['merchant'])->postJson(self::COUNT_URI . $this->store($f), [
                'product_id' => $f['product']->id,
                'counted' => 9,
                'shown' => 9,
            ]),
            self::ADJUST_URI => $this->bearer($f['merchant'])->postJson(self::ADJUST_URI . $this->store($f), [
                'product_id' => $f['product']->id,
                'delta' => 1,
                'reason' => StockCorrections::EVENT_ADJUSTMENT_FOUND,
            ]),
        ];

        foreach ($responses as $uri => $response) {
            $body = json_encode($response->json('data'));

            foreach (['price', 'sale_price', 'cost_price', 'amount', 'total_price'] as $money) {
                $this->assertStringNotContainsString(
                    '"' . $money . '"',
                    (string) $body,
                    $uri . ': a stocktake answers how many, never how much — a price here would be a '
                    . 'second place a client could read one from, and cost is confidential under PRICE-006'
                );
            }

            $envelope = (array) $response->json();
            $this->assertSame(
                0,
                $envelope['max_price'] ?? null,
                $uri . ': `ApiResponser::success()` no longer puts a constant 0 here, so this claim '
                . 'needs re-measuring rather than re-asserting'
            );
        }
    }

    /**
     * THE READ DOOR SAYS WHETHER THE WRITE DOORS WOULD ADMIT THIS PRINCIPAL.
     *
     * `may_write` is answered by the same three limbs the write handlers use, so an employee holding
     * only the read name is told `false` and the app hides a form rather than offering one that fails
     * on submit. Both directions, because a `may_write` that is always true is the same screen as no
     * field at all.
     */
    public function test_may_write_is_false_for_a_principal_the_write_doors_would_refuse(): void
    {
        $f = $this->scenario();

        $this->assertTrue(
            $this->bearer($f['merchant'])
                ->getJson(self::READ_URI . '?store_id=' . $f['store']->id)
                ->json('data.may_write')
        );

        $employee = $this->makeStaff($f['merchant'], ['current_store' => $f['store']->id]);
        $this->grantPermission($employee, StocktakeController::READ_PERMISSION);
        Cache::forget('admin_details');

        $this->assertNotSame(
            (int) $employee->id,
            (int) $employee->creatorId(),
            'PREMISE: staff must not be their own tenant root, or limb 2 would admit them'
        );

        $read = $this->bearer($employee)->getJson(self::READ_URI . '?store_id=' . $f['store']->id);

        $this->assertSame(1, $read->json('status'), 'the read name alone opens the read door');
        $this->assertFalse($read->json('data.may_write'));

        $write = $this->bearer($employee)->postJson(self::COUNT_URI . $this->store($f), [
            'product_id' => $f['product']->id,
            'counted' => 7,
            'shown' => 9,
        ]);

        $this->assertSame(0, $write->json('status'), 'and the read name alone must not open a write door');
        $this->assertSame(StocktakeOutcomes::NOT_AUTHORISED, $write->json('data.outcome'));
    }

    /**
     * `?store_id=`, WHICH IS WHERE THE CLIENT PUTS IT AND THE ONLY PLACE THE SERVER READS IT.
     *
     * {@see \App\Support\Api\AdminApiStore::forPrincipal()} reads `query('store_id')` only. A
     * `store_id` in a JSON body is ignored and the resolver falls back to the principal's own
     * `current_store` — which in this file's one-store fixture is the SAME store, so every case here
     * passed with the id in the body while proving nothing about where the contract carries it. The
     * Flutter repository appends it to the path for all three doors; so does this file now.
     *
     * @param  array{merchant: User, store: Store, product: Product}  $f
     */
    private function store(array $f): string
    {
        return '?store_id=' . $f['store']->id;
    }

    private function makeProduct(Store $store, string $name, ?int $stock): Product
    {
        $product = new Product();
        $product->name = $name;
        $product->slug = Str::slug($name) . '-' . $store->id;
        $product->track_stock = 1;
        $product->stock_order_status = 'not_allow';
        $product->product_stock = $stock;
        $product->low_stock_threshold = 0;
        $product->price = 10;
        $product->sale_price = 0;
        $product->variant_product = 0;
        $product->status = 1;
        $product->store_id = $store->id;
        $product->created_by = $store->created_by;
        $product->save();

        return $product;
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }
}
