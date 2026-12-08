<?php

namespace App\Support\Shipping;

use App\Models\Shipping;
use App\Models\ShippingMethod;
use Illuminate\Support\Facades\Log;

/**
 * THE CARRIER AN ORDER MAY RECORD, AND IT IS NOT WHATEVER THE CALLER POSTED.  `P04-RET-01`.
 *
 * Owner Decision 10, 2026-12-05, in its own clause and ordered BEFORE the return window itself:
 *
 *   > *"Correct the `delivery_id` tenant-ownership validation before introducing any new dependency
 *   >  on delivery settings."*
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT WAS WRONG, MEASURED THROUGH THE LIVE ROUTE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Twelve order writers in `app/` spell the carrier identically —
 * `$order->delivery_id = $requests_data['method_id'] ?? 0;` — and nothing between the socket and
 * the column asked whose shipping method that id names. The two storefront API writers advertise
 * `delivery_id` in their rule arrays as the bare string `'required'`, which is not even the key
 * they store; the ten gateway writers validate neither key.
 *
 * MEASURED on `POST api/{slug}/order-save` with two tenants
 * (`OrderShippingMethodOwnershipTest::test_an_order_cannot_record_another_tenants_shipping_method`,
 * RED before this class): a store-A shopper posted store B's `shipping_methods.id` and store A's
 * order row came back holding it.
 *
 * {@see \App\Support\Shipping\CarrierPerformance}'s header had already measured and published the
 * gap — *"nothing validates that the method belongs to the store taking the order. So a merchant's
 * own order really can hold an id that names another store's shipping method"* — and defends itself
 * with its own `shipping_methods.store_id` predicate, answering *"unknown"* for a foreign id.
 * `F263` closed the four **quote** paths with the same predicate. **The WRITE was never closed**, so
 * the platform refused to quote a foreign method and then stored one.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE PREDICATE IS DERIVED FROM THE PRINCIPAL. ONLY THE ID BEING JUDGED IS CALLER-SUPPLIED
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md: *"A tenant predicate built from caller-supplied input is not a tenant check — it only
 * compares the caller's own two values. This has produced four separate defects."*
 *
 * So `$storeId` here is **the store the order is being written for** — the same `$store->id` every
 * caller assigns to `$order->store_id` within a few lines — and on the two storefront writers that
 * store has already been proved to be the authenticated shopper's own by
 * `ApiController::resolveStoreCustomer()`. The posted `method_id` is the only caller-supplied half
 * and it is the half under judgement, compared against a **stored** fact: the method row's own
 * `store_id`.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * A FOREIGN ID BECOMES `NO_CARRIER`, NOT A REFUSAL
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Every one of the twelve writers already has `?? 0` as its own default, `orders.delivery_id`
 * defaults to 0, and {@see CarrierPerformance::NO_CARRIER} is a **row of the merchant's report**
 * rather than a dropped bucket — so 0 is a value the platform's readers already understand and
 * already count. Refusing the checkout instead would turn a tenancy correction into a new HTTP 422
 * on thirteen live payment paths, including ten third-party gateway returns that run AFTER money has
 * moved: a shopper whose card had been charged would be told their order could not be written.
 * CLAUDE.md puts a public-API compatibility change in the escalate set, and this one would also
 * leave a half-settled payment. The delivery CHARGE is unaffected either way — it is computed by
 * `CartController::get_shipping_method()` / `ApiController::delivery_charge()` from their own
 * already-scoped (`F263`) lookups and stored in `orders.delivery_price`, a different column.
 *
 * So the shopper's order is written, it is written for the amount the already-scoped quote
 * produced, and it records *no carrier* rather than a competitor's. The one line below is how an
 * operator finds out it happened.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * A NULL `store_id` IS ACCEPTED, AND THAT IS NOT A HOLE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `shipping_methods.store_id` is `nullable()` (`2023_12_19_061038_create_shipping_methods_table`)
 * and legacy rows may not carry it. All four `F263` quote predicates accept a NULL for that reason,
 * in the words of the first of them: *"What is refused is a method belonging to a DIFFERENT store."*
 * Diverging here would make a store's own method quotable and then unrecordable — a broken checkout
 * in place of a fix. The predicate is therefore **identical** to the four quote paths', so the
 * figure quoted and the carrier stored cannot disagree about which rows exist.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * STRICT INTEGER PARSING, BECAUSE `is_numeric` IS NOT ENOUGH
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * CLAUDE.md §4: *"`is_numeric` is not enough: it accepts `'5.9'` and rejects `'5abc'`, while MySQL
 * coerces `'5abc'` to row 5 in a `WHERE id = ?` comparison. Use `filter_var($v,
 * FILTER_VALIDATE_INT)`."* A posted `method_id` of `'5abc'` would otherwise be rejected by a PHP
 * check and then accepted by the engine's own comparison — the two answering differently about the
 * same bytes. Anything that is not a plain positive integer is `NO_CARRIER`, which is also what the
 * writers' own `?? 0` produced for a missing key.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * NO ELOQUENT MODEL, NO RAW QUERY
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `ShippingMethod` and `Shipping` already exist, so this adds nothing to `app/Models/` — which
 * `tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest` counts — and it asks through Eloquent rather
 * than `DB::table()`, so it adds no row to `ResidualTenancyExposureTest`'s raw-query inventory.
 * Neither model is in `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()`
 * short-circuits and no global scope adds a predicate for any principal: **every statement here
 * writes its own `store_id` clause**, which is why there is one place to read them.
 */
final class OrderShippingMethod
{
    /**
     * `orders.delivery_id` when no shipping method applies to the order.
     *
     * The same value, for the same reason, as {@see CarrierPerformance::NO_CARRIER}: it is what
     * every writer's `?? 0` already produced and what the merchant's carrier report already counts
     * as its own row. Named here as well so that a reader of a writer does not have to open a
     * report class to learn what `0` means.
     */
    public const NO_CARRIER = 0;

    /**
     * The `shipping_methods.id` this store's order may record, or {@see self::NO_CARRIER}.
     *
     * @param  mixed  $posted     the caller's `method_id` / `delivery_id`, unparsed.
     * @param  mixed  $storeId    the store the ORDER is being written for — `$store->id`, never a
     *                            request value. A null or non-positive store id answers
     *                            `NO_CARRIER` rather than matching every NULL-`store_id` row,
     *                            because "no tenant resolved" must not widen what is readable
     *                            (`null_tenant => 'open'`, CLAUDE.md).
     * @param  string  $site      the calling writer, for the log line only.
     */
    public static function idForStore($posted, $storeId, string $site): int
    {
        $methodId = filter_var($posted, FILTER_VALIDATE_INT);
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($methodId === false || $methodId <= 0) {
            return self::NO_CARRIER;
        }

        if ($store === false || $store <= 0) {
            return self::NO_CARRIER;
        }

        /*
         * The `F263` predicate verbatim (`CartController::cart_list_sidebar()`,
         * `CartController::get_shipping_method()`, `Api\ApiController::delivery_charge()`): the
         * method is this store's, or it carries no store at all.
         */
        $owned = ShippingMethod::where('id', $methodId)
            ->where(function ($query) use ($store) {
                $query->where('store_id', $store)->orWhereNull('store_id');
            })
            ->exists();

        if ($owned) {
            return $methodId;
        }

        /*
         * WHY THIS IS A `warning` AND WHAT AN OPERATOR DOES WITH IT. Registered in
         * `docs/security/P01-OBSERVABILITY-INVENTORY.md`.
         *
         * The four `F263` quote paths refuse a foreign method SILENTLY — they answer a zero charge
         * and log nothing — so until this line there was no signal anywhere that a checkout had
         * named another tenant's carrier. A single line is a client sending a stale or guessed id;
         * a burst on one store is somebody enumerating `shipping_methods.id`, which is a global
         * auto-increment and therefore enumerable.
         *
         * It carries the order's store, the id that was refused and the writer that refused it.
         * **It deliberately does not carry the foreign method's own store id or name**: that would
         * put one tenant's data in another tenant's log context to describe a refusal, and the
         * three fields here are enough to find the row by hand. No customer field, no price, no
         * credential.
         */
        Log::warning('order refused a shipping method belonging to another store', [
            'order_store_id' => $store,
            'refused_method_id' => $methodId,
            'site' => $site,
        ]);

        return self::NO_CARRIER;
    }

    /**
     * A SHIPPING CLASS (`shippings`), resolved only within the store's own rows.
     *
     * `Api\ApiController::confirm_order()` and `::ordersave()` build their response's `delivery`
     * key from `Shipping::find($request->delivery_id)`, and `14f514dcf` measured that read being
     * wrong twice over:
     *
     *   1. **The wrong table.** `orders.delivery_id` is a `shipping_methods` id; `shippings` is a
     *      different table with a different id space.
     *   2. **No predicate.** `Shipping` is absent from `config/tenancy.php`'s `scoped_models`, so
     *      no global scope adds one for any principal.
     *
     * `Shipping` declares no `image_path` attribute, so the FOUND branch of both callers answers
     * `null` while the NOT-FOUND branch answers the default image — which made the pair a
     * cross-tenant **existence oracle** on the shopper's own confirmation payload: post an id, read
     * the `delivery` key, learn whether that row exists in some tenant's `shippings`. Scoping the
     * read makes a foreign id unresolvable, so the caller answers the default image, which is the
     * truthful answer as well as the safe one — the same posture `CarrierPerformance` takes with
     * *"unknown"*.
     *
     * NULL `store_id` is accepted here too: `shippings.store_id` is nullable
     * (`2023_12_19_054936_create_shippings_table`) and
     * `ApiController::shippingClassOfStore()` already accepts one, for the reason its docblock
     * gives.
     *
     * **A THIRD CALLER ARRIVED ON 2026-12-06 -- `Order::getDeliveredImageAttribute()` -- AND THE WAY
     * IT WAS MISSED IS WORTH MORE THAN THE FIX.** The sweep that closed the twelve writers and the
     * two API readers was keyed on the ASSIGNMENT `$order->delivery_id = ...` and on the two
     * handlers an earlier commit had already named, so an ACCESSOR on the model was in neither net
     * -- while `grep -rn delivery_id app/` had been listing it all along. CLAUDE.md's census lesson
     * in miniature: a hunt keyed on a SPELLING is always short by the one nobody thought of.
     *
     * It was inert, and that is measured rather than claimed: `shippings` declares no `image_path`
     * column and `Shipping` appends no attribute, so `$Shipping->image_path` was always null and the
     * accessor always answered `''` -- an unscoped cross-tenant read whose answer was discarded.
     * **Which is precisely the shape that becomes a disclosure on three surfaces at once the day
     * somebody adds the column**, with no code change to review: `delivered_image` reaches
     * `$order_array['delivery']` on every `Order::order_detail()` payload, i.e. the merchant screen,
     * the shipped Flutter admin app and the shopper's own storefront order page.
     * `DeliveredImageIsScopedToTheOrdersStoreTest` asserts the absent column as a PREMISE and the
     * emitted `store_id` predicate as the property, because with no column the scoped and unscoped
     * reads answer identically and a value assertion could not tell them apart.
     *
     * @param  mixed  $posted   the caller's `delivery_id`, unparsed.
     * @param  mixed  $storeId  the store the response is being built for.
     */
    public static function shippingClassForStore($posted, $storeId): ?Shipping
    {
        $classId = filter_var($posted, FILTER_VALIDATE_INT);
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($classId === false || $classId <= 0 || $store === false || $store <= 0) {
            return null;
        }

        return Shipping::where('id', $classId)
            ->where(function ($query) use ($store) {
                $query->where('store_id', $store)->orWhereNull('store_id');
            })
            ->first();
    }

    /**
     * The SHIPPING METHOD (`shipping_methods`) an order recorded, resolved only within its store.
     *
     * THE FOURTEENTH AND FIFTEENTH READERS OF `delivery_id`, FOUND 2026-12-06 BY RUNNING THE
     * CENSUS THE SWEEP WAS SUPPOSED TO HAVE RUN, AND THESE TWO DECIDE MONEY.
     * `OrderController::order_assign()` (merchant web, AJAX) and
     * `Api\DashboardController::assignOrder()` (`POST api/admin/assignOrders`, the shipped
     * Flutter admin app's door) both resolved
     * the order's carrier with a bare `ShippingMethod::find($order->delivery_id)` and then used the
     * resolved row's `method_name` as the WHOLE test of whether the assigned driver earns a
     * commission. `ShippingMethod` is absent from `config/tenancy.php`'s `scoped_models`, so
     * `StoreScope::isActiveFor()` short-circuits and the read spanned every tenant's methods.
     *
     * **THE ARITHMETIC THIS GUARDS, AND IT RUNS IN BOTH DIRECTIONS.** Both doors compute
     * `commission_amount = (orders.delivery_price * delivery_boys.commission_percentage) / 100`,
     * written once per order into `delivery_earnings`, and they compute it **only when**
     * `strtolower(trim($method->method_name)) === 'local pickup'`. So the unscoped read was not a
     * disclosure with a discarded answer -- the answer was the gate on a payment:
     *
     *   - OVER-PAYMENT. Store A's order records `delivery_id = 7`. Row 7 is store **B**'s method,
     *     named `Local Pickup`. `delivery_price` 20.00, driver at 10% -> a `pending`
     *     `delivery_earnings` row of **2.00** that store A owes for a delivery that was never a
     *     pickup. Scoped, row 7 does not resolve, the branch is skipped and **0.00** is written.
     *   - UNDER-PAYMENT, which is the direction a reviewer does not look for. Store A's own method
     *     7 IS `Local Pickup`, but a stale or guessed `delivery_id` resolves store B's row named
     *     `Express`, so the branch is skipped and the driver is paid **0.00** on an earning of
     *     2.00. Either way the figure follows from somebody else's tenant's row.
     *   - And `delivery_earnings.shipping_method_id` STORES the resolved id, so the first case also
     *     put a foreign key to another tenant's row inside a money record.
     *
     * Pinned with those exact minor-unit figures, in both directions, by
     * `tests/Feature/Commerce/DeliveryCommissionMethodIsTheOrdersOwnTest`.
     *
     * **THE PREDICATE IS DELIBERATELY THE WRITER'S, NOT A TIGHTER ONE.** `idForStore()` ACCEPTS a
     * method whose `store_id` is NULL -- the F263 rule for a platform-wide method -- and therefore
     * stores such an id on the order. A reader that demanded `store_id = $store` would then fail to
     * resolve a value this class itself had just approved, and the driver would lose a legitimate
     * commission: a tightening here would read as "more secure" and would be a second, divergent
     * definition of ownership on the same column. Same predicate, one definition, asserted in both
     * directions by that test.
     *
     * @param  mixed  $posted   the order's recorded `delivery_id`, unparsed.
     * @param  mixed  $storeId  the store the ORDER belongs to -- `$order->store_id`, never a
     *                          request value. A null or non-positive store id answers `null`
     *                          rather than matching every NULL-`store_id` row, because "no tenant
     *                          resolved" must not widen what is readable (`null_tenant => 'open'`).
     */
    public static function methodForStore($posted, $storeId): ?ShippingMethod
    {
        $methodId = filter_var($posted, FILTER_VALIDATE_INT);
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($methodId === false || $methodId <= 0 || $store === false || $store <= 0) {
            return null;
        }

        return ShippingMethod::where('id', $methodId)
            ->where(function ($query) use ($store) {
                $query->where('store_id', $store)->orWhereNull('store_id');
            })
            ->first();
    }
}
