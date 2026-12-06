<?php

namespace Tests\Feature\Commerce;

use App\Models\Category;
use App\Models\User;
use App\Services\Commerce\BackorderPromises;
use App\Support\Commerce\BackorderPolicy;
use App\Support\Help\ContextualHelp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-006` (`GAP-182`) — THE STORE'S DEFAULT BACKORDER CHOICE AND THE PROMISED DATE: A SCREEN, A
 * WAY IN, A WRITE THAT CHANGES WHAT NEW PRODUCTS LAND WITH, AND A DATE A MERCHANT READS BACK.
 * =================================================================================================
 *
 * «الطلب المسبق الاختياري والصريح.» / *optional and explicit pre-order*, with `INV-004`
 * «منع البيع فوق المتاح افتراضياً» / *prevent selling above available by default* beside it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO CASES THIS FILE EXISTS FOR, AND BOTH ARE ABOUT WHAT MUST **NOT** HAPPEN
 * -------------------------------------------------------------------------------------------------
 *
 *   * {@see test_the_store_default_does_not_touch_a_product_that_already_exists}. The whole slice is
 *     safe only because the default is read at CREATE time. A sweep over
 *     `products.stock_order_status` would be a stock business-rule change on live data — which
 *     `CLAUDE.md` §2 reserves to the owner and `J74` rules out in the same words — and it is the
 *     single most plausible "improvement" a later reader would make to this code.
 *   * {@see test_a_promised_date_grants_no_permission}. A date is information about an
 *     already-permitted sale. If it ever became a second way to permit an oversell, there would be
 *     two vocabularies for the column that decides whether a shop can sell what it does not have.
 *
 * AND THE REFUSALS ARE KEYED ON THE REASON. Every door here answers 302 — the permission gate, the
 * unchosen-operator limb, and each of the five save refusals. A 302 from a gate and a 302 from a
 * missing row are the same status and opposite facts.
 *
 * THE DOCUMENT IS READ FROM THE RAW TABLE. `Setting` and `Product` are both outside
 * `config/tenancy.php`'s `scoped_models`, so no global scope filters either and an Eloquent read in
 * a test body answers against whichever tenant happens to be resolved — the false reading CLAUDE.md
 * records a cart test getting, reporting a row deleted while the table still held it.
 */
class BackorderPolicyScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * A merchant who can reach the policy screen and the product form.
     *
     * @return array{merchant:User,store:\App\Models\Store,category:Category}
     */
    private function merchant(): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();

        foreach (['Manage Products', 'Edit Products', 'Create Product'] as $permission) {
            $this->grantPermission(User::find($merchant->id), $permission);
        }

        $merchant = User::find($merchant->id);
        $merchant->plan_id = DB::table('plans')->insertGetId([
            'name' => 'inv006-plan-' . uniqid(),
            'price' => 0,
            'themes' => '[]',
            'max_products' => 1000,
            'storage_limit' => '100',
            'shipping_method' => 'off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $merchant->current_store = $store->id;
        $merchant->save();

        Cache::forget('admin_details');

        return [
            'merchant' => User::find($merchant->id),
            'store' => $store,
            'category' => $this->category($store->id),
        ];
    }

    private function category(int $storeId): Category
    {
        return Category::withoutGlobalScopes()->create([
            'name' => 'Shoes-' . uniqid(),
            'slug' => 'c-' . uniqid(),
            'store_id' => $storeId,
            'created_by' => 1,
        ]);
    }

    /** A stock-tracked product with an explicit backorder choice. A raw insert — see below. */
    private function product(int $storeId, int $categoryId, string $choice, int $stock = 0): int
    {
        /*
         * `DB::table()` AND NOT `Product::create()`, measured rather than preferred: `created_by`
         * and `track_stock` are not on `Product`'s fillable set and both columns are NOT NULL, so
         * `create()` silently drops them and the INSERT fails.
         */
        return DB::table('products')->insertGetId([
            'name' => 'P-' . uniqid(),
            'slug' => 'p-' . uniqid(),
            'category_id' => $categoryId,
            'price' => 10,
            'track_stock' => 1,
            'product_stock' => $stock,
            'stock_order_status' => $choice,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function document(int $storeId): array
    {
        $raw = DB::table('settings')
            ->where('store_id', $storeId)
            ->where('name', BackorderPromises::SETTING_NAME)
            ->value('value');

        return is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    }

    private function body($response): string
    {
        return (string) preg_replace('/\s+/', ' ', $response->getContent());
    }

    // ───────────────────────────────────────────────────────────────── THE SCREEN AND THE WAY IN

    public function test_the_screen_renders_and_starts_at_the_strict_default(): void
    {
        $f = $this->merchant();

        $response = $this->actingAs($f['merchant'])->get(route('backorder-policy.index'));

        $this->assertNotSame(404, $response->getStatusCode(),
            'the route does not exist, so every other case here measures a 404');
        $this->assertNotSame(500, $response->getStatusCode(), 'the screen 500s');
        $this->assertSame(200, $response->getStatusCode(),
            'the screen did not render for a merchant holding Manage Products');

        $body = $this->body($response);

        $this->assertStringContainsString('What new products start with', $body);
        $this->assertStringContainsString('No products allow backorders', $body,
            'the empty state is missing, so a shop with no permissive product reads a blank table');

        $this->assertSame(
            BackorderPolicy::NOT_ALLOW,
            BackorderPromises::defaultChoiceFor($f['store']->id),
            'a store that has set nothing does not start at the strict choice. INV-004 is "prevent '
            . 'selling above available BY DEFAULT", so the floor is the shipped behaviour and not '
            . 'a preference'
        );
    }

    public function test_the_stock_screen_links_to_the_policy_screen(): void
    {
        $f = $this->merchant();

        $body = $this->body($this->actingAs($f['merchant'])->get(route('inventory.index')));

        $this->assertStringContainsString(
            route('backorder-policy.index'),
            $body,
            'the stock screen no longer links to the backorder policy, so the feature is reachable '
            . 'only by typing a URL — and no census here can ask about a screen nothing links to'
        );
    }

    public function test_the_screen_has_a_contextual_help_surface(): void
    {
        $this->assertSame(
            'inventory',
            ContextualHelp::surfaceForRoute('backorder-policy.index'),
            'the policy screen resolves no help surface, so ContextualHelpPanelCoverageTest counts '
            . 'it as an unanswered merchant screen'
        );
    }

    public function test_a_principal_without_the_read_permission_is_refused_by_the_gate(): void
    {
        $f = $this->merchant();

        $stranger = $this->makeMerchant();
        $this->makeStore($stranger);
        $stranger = User::find($stranger->id);
        $stranger->current_store = $f['store']->id;
        $stranger->save();

        $response = $this->actingAs($stranger)->get(route('backorder-policy.index'));

        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertSame('Permission denied.', session('error'),
            'the refusal did not come from the permission gate, and a 302 is also what "no store '
            . 'is selected" and the web stack answer');
    }

    public function test_setting_the_default_requires_the_write_permission(): void
    {
        $f = $this->merchant();

        $reader = $this->makeMerchant();
        $this->makeStore($reader);
        $this->grantPermission(User::find($reader->id), 'Manage Products');
        $reader = User::find($reader->id);
        $reader->current_store = $f['store']->id;
        $reader->save();

        $this->actingAs($reader)->post(route('backorder-policy.default'), [
            'choice' => BackorderPolicy::ALLOW,
        ]);

        $this->assertSame('Permission denied.', session('error'));
        $this->assertSame(
            BackorderPolicy::NOT_ALLOW,
            BackorderPromises::defaultChoiceFor($f['store']->id),
            'a principal holding only the READ permission raised their store\'s oversell default'
        );
    }

    // ───────────────────────────────────────────────────────────────────────── THE STORE DEFAULT

    public function test_the_merchant_raises_the_default_and_a_new_product_lands_with_it(): void
    {
        $f = $this->merchant();

        $this->actingAs($f['merchant'])->post(route('backorder-policy.default'), [
            'choice' => BackorderPolicy::NOTIFY_CUSTOMER,
        ]);

        $this->assertNotNull(session('success'), 'the save was refused: ' . (string) session('error'));

        $this->assertSame(
            BackorderPolicy::NOTIFY_CUSTOMER,
            BackorderPromises::defaultChoiceFor($f['store']->id),
            'the stated default did not reach the store\'s own document'
        );

        /*
         * THE BEHAVIOURAL ASSERTION, AND IT IS THE POINT OF THE WHOLE SLICE. A caller that posts no
         * choice at all -- which is what the shipped Flutter admin app does, measured: it writes
         * this column NOWHERE -- now lands the merchant's stated default rather than the hard-coded
         * floor. `BackorderPolicy::forCreateInStore()` is asked at every first-party create writer.
         */
        $this->assertSame(
            BackorderPolicy::NOTIFY_CUSTOMER,
            BackorderPolicy::forCreateInStore(null, BackorderPromises::defaultChoiceFor($f['store']->id)),
            'a create with no posted choice ignores the store default, so the setting is stored and '
            . 'honoured by nothing'
        );

        $this->assertSame(
            BackorderPolicy::NOT_ALLOW,
            BackorderPolicy::forCreateInStore(BackorderPolicy::NOT_ALLOW, BackorderPolicy::ALLOW),
            'the store default overruled an explicit posted choice. A merchant choosing on the form '
            . 'is the most specific statement there is'
        );
    }

    public function test_an_unrecognised_default_is_refused_and_the_floor_stands(): void
    {
        $f = $this->merchant();

        foreach ([['choice' => 'oversell_please'], ['choice' => ''], ['choice' => '1'], []] as $posted) {
            $this->actingAs($f['merchant'])->post(route('backorder-policy.default'), $posted);

            $this->assertSame('Choose one of the three backorder options.', session('error'));
        }

        $this->assertSame(BackorderPolicy::NOT_ALLOW, BackorderPromises::defaultChoiceFor($f['store']->id));
    }

    /**
     * THE CASE THE SLICE IS SAFE BECAUSE OF.
     *
     * The default is read at CREATE time and nothing sweeps existing rows. A later reader
     * "finishing the feature" by applying it across the catalogue would be making the live
     * stock-rule change this whole design avoids.
     */
    public function test_the_store_default_does_not_touch_a_product_that_already_exists(): void
    {
        $f = $this->merchant();

        $strict = $this->product($f['store']->id, $f['category']->id, BackorderPolicy::NOT_ALLOW);

        $this->actingAs($f['merchant'])->post(route('backorder-policy.default'), [
            'choice' => BackorderPolicy::ALLOW,
        ]);

        $this->assertSame(
            BackorderPolicy::NOT_ALLOW,
            DB::table('products')->where('id', $strict)->value('stock_order_status'),
            'raising the store default rewrote a product\'s own stored choice. That is a stock '
            . 'business-rule change on live data, which CLAUDE.md reserves to the owner and J74 '
            . 'rules out in the same words'
        );
    }

    public function test_the_default_is_this_stores_and_not_another_stores(): void
    {
        $f = $this->merchant();

        $other = $this->makeMerchant();
        $otherStore = $this->makeStore($other);
        $this->grantPermission(User::find($other->id), 'Edit Products');
        $other = User::find($other->id);
        $other->current_store = $otherStore->id;
        $other->save();

        $this->actingAs($other)->post(route('backorder-policy.default'), [
            'choice' => BackorderPolicy::ALLOW,
        ]);

        $this->assertSame(BackorderPolicy::ALLOW, BackorderPromises::defaultChoiceFor($otherStore->id),
            'premise: the other store did not store its default, so this case is about nothing');

        $this->assertSame(
            BackorderPolicy::NOT_ALLOW,
            BackorderPromises::defaultChoiceFor($f['store']->id),
            'one store\'s oversell default is answered for another. `Setting` is outside '
            . 'scoped_models, so its global scope adds no predicate and the explicit store_id is '
            . 'the whole control'
        );
    }

    // ────────────────────────────────────────────────────────────────────── THE PROMISED DATE

    public function test_only_products_that_already_allow_backorders_are_listed(): void
    {
        $f = $this->merchant();

        $strict = $this->product($f['store']->id, $f['category']->id, BackorderPolicy::NOT_ALLOW);
        $permissive = $this->product($f['store']->id, $f['category']->id, BackorderPolicy::ALLOW);
        $legacy = $this->product($f['store']->id, $f['category']->id, '');

        $strictName = DB::table('products')->where('id', $strict)->value('name');
        $permissiveName = DB::table('products')->where('id', $permissive)->value('name');
        $legacyName = DB::table('products')->where('id', $legacy)->value('name');

        $body = $this->body($this->actingAs($f['merchant'])->get(route('backorder-policy.index')));

        $this->assertStringContainsString($permissiveName, $body,
            'a product that allows backorders is not offered a date, so the screen is empty for '
            . 'exactly the products it is for');

        $this->assertStringNotContainsString($strictName, $body,
            'a product that REFUSES a backorder is offered a promised date, which implies the date '
            . 'grants something');

        $this->assertStringNotContainsString($legacyName, $body,
            'a legacy row with no stated choice is listed as though it had an explicit permission. '
            . 'J74 inverted exactly that default: the absence of a decision refuses, so '
            . '`whereNot(... not_allow)` would have been the wrong predicate');
    }

    public function test_a_merchant_promises_a_date_and_reads_it_back_on_the_stock_screen(): void
    {
        $f = $this->merchant();

        $product = $this->product($f['store']->id, $f['category']->id, BackorderPolicy::NOTIFY_CUSTOMER);
        $date = now()->addDays(30)->format('Y-m-d');

        $this->actingAs($f['merchant'])->post(route('backorder-policy.promise', ['product' => $product]), [
            'available_from' => $date,
        ]);

        $this->assertSame('Date saved.', session('success'),
            'the promise was refused: ' . (string) session('error'));

        $this->assertSame($date, BackorderPromises::promisedDateFor($f['store']->id, $product));

        $this->assertSame(
            ['promised' => [(string) $product => $date]],
            $this->document($f['store']->id),
            'what reached the store\'s own settings document is not the promise'
        );

        $body = $this->body($this->actingAs($f['merchant'])->get(route('inventory.index')));

        $this->assertStringContainsString('data-ss-backorder-promise="' . $product . '"', $body,
            'the promised date is not shown on the stock screen, so a merchant stores a date and '
            . 'reads it back only on the screen that wrote it');
        $this->assertStringContainsString($date, $body);
    }

    public function test_clearing_the_field_removes_the_promise(): void
    {
        $f = $this->merchant();

        $product = $this->product($f['store']->id, $f['category']->id, BackorderPolicy::ALLOW);

        $this->actingAs($f['merchant'])->post(route('backorder-policy.promise', ['product' => $product]), [
            'available_from' => now()->addDays(10)->format('Y-m-d'),
        ]);
        $this->assertNotNull(BackorderPromises::promisedDateFor($f['store']->id, $product),
            'premise: no promise was stored, so the removal is about nothing');

        $this->actingAs($f['merchant'])->post(route('backorder-policy.promise', ['product' => $product]), [
            'available_from' => '',
        ]);

        $this->assertSame('Date removed.', session('success'));
        $this->assertNull(BackorderPromises::promisedDateFor($f['store']->id, $product));
    }

    public function test_removing_a_promise_that_is_not_there_writes_nothing(): void
    {
        $f = $this->merchant();

        $product = $this->product($f['store']->id, $f['category']->id, BackorderPolicy::ALLOW);

        $response = $this->actingAs($f['merchant'])
            ->post(route('backorder-policy.promise', ['product' => $product]), ['available_from' => '']);

        $this->assertNotSame(500, $response->getStatusCode(),
            'the first write for a store with no settings row is a 500 — the measured shape of the '
            . 'defect found in ProductBundleDefinitions::forget(): an unconditional write with no '
            . 'resolved owner against settings.created_by, a string column with no nullable() and '
            . 'no default');

        $this->assertSame('Date removed.', session('success'));
        $this->assertSame([], $this->document($f['store']->id),
            'a store that only ever clears now carries a document row');
    }

    public function test_a_date_is_refused_when_it_has_passed_or_is_absurd_or_is_not_a_real_day(): void
    {
        $f = $this->merchant();

        $product = $this->product($f['store']->id, $f['category']->id, BackorderPolicy::ALLOW);

        foreach ([
            [now()->subDay()->format('Y-m-d'), 'Choose a date that has not already passed.'],
            [now()->addDays(BackorderPromises::HORIZON_DAYS + 5)->format('Y-m-d'), 'That date is too far ahead to promise a shopper.'],
            /* THE LOOSE PARSER ANSWERS 3 MARCH FOR THIS, so a merchant's typo would become a
               different promise than the one they read back. The round-trip comparison refuses it. */
            ['2099-02-31', 'Give a date as a real calendar day.'],
            ['31/12/2099', 'Give a date as a real calendar day.'],
            ['tomorrow', 'Give a date as a real calendar day.'],
        ] as [$posted, $expected]) {
            $this->actingAs($f['merchant'])
                ->post(route('backorder-policy.promise', ['product' => $product]), ['available_from' => $posted]);

            $this->assertSame($expected, session('error'), 'posted: ' . $posted);
        }

        $this->assertSame([], $this->document($f['store']->id));
    }

    public function test_today_is_a_legitimate_promise(): void
    {
        $f = $this->merchant();

        $product = $this->product($f['store']->id, $f['category']->id, BackorderPolicy::ALLOW);

        $this->actingAs($f['merchant'])->post(route('backorder-policy.promise', ['product' => $product]), [
            'available_from' => now()->format('Y-m-d'),
        ]);

        $this->assertSame(
            'Date saved.',
            session('success'),
            'today was refused as "already passed", so the comparison is against the moment the '
            . 'request arrived rather than against the day'
        );
    }

    public function test_a_date_that_has_passed_stops_being_answered_without_a_sweep(): void
    {
        $f = $this->merchant();

        $product = $this->product($f['store']->id, $f['category']->id, BackorderPolicy::ALLOW);

        /*
         * WRITTEN STRAIGHT INTO THE DOCUMENT, because the handler refuses a past date -- which is
         * the point: a promise goes stale by the calendar moving, not by anybody posting it.
         */
        DB::table('settings')->insert([
            'name' => BackorderPromises::SETTING_NAME,
            'value' => json_encode(['promised' => [(string) $product => now()->subDay()->format('Y-m-d')]]),
            'store_id' => $f['store']->id,
            'created_by' => $f['merchant']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertNull(
            BackorderPromises::promisedDateFor($f['store']->id, $product),
            'a promise that has passed is still answered, so a shopper would be told a product is '
            . 'available from a date in the past'
        );

        $body = $this->body($this->actingAs($f['merchant'])->get(route('inventory.index')));

        $this->assertStringNotContainsString('data-ss-backorder-promise', $body);
    }

    // ──────────────────────────────────────────────────────────────────────── TENANT ISOLATION

    public function test_another_stores_product_cannot_be_promised_a_date(): void
    {
        $f = $this->merchant();

        $other = $this->makeMerchant();
        $otherStore = $this->makeStore($other);
        $foreign = $this->product($otherStore->id, $this->category($otherStore->id)->id, BackorderPolicy::ALLOW);

        $this->actingAs($f['merchant'])->post(route('backorder-policy.promise', ['product' => $foreign]), [
            'available_from' => now()->addDays(5)->format('Y-m-d'),
        ]);

        $this->assertSame(
            'That product is not in your store.',
            session('error'),
            'a foreign product was accepted, or it was reported as MISSING rather than as another '
            . 'store\'s — two different facts'
        );

        $this->assertSame([], $this->document($f['store']->id));
        $this->assertSame([], $this->document($otherStore->id),
            'the promise was written into the OTHER store\'s document, which is the cross-tenant '
            . 'write this predicate exists to refuse');
    }

    public function test_a_product_that_does_not_exist_is_reported_as_gone(): void
    {
        $f = $this->merchant();

        $this->actingAs($f['merchant'])->post(route('backorder-policy.promise', ['product' => 99999999]), [
            'available_from' => now()->addDays(5)->format('Y-m-d'),
        ]);

        $this->assertSame('That product no longer exists.', session('error'));
    }

    // ──────────────────────────────────────────────────── THE DATE GRANTS NOTHING, AND NOR DOES IT

    /**
     * A date is information about an already-permitted sale and must never become a permission.
     *
     * Driven against `BackorderPolicy::permitsOversell()` itself — the method
     * `ProductStockService::mustNotOversell()` and `PaymentController::assertStockAvailable()` both
     * ask — rather than against a screen, because the screen could stop showing the date without
     * the permission changing and vice versa.
     */
    public function test_a_promised_date_grants_no_permission(): void
    {
        $f = $this->merchant();

        $strict = $this->product($f['store']->id, $f['category']->id, BackorderPolicy::NOT_ALLOW);

        DB::table('settings')->insert([
            'name' => BackorderPromises::SETTING_NAME,
            'value' => json_encode([
                'default' => BackorderPolicy::ALLOW,
                'promised' => [(string) $strict => now()->addDays(5)->format('Y-m-d')],
            ]),
            'store_id' => $f['store']->id,
            'created_by' => $f['merchant']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = DB::table('products')->where('id', $strict)->first();

        $this->assertFalse(
            BackorderPolicy::permitsOversell($row),
            'a stored promise, or a permissive STORE DEFAULT, made a product that refuses '
            . 'backorders sellable beyond its stock. That would be a second oversell vocabulary for '
            . 'the one column the sale gate reads, which ARCH-002 forbids and J74 rules out: '
            . '"overselling must require explicit permission"'
        );
    }

    // ──────────────────────────────────────────────────────────────────────────── BOTH LANGUAGES

    public function test_the_screen_renders_in_arabic(): void
    {
        $f = $this->merchant();

        $response = $this->actingAs($f['merchant'])
            ->withSession(['LANGUAGE' => 'ar'])
            ->get(route('backorder-policy.index'));

        $this->assertSame(200, $response->getStatusCode());

        $body = $this->body($response);

        /*
         * THE LOCALE GOES THROUGH THE SESSION. `SetLocate` runs on the whole `web` group and
         * re-reads the language every request, so an `App::setLocale()` in a test body is
         * overwritten before the view renders -- and an ABSENCE assertion then holds against an
         * English page. The premise is therefore asserted POSITIVELY first.
         */
        $this->assertStringContainsString('سياسة الطلبات الخلفية', $body,
            'the page did not arrive in Arabic, so every Arabic assertion below is about an '
            . 'English page');

        $this->assertStringContainsString('ما تبدأ به المنتجات الجديدة', $body);

        $this->assertStringNotContainsString('What new products start with', $body,
            'an English string survives on the Arabic page, so a key is missing from ar.json — '
            . 'which renders at HTTP 200 with English words in it and no error anywhere');
    }
}
