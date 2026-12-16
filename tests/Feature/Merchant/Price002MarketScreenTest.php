<?php

namespace Tests\Feature\Merchant;

use App\Support\Commerce\MarketDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002` — THE MARKETS SCREEN'S OWN GATE AND ITS FIVE DOORS, DRIVEN OVER HTTP.
 * =================================================================================================
 *
 * WRITTEN BECAUSE AN INDEPENDENT REVIEW ASKED THE RIGHT QUESTION AND THE ANSWER WAS "NOTHING".
 * `Price002MarketAxisTest` drives the pricing and the storefront pin; `Price002PriceListUiTest`
 * drives the price-list CRUD including its staff refusal. Between them, the five `store-markets.*`
 * routes were driven by NO test at all — so deleting the operator, owner or `Manage Product` limb of
 * `StoreMarketController::permits()` would have failed nothing, and a change to the markets screen
 * could not be told from a change to a dead one.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A HANDLER-LEVEL GATE NEEDS AN HTTP TEST **AND** A LANDED-PATH ASSERTION
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md records both halves of this trap, each from a measured defect:
 *
 *   * A handler check behind an `abort()`ing middleware is INVISIBLE to an HTTP test — the route
 *     answers 403 whether or not the handler checks anything (`GAP-307`). These five sit behind
 *     `['auth','xss','setlocate','verified']`, which REDIRECT rather than abort, so the handler is
 *     reached; `SecurityTestCase::satisfyUpdaterGate()` is what gets a `super admin` past `XSS`.
 *   * A status code is not a destination. Every gate here answers `redirect()->route('dashboard')`,
 *     which is an HTTP 200 on the dashboard — *"which a status-code assertion photographs as the
 *     screen"*. So every refusal below is keyed on the LANDED PATH **and** on the reason, because a
 *     gateless handler's own "not found" branch is also a 302.
 */
final class Price002MarketScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private $owner;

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

    /** The tenant owner reaches the screen; the five doors are the merchant's own. */
    public function test_the_tenant_owner_can_open_the_markets_screen(): void
    {
        MarketDirectory::create($this->store->id, 'Gulf', 'gulf', true, true);

        $response = $this->actingAs($this->owner)->get('store-markets');

        $response->assertOk();
        $response->assertSee('Gulf');
    }

    /**
     * THE WHOLE CRUD, IN ONE JOURNEY, because each door's effect is the next one's premise: a
     * created market is what `update` renames, what `default` promotes and what `destroy` removes.
     * Driving them separately would need four fixtures and would not prove they agree.
     */
    public function test_the_five_doors_create_rename_promote_and_remove_a_market(): void
    {
        // CREATE
        $this->actingAs($this->owner)->post('store-markets', [
            'name' => 'Gulf', 'code' => 'Gulf Region', 'is_active' => 1,
        ])->assertRedirect(route('store-markets.index'))->assertSessionHas('success', __('Market saved.'));

        $row = DB::table('store_markets')->where('store_id', $this->store->id)->first();
        $this->assertNotNull($row, 'the create door stored nothing.');
        // The handle is normalised: a merchant typing "Gulf Region" means one stable key.
        $this->assertSame('gulf-region', (string) $row->code);
        $this->assertSame(0, (int) $row->is_default, 'a market is not the default unless asked.');

        // RENAME + keep active
        $this->actingAs($this->owner)->put('store-markets/' . $row->id, [
            'name' => 'Gulf states', 'is_active' => 1,
        ])->assertSessionHas('success', __('Market updated.'));
        $this->assertSame('Gulf states', (string) DB::table('store_markets')->where('id', $row->id)->value('name'));

        // PROMOTE to default
        $this->actingAs($this->owner)->put('store-markets/' . $row->id . '/default')
            ->assertSessionHas('success', __('Default market updated.'));
        $this->assertSame(1, (int) DB::table('store_markets')->where('id', $row->id)->value('is_default'));

        // REMOVE
        $this->actingAs($this->owner)->delete('store-markets/' . $row->id)
            ->assertSessionHas('success', __('Market removed. Any prices set for it now apply in every market.'));
        $this->assertDatabaseMissing('store_markets', ['id' => $row->id]);
    }

    /**
     * THE GATE. A staff user of this very store — authenticated, verified, inside the tenant — with
     * neither ownership nor `Manage Product` is refused at the HANDLER, not by the middleware.
     *
     * Keyed on the destination AND the reason. `assertRedirect(route('dashboard'))` alone would also
     * pass for a handler that refused for a different reason, or for none.
     */
    public function test_a_staff_user_without_the_permission_is_refused_at_every_door(): void
    {
        $staff = $this->makeMerchant(['type' => 'staff', 'created_by' => $this->owner->id]);
        $existing = MarketDirectory::create($this->store->id, 'Gulf', 'gulf', true, true);

        $read = $this->actingAs($staff)->get('store-markets');
        $read->assertRedirect(route('dashboard'));
        $read->assertSessionHas('error', __('Permission denied.'));

        // And every WRITE door refuses the same principal and changes nothing.
        $this->actingAs($staff)->post('store-markets', [
            'name' => 'Levant', 'code' => 'levant', 'is_active' => 1,
        ])->assertSessionHas('error', __('Permission denied.'));
        $this->assertDatabaseMissing('store_markets', ['code' => 'levant']);

        $this->actingAs($staff)->put('store-markets/' . $existing, ['name' => 'Taken over', 'is_active' => 1])
            ->assertSessionHas('error', __('Permission denied.'));
        $this->assertSame('Gulf', (string) DB::table('store_markets')->where('id', $existing)->value('name'));

        $this->actingAs($staff)->delete('store-markets/' . $existing)
            ->assertSessionHas('error', __('Permission denied.'));
        $this->assertDatabaseHas('store_markets', ['id' => $existing]);
    }

    /**
     * ANOTHER MERCHANT'S MARKET IS NOT REACHABLE THROUGH THESE DOORS.
     *
     * `store_markets` has no model and therefore NO global scope, so every statement's own
     * `where('store_id', …)` is the entire control. The assertions re-read the raw row, not a
     * scoped Eloquent read — CLAUDE.md's rule for the eleven models that DO filter applies in
     * spirit here: an "it is gone" assertion must be asked of the table.
     */
    public function test_a_merchant_cannot_rename_promote_or_delete_another_stores_market(): void
    {
        [, $storeB] = $this->makeTenant();
        $foreign = MarketDirectory::create($storeB->id, 'Gulf', 'gulf', true, true);
        $this->assertGreaterThan(0, $foreign);

        $this->actingAs($this->owner)->put('store-markets/' . $foreign, ['name' => 'Mine now', 'is_active' => 1])
            ->assertSessionHas('error', __('That market was not found in this store.'));

        $this->actingAs($this->owner)->put('store-markets/' . $foreign . '/default')
            ->assertSessionHas('error', __('That market was not found in this store, or it is not active.'));

        $this->actingAs($this->owner)->delete('store-markets/' . $foreign)
            ->assertSessionHas('error', __('That market was not found in this store.'));

        $after = DB::table('store_markets')->where('id', $foreign)->first();
        $this->assertNotNull($after, "another store's market was deleted through this store's screen.");
        $this->assertSame('Gulf', (string) $after->name, "another store's market was renamed.");
        $this->assertSame((int) $storeB->id, (int) $after->store_id);
    }

    /**
     * A MARKET THAT IS ASKED TO BE BOTH THE DEFAULT AND WITHDRAWN IS REFUSED, NOT SILENTLY IGNORED.
     *
     * Found by the same review. `makeDefault()` requires `is_active = 1` — the default has to be a
     * market a shopper can be priced in — so the pair produced a market that was NOT the default
     * while the screen flashed "Market saved." The shipped form cannot reach it (its own default
     * for an unticked Active box is `true`), so this drives the hand-made POST that can.
     */
    public function test_a_withdrawn_market_cannot_be_asked_to_be_the_default(): void
    {
        $response = $this->actingAs($this->owner)->post('store-markets', [
            'name' => 'Gulf', 'code' => 'gulf', 'is_default' => 1, 'is_active' => 0,
        ]);

        $response->assertSessionHas('error', __('A withdrawn market cannot be the default one. Reopen it first, or save it without making it the default.'));
        $response->assertSessionMissing('success');
        $this->assertDatabaseMissing('store_markets', ['code' => 'gulf']);

        // THE CONTROL: the same POST with Active on is accepted and IS the default, so the refusal
        // above is about the contradiction and not about `is_default` being refused outright.
        $ok = $this->actingAs($this->owner)->post('store-markets', [
            'name' => 'Gulf', 'code' => 'gulf', 'is_default' => 1, 'is_active' => 1,
        ]);
        $ok->assertSessionHas('success', __('Market saved.'));
        $this->assertSame(
            1,
            (int) DB::table('store_markets')->where('store_id', $this->store->id)->where('code', 'gulf')->value('is_default')
        );
    }

    /**
     * WITHDRAWING A MARKET RETURNS ITS PRICE ROWS TO THE STORE-WIDE RATE, AND SAYS SO.
     *
     * `MarketDirectory::delete()` clears `price_lists.market_id` for the deleted market. That is a
     * MONEY WRITE behind a delete — a regional rate becomes the every-market rate — and it is by
     * design, disclosed on the screen. Driven here because the review flagged it as the one place
     * "tidy the region list" moves a price.
     */
    public function test_removing_a_market_returns_its_price_rows_to_the_store_wide_rate(): void
    {
        $market = MarketDirectory::create($this->store->id, 'Gulf', 'gulf', true, true);
        $other = MarketDirectory::create($this->store->id, 'Levant', 'levant', false, true);

        $mine = DB::table('price_lists')->insertGetId([
            'store_id' => $this->store->id, 'product_id' => 4242, 'variant_id' => 0,
            'customer_group_id' => null, 'market_id' => $market, 'unit_price' => 52, 'is_active' => 1,
            'priority' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $untouched = DB::table('price_lists')->insertGetId([
            'store_id' => $this->store->id, 'product_id' => 4242, 'variant_id' => 0,
            'customer_group_id' => null, 'market_id' => $other, 'unit_price' => 55, 'is_active' => 1,
            'priority' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->owner)->delete('store-markets/' . $market)
            ->assertSessionHas('success', __('Market removed. Any prices set for it now apply in every market.'));

        $this->assertNull(DB::table('price_lists')->where('id', $mine)->value('market_id'),
            "the deleted market's price row still points at a market that no longer exists.");
        $this->assertSame($other, (int) DB::table('price_lists')->where('id', $untouched)->value('market_id'),
            'the delete cleared a row belonging to a DIFFERENT market.');
    }
}
