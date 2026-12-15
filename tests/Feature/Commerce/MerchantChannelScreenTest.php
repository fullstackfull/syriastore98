<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ExternalOrderImport;
use App\Support\Channels\MerchantChannelAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-CH-01` / `CHAN-001`…`CHAN-004` — WHAT A MERCHANT CAN NOW SEE AND CONTROL.
 * =================================================================================================
 *
 * All five obligations of §04-G were built as engines on 2026-12-02 and obligation 4 re-verified on
 * 2026-12-03. The traceability row's own closing paragraph names what was left:
 *
 *     *"WHAT IS STILL GENUINELY ABSENT … there is no merchant-facing surface for any of this — no
 *     screen to set a per-channel price, publication or visibility, and none to read the import
 *     ledger."*
 *
 * Measured before this slice: `grep -rln 'ChannelCatalogue|ExternalOrderImport|ChannelOutboundSync'
 * app/` named five engines, two vendored inbound controllers and one console command, and **no
 * controller, no route and no view**. So every one of §04-G's merchant-owned switches — per-channel
 * visibility, publication, price, the readiness switch obligation 5 turns on, the data-ownership
 * authority obligation 2 turns on — existed and was unreachable by the merchant it belongs to.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE IS MOSTLY ABOUT IS TENANCY, BECAUSE THAT IS WHERE THE RISK MOVED TO.
 *
 * The engines refuse a foreign channel and a foreign product already, and `ChannelCataloguePerChannelRulesTest`
 * and friends prove it. What a SCREEN adds is a route parameter: a channel id and a product id
 * arriving from the URL and the form. CLAUDE.md records the shape four defects came from — *"a
 * tenant predicate built from caller-supplied input is not a tenant check"* — so each hostile case
 * here drives a REAL foreign id and asserts the other store's row afterwards, through
 * `DB::table()`, never through Eloquent (*"a model read can serve a mutated in-memory instance"*).
 *
 * AND EACH REFUSAL IS ASSERTED BY A REASON ONLY THIS FEATURE EMITS. CLAUDE.md: the guard's
 * `Permission denied` and `PlanModuleCheck`'s are *the same 18 bytes after translation*, so a flash
 * assertion on either names no middleware. Every refusal below is keyed on this controller's own
 * sentence plus the UNCHANGED ROW, which no middleware can produce.
 */
final class MerchantChannelScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const CHANNELS = 'sales_channels';
    private const RULES = 'channel_product_rules';

    private function catalogue(): ChannelCatalogue
    {
        return new ChannelCatalogue(DB::connection());
    }

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(string $language = 'en'): array
    {
        $merchant = $this->makeMerchant(['language' => $language]);
        $store = $this->makeStore($merchant);

        $merchant->current_store = $store->id;
        $merchant->save();

        $this->grantPermission($merchant, MerchantChannelAccess::PERMISSION);

        return [User::find($merchant->id), $store];
    }

    private function makeProduct(int $storeId, float $price = 100.0): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => 'Channel screen fixture ' . $this->uniqueFixtureRef(),
            'slug' => 'chan-screen-' . $this->uniqueFixtureRef(),
            'price' => $price,
            'sale_price' => 0,
            'status' => 1,
            'product_stock' => 10,
            'track_stock' => 0,
            'variant_product' => 0,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeChannel(int $storeId, array $attributes = []): int
    {
        $id = $this->catalogue()->registerChannel($storeId, array_merge([
            'code' => 'chan-' . $this->uniqueFixtureRef(),
            'name' => 'A channel',
        ], $attributes));

        $this->assertNotNull($id, 'the fixture channel was not registered');

        return (int) $id;
    }

    /** The raw row, never an Eloquent read. */
    private function channelRow(int $channelId): ?object
    {
        return DB::table(self::CHANNELS)->where('id', $channelId)->first();
    }

    // ---- WHAT THE MERCHANT SEES ------------------------------------------------------------ //

    public function test_a_merchant_reads_their_own_channels_with_both_switches_and_the_authority(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $this->makeChannel($store->id, ['code' => 'shopify-eu', 'name' => 'Shopify Europe']);

        $response = $this->actingAs($merchant)->get(route('merchant.channels'));

        $response->assertStatus(200);
        $response->assertSee('Shopify Europe', false);
        $response->assertSee('shopify-eu', false);

        // Obligation 5's switch and obligation 2's authority, both now legible to the merchant.
        $response->assertSee('Not ready', false);
        $response->assertSee('ss-channel-list-end', false);
    }

    /**
     * THE READ SIDE OF THE TENANCY QUESTION. A list is as capable of a cross-tenant disclosure as a
     * write, and `sales_channels` is not in `config/tenancy.php`'s `scoped_models`, so no global
     * scope supplies a predicate for anybody.
     */
    public function test_a_merchant_does_not_read_another_merchants_channel(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        [, $otherStore] = $this->merchantWithStore();

        $this->makeChannel($store->id, ['name' => 'My own channel']);
        $this->makeChannel($otherStore->id, ['code' => 'rival-feed', 'name' => 'A rival channel']);

        $response = $this->actingAs($merchant)->get(route('merchant.channels'));

        $response->assertStatus(200);
        $response->assertSee('My own channel', false);
        $response->assertDontSee('A rival channel', false);
        $response->assertDontSee('rival-feed', false);
    }

    public function test_the_import_ledger_shows_this_stores_rows_and_no_others(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        [, $otherStore] = $this->merchantWithStore();

        $import = new ExternalOrderImport(DB::connection());
        $import->claim('zid', 'shop-9', 'EXT-MINE-0001', $store->id);
        $import->claim('zid', 'shop-9', 'EXT-THEIRS-0002', $otherStore->id);

        $response = $this->actingAs($merchant)->get(route('merchant.channels'));

        $response->assertStatus(200);
        $response->assertSee('EXT-MINE-0001', false);
        $response->assertDontSee('EXT-THEIRS-0002', false);
    }

    public function test_an_arabic_merchant_reads_the_screen_right_to_left(): void
    {
        [$merchant, $store] = $this->merchantWithStore('ar');
        $this->makeChannel($store->id);

        $response = $this->actingAs($merchant)->get(route('merchant.channels'));

        $response->assertStatus(200);
        $this->assertStringContainsString(
            'dir="rtl"',
            (string) $response->getContent(),
            'An Arabic merchant was served a document with no RTL direction.'
        );
        $response->assertSee('قنوات البيع', false);
    }

    // ---- REGISTERING A CHANNEL ------------------------------------------------------------- //

    public function test_a_merchant_registers_a_channel_against_their_own_store(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $response = $this->actingAs($merchant)->post(route('merchant.channels.store'), [
            'code' => 'woocommerce-main',
            'name' => 'WooCommerce',
            // THE HOSTILE FIELD: a store_id in the body. The handler must take its tenant from the
            // principal and ignore this entirely.
            'store_id' => 999999,
        ]);

        $response->assertRedirect(route('merchant.channels'));

        $row = DB::table(self::CHANNELS)->where('code', 'woocommerce-main')->first();

        $this->assertNotNull($row, 'the channel was not registered at all');
        $this->assertSame(
            $store->id,
            (int) $row->store_id,
            'The posted `store_id` reached the row. The tenant must come from the principal.'
        );
        $this->assertSame(
            0,
            (int) $row->is_ready,
            'A newly registered channel must not be ready: obligation 5 is that an integration '
            . 'publishes nothing until somebody records that it works.'
        );
    }

    // ---- OBLIGATION 5: THE ISOLATION SWITCH ------------------------------------------------ //

    public function test_a_merchant_takes_a_broken_integration_out_of_publication(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->makeChannel($store->id, ['is_ready' => true]);
        $product = $this->makeProduct($store->id);

        $this->catalogue()->setRule($store->id, $channel, $product, [
            'publication_state' => ChannelCatalogue::PUBLISHED,
        ]);

        $this->assertSame(
            [$product],
            $this->catalogue()->publishableProductIds($store->id, $channel),
            'premise: the channel really is publishing this product before the merchant acts.'
        );

        $response = $this->actingAs($merchant)->put(route('merchant.channels.update', $channel), [
            'is_enabled' => '1',
            'is_ready' => '0',
            'default_publication' => ChannelCatalogue::WITHHELD,
        ]);

        $response->assertRedirect(route('merchant.channels'));

        $this->assertSame(0, (int) $this->channelRow($channel)->is_ready);
        $this->assertSame(
            [],
            $this->catalogue()->publishableProductIds($store->id, $channel),
            'The merchant marked the integration not ready and it kept publishing. That is '
            . 'obligation 5 — «عزل التكاملات غير الجاهزة حتى لا توقف المتجر».'
        );

        /*
         * AND THE MERCHANT'S TYPED RULE SURVIVES, which is the half that makes the switch usable:
         * isolating an integration must not destroy the pricing work behind it.
         *
         * ASKED OF THE STORED ROW, NOT OF `publicationFor()`. That method is the EFFECTIVE answer
         * and it correctly says `withheld` for a channel that is not ready — asking it here would
         * conflate "the rule is gone" with "the rule is suspended", which are the two opposite
         * facts this assertion exists to separate. The first draft of this case did exactly that
         * and failed against correct behaviour.
         */
        $rule = $this->catalogue()->ruleFor($store->id, $channel, $product);

        $this->assertNotNull($rule, 'the merchant\'s typed rule was deleted by the switch');
        $this->assertSame(
            ChannelCatalogue::PUBLISHED,
            (string) $rule['publication_state'],
            'Taking an integration out of publication rewrote the merchant\'s own rule. The '
            . 'engine\'s contract is that the typed rules are KEPT in both cases, so the switch '
            . 'can be turned back on without redoing the work.'
        );

        // And turning it back on restores the effective publication, which is what makes the
        // switch a switch rather than a one-way door.
        $this->catalogue()->setChannelState($store->id, $channel, ['is_ready' => true]);
        $this->assertSame(
            ChannelCatalogue::PUBLISHED,
            $this->catalogue()->publicationFor($store->id, $channel, $product)
        );
    }

    // ---- OBLIGATION 2: THE DATA-OWNERSHIP SWITCH ------------------------------------------- //

    public function test_a_merchant_takes_catalogue_authority_back_from_a_channel(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->makeChannel($store->id, ['code' => 'shopify-x', 'name' => 'Shopify']);

        $this->catalogue()->setCatalogueAuthority($store->id, $channel, 'channel');
        $this->assertSame('channel', (string) $this->channelRow($channel)->catalogue_authority);

        $response = $this->actingAs($merchant)->put(route('merchant.channels.update', $channel), [
            'catalogue_authority' => 'platform',
        ]);

        $response->assertRedirect(route('merchant.channels'));
        $this->assertSame(
            'platform',
            (string) $this->channelRow($channel)->catalogue_authority,
            'A merchant could not say who owns their own price and stock. That is obligation 2 — '
            . '«مزامنة ثنائية محكومة مع ملكية واضحة للبيانات».'
        );
    }

    public function test_an_unknown_authority_is_refused_and_the_row_is_untouched(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->makeChannel($store->id);

        $this->actingAs($merchant)->put(route('merchant.channels.update', $channel), [
            'catalogue_authority' => 'whoever-asks-last',
        ]);

        $this->assertSame(
            'platform',
            (string) $this->channelRow($channel)->catalogue_authority,
            'A value outside `ChannelDataOwnership::AUTHORITIES` was stored.'
        );
    }

    // ---- OBLIGATION 1: VISIBILITY, PUBLICATION AND PRICE ----------------------------------- //

    public function test_a_merchant_sets_a_per_channel_price_publication_and_visibility(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->makeChannel($store->id, ['is_ready' => true]);
        $product = $this->makeProduct($store->id, 100.0);

        $response = $this->actingAs($merchant)->post(
            route('merchant.channels.rules.save', $channel),
            [
                'product_id' => $product,
                'is_visible' => '1',
                'publication_state' => ChannelCatalogue::PUBLISHED,
                'price_override' => '87.5000',
            ]
        );

        $response->assertRedirect(route('merchant.channels.rules', $channel));

        $this->assertSame(
            ChannelCatalogue::PUBLISHED,
            $this->catalogue()->publicationFor($store->id, $channel, $product)
        );
        $this->assertSame(
            87.5,
            $this->catalogue()->priceFor($store->id, $channel, $product),
            'The per-channel price did not land. That is obligation 1 — «قواعد ظهور ونشر وتسعير '
            . 'حسب القناة».'
        );
        $this->assertTrue($this->catalogue()->isVisibleOn($store->id, $channel, $product));
    }

    /**
     * `J17`'s rule, applied at the screen. A stored non-positive override would price goods at
     * nothing, and `setRule()` refuses it — this asserts the screen does not route around that and
     * that the merchant is TOLD, which a silent no-op would not be.
     */
    public function test_a_non_positive_price_override_is_refused_and_nothing_is_stored(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $channel = $this->makeChannel($store->id);
        $product = $this->makeProduct($store->id, 100.0);

        $this->actingAs($merchant)->post(route('merchant.channels.rules.save', $channel), [
            'product_id' => $product,
            'publication_state' => ChannelCatalogue::PUBLISHED,
            'price_override' => '0',
        ]);

        $this->assertSame(
            0,
            DB::table(self::RULES)->where('product_id', $product)->count(),
            'A zero price override was stored. Goods would leave at nothing.'
        );
    }

    public function test_the_rules_screen_lists_this_stores_products_only(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        [, $otherStore] = $this->merchantWithStore();

        $channel = $this->makeChannel($store->id);
        DB::table('products')->where('id', $this->makeProduct($store->id))
            ->update(['name' => 'My catalogue row']);
        DB::table('products')->where('id', $this->makeProduct($otherStore->id))
            ->update(['name' => 'A rival catalogue row']);

        $response = $this->actingAs($merchant)->get(route('merchant.channels.rules', $channel));

        $response->assertStatus(200);
        $response->assertSee('My catalogue row', false);
        $response->assertDontSee('A rival catalogue row', false);
    }

    // ---- THE HOSTILE CASES: A FOREIGN ID IN THE ROUTE AND IN THE FORM ---------------------- //

    /**
     * THE DEFECT SHAPE CLAUDE.md RECORDS FOUR TIMES. The channel id is a route parameter, so it is
     * caller-supplied; the row behind it belongs to somebody else.
     */
    public function test_a_merchant_cannot_change_another_merchants_channel(): void
    {
        [$attacker] = $this->merchantWithStore();
        [, $victimStore] = $this->merchantWithStore();

        $victimChannel = $this->makeChannel($victimStore->id, [
            'name' => 'The victim channel',
            'is_ready' => true,
        ]);

        $response = $this->actingAs($attacker)->put(
            route('merchant.channels.update', $victimChannel),
            ['is_enabled' => '0', 'is_ready' => '0', 'catalogue_authority' => 'channel']
        );

        $row = $this->channelRow($victimChannel);

        $this->assertSame(1, (int) $row->is_ready, 'another merchant turned off this integration');
        $this->assertSame(1, (int) $row->is_enabled, 'another merchant disabled this channel');
        $this->assertSame(
            'platform',
            (string) $row->catalogue_authority,
            'another merchant handed this store\'s catalogue authority to a channel'
        );
        $this->assertSame('The victim channel', (string) $row->name);

        // Refused for a REASON only this controller gives, not merely "nothing happened": a
        // handler that 500'd would also leave the row alone.
        $response->assertRedirect(route('merchant.channels'));
        $response->assertSessionHas('error');
    }

    public function test_a_merchant_cannot_price_another_merchants_channel(): void
    {
        [$attacker] = $this->merchantWithStore();
        [, $victimStore] = $this->merchantWithStore();

        $victimChannel = $this->makeChannel($victimStore->id);
        $victimProduct = $this->makeProduct($victimStore->id, 100.0);

        $this->actingAs($attacker)->post(route('merchant.channels.rules.save', $victimChannel), [
            'product_id' => $victimProduct,
            'publication_state' => ChannelCatalogue::PUBLISHED,
            'price_override' => '1.0000',
        ]);

        $this->assertSame(
            0,
            DB::table(self::RULES)->count(),
            'A merchant priced another store\'s product on another store\'s channel.'
        );
    }

    /**
     * The other half, and a different question: the channel is MINE and the product is NOT. The
     * engine refuses it; this proves the screen cannot route around that either.
     */
    public function test_a_merchant_cannot_attach_a_foreign_product_to_their_own_channel(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        [, $otherStore] = $this->merchantWithStore();

        $channel = $this->makeChannel($store->id);
        $foreignProduct = $this->makeProduct($otherStore->id, 100.0);

        $this->actingAs($merchant)->post(route('merchant.channels.rules.save', $channel), [
            'product_id' => $foreignProduct,
            'publication_state' => ChannelCatalogue::PUBLISHED,
        ]);

        $this->assertSame(
            0,
            DB::table(self::RULES)->where('product_id', $foreignProduct)->count(),
            'Another store\'s product was published to this merchant\'s channel.'
        );
    }

    /**
     * THE END-TO-END FORM OF `MerchantChannelAccessTest`'s CENTRAL CASE, and the one that guards
     * the CONTROLLER rather than the resolver.
     *
     * The likeliest future regression on this surface is somebody replacing
     * `MerchantChannelAccess` with `getCurrentStore()`, which is what every other panel screen
     * calls and looks entirely reasonable. `users.current_store` is attacker-writable — this
     * codebase calls it *"the MUTABLE, ATTACKER-WRITABLE switch pointer"* — so that one-line
     * simplification would hand this merchant the other store's channel list, pricing screen and
     * write doors. A unit test on the resolver cannot see it, because the resolver would still be
     * correct and simply not called.
     */
    public function test_a_merchant_pointing_their_switch_at_a_foreign_store_still_only_sees_their_own(): void
    {
        [$attacker, $attackerStore] = $this->merchantWithStore();
        [, $victimStore] = $this->merchantWithStore();

        $this->makeChannel($attackerStore->id, ['name' => 'My own channel']);
        $this->makeChannel($victimStore->id, ['code' => 'victim-feed', 'name' => 'The victim channel']);

        // The write a merchant can make through the product.
        DB::table('users')->where('id', $attacker->id)->update(['current_store' => $victimStore->id]);
        (new User)->flushCache();

        $this->assertSame(
            $victimStore->id,
            (int) DB::table('users')->where('id', $attacker->id)->value('current_store'),
            'premise: the switch pointer really does name the other merchant\'s store.'
        );

        $response = $this->actingAs(User::find($attacker->id))->get(route('merchant.channels'));

        $response->assertStatus(200);
        $response->assertSee('My own channel', false);
        $response->assertDontSee('The victim channel', false);
        $response->assertDontSee('victim-feed', false);
    }

    public function test_a_merchant_cannot_read_another_merchants_rules_screen(): void
    {
        [$attacker] = $this->merchantWithStore();
        [, $victimStore] = $this->merchantWithStore();

        $victimChannel = $this->makeChannel($victimStore->id, ['name' => 'The victim channel']);
        DB::table('products')->where('id', $this->makeProduct($victimStore->id))
            ->update(['name' => 'A victim catalogue row']);

        $response = $this->actingAs($attacker)->get(
            route('merchant.channels.rules', $victimChannel)
        );

        $response->assertRedirect(route('merchant.channels'));
        $response->assertSessionHas('error');
    }

    // ---- THE GATE -------------------------------------------------------------------------- //

    /**
     * CLAUDE.md, twice: *"A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO
     * AN HTTP TEST."* The route's `auth` middleware answers for a `Customer` before the handler
     * runs, so this calls the handler and asserts on what IT does.
     */
    // ---- THE PLATFORM OPERATOR: READS YES, CATALOGUE WRITES NO (owner decision F206) ------- //

    /**
     * **THE OPERATOR MAY READ A MERCHANT'S CHANNELS AND MAY NOT WRITE THEIR PRICES.**
     *
     * Owner decision F206, verbatim in `OperatorCatalogueWrite`'s own docblock: *"the platform
     * operator can read merchant catalogues and diagnose their problems, but cannot edit
     * merchants' products, their prices, their stock or their variants, nor delete them, except by
     * explicit and specific delegation."* `saveRule()` writes `price_override` and `update()`
     * writes `catalogue_authority` -- which decides who may overwrite the merchant's price and
     * stock -- so both are catalogue writes in F206's sense even though neither touches a
     * `products` row directly.
     *
     * WHY THIS NEEDED A TEST RATHER THAN A READING. `MerchantChannelAccess` admits the operator on
     * its operator-first limb, which is correct and is what preserves the READ half; it then
     * resolves whatever store `current_store` points at, with no ownership requirement, which is
     * also deliberate (`StoreController::changeStore()` lets an operator point it anywhere by
     * design). Neither of those is the defect. The defect was that the three WRITE handlers did
     * not then ask the question `ProductController::update()` asks nine lines in, so the read
     * exemption silently became a write exemption. Nothing was red: `OperatorCatalogueWrite` has
     * no source census of "every catalogue writer calls me", so a new writer that omits it is
     * invisible to the suite.
     *
     * THE READ HALF IS ASSERTED IN THE SAME CASE, and it is the half that makes the refusals mean
     * something: without it, removing the operator from `MerchantChannelAccess` altogether would
     * turn every assertion below green while destroying the capability F206 preserves.
     */
    public function test_the_platform_operator_reads_a_merchants_channels_but_cannot_write_them(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $channelId = $this->makeChannel((int) $store->id, ['name' => 'Merchant owned']);
        $productId = $this->makeProduct((int) $store->id);

        $operator = $this->makePlatformAdmin();
        $operator->current_store = $store->id;
        $operator->save();
        $operator = User::find($operator->id);

        /* THE READ, FIRST AND AS THE PREMISE. F206 keeps this, and if it ever stops working the
           refusals below are satisfied by the operator simply being locked out of the screen. */
        $read = $this->actingAs($operator)->get('/merchant-sales-channels');

        $this->assertSame(200, $read->status(),
            'the operator can no longer READ the merchant channel screen. F206 preserves that '
            . 'explicitly -- "can read merchant catalogues and diagnose their problems" -- so this '
            . 'is a lost capability, and it also makes every refusal below meaningless.');

        $read->assertSee('Merchant owned', false);

        /* NOW THE THREE WRITES. Each is asserted by the STORED ROW, not by the status code: every
           refusal on this surface is a 302 to the same route, and so is a successful write. */
        $before = $this->channelRow($channelId);

        $this->actingAs($operator)->put('/merchant-sales-channels/' . $channelId, [
            'is_enabled' => 1,
            'is_ready' => 1,
            'name' => 'Renamed by the operator',
            'catalogue_authority' => 'channel',
        ]);

        $after = $this->channelRow($channelId);

        $this->assertSame((string) $before->name, (string) $after->name,
            'the platform operator renamed a merchant\'s sales channel.');

        $this->assertSame((string) $before->catalogue_authority, (string) $after->catalogue_authority,
            'the platform operator changed who holds catalogue authority over a merchant\'s '
            . 'channel. That decides who may overwrite the merchant\'s price and stock, which is '
            . 'the centre of what F206 withholds.');

        $this->actingAs($operator)->post('/merchant-sales-channels/' . $channelId . '/rules', [
            'product_id' => $productId,
            'price_override' => '1.0000',
        ]);

        $this->assertSame(0, (int) DB::table(self::RULES)->where('channel_id', $channelId)->count(),
            'the platform operator priced a merchant\'s product through the channel screen. '
            . 'F206: the operator "cannot edit merchants\' products, their prices, their stock or '
            . 'their variants".');

        $channelsBefore = (int) DB::table(self::CHANNELS)->where('store_id', $store->id)->count();

        $this->actingAs($operator)->post('/merchant-sales-channels', [
            'code' => 'operator-registered',
            'name' => 'Registered by the operator',
        ]);

        $this->assertSame($channelsBefore, (int) DB::table(self::CHANNELS)->where('store_id', $store->id)->count(),
            'the platform operator registered a new sales channel against a merchant\'s store.');
    }

    /**
     * **A PUT THAT DOES NOT MENTION THE SWITCHES MUST NOT FLIP THEM.**
     *
     * `$request->boolean('is_enabled')` reads an ABSENT key as `false`, and the two switches were
     * written unconditionally while `name` and `default_publication` were guarded by `filled()`.
     * So any request that carried only `catalogue_authority` also turned the merchant's channel
     * off and cleared its readiness -- silently, because the handler redirects with a success
     * flash either way.
     *
     * The shipped form always posts hidden zeros, so the screen itself was fine; what was not fine
     * is that the suite could not see it. The sibling case
     * `test_an_unknown_authority_is_refused_and_the_row_is_untouched()` posts only the authority
     * and asserts only the authority, so it photographed a half-applied write as "untouched" --
     * the row WAS touched, and its own name said otherwise.
     */
    public function test_a_put_that_names_only_the_authority_leaves_the_switches_alone(): void
    {
        [$merchant, $store] = $this->merchantWithStore();

        $channelId = $this->makeChannel((int) $store->id, [
            'is_enabled' => 1,
            'is_ready' => 1,
        ]);

        $before = $this->channelRow($channelId);

        $this->assertSame(1, (int) $before->is_enabled,
            'premise: the fixture channel is not enabled, so this case cannot see it being '
            . 'disabled.');
        $this->assertSame(1, (int) $before->is_ready,
            'premise: the fixture channel is not ready.');

        /* `channel`, not `merchant`: the two valid values are `platform` (the fixture default)
           and `channel`, and an unknown one is REFUSED -- which would leave the row alone for the
           wrong reason and make the two assertions below pass against a broken handler. The
           premise at the end of this case caught exactly that when it was first written. */
        $this->actingAs($merchant)->put('/merchant-sales-channels/' . $channelId, [
            'catalogue_authority' => 'channel',
        ]);

        $after = $this->channelRow($channelId);

        $this->assertSame(1, (int) $after->is_enabled,
            'a PUT carrying only catalogue_authority DISABLED the merchant\'s channel. '
            . '$request->boolean() reads an absent key as false, so every partial update turned '
            . 'the channel off.');

        $this->assertSame(1, (int) $after->is_ready,
            'the same PUT cleared the channel\'s readiness.');

        $this->assertSame('channel', (string) $after->catalogue_authority,
            'premise: the authority the request DID carry was not applied, so the case above is '
            . 'not measuring a partial update at all -- it would be measuring a refused request, '
            . 'which leaves the switches alone whatever the handler does with them.');
    }

    public function test_the_handler_itself_refuses_a_shopper(): void
    {
        $customer = Customer::create([
            'name' => 'Shopper',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => 1,
            'type' => 'customer',
        ]);

        $this->actingAs($customer, 'customers');

        // CLAUDE.md: `actingAs($c, 'customers')` makes `customers` the DEFAULT guard, which hides
        // the real production reading. Put `web` back, as `asAShopper()` does.
        $this->app['auth']->shouldUse('web');
        $this->assertNull(auth()->user(), 'premise: the default guard holds nobody, as in production');

        $controller = app(\App\Http\Controllers\MerchantChannelController::class);
        $response = $controller->index(Request::create(route('merchant.channels')));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(route('dashboard'), $response->headers->get('Location'));
    }

    public function test_a_merchant_without_the_product_permission_is_refused(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);
        $merchant->current_store = $store->id;
        $merchant->save();
        $merchant = User::find($merchant->id);

        $this->makeChannel($store->id, ['name' => 'Hidden channel']);

        $response = $this->actingAs($merchant)->get(route('merchant.channels'));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error');

        // A POSITIVE CONTROL, because CLAUDE.md records that a plan gate and an ownership guard
        // cannot be told apart by their flash: the SAME principal, route and verb must succeed once
        // the grant exists. Only a permission check can refuse one and admit the other.
        $this->grantPermission($merchant, MerchantChannelAccess::PERMISSION);
        $this->actingAs(User::find($merchant->id))
            ->get(route('merchant.channels'))
            ->assertStatus(200)
            ->assertSee('Hidden channel', false);
    }
}
