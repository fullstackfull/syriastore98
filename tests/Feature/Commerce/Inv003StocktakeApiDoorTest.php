<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\StocktakeController;
use App\Models\Customer;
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
use Tests\Support\StripsSourceComments;

/**
 * `INV-003` — WHO MAY MOVE A STOCK FIGURE FROM A PHONE, AND WHAT A REFUSAL LEAVES BEHIND.
 * =================================================================================================
 *
 * `POST api/admin/stocktake/count` and `POST api/admin/stocktake/adjust` are the first doors on this
 * API whose PURPOSE is to change `products.product_stock`. Every other writer changes it while doing
 * something else. So the question this file asks is not *"does the handler check"* — it is *"what is
 * in the column after each refusal"*, asserted on the column itself rather than on a response.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR PRINCIPALS, AND WHY A MERCHANT ALONE PROVES NOTHING
 * -------------------------------------------------------------------------------------------------
 *
 * `custom.auth` resolves a Sanctum token and logs its owner into whichever guard matches the
 * **tokenable class**: `Customer` → `customers`, `User` → `web`, `DeliveryBoy` → `deliveryboy`. So a
 * merchant's, a shopper's and a driver's token all PASS the middleware, and only the handler's own
 * `auth('web')` + `instanceof User` pair tells them apart. **A customer-token probe cannot test the
 * trap**: a `Customer` takes the SAFE branch of the shape that produced thirty-one measured defects
 * in this codebase, which is why the driver case exists beside it.
 *
 * The fourth is the one no middleware can catch: **another tenant's merchant, with a perfectly valid
 * `web` token, naming this store in `?store_id=`**. {@see \App\Support\Api\AdminApiStore::forPrincipal()}
 * intersects the asked-for id with the stores the principal owns, so the refusal is an EMPTY SET and
 * not a comparison between the caller's own two values.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PERMISSION PAIR IS THE PART A SINGLE-NAME TEST WOULD MISS
 * -------------------------------------------------------------------------------------------------
 *
 * `GET` asks `Manage Products`; both writes ask `Edit Products`. An employee holding only the read
 * name may LOOK at the figures and may not MOVE them — and the failure mode if that drifted is
 * silent, because every merchant and every operator passes limbs 1 and 2 of the gate and would never
 * notice. Driven here on a store-scoped employee, in both directions.
 *
 * @see \App\Http\Controllers\Api\StocktakeApiController
 * @see \App\Http\Controllers\StocktakeController  the web twin whose gate method this door calls
 */
class Inv003StocktakeApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const READ_URI = '/api/admin/stocktake';

    private const COUNT_URI = '/api/admin/stocktake/count';

    private const ADJUST_URI = '/api/admin/stocktake/adjust';

    /**
     * A SHOPPER'S TOKEN PASSES `custom.auth` AND IS REFUSED BY THE GATE.
     *
     * It is logged into `customers`, so `auth('web')` stays null. A customer token takes the SAFE
     * branch of that shape, which is why the driver case below exists as well.
     */
    public function test_a_shoppers_token_is_refused_on_all_three_doors(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->makeProduct($store, 'Olive soap', 9);

        $customer = Customer::create([
            'name' => 'Shopper',
            'email' => 'shopper-stocktake@example.com',
            'password' => bcrypt('secret-password'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        $this->assertEveryDoorRefuses($customer, $store, $product, StocktakeOutcomes::NOT_AUTHORISED);
    }

    /** A DRIVER'S TOKEN, which is the probe a customer token cannot be. */
    public function test_a_drivers_token_is_refused_the_same_way(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->makeProduct($store, 'Olive soap', 9);

        $driver = DeliveryBoy::create([
            'name' => 'Driver',
            'email' => 'driver-stocktake@example.com',
            'password' => bcrypt('secret-password'),
            'phone_number' => '0100000000',
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        $this->assertEveryDoorRefuses($driver, $store, $product, StocktakeOutcomes::NOT_AUTHORISED);
    }

    /**
     * ANOTHER TENANT'S MERCHANT, NAMING THIS STORE, IS REFUSED — AND THE REFUSAL IS AN EMPTY SET.
     *
     * The intruder holds a valid `web` token and passes `custom.auth`, passes `instanceof User`, and
     * would pass limb 2 of the gate (they ARE their own tenant root). What refuses them is the STORE
     * resolution, which is why this door asks for the store before the permission.
     *
     * **MUTATION THAT MATTERS:** replacing `AdminApiStore::forPrincipal()`'s intersection with a bare
     * `where('id', $asked)` reddens this case and leaves the rest of the file green.
     */
    public function test_another_tenants_merchant_naming_this_store_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->makeProduct($store, 'Olive soap', 9);

        [$intruder, $theirStore] = $this->makeTenant();
        $intruderUser = User::find($intruder->id);
        $this->grantPermission($intruderUser, StocktakeController::READ_PERMISSION);
        $this->grantPermission($intruderUser, StocktakeController::WRITE_PERMISSION);
        Cache::forget('admin_details');

        $this->assertNotSame((int) $store->id, (int) $theirStore->id);

        $this->assertEveryDoorRefuses(
            User::find($intruder->id),
            $store,
            $product,
            StocktakeOutcomes::NO_STORE
        );
    }

    /**
     * A PRODUCT OF ANOTHER STORE IS REFUSED BY ITS OWN SENTENCE, AND THE FIGURE DOES NOT MOVE.
     *
     * `Product` carries a `StoreScope` and is in NO `scoped_models` list, so the scope adds no
     * predicate for any principal and `Product::find($id)` reaches every tenant's catalogue — the S19
     * stock drain. The `store_id` comparison in the handler is the whole control.
     */
    public function test_a_product_of_another_store_is_refused_and_nothing_is_written(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $user = User::find($merchant->id);
        $this->grantPermission($user, StocktakeController::WRITE_PERMISSION);
        Cache::forget('admin_details');

        [, $theirStore] = $this->makeTenant();
        $theirProduct = $this->makeProduct($theirStore, 'Their soap', 40);

        foreach ([
            self::COUNT_URI => ['counted' => 1, 'shown' => 40],
            self::ADJUST_URI => ['delta' => -39, 'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST],
        ] as $uri => $body) {
            $response = $this->bearer(User::find($merchant->id))->postJson($uri, $body + [
                'store_id' => $store->id,
                'product_id' => $theirProduct->id,
            ]);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri);
            $this->assertSame(
                StocktakeOutcomes::FOREIGN_PRODUCT,
                $response->json('data.outcome'),
                $uri . ' refused another store\'s product for a reason other than its tenancy'
            );
        }

        $this->assertSame(
            40,
            (int) DB::table('products')->where('id', $theirProduct->id)->value('product_stock'),
            'another store\'s figure moved'
        );
    }

    /**
     * AN OPERATOR WHO HAS NAMED NO MERCHANT IS REFUSED, WHICH IS NARROWER THAN THE WEB TWIN.
     *
     * `OperatorStoreSelection::reportStoreId()` can resolve a real merchant's tenant for a
     * `super admin` who has chosen nobody — `getCurrentStore()` answers a literal `1`, and store 1 is
     * a real merchant's store. `AdminApiStore::forPrincipal()` answers NULL for an operator who names
     * no store, so this door refuses where the browser would serve.
     *
     * **THE STORE IS DELIBERATELY NOT NAMED, and the first draft of this case named it and passed a
     * read.** An operator's owned-store set is EVERY store by design — the resolver returns the whole
     * `stores` query for them — so `?store_id=X` serves X to an operator and that is the authorised
     * behaviour of an operator who HAS chosen a merchant. What is refused is the unchosen case, which
     * is the only one this door is narrower on. A case that named a store was therefore asserting the
     * opposite of the claim in its own name.
     */
    public function test_an_operator_who_named_no_merchant_is_refused(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->makeProduct($store, 'Olive soap', 9);

        $operator = $this->makeMerchant(['type' => 'super admin']);

        $this->assertEveryDoorRefuses($operator, $store, $product, StocktakeOutcomes::NO_STORE, false);
    }

    /**
     * AND AN OPERATOR WHO NAMES A MERCHANT IS SERVED, which is the other half and keeps the case
     * above honest: a resolver that refused every operator would pass it for the wrong reason.
     */
    public function test_an_operator_who_names_a_merchant_is_served(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->makeProduct($store, 'Olive soap', 9);

        $operator = $this->makeMerchant(['type' => 'super admin']);

        $response = $this->bearer($operator)->postJson(self::COUNT_URI . '?store_id=' . $store->id, [
            'product_id' => $product->id,
            'counted' => 7,
            'shown' => 9,
        ]);

        $this->assertSame(1, $response->json('status'));
        $this->assertSame(StocktakeOutcomes::COUNTED, $response->json('data.outcome'));
        $this->assertSame(7, $this->recorded($product));
    }

    /**
     * THE READ NAME ALONE OPENS THE READ DOOR AND NEITHER WRITE DOOR.
     *
     * The failure mode this guards is silent: every merchant and every operator passes limbs 1 and 2
     * of the gate, so a door that asked the READ name for a WRITE would behave identically for
     * everybody except an employee — and an employee is exactly who the pair exists for.
     */
    public function test_the_read_permission_alone_does_not_open_a_write_door(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->makeProduct($store, 'Olive soap', 9);

        $employee = $this->makeStaff(User::find($merchant->id), ['current_store' => $store->id]);
        $this->grantPermission($employee, StocktakeController::READ_PERMISSION);
        Cache::forget('admin_details');

        $this->assertNotSame(
            (int) $employee->id,
            (int) $employee->creatorId(),
            'PREMISE: staff must not be their own tenant root, or limb 2 would admit them'
        );

        $read = $this->bearer(User::find($employee->id))
            ->getJson(self::READ_URI . '?store_id=' . $store->id);

        $this->assertSame(1, $read->json('status'), 'the read name did not open the read door');
        $this->assertFalse($read->json('data.may_write'));

        foreach ([
            self::COUNT_URI => ['counted' => 1, 'shown' => 9],
            self::ADJUST_URI => ['delta' => -1, 'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST],
        ] as $uri => $body) {
            $response = $this->bearer(User::find($employee->id))->postJson($uri, $body + [
                'store_id' => $store->id,
                'product_id' => $product->id,
            ]);

            $this->assertSame(0, $response->json('status'), $uri . ' admitted the read permission');
            $this->assertSame(StocktakeOutcomes::NOT_AUTHORISED, $response->json('data.outcome'), $uri);
        }

        $this->assertSame(9, $this->recorded($product), 'an employee without the write name moved the figure');
    }

    /** And the write name opens both, which is the other half of the same claim. */
    public function test_the_write_permission_opens_both_write_doors_for_an_employee(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->makeProduct($store, 'Olive soap', 9);

        $employee = $this->makeStaff(User::find($merchant->id), ['current_store' => $store->id]);
        $this->grantPermission($employee, StocktakeController::READ_PERMISSION);
        $this->grantPermission($employee, StocktakeController::WRITE_PERMISSION);
        Cache::forget('admin_details');

        $count = $this->bearer(User::find($employee->id))->postJson(self::COUNT_URI, [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'counted' => 7,
            'shown' => 9,
        ]);

        $this->assertSame(1, $count->json('status'));
        $this->assertSame(StocktakeOutcomes::COUNTED, $count->json('data.outcome'));
        $this->assertSame(7, $this->recorded($product));

        $adjust = $this->bearer(User::find($employee->id))->postJson(self::ADJUST_URI, [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'delta' => -2,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_DAMAGED,
        ]);

        $this->assertSame(1, $adjust->json('status'));
        $this->assertSame(StocktakeOutcomes::ADJUSTED, $adjust->json('data.outcome'));
        $this->assertSame(5, $this->recorded($product));
    }

    /**
     * BOTH WRITES LAND IN THE AUDIT HISTORY, UNDER THE SAME SOURCE THE BROWSER USES.
     *
     * `SOURCE_STOCKTAKE` and not a fifth `admin_api` source, which is the one judgement in this door
     * worth a test of its own: a history filtered to the stocktake source would otherwise omit every
     * count a merchant filed from their phone, and *"when did I last count this?"* would answer with
     * half the truth.
     */
    public function test_both_writes_are_recorded_in_the_history_under_the_web_twins_own_source(): void
    {
        [$merchant, $store, $product] = $this->granted(9);

        $this->bearer(User::find($merchant->id))->postJson(self::COUNT_URI, [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'counted' => 7,
            'shown' => 9,
            'note' => 'counted at the depot',
        ]);

        $this->bearer(User::find($merchant->id))->postJson(self::ADJUST_URI, [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'delta' => -2,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_DAMAGED,
        ]);

        $rows = DB::table('stock_corrections')
            ->where('store_id', $store->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $rows);

        $this->assertSame(StockCorrections::SOURCE_STOCKTAKE, $rows[0]->source);
        $this->assertSame(StockCorrections::EVENT_STOCKTAKE_COUNT, $rows[0]->event);
        $this->assertSame(9, (int) $rows[0]->quantity_before);
        $this->assertSame(7, (int) $rows[0]->quantity_after);
        $this->assertSame('counted at the depot', $rows[0]->note);
        $this->assertSame((int) $merchant->id, (int) $rows[0]->actor_id);

        $this->assertSame(StockCorrections::SOURCE_STOCKTAKE, $rows[1]->source);
        $this->assertSame(StockCorrections::EVENT_ADJUSTMENT_DAMAGED, $rows[1]->event);
        $this->assertSame(7, (int) $rows[1]->quantity_before);
        $this->assertSame(5, (int) $rows[1]->quantity_after);
        $this->assertNull($rows[1]->note);
    }

    /**
     * A COUNT THAT AGREED IS RECORDED TOO, AND IT IS THE ROW A READER WOULD EXPECT TO BE ABSENT.
     *
     * Nothing was written to the stock column, so the easy reading is that there is nothing to
     * record. The row says *"the shelf was counted and it agreed"*, which is the answer to *"when did
     * I last count this?"* — and the web twin writes it for the same reason.
     */
    public function test_a_count_that_agreed_still_writes_a_history_row(): void
    {
        [$merchant, $store, $product] = $this->granted(9);

        $this->bearer(User::find($merchant->id))->postJson(self::COUNT_URI, [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'counted' => 9,
            'shown' => 9,
        ]);

        $row = DB::table('stock_corrections')->where('store_id', $store->id)->first();

        $this->assertNotNull($row, 'a count that agreed left no trace that it happened');
        $this->assertSame(StockCorrections::EVENT_STOCKTAKE_COUNT, $row->event);
        $this->assertSame(9, (int) $row->quantity_before);
        $this->assertSame(
            9,
            (int) $row->quantity_after,
            'before and after are the same figure on purpose: the table has no direction and no '
            . 'quantity column, so a row stating one position twice cannot be summed into anything'
        );
    }

    /**
     * `counted = 0` IS AN EMPTY SHELF AND IS ACCEPTED.
     *
     * This is the single most likely count after a write-off, and it is the case the shared
     * `AdminApiStore::integer()` coercion would have refused — its contract is *"null for a non-scalar
     * and for `<= 0`"*, which is right on a page number and wrong on a stock figure.
     */
    public function test_a_count_of_zero_is_a_real_count(): void
    {
        [$merchant, $store, $product] = $this->granted(4);

        $response = $this->bearer(User::find($merchant->id))->postJson(self::COUNT_URI, [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'counted' => 0,
            'shown' => 4,
        ]);

        $this->assertSame(1, $response->json('status'));
        $this->assertSame(StocktakeOutcomes::COUNTED, $response->json('data.outcome'));
        $this->assertSame(0, $this->recorded($product));
    }

    /**
     * THE FOUR VALUES THAT ARE NOT A FIGURE, EACH REFUSED, WITH THE COLUMN ASSERTED AFTERWARDS.
     *
     * `filter_var` rather than `is_numeric`, which accepts `'5.9'` — and MySQL coerces `'5abc'` to
     * row 5 in a `WHERE id = ?` comparison. An ARRAY is in the list because a JSON body can post one
     * and `is_numeric([7])` is false but `(int) [7]` is 1.
     */
    public function test_a_figure_that_is_not_an_integer_is_refused_and_writes_nothing(): void
    {
        [$merchant, $store, $product] = $this->granted(9);

        foreach (['7.5', '7abc', [7], true] as $i => $bad) {
            $response = $this->bearer(User::find($merchant->id))->postJson(self::COUNT_URI, [
                'store_id' => $store->id,
                'product_id' => $product->id,
                'counted' => $bad,
                'shown' => 9,
            ]);

            $this->assertSame(0, $response->json('status'), 'case ' . $i);
            $this->assertSame(StocktakeOutcomes::NO_COUNT, $response->json('data.outcome'), 'case ' . $i);
        }

        $this->assertSame(9, $this->recorded($product));
    }

    /** A negative count is refused: you cannot have counted minus three of anything. */
    public function test_a_negative_count_is_refused(): void
    {
        [$merchant, $store, $product] = $this->granted(9);

        $response = $this->bearer(User::find($merchant->id))->postJson(self::COUNT_URI, [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'counted' => -3,
            'shown' => 9,
        ]);

        $this->assertSame(0, $response->json('status'));
        $this->assertSame(StocktakeOutcomes::NO_COUNT, $response->json('data.outcome'));
        $this->assertSame(9, $this->recorded($product));
    }

    /**
     * `variant_id = -1` IS REFUSED RATHER THAN SILENTLY RETARGETED AT THE PRODUCT.
     *
     * The service does `max(0, $variantId)` and the web twin treats any non-positive value as *"the
     * product itself"* — safe in a browser, where the page reloads and shows which row moved. On a
     * phone a success for a figure the merchant did not name is a figure that moved somewhere they
     * cannot see.
     *
     * **MUTATION THAT MATTERS:** dropping the `< 0` arm of `postedVariant()` makes this case write the
     * PRODUCT's figure and report success.
     */
    public function test_a_negative_variant_id_is_refused_and_does_not_write_the_products_figure(): void
    {
        [$merchant, $store, $product] = $this->granted(9);

        $response = $this->bearer(User::find($merchant->id))->postJson(self::COUNT_URI, [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'variant_id' => -1,
            'counted' => 1,
            'shown' => 9,
        ]);

        $this->assertSame(0, $response->json('status'));
        $this->assertSame(StocktakeOutcomes::UNKNOWN_VARIANT, $response->json('data.outcome'));
        $this->assertSame(9, $this->recorded($product), 'the product\'s own figure was written instead');
    }

    /** A variant of another product is refused, which is the chain the handler relies on. */
    public function test_a_variant_of_another_product_is_refused(): void
    {
        [$merchant, $store, $product] = $this->granted(9);

        $other = $this->makeProduct($store, 'Other soap', 5);
        $foreignVariant = $this->makeVariant($store, $other, 'Large', 5);

        $response = $this->bearer(User::find($merchant->id))->postJson(self::COUNT_URI, [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'variant_id' => $foreignVariant,
            'counted' => 1,
            'shown' => 5,
        ]);

        $this->assertSame(0, $response->json('status'));
        $this->assertSame(StocktakeOutcomes::UNKNOWN_VARIANT, $response->json('data.outcome'));
        $this->assertSame(5, (int) DB::table('product_variants')->where('id', $foreignVariant)->value('stock'));
    }

    /**
     * A LEGACY VARIANT WITH NO `store_id` IS STILL COUNTABLE, AND THE LIST STILL OFFERS IT.
     *
     * `product_variants.store_id` is nullable and only the merchant product form fills it, so an
     * imported or legacy variant of this merchant's own product carries NULL. Keying the lookup on
     * that column would make such a variant impossible to count — which is the whole purpose of the
     * door — and the parent product's own `store_id`, compared one statement earlier, is what proves
     * ownership.
     *
     * **BOTH HALVES, because the list and the write path must agree:** a variant offered a count box
     * the write door then refused would be a dead input, and the reverse would be a figure with no way
     * to reach it.
     */
    public function test_a_legacy_variant_with_no_store_id_is_listed_and_countable(): void
    {
        [$merchant, $store, $product] = $this->granted(0);

        DB::table('products')->where('id', $product->id)->update(['variant_product' => 1]);
        $variantId = $this->makeVariant($store, $product, 'Legacy', 12);
        DB::table('product_variants')->where('id', $variantId)->update(['store_id' => null]);

        $row = collect(
            $this->bearer(User::find($merchant->id))
                ->getJson(self::READ_URI . '?store_id=' . $store->id)
                ->json('data.products')
        )->firstWhere('product_id', (int) $product->id);

        $this->assertSame(
            [(int) $variantId],
            array_column($row['variants'], 'variant_id'),
            'the list dropped a legacy variant of this merchant\'s own product'
        );

        $response = $this->bearer(User::find($merchant->id))->postJson(self::COUNT_URI, [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'variant_id' => $variantId,
            'counted' => 10,
            'shown' => 12,
        ]);

        $this->assertSame(1, $response->json('status'));
        $this->assertSame(10, (int) DB::table('product_variants')->where('id', $variantId)->value('stock'));
    }

    /** A removal larger than the figure is refused by its own sentence, not by the count's. */
    public function test_removing_more_than_there_is_is_refused_by_its_own_reason(): void
    {
        [$merchant, $store, $product] = $this->granted(3);

        $response = $this->bearer(User::find($merchant->id))->postJson(self::ADJUST_URI, [
            'store_id' => $store->id,
            'product_id' => $product->id,
            'delta' => -5,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_DAMAGED,
        ]);

        $this->assertSame(0, $response->json('status'));
        $this->assertSame(StocktakeOutcomes::NOT_ENOUGH_TO_REMOVE, $response->json('data.outcome'));
        $this->assertSame(3, $this->recorded($product));
        $this->assertSame(0, DB::table('stock_corrections')->where('store_id', $store->id)->count());
    }

    /**
     * A REASON OUTSIDE THE ADJUSTMENT SET IS REFUSED — INCLUDING THE PRODUCT FORM'S OWN EVENT.
     *
     * `StockCorrections::EVENTS` serves every writer of the stock columns. If this door accepted the
     * whole vocabulary, a merchant could file their own write-off as `product_update` and have it read
     * in the history like a catalogue edit — which is the distinction the history exists to make.
     */
    public function test_an_event_outside_the_adjustment_set_is_refused(): void
    {
        [$merchant, $store, $product] = $this->granted(9);

        foreach ([
            StockCorrections::EVENT_PRODUCT_UPDATE,
            StockCorrections::EVENT_STOCKTAKE_COUNT,
            'invented_reason',
            '',
        ] as $reason) {
            $response = $this->bearer(User::find($merchant->id))->postJson(self::ADJUST_URI, [
                'store_id' => $store->id,
                'product_id' => $product->id,
                'delta' => -1,
                'reason' => $reason,
            ]);

            $this->assertSame(0, $response->json('status'), $reason);
            $this->assertSame(StocktakeOutcomes::NO_REASON, $response->json('data.outcome'), $reason);
        }

        $this->assertSame(9, $this->recorded($product));
        $this->assertSame(0, DB::table('stock_corrections')->where('store_id', $store->id)->count());
    }

    /**
     * THE READ DOOR LISTS THIS STORE'S CATALOGUE AND NOBODY ELSE'S.
     *
     * The `where('store_id', ...)` is the whole tenancy control for the list, because the scope adds
     * no predicate for `Product` for any principal.
     */
    public function test_the_read_door_lists_only_this_stores_products(): void
    {
        [$merchant, $store, $product] = $this->granted(9);

        [, $theirStore] = $this->makeTenant();
        $theirProduct = $this->makeProduct($theirStore, 'Their soap', 40);

        $ids = array_column(
            $this->bearer(User::find($merchant->id))
                ->getJson(self::READ_URI . '?store_id=' . $store->id)
                ->json('data.products'),
            'product_id'
        );

        $this->assertSame([(int) $product->id], $ids);
        $this->assertNotContains((int) $theirProduct->id, $ids);
    }

    /**
     * THE API DOOR IS NOT WIDER THAN THE WEB SCREEN FOR ANY PRINCIPAL, ASSERTED AS AN IDENTITY.
     *
     * The handler calls {@see StocktakeController::permits()} rather than reproducing it, so the three
     * limbs and — the part that matters — their ORDER cannot drift between the browser and the phone.
     * This asserts the call rather than the behaviour, because the behaviour is already covered above
     * and a COPY of the method would pass every one of those cases.
     */
    public function test_the_api_door_calls_the_web_twins_gate_rather_than_copying_it(): void
    {
        $source = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/Api/StocktakeApiController.php')
        );

        $this->assertStringContainsString('StocktakeController::permits(', $source);
        $this->assertStringContainsString('StocktakeController::READ_PERMISSION', $source);
        $this->assertStringContainsString('StocktakeController::WRITE_PERMISSION', $source);

        foreach (['isOperator', 'creatorId', 'MerchantPermissions', 'isAbleTo'] as $limb) {
            $this->assertStringNotContainsString(
                $limb,
                $source,
                'the API door has its own copy of gate limb `' . $limb . '`; the ORDER of the limbs is '
                . 'the control and a second copy is a second place for it to drift'
            );
        }

        foreach (["'Manage Products'", "'Edit Products'"] as $literal) {
            $this->assertStringNotContainsString(
                $literal,
                $source,
                'the API door spells a permission name itself; a door that asked the read name for a '
                . 'write would hand `Manage Products` the power to move a sellable total'
            );
        }
    }

    /**
     * THE SENTENCES COME FROM THE VOCABULARY AND ARE NOT SPELLED OUT HERE.
     *
     * The web twin is already asserted on this by `Inv003StocktakeScreenTest`; this is the same claim
     * about the second door, and it is why there are two files rather than a widened one — the browser
     * and the phone could drift apart only if one of them stopped reading the vocabulary.
     */
    public function test_the_api_door_spells_no_refusal_of_its_own(): void
    {
        $source = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/Api/StocktakeApiController.php')
        );

        foreach ([
            'Your count has been recorded',
            'The stock figure has been adjusted',
            'Enter how many units',
            'You do not have that many',
            'Choose why you are adjusting',
            'Permission denied',
            'No store is selected',
        ] as $sentence) {
            $this->assertStringNotContainsString(
                $sentence,
                $source,
                'a sentence is spelled out at the API door; two doors spelling one refusal two ways is '
                . 'what `StocktakeOutcomes` exists to prevent'
            );
        }

        $this->assertStringContainsString('StocktakeOutcomes::phrase(', $source);
    }

    // =============================================================================================

    /**
     * Every door refuses this principal, and the figure is asserted afterwards.
     *
     * The READ is included because a refusal that leaked the catalogue would be a disclosure even
     * with the writes closed.
     */
    private function assertEveryDoorRefuses(
        object $token,
        Store $store,
        Product $product,
        string $outcome,
        bool $namesTheStore = true
    ): void {
        $before = $this->recorded($product);

        /*
         * `?store_id=` IN THE QUERY STRING AND NOT IN THE BODY, WHICH IS NOT A STYLE CHOICE AND WAS
         * MEASURED HERE. {@see \App\Support\Api\AdminApiStore::forPrincipal()} reads
         * `query('store_id')` ONLY. A `store_id` posted in the JSON body is ignored, and the resolver
         * then falls back to the principal's own `current_store` — so the cross-tenant case below,
         * written first with the id in the body, resolved the INTRUDER's own store and answered
         * `foreign_product`: a refusal, for the wrong reason, which would have passed a weaker
         * assertion while proving nothing about the intersection. The Flutter repository puts it in
         * the query string for every one of these doors.
         */
        $query = $namesTheStore ? '?store_id=' . $store->id : '';

        $read = $this->bearer($token)->getJson(self::READ_URI . $query);
        $read->assertStatus(200);
        $this->assertSame(0, $read->json('status'), self::READ_URI);
        $this->assertSame($outcome, $read->json('data.outcome'), self::READ_URI);
        $this->assertNull($read->json('data.products'), 'a refused read handed back a catalogue');

        foreach ([
            self::COUNT_URI => ['counted' => 1, 'shown' => $before],
            self::ADJUST_URI => ['delta' => -1, 'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST],
        ] as $uri => $body) {
            $response = $this->bearer($token)->postJson($uri . $query, $body + [
                'product_id' => $product->id,
            ]);

            $response->assertStatus(200);
            $this->assertSame(0, $response->json('status'), $uri);
            $this->assertSame($outcome, $response->json('data.outcome'), $uri);
        }

        $this->assertSame($before, $this->recorded($product), 'a refused principal moved the figure');
        $this->assertSame(0, DB::table('stock_corrections')->where('store_id', $store->id)->count());
    }

    /** @return array{0: User, 1: Store, 2: Product} a merchant holding both names, their store, a product */
    private function granted(int $stock): array
    {
        [$merchant, $store] = $this->makeTenant();

        $user = User::find($merchant->id);
        $this->grantPermission($user, StocktakeController::READ_PERMISSION);
        $this->grantPermission($user, StocktakeController::WRITE_PERMISSION);
        Cache::forget('admin_details');

        return [User::find($merchant->id), $store, $this->makeProduct($store, 'Olive soap', $stock)];
    }

    private function recorded(Product $product): int
    {
        return (int) DB::table('products')->where('id', $product->id)->value('product_stock');
    }

    private function makeVariant(Store $store, Product $product, string $label, int $stock): int
    {
        return (int) DB::table('product_variants')->insertGetId([
            'product_id' => $product->id,
            'store_id' => $store->id,
            'variant' => $label,
            'sku' => Str::slug($label) . '-' . $product->id,
            'price' => 10,
            'stock' => $stock,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeProduct(Store $store, string $name, ?int $stock): Product
    {
        $product = new Product();
        $product->name = $name;
        $product->slug = Str::slug($name) . '-' . $store->id . '-' . Str::random(4);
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
