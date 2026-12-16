<?php

namespace Tests\Feature\Merchant;

use App\Models\Product;
use App\Models\User;
use App\Support\Commerce\MarketDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002` / `GAP-186` — THE MERCHANT PRICE-LIST CRUD SURFACE.
 * =================================================================================================
 *
 * Drives the four panel routes end to end: the screen opens, a created list REACHES THE CHARGE, an
 * update and a delete take effect, a posted id or product of ANOTHER store is a no-op / refusal, and
 * a principal with neither ownership nor the permission is refused at the handler. The panel routes
 * sit behind `['auth','xss','setlocate','verified']`, so each request `actingAs()` a verified
 * `web`-guard user, the way `Price002PolicyVisibilityTest` drives `/setting-form`.
 */
final class Price002PriceListUiTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $owner;

    private $store;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);

        [$merchant, $store] = $this->makeTenant();
        $this->owner = $merchant;
        $this->store = $store;
        Cache::flush();
    }

    private function product($store = null, float $price = 100.00, float $sale = 80.00): Product
    {
        $store = $store ?? $this->store;

        return Product::forceCreate([
            'name' => 'pl-ui-' . uniqid(), 'slug' => 'pl-ui-' . uniqid(),
            'price' => $price, 'sale_price' => $sale,
            'product_stock' => 50, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function unit($store, Product $product): float
    {
        return round((float) Product::ProductPrice($store->slug, $product->id), 2);
    }

    public function test_the_merchant_can_open_the_price_list_screen(): void
    {
        $response = $this->actingAs($this->owner)->get('price-lists');

        $response->assertStatus(200);
        $response->assertSee('Price Lists');
        $response->assertSee('New price list');
    }

    public function test_creating_a_price_list_through_the_ui_changes_the_charge(): void
    {
        $product = $this->product();
        $this->assertSame(80.00, $this->unit($this->store, $product), 'premise: pre-list charge is 80.00.');

        $response = $this->actingAs($this->owner)->post('price-lists', [
            'product_id' => $product->id,
            'unit_price' => 60,
            'priority' => 0,
            'is_active' => 1,
        ]);

        $response->assertRedirect(route('price-lists.index'));

        $this->assertDatabaseHas('price_lists', [
            'store_id' => $this->store->id, 'product_id' => $product->id,
            'customer_group_id' => null, 'unit_price' => 60,
        ]);

        // The UI wrote a store-wide row, so the engine charges it (no shopper logged in here ->
        // store-wide resolution). The whole loop: merchant form -> price_lists -> the charge.
        $this->assertSame(60.00, $this->unit($this->store, $product),
            'the price a merchant set in the UI did not reach Product::ProductPrice().');
    }

    public function test_updating_a_price_list_through_the_ui_takes_effect(): void
    {
        $product = $this->product();
        $id = DB::table('price_lists')->insertGetId([
            'store_id' => $this->store->id, 'product_id' => $product->id, 'variant_id' => 0,
            'customer_group_id' => null, 'unit_price' => 60, 'is_active' => 1, 'priority' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAs($this->owner)->put('price-lists/' . $id, [
            'unit_price' => 55, 'priority' => 2, 'is_active' => 1,
        ]);

        $response->assertRedirect(route('price-lists.index'));
        // Compared as a float: SQLite's type affinity stores a decimal without trailing zeros, so
        // the string form differs from MySQL's — the NUMBER is what matters.
        $this->assertSame(55.0, (float) DB::table('price_lists')->where('id', $id)->value('unit_price'));
        $this->assertSame(55.00, $this->unit($this->store, $product));
    }

    public function test_deleting_a_price_list_through_the_ui_removes_it(): void
    {
        $product = $this->product();
        $id = DB::table('price_lists')->insertGetId([
            'store_id' => $this->store->id, 'product_id' => $product->id, 'variant_id' => 0,
            'customer_group_id' => null, 'unit_price' => 60, 'is_active' => 1, 'priority' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAs($this->owner)->delete('price-lists/' . $id);

        $response->assertRedirect(route('price-lists.index'));
        $this->assertDatabaseMissing('price_lists', ['id' => $id]);
        $this->assertSame(80.00, $this->unit($this->store, $product), 'the charge did not revert after delete.');
    }

    public function test_a_merchant_cannot_update_or_delete_another_stores_row(): void
    {
        // Store A's own row.
        [$ownerA, $storeA] = $this->makeTenant();
        $productA = $this->product($storeA);
        $rowA = DB::table('price_lists')->insertGetId([
            'store_id' => $storeA->id, 'product_id' => $productA->id, 'variant_id' => 0,
            'customer_group_id' => null, 'unit_price' => 60, 'is_active' => 1, 'priority' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // This store's merchant posts store A's row id. The directory's `where('store_id', ...)`
        // makes it a no-op — the row is not theirs.
        $this->actingAs($this->owner)->put('price-lists/' . $rowA, ['unit_price' => 1, 'is_active' => 1]);
        $this->assertSame(60.0, (float) DB::table('price_lists')->where('id', $rowA)->value('unit_price'),
            'a merchant rewrote another store\'s price by posting its id.');

        $this->actingAs($this->owner)->delete('price-lists/' . $rowA);
        $this->assertDatabaseHas('price_lists', ['id' => $rowA]);
    }

    public function test_a_product_of_another_store_cannot_be_targeted(): void
    {
        [$ownerB, $storeB] = $this->makeTenant();
        $foreignProduct = $this->product($storeB);

        $response = $this->actingAs($this->owner)->post('price-lists', [
            'product_id' => $foreignProduct->id, 'unit_price' => 5, 'is_active' => 1,
        ]);

        $response->assertRedirect(route('price-lists.index'));
        $this->assertDatabaseMissing('price_lists', [
            'store_id' => $this->store->id, 'product_id' => $foreignProduct->id,
        ]);
        // ...and nothing was written under store B either (the attacker's own store is this store).
        $this->assertDatabaseMissing('price_lists', ['product_id' => $foreignProduct->id]);
    }

    public function test_a_principal_with_neither_ownership_nor_the_permission_is_refused(): void
    {
        // A staff user of this store: type not admin, created_by the owner, so `creatorId()` is the
        // owner and not self (not the owner limb), and `isAbleTo('Manage Product')` is false.
        $staff = $this->makeMerchant(['type' => 'staff', 'created_by' => $this->owner->id]);

        $response = $this->actingAs($staff)->get('price-lists');

        // The handler's own refusal — NOT the auth middleware (the staff user is authenticated and
        // verified). Keyed on the destination AND the reason, per CLAUDE.md.
        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error', __('Permission denied.'));

        // And the write doors refuse the same principal.
        $product = $this->product();
        $this->actingAs($staff)->post('price-lists', ['product_id' => $product->id, 'unit_price' => 1, 'is_active' => 1]);
        $this->assertDatabaseMissing('price_lists', ['product_id' => $product->id]);
    }

    /** FIX 2: a sub-cent unit price is rounded to 2 dp before storage (money is 2-dp here). */
    public function test_unit_price_is_rounded_to_two_decimals_on_create(): void
    {
        $product = $this->product();

        $this->actingAs($this->owner)->post('price-lists', [
            'product_id' => $product->id, 'unit_price' => 60.126, 'is_active' => 1,
        ])->assertRedirect(route('price-lists.index'));

        $stored = (float) DB::table('price_lists')
            ->where('store_id', $this->store->id)->where('product_id', $product->id)->value('unit_price');

        // Assert the STORED value is already 2-dp — NOT round($stored, 2), which would pass
        // vacuously whether or not the controller rounded (60.126 and 60.13 both round to 60.13).
        // Rounded to 4 dp the stored figure must be the 2-dp 60.13, not the posted 60.126.
        $this->assertSame(60.13, round($stored, 4),
            'the controller stored a sub-cent unit price unrounded (60.126); a 2-dp display and the '
            . 'stored figure then diverge and can flip the price explanation to reconciled => false.');
    }

    /**
     * FIX 4: a no-op update/delete (a nonexistent or foreign id — already cross-tenant-safe via the
     * directory's store_id predicate) flashes "not found" rather than falsely reporting success.
     */
    public function test_a_no_op_write_flashes_not_found_rather_than_success(): void
    {
        $missingId = 999999;

        $update = $this->actingAs($this->owner)->put('price-lists/' . $missingId, ['unit_price' => 5, 'is_active' => 1]);
        $update->assertRedirect(route('price-lists.index'));
        $update->assertSessionHas('error', __('That price list was not found in this store.'));
        $update->assertSessionMissing('success');

        $delete = $this->actingAs($this->owner)->delete('price-lists/' . $missingId);
        $delete->assertRedirect(route('price-lists.index'));
        $delete->assertSessionHas('error', __('That price list was not found in this store.'));
        $delete->assertSessionMissing('success');

        // A real row of this store still flashes success — the control that keeps the above honest.
        $product = $this->product();
        $id = DB::table('price_lists')->insertGetId([
            'store_id' => $this->store->id, 'product_id' => $product->id, 'variant_id' => 0,
            'customer_group_id' => null, 'unit_price' => 60, 'is_active' => 1, 'priority' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($this->owner)->put('price-lists/' . $id, ['unit_price' => 55, 'is_active' => 1])
            ->assertSessionHas('success', __('Price list updated.'));
    }

    /**
     * ========================================================================================
     * THE FOUR CASES BELOW CAME FROM AN INDEPENDENT REVIEW OF THE MARKETS AXIS (2026-12-15).
     * ========================================================================================
     *
     * Each one drives a defect the review FOUND rather than a property the change claimed, so each
     * is written to fail on the code as it was. Three of them are money writes on the same screen.
     */

    /**
     * F1 — AN UPDATE THAT DOES NOT MENTION THE MARKET MUST LEAVE IT ALONE.
     *
     * The handler read the posted market with `isset()`, which is FALSE for a key that is present
     * and null — and Laravel's global `ConvertEmptyStringsToNull` has already turned the select's
     * `<option value="">` into null. So an ABSENT field and a CLEARED field were one value, and the
     * handler passed `null` — *"every market"* — in both cases, defeating the `false` sentinel
     * `PriceListDirectory::update()` was given for exactly that distinction.
     *
     * THE CONSEQUENCE IS A PRICE, NOT A FLAG: the row falls to specificity 0, ties with the real
     * store-wide row and wins on the newer id, so a REGIONAL rate is charged to every shopper of
     * that store.
     *
     * THREE DIRECTIONS IN ONE CASE, because any two of them pass under some wrong implementation:
     * absent leaves it, an explicit empty string clears it, and a named market re-points it.
     */
    public function test_an_update_that_does_not_mention_the_market_leaves_it_alone(): void
    {
        $product = $this->product();
        $gulf = MarketDirectory::create($this->store->id, 'Gulf', 'gulf', true, true);
        $levant = MarketDirectory::create($this->store->id, 'Levant', 'levant', false, true);
        $this->assertGreaterThan(0, $gulf);
        $this->assertGreaterThan(0, $levant);

        $id = DB::table('price_lists')->insertGetId([
            'store_id' => $this->store->id, 'product_id' => $product->id, 'variant_id' => 0,
            'customer_group_id' => null, 'market_id' => $gulf, 'unit_price' => 52, 'is_active' => 1,
            'priority' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // (1) The field is not mentioned at all. The row's market must survive.
        $this->actingAs($this->owner)->put('price-lists/' . $id, ['unit_price' => 51, 'is_active' => 1])
            ->assertSessionHas('success', __('Price list updated.'));

        $this->assertSame(
            $gulf,
            (int) DB::table('price_lists')->where('id', $id)->value('market_id'),
            'an update that never mentioned the market CLEARED it, so a Gulf-only rate became the '
            . 'store-wide rate and is now charged to every shopper of this store.'
        );
        $this->assertSame(51.0, (float) DB::table('price_lists')->where('id', $id)->value('unit_price'),
            'premise: the update did not take effect at all, so the assertion above proves nothing.');

        // (2) The field IS mentioned, as the empty string the "All markets" option posts. Cleared.
        $this->actingAs($this->owner)->put('price-lists/' . $id, [
            'unit_price' => 51, 'is_active' => 1, 'market_id' => '',
        ])->assertSessionHas('success', __('Price list updated.'));

        $this->assertNull(
            DB::table('price_lists')->where('id', $id)->value('market_id'),
            'choosing "All markets" no longer clears the market, so the merchant cannot widen a row.'
        );

        // (3) And a named market re-points it, which is what keeps (1) from passing for the wrong
        //     reason — a handler that ignored the field entirely would satisfy (1) and fail here.
        $this->actingAs($this->owner)->put('price-lists/' . $id, [
            'unit_price' => 51, 'is_active' => 1, 'market_id' => $levant,
        ])->assertSessionHas('success', __('Price list updated.'));

        $this->assertSame($levant, (int) DB::table('price_lists')->where('id', $id)->value('market_id'));
    }

    /**
     * F1, THE VIEW HALF — A WITHDRAWN MARKET IS STILL AN OPTION ON ITS OWN ROW.
     *
     * `$markets` is `MarketDirectory::activeForStore()`, so a row pointing at a market the merchant
     * had since unticked matched NO rendered `<option>`. A non-multiple `<select>` submits its first
     * option when none is selected, and the first option is "All markets" — so saving the row's
     * PRICE silently widened it to every region. The controller sentinel is the control; this is
     * what keeps the merchant able to SEE and re-point the row.
     */
    public function test_the_row_form_offers_a_withdrawn_market_so_it_is_not_silently_cleared(): void
    {
        $product = $this->product();
        $gulf = MarketDirectory::create($this->store->id, 'Gulf', 'gulf', false, true);
        DB::table('price_lists')->insert([
            'store_id' => $this->store->id, 'product_id' => $product->id, 'variant_id' => 0,
            'customer_group_id' => null, 'market_id' => $gulf, 'unit_price' => 52, 'is_active' => 1,
            'priority' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Withdraw it: `activeForStore()` is now empty, which is the state that rendered no select.
        MarketDirectory::update($this->store->id, $gulf, 'Gulf', false);
        $this->assertSame(0, MarketDirectory::activeForStore($this->store->id)->count(), 'premise');

        $html = $this->actingAs($this->owner)->get('price-lists')->assertOk()->getContent();

        $this->assertStringContainsString('name="market_id"', (string) $html,
            'the row form renders no market select at all once every market is withdrawn, so saving '
            . "the row's price posts no market and the handler cannot tell that from \"All markets\".");
        $this->assertStringContainsString('value="' . $gulf . '" selected', (string) $html,
            "the row's own market is not offered as a selected option, so the browser submits the "
            . 'first option instead and the row is silently widened to every market.');
    }

    /**
     * F1, THE PREDICATE HALF — A WITHDRAWN MARKET CAN STILL BE SAVED ON ITS OWN ROW.
     *
     * The update door used `MarketDirectory::knows()`, which requires `is_active`. With it, a
     * merchant whose market had since been withdrawn could not save their own row AT ALL — not even
     * to change its price — and was told *"that market is not in this store"*, which was false.
     * `belongsTo()` names the same `store_id`, so the cross-tenant property is unchanged, and the
     * second half of this case is what proves that rather than the sentence.
     */
    public function test_a_withdrawn_market_can_still_be_saved_on_its_own_row_but_a_foreign_one_cannot(): void
    {
        $product = $this->product();
        $gulf = MarketDirectory::create($this->store->id, 'Gulf', 'gulf', false, true);
        $id = DB::table('price_lists')->insertGetId([
            'store_id' => $this->store->id, 'product_id' => $product->id, 'variant_id' => 0,
            'customer_group_id' => null, 'market_id' => $gulf, 'unit_price' => 52, 'is_active' => 1,
            'priority' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        MarketDirectory::update($this->store->id, $gulf, 'Gulf', false);

        $this->actingAs($this->owner)->put('price-lists/' . $id, [
            'unit_price' => 49, 'is_active' => 1, 'market_id' => $gulf,
        ])->assertSessionHas('success', __('Price list updated.'));

        $this->assertSame(49.0, (float) DB::table('price_lists')->where('id', $id)->value('unit_price'));
        $this->assertSame($gulf, (int) DB::table('price_lists')->where('id', $id)->value('market_id'));

        // THE CONTROL. Another store's market is refused, active or not — the property `belongsTo()`
        // must keep, and the reason the relaxation above is about `is_active` and nothing else.
        [, $storeB] = $this->makeTenant();
        $foreign = MarketDirectory::create($storeB->id, 'Gulf', 'gulf', false, true);

        $refusal = $this->actingAs($this->owner)->put('price-lists/' . $id, [
            'unit_price' => 48, 'is_active' => 1, 'market_id' => $foreign,
        ]);
        $refusal->assertSessionHas('error', __('That market is not in this store.'));
        $this->assertSame($gulf, (int) DB::table('price_lists')->where('id', $id)->value('market_id'),
            "another store's market was written onto this store's price row.");
        $this->assertSame(49.0, (float) DB::table('price_lists')->where('id', $id)->value('unit_price'),
            'the refusal happened AFTER the price was written, so the row was half-updated.');
    }

    /**
     * AN UNTICKED CHECKBOX POSTS NOTHING, so `$data['is_active'] ?? true` read an absent key as
     * "active" and UNTICKING "Active" ON THE ROW FORM DID NOTHING. Pre-existing, on the same screen
     * and in the same class of defect as F1, which is why it is fixed and pinned here.
     *
     * THE FIX IS IN THE VIEW, so the assertion is over the RENDERED FORM. A test that only posted
     * `is_active => 0` would pass on the broken page: the handler was always able to honour an
     * explicit zero — nothing ever sent it one.
     */
    public function test_the_active_checkbox_posts_a_zero_when_it_is_unticked(): void
    {
        $product = $this->product();
        DB::table('price_lists')->insert([
            'store_id' => $this->store->id, 'product_id' => $product->id, 'variant_id' => 0,
            'customer_group_id' => null, 'unit_price' => 60, 'is_active' => 1, 'priority' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $html = (string) $this->actingAs($this->owner)->get('price-lists')->assertOk()->getContent();

        // One companion in the single row's form, one in the create form. Counted rather than merely
        // found, because finding it once would pass with only the create form repaired.
        $this->assertSame(
            2,
            substr_count($html, '<input type="hidden" name="is_active" value="0">'),
            'an "Active" checkbox has no companion hidden input, so unticking it posts nothing and '
            . "the handler's `?? true` default silently keeps the row active."
        );
    }
}
