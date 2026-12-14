<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-387` — THE STOCK-NOTIFICATION SETTING MUST HAVE A VALIDATED SHAPE, NOT MERELY A PRESENT ROW.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE DEFECT, AND WHY `GAP-380`'s GUARD DOES NOT REACH IT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `GAP-380` closed the ABSENT row: every `$settings['notification']` read fed by a raw
 * `Setting::pluck()` now carries `?? '[]'`, the platform's own declared default. That guard answers
 * the question *"is there a row?"* and nothing else.
 *
 * `SettingController::StockSettings()` stores `json_encode($request->input('notification'))` under
 * a rule that was only `required`. A `Manage Setting` holder who posts `notification=abc` therefore
 * stores the string `'"abc"'` — a row that is PRESENT, so `?? '[]'` never fires. Then:
 *
 *     json_decode('"abc"')                       === 'abc'      // a string, not an array
 *     !empty('abc')                              === true       // the first conjunct passes
 *     in_array('enable_low_stock', 'abc')         → TypeError    // in_array(): Argument #2
 *                                                                // ($haystack) must be of type
 *                                                                // array, string given
 *
 * A `TypeError` is an `Error`, not an `Exception`, so no `catch (\Exception)` on this path catches
 * it. The end state is `GAP-380`'s exactly: **HTTP 500 · 0 `orders` rows · the unit gone from
 * `product_stock` · the basket intact** — because the decrement has already run and
 * `restoreStockDecrements()` belongs to a transaction that has not opened yet (`GAP-386`'s window).
 *
 * `'{}'` and `'5'` do it too; `''`, `'null'`, `'0'` and malformed JSON are safe, which is why
 * `#[DataProvider] storedShapes()` drives both sides rather than only the crashing one. A test that
 * drove only `'"abc"'` would pass against a read guard that merely tested `is_string()`.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE FIX IS IN TWO HALVES, AND EACH ONE ALONE IS INSUFFICIENT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **(a) VALIDATE THE SHAPE WHERE IT IS WRITTEN.** `StockSettings()` now requires `notification` to
 * be a LIST OF STRINGS, which is the only shape the panel's own `notification[]` checkboxes can
 * produce and the only shape `json_encode()` turns into a JSON array. `required|array` ALONE IS NOT
 * ENOUGH and that is measured, not assumed: `notification[a]=x` is an array, and
 * `json_encode(['a' => 'x'])` is `'{"a":"x"}'`, which `json_decode` returns as a **stdClass** —
 * `!empty($obj)` is true for ANY object -- an empty `stdClass` included, which is why `'{}'` is
 * in the crashing set -- and `in_array(..., $obj)` is the same
 * TypeError. Hence the list check, driven by
 * `test_the_writer_refuses_every_shape_that_would_crash_a_later_checkout`.
 *
 * **THE SHAPE RULE IS A SHAPE RULE AND DELIBERATELY NOT A VOCABULARY RULE.** It does not add
 * `in:enable_low_stock,enable_out_of_stock`. The readers are correct for ANY list of strings, the
 * register's own remedy says so, and restricting which tokens a merchant may store would be a new
 * policy rather than this defect's repair — `SettingsCreatedByOwnershipTest` and
 * `SettingsRestrictedWriteTest` both store `['mail']` and are untouched by this change.
 *
 * **(b) HANDLE THE LEGACY SHAPE AT READ TIME, WITHOUT REWRITING ANYBODY'S STORED SETTING.** Every
 * store that already holds `'"abc"'` keeps that row. Validation at the writer cannot help them —
 * they wrote it before the rule existed — so the readers go through ONE accessor,
 * `App\Support\Settings\StockNotificationSettings`, which reads a shape it cannot use as the
 * platform's own declared default `[]`. `test_a_store_that_already_holds_the_bad_shape_still_sells`
 * is the case that makes this half load-bearing: it stores the bad value RAW, exactly as the
 * pre-rule writer did, and drives a real sale.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY ONE ACCESSOR AND NOT A THIRD DEFENSIVE READ
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * There were already THREE independent spellings of this read in the tree — the order writers'
 * `!empty(json_decode(...)) && in_array(..., json_decode(...))`, and
 * `setting/stock_setting.blade.php`'s own `is_array($notifications) ? $notifications : []`, which
 * is the display site having already met this hazard and solved it locally. `CLAUDE.md` §3 records
 * what a second copy of a defensive read costs; `GAP-388` is that cost already paid, on the
 * neighbouring key. A fourth copy was the wrong answer.
 *
 * `test_no_order_writer_decodes_this_key_by_hand_any_more` is the ratchet: it is keyed on the
 * CONSTRUCT, not on a line number, so an insertion anywhere in those files cannot stale it.
 */
class Gap387StockNotificationShapeTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const PRICE = 120.00;

    // =============================================================================================
    // FIXTURES
    // =============================================================================================

    /**
     * A store selling one unit, with `stock_management` on and NO `notification` row — then
     * whatever shape the case under test wants written RAW into that row, which is what the
     * pre-rule writer did and what a merchant's database still holds.
     */
    private function aStoreHoldingThisNotificationValue(?string $stored): array
    {
        /* Decoys, so that no id under test is 1 and the store id is not the owner id. */
        $decoy = User::factory()->create([
            'type' => 'admin', 'created_by' => 1, 'is_active' => 1, 'email_verified_at' => now(),
        ]);
        $this->makeStore($decoy, ['slug' => 'decoy-387-' . $this->uniqueFixtureRef()]);

        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, [
            'slug' => 'gap387-' . $this->uniqueFixtureRef(),
            'default_language' => 'en',
        ]);
        $merchant->current_store = $store->id;
        $merchant->save();

        $product = Product::forceCreate([
            'name' => 'Aleppo Soap Bar',
            'slug' => 'soap-' . $this->uniqueFixtureRef(),
            'price' => self::PRICE,
            'product_stock' => 1,
            'track_stock' => 1,
            'variant_product' => 0,
            'stock_order_status' => 'not_allow',
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        $rows = [['name' => 'stock_management', 'value' => 'on']];
        if ($stored !== null) {
            $rows[] = ['name' => 'notification', 'value' => $stored];
        }

        foreach ($rows as $row) {
            DB::table('settings')->insert($row + [
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        (new User)->flushCache();
        (new Setting)->flushCache();
        Cache::forget('admin_details');

        return [$merchant, $store, $product];
    }

    /** The basket the application itself minted — spelling taken from `Gap380StockEmptyingSaleTest`. */
    private function aBasketMintedByTheApplication(Store $store, Product $product, int $qty = 1): string
    {
        $add = $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => $qty,
        ]);

        $this->assertSame(200, $add->status(), 'premise: the storefront cart endpoint answered '
            . $add->status() . ' rather than 200, so there is no basket to carry into checkout.');

        $body = json_decode((string) $add->getContent(), true);
        $this->assertSame(1, $body['status'] ?? null,
            'premise: the cart endpoint refused the line: ' . (string) $add->getContent());

        $cookie = $add->getCookie('cart')?->getValue();
        $this->assertIsString($cookie);
        $this->assertNotSame('', $cookie, 'premise: no `cart` cookie was minted.');

        /* withoutGlobalScopes() because Cart IS one of the eleven models config/tenancy.php really
           scopes -- a plain Cart::count() here answers against whichever tenant resolved. */
        $rows = Cart::withoutGlobalScopes()->forGuestCookie($cookie)->get();
        $this->assertCount(1, $rows, 'premise: the minted cookie does not select the basket row.');

        return $cookie;
    }

    private function theCheckoutFormsOwnFields(): array
    {
        return [
            'billing_info' => [
                'firstname' => 'Guest', 'lastname' => 'Buyer',
                'email' => 'guest-' . $this->uniqueFixtureRef() . '@example.test',
                'billing_user_telephone' => '0100000000',
                'billing_address' => '12 Souq Street', 'billing_country' => '1',
                'billing_state' => '1', 'billing_city' => '1', 'billing_postecode' => '0000',
                'delivery_address' => '12 Souq Street', 'delivery_country' => '1',
                'delivery_state' => '1', 'delivery_city' => '1', 'delivery_postcode' => '0000',
            ],
        ];
    }

    private function orders(): \Illuminate\Database\Eloquent\Builder
    {
        return Order::withoutGlobalScopes();
    }

    /** The authoritative stock figure, read past every cache. */
    private function stockOf(Product $product): int
    {
        return (int) DB::table('products')->where('id', $product->id)->value('product_stock');
    }

    private function storedNotification(Store $store): ?string
    {
        return DB::table('settings')->where('store_id', $store->id)
            ->where('name', 'notification')->value('value');
    }

    /** A COD sale of the single unit. */
    private function sellTheLastUnit(Store $store, Product $product): \Illuminate\Testing\TestResponse
    {
        $cart = $this->aBasketMintedByTheApplication($store, $product);

        return $this->withCookie('cart', $cart)->post(
            '/' . $store->slug . '/process-order',
            ['payment_type' => 'cod'] + $this->theCheckoutFormsOwnFields()
        );
    }

    // =============================================================================================
    // PREMISES — the shapes, measured against PHP rather than asserted from the register
    // =============================================================================================

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function storedShapes(): array
    {
        return [
            // stored value        crashes the hand-rolled read?
            'a JSON string'    => ['"abc"', true],
            'a JSON object'    => ['{}', true],
            'a JSON number'    => ['5', true],
            'the empty string' => ['', false],
            'JSON null'        => ['null', false],
            'JSON zero'        => ['0', false],
            'malformed JSON'   => ['{oops', false],
            'the declared default' => ['[]', false],
            'a real set'       => ['["enable_low_stock"]', false],
        ];
    }

    #[Test]
    #[DataProvider('storedShapes')]
    public function test_premise_which_stored_shapes_crash_a_hand_rolled_decode(string $stored, bool $crashes): void
    {
        $threw = false;

        try {
            /* The construct as the order writers spelled it before this change, verbatim. */
            $decoded = json_decode($stored);
            if (!empty($decoded) && in_array('enable_low_stock', $decoded)) {
                // reaching here is irrelevant; the question is whether in_array() threw.
            }
        } catch (\TypeError $e) {
            $threw = true;
        }

        $this->assertSame($crashes, $threw,
            'premise: the register names ' . var_export($stored, true) . ' as '
            . ($crashes ? 'crashing' : 'safe') . '. If PHP disagrees, every case below is keyed '
            . 'on the wrong set and the register row needs re-measuring, not this test re-tuning.');
    }

    #[Test]
    public function test_premise_the_platforms_own_declared_default_for_this_key_is_an_empty_json_array(): void
    {
        $settings = \App\Models\Utility::Setting(null);

        $this->assertSame('[]', $settings['notification'] ?? null,
            'premise: the whole argument that the read-time fallback invents no policy rests on '
            . 'the platform having declared `[]` itself.');
    }

    // =============================================================================================
    // (a) THE WRITER — the shape is refused where it is written
    // =============================================================================================

    /**
     * THE SHAPES THE PANEL MUST REFUSE, AND WHETHER EACH ONE ALSO CRASHES A LATER CHECKOUT.
     *
     * The distinction is kept explicit because conflating it would teach the next reader something
     * false. A **non-array** and a **non-list array** both reach `json_encode()` as something that
     * decodes to a non-array -- `'"abc"'` and `'{"a":"x"}'` -- and raise the TypeError. A **list
     * with a nested member** encodes to `'[["x"]]'`, which decodes to an array and is harmless at
     * read time; it is refused because the panel's contract is a list of strings, not because it is
     * dangerous.
     *
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function postedShapesThatCannotBeStored(): array
    {
        return [
            //                               posted                      crashes a later checkout?
            'a bare scalar'               => ['abc',                     true],
            'the string "on"'             => ['on',                      true],
            'a number'                    => ['5',                       true],
            'an associative array'        => [['a' => 'x'],              true],
            'a nested associative array'  => [['enable_low_stock' => ['deep']], true],
            'a non-list array'            => [[1 => 'enable_low_stock'], true],
            'a list with a nested member' => [[['enable_low_stock']],    false],
        ];
    }

    #[Test]
    #[DataProvider('postedShapesThatCannotBeStored')]
    public function test_the_writer_refuses_every_shape_that_is_not_a_list_of_strings(
        mixed $posted,
        bool $crashes,
    ): void {
        [$merchant, $store] = $this->aStoreHoldingThisNotificationValue(null);

        $response = $this->actingAs($merchant)->post(route('stock.settings'), [
            'low_stock_threshold' => '2',
            'out_of_stock_threshold' => '0',
            'notification' => $posted,
        ]);

        $response->assertSessionHas('error');

        $this->assertNull($this->storedNotification($store),
            'THE WRITER STORED A SHAPE ITS OWN PANEL CANNOT POST. `StockSettings()` ran '
            . '`json_encode($request->input(\'notification\'))` over ' . var_export($posted, true)
            . ' and wrote ' . var_export($this->storedNotification($store), true) . '. '
            . ($crashes
                ? 'Every later reader of this key then decodes a non-array and `in_array()` raises '
                . 'a TypeError no `catch (\\Exception)` on the order path catches -- HTTP 500, no '
                . 'order, the unit gone. GAP-387.'
                : 'This one does NOT crash a reader -- it decodes to an array -- but the panel\'s '
                . 'contract is a list of strings and `isStorableNotificationShape()` says so.'));
    }

    #[Test]
    public function test_the_accessors_declared_defaults_are_the_platforms_own(): void
    {
        /* CLAUDE.md §3: a duplicated figure is only safe if something checks it. The accessor keeps
           constants rather than calling Utility::Setting(), which reads the database, and this is
           the check -- in both directions, so a change to either side says so. */
        $declared = \App\Models\Utility::Setting(null);
        $accessor = \App\Support\Settings\StockNotificationSettings::class;

        $this->assertSame($declared['notification'] ?? null, $accessor::NOTIFICATION_DEFAULT,
            'StockNotificationSettings::NOTIFICATION_DEFAULT has drifted from the platform\'s own '
            . 'declared default for this key. One of the two is now wrong and the readers follow '
            . 'the constant.');
        $this->assertSame($declared['out_of_stock_threshold'] ?? null,
            $accessor::OUT_OF_STOCK_THRESHOLD_DEFAULT,
            'StockNotificationSettings::OUT_OF_STOCK_THRESHOLD_DEFAULT has drifted from the '
            . 'platform\'s own declared default. GAP-388 rests on `0` being the platform\'s figure '
            . 'and not this class\'s invention.');
    }

    #[Test]
    public function test_the_writer_still_accepts_the_shape_the_panels_own_checkboxes_post(): void
    {
        [$merchant, $store] = $this->aStoreHoldingThisNotificationValue(null);

        $response = $this->actingAs($merchant)->post(route('stock.settings'), [
            'low_stock_threshold' => '2',
            'out_of_stock_threshold' => '0',
            'notification' => ['enable_low_stock', 'enable_out_of_stock'],
        ]);

        $response->assertSessionHas('success');
        $this->assertSame(json_encode(['enable_low_stock', 'enable_out_of_stock']),
            $this->storedNotification($store),
            'THE POSITIVE CONTROL. The shape rule must refuse only what crashes; the two '
            . '`notification[]` checkboxes of setting/stock_setting.blade.php are the shape the '
            . 'product actually posts and must still be stored byte-for-byte as before.');
    }

    #[Test]
    public function test_the_writer_still_accepts_a_token_outside_the_panels_own_vocabulary(): void
    {
        /* A SHAPE RULE, NOT A VOCABULARY RULE -- stated as a test so that adding `in:` later is a
           deliberate decision with a red case rather than a quiet tightening. Two shipped tests
           (SettingsCreatedByOwnershipTest, SettingsRestrictedWriteTest) store exactly this. */
        [$merchant, $store] = $this->aStoreHoldingThisNotificationValue(null);

        $this->actingAs($merchant)->post(route('stock.settings'), [
            'low_stock_threshold' => '2',
            'out_of_stock_threshold' => '0',
            'notification' => ['mail'],
        ])->assertSessionHas('success');

        $this->assertSame(json_encode(['mail']), $this->storedNotification($store));
    }

    #[Test]
    public function test_the_owner_is_still_refused_when_they_clear_every_notification_box(): void
    {
        /* GAP-060 WS5's decision, preserved: an empty set is a request to turn the alerts off and
           is NOT the same decision as the stored set, so the panel refuses rather than guesses.
           The new shape rule must not quietly turn that refusal into an acceptance. */
        [$merchant, $store] = $this->aStoreHoldingThisNotificationValue(null);

        $this->actingAs($merchant)->post(route('stock.settings'), [
            'low_stock_threshold' => '2',
            'out_of_stock_threshold' => '0',
        ])->assertSessionHas('error');

        $this->assertNull($this->storedNotification($store));
        $this->assertNull(
            DB::table('settings')->where('store_id', $store->id)
                ->where('name', 'low_stock_threshold')->value('value'),
            'the refusal returns before the write, which is GAP-289\'s recorded behaviour'
        );
    }

    // =============================================================================================
    // (b) THE READERS — a store that ALREADY holds the bad shape keeps selling
    // =============================================================================================

    #[Test]
    public function test_a_store_that_already_holds_the_bad_shape_still_sells_and_keeps_its_unit(): void
    {
        [, $store, $product] = $this->aStoreHoldingThisNotificationValue('"abc"');

        $this->assertSame('"abc"', $this->storedNotification($store),
            'premise: the row holds the pre-rule value RAW. Validation at the writer cannot help '
            . 'this store -- it wrote the value before the rule existed -- so the repair has to be '
            . 'at READ time and this case is what makes that half load-bearing.');
        $this->assertSame(1, $this->stockOf($product), 'premise: one unit before the sale.');

        $response = $this->sellTheLastUnit($store, $product);

        $this->assertNotSame(500, $response->status(),
            'GAP-387: the sale that empties this product still answers HTTP 500. '
            . '`in_array(\'enable_low_stock\', json_decode(\'"abc"\'))` is a TypeError, raised '
            . 'after decrementStockOrFail() and before DB::beginTransaction(), so the unit is '
            . 'gone and no order exists. Body: ' . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(1, $this->orders()->count(),
            'GAP-387: the sale must write exactly one order row. Zero means the crash still eats '
            . 'the purchase.');

        $this->assertSame(0, $this->stockOf($product),
            'STOCK INTEGRITY: the unit left, and an order says where it went.');
    }

    #[Test]
    #[DataProvider('storedShapes')]
    public function test_every_stored_shape_sells_the_last_unit_without_crashing(string $stored, bool $crashes): void
    {
        [, $store, $product] = $this->aStoreHoldingThisNotificationValue($stored);

        $response = $this->sellTheLastUnit($store, $product);

        $this->assertNotSame(500, $response->status(),
            'A store holding ' . var_export($stored, true) . ' in its `notification` row answered '
            . 'HTTP 500 for the sale that empties a product'
            . ($crashes ? ' -- this is GAP-387\'s crashing set.' : ' -- and this shape was already '
                . 'safe before the fix, so a 500 here is a REGRESSION introduced by the repair.')
            . ' Body: ' . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(1, $this->orders()->count(),
            'the sale must write exactly one order row for stored value ' . var_export($stored, true));
        $this->assertSame(0, $this->stockOf($product));
    }

    #[Test]
    public function test_a_store_that_enabled_low_stock_notification_still_reaches_its_branch(): void
    {
        /* THE SECOND DIRECTION. Without this the whole change reads as "switch the notifications
           off", which would pass every case above. `twilio_setting_enabled` is the innermost gate
           on the merchant alert and is left OFF deliberately: the assertion is that the decoded set
           still CONTAINS the token, measured through the shared accessor the writers now use, not
           that an SMS left the building. */
        [$merchant, $store] = $this->aStoreHoldingThisNotificationValue('["enable_low_stock"]');

        $settings = DB::table('settings')->where('store_id', $store->id)
            ->pluck('value', 'name')->toArray();

        $reader = \App\Support\Settings\StockNotificationSettings::fromStoreSettings($settings);

        $this->assertTrue($reader->wants('enable_low_stock'),
            'a store that saved the low-stock preference must still be read as wanting it');
        $this->assertFalse($reader->wants('enable_out_of_stock'),
            'and must not be read as wanting the one it did not save');

        $this->assertNotNull($merchant);
    }

    // =============================================================================================
    // THE RATCHET — keyed on the construct, so no insertion can stale it
    // =============================================================================================

    /** The live order writers this change converts. */
    private const CONVERTED = [
        'app/Services/PaymentService.php',
        'app/Http/Controllers/PaymentController.php',
        'app/Http/Controllers/Api/ApiController.php',
    ];

    /**
     * THE DECLARED RESIDUAL. Seven gateway-return controllers still carry the hand-rolled decode,
     * six sites each. They are NOT converted here, and that is a scope statement rather than an
     * omission: each is a separate live payment rail this slice cannot drive,
     * `PayUPaymentController` is unrouted dead code (`F94`), and a mechanical sweep of seven
     * payment controllers belongs in its own package with its own review. The writer-side rule of
     * `GAP-387` protects all of them from today's merchants; what remains exposed is a store that
     * ALREADY holds a bad shape and checks out through one of these seven.
     */
    private const DECLARED_RESIDUAL = [
        'app/Http/Controllers/AuthorizeNetPaymnetController.php',
        'app/Http/Controllers/CinetPayController.php',
        'app/Http/Controllers/EasebuzzController.php',
        'app/Http/Controllers/KhaltiPaymnetController.php',
        'app/Http/Controllers/NMIPayController.php',
        'app/Http/Controllers/PaiementProPaymentController.php',
        'app/Http/Controllers/PayUPaymentController.php',
    ];

    /** The construct this change removes, spelled once. */
    private const HAND_ROLLED_DECODE = 'json_decode($settings[\'notification\']';

    #[Test]
    public function test_no_order_writer_decodes_this_key_by_hand_any_more(): void
    {
        /* CITED BY CONSTRUCT, NOT BY LINE. CLAUDE.md 3: an absolute line citation goes stale on
           any insertion above it, and only the ones a test covers will say so. */
        foreach (self::CONVERTED as $relative) {
            $source = $this->sourceWithoutComments(base_path($relative));

            $this->assertStringNotContainsString(self::HAND_ROLLED_DECODE, $source,
                $relative . ' still decodes the `notification` setting by hand. Every such site is '
                . 'its own answer to GAP-387\'s shape question, and three independent answers is '
                . 'how GAP-388 happened on the neighbouring key. Route it through '
                . 'App\\Support\\Settings\\StockNotificationSettings::wants() instead.');
        }
    }

    #[Test]
    public function test_the_unconverted_population_is_exactly_the_declared_gateway_controllers(): void
    {
        /* A CENSUS WITH AN ENUMERATED RESIDUAL, IN BOTH DIRECTIONS. CLAUDE.md 3 says to enumerate
           the safe set rather than hunt for a dangerous spelling; the same argument applies to a
           partial conversion. An UNDECLARED file carrying the construct fails this -- it is a new
           copy of a defensive read. So does a DECLARED one that no longer carries it, because the
           docblock above then misstates which rails are still exposed, and a reader would believe
           it. */
        $found = [];

        foreach ($this->firstPartyPhpFiles() as $relative) {
            if ($relative === 'app/Support/Settings/StockNotificationSettings.php') {
                /* The accessor's own docblock quotes the construct it replaced, which is the one
                   place that SHOULD state it. Excluded by name rather than silently, so a reader
                   can see the exclusion -- CLAUDE.md 3 on a census satisfied by prose about its
                   own subject. */
                continue;
            }

            if (str_contains($this->sourceWithoutComments(base_path($relative)), self::HAND_ROLLED_DECODE)) {
                $found[] = $relative;
            }
        }

        sort($found);
        $declared = self::DECLARED_RESIDUAL;
        sort($declared);

        $this->assertSame($declared, $found,
            'The population of files that still decode the `notification` setting by hand has '
            . 'changed. If a file was ADDED it is a new copy of a defensive read and belongs on the '
            . 'accessor. If one was REMOVED the conversion is welcome -- delete it from '
            . 'DECLARED_RESIDUAL and from this test\'s docblock, which is what tells a reader which '
            . 'rails are still exposed to an already-stored bad shape. Found: '
            . implode(', ', $found));
    }

    /** @return list<string> every first-party PHP file under `app/`. */
    private function firstPartyPhpFiles(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
            }
        }

        sort($files);

        return $files;
    }

    #[Test]
    public function test_the_writer_states_the_shape_rather_than_merely_requiring_the_field(): void
    {
        $source = $this->sourceWithoutComments(base_path('app/Http/Controllers/SettingController.php'));

        $this->assertStringNotContainsString("\$rules['notification'] = 'required';", $source,
            'GAP-387: `StockSettings()` still validates this key with a bare `required`, which '
            . 'answers ABSENCE and not SHAPE. That is the writer half of the defect.');
    }
}
