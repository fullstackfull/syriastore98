<?php

namespace Tests\Feature\Security;

use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Orders\FulfilmentStateMachine as SM;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;

/**
 * `J21` — THE SAFE SET, IN THE TWO DIMENSIONS THE RULING'S OWN EVIDENCE DOES NOT ENUMERATE.
 * =================================================================================================
 *
 * `J21CourierReturnRefusedTest` proves the ruling at the three doors it names, and
 * `J21CourierReturnVocabularyTest` enumerates the WORD dimension — nineteen shapes of the writer's
 * own loose comparison, every governed word, and the two ungoverned module words. Two dimensions
 * are left as PROSE in those files, and this one executes them. Neither is a defect found here:
 * both are claims that were true when written and that nothing re-checks, which is the shape this
 * project keeps paying for.
 *
 * -------------------------------------------------------------------------------------------------
 * DIMENSION ONE — THE FROM-STATE. `PERMITTED` ADMITS `return` FROM SIX STATES; TWO WERE DRIVEN.
 * -------------------------------------------------------------------------------------------------
 *
 * `FulfilmentStateMachine::refusalForDriver()` deliberately *"does not ask which state the order is
 * in"*, and `J21CourierReturnRefusedTest` drives the courier's `return` out of `STATE_SHIPPED`, out
 * of `STATE_DELIVERED`, and as the `6 -> delivered -> return` composition. But `matrix()` holds
 * `return` in **six** rows — `STATE_CONFIRMED`, `STATE_PICKED_UP`, `STATE_SHIPPED`,
 * `STATE_DELIVERED`, `STATE_PARTIALLY_PAID` and `STATE_PRE_ORDER` — so four of the six were
 * reasoned about and not measured. From-state independence is exactly the property a later
 * narrowing would break first (a `=== STATE_SHIPPED` added "to match the authorising sentence"
 * passes every case in that file), and the two module states are the ones a hand-written list
 * forgets: `ApiOrderFilterStatusCoverageTest` exists because 7 and 8 had already been missed once.
 *
 * SO THIS IS THE SAFE-SET INVERSION APPLIED TO THE STATE AXIS, and it is keyed on the REASON rather
 * than the status code, because the two controls answer different sentences and a case that accepted
 * either would pass on the wrong one: J21 answers *You do not have permission to perform this
 * action.* while the machine's own `MESSAGE_NOT_PERMITTED` is *This order cannot be moved to that
 * status.* A refusal that arrived as the machine's sentence would mean the row was out of the
 * courier's reach anyway and the courier rule was never consulted.
 *
 * -------------------------------------------------------------------------------------------------
 * DIMENSION TWO — THE DOOR. A FOURTH HANDLER WRITES THE RETURN AND IS REFUSED BY SOMETHING ELSE.
 * -------------------------------------------------------------------------------------------------
 *
 * `Api\DashboardController::updateStatus` — `POST api/admin/orders/update-status`, the endpoint the
 * shipped Flutter admin app actually calls — carries `custom.auth` like the three J21 doors, and its
 * `case 3` arm writes `orders.delivered_status = 3` **and** `orders.return_status = 1`. It has no
 * J21 gate and needs none, and `J21CourierReturnRefusedTest`'s docblock says so in prose: *"refuses
 * a non-`User` outright"*, *"measured rather than assumed"*. **Nothing in the suite executed it.**
 *
 * That matters more than a missing case usually does, because the protection is INCIDENTAL to J21.
 * Measured here rather than described: a `DeliveryBoy` token is refused TWICE over before `case 3`,
 * by two controls that exist for other reasons —
 *
 *   1. `getCurrentStore()` reads `auth()->user()`, which is the DEFAULT (`web`) guard. `custom.auth`
 *      puts a driver in the `deliveryboy` guard, so it answers null and the handler's own
 *      *Current store could not be resolved.* fires first. This is the one that actually answers.
 *   2. `! $actor instanceof \App\Models\User` behind it, for the same guard reason.
 *
 * Neither mentions a courier, neither is reachable from the J21 predicate, and a change to EITHER —
 * giving drivers a `current_store`, or widening the principal test to the driver guard so the app
 * can show a driver their own board — reinstates the exact row the owner refused, with every
 * existing J21 case still green. So the test asserts the refusal AND the columns, and names which
 * control answered, so that a future reading of this handler has to come back here.
 *
 * THE ROUTER CENSUS BESIDE IT closes the dimension rather than this one door: every `custom.auth`
 * route whose handler can write `orders.delivered_status` is enumerated from the booted router and
 * the handler's own source, and the set must equal the declared one. A new driver-reachable
 * order-state writer fails this test instead of shipping.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE DELIBERATELY DOES NOT DO
 * -------------------------------------------------------------------------------------------------
 *
 * It adds no gate and changes no behaviour. The courier's `cancel` is NOT asserted refused: whether
 * a courier may cancel is `GAP-255` / `H4` (`6 -> 0 -> 2`, crediting stock for goods in transit),
 * which the `J21` entry's own *"Not taken"* row records as *"the same family and already yours"* —
 * an open owner question, not this decision. `Api\DeliverySyriaOrderController` is likewise left
 * alone: it writes `delivered_status = 3` but its principal holds the merchant's
 * `deliverysyria_secret` and is not a `DeliveryBoy`, and extending a narrowing to a new principal by
 * analogy is what `J21`'s *"Why it is yours"* row reserves to the owner. **Measured while writing
 * this file, and it corrected the first draft:** that route carries NO middleware at all — it is
 * declared above `Route::prefix('admin')` with no `custom.auth` — so it is not in the set this
 * census covers and its real path is `api/delivery-syria/...`, not `api/admin/delivery-syria/...`.
 * The draft had it in the declared list on the strength of the prefix; the router said otherwise.
 *
 * Nor are the two vendored module doors that call the host writers — `LotteryPrizes`'s
 * `order_status_change`/`order_return` and `AuctionProduct`'s — which are `routes/web.php`
 * declarations behind the `web` session and so unreachable by a token-bearing courier, and which
 * must not be edited in any case.
 *
 * Reads go through `DB::table()` throughout: `Order` and `Product` are `Cachable` and the suite runs
 * under `CACHE_STORE=array`, where an Eloquent read after a raw write serves the pre-write row.
 */
class J21CourierReturnDoorCensusTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    /**
     * HOW MANY ROUTES A `DeliveryBoy` TOKEN CAN REACH AT ALL. The safe-set half of the census.
     *
     * Measured from the booted router, not estimated. The figure is the point: a route arriving in
     * this set is reachable by a courier's never-expiring token, and `J21` is the decision that
     * three such routes let one declare a return.
     *
     * **199 -> 200 ON 2026-12-03**, for the owner's `J270` ruling: `api/admin/cod-collection-confirm`
     * (`Api\CodCourierConfirmationController::confirm()`) is the authorized courier confirmation
     * surface the ruling asked for, and it is DELIBERATELY driver-reachable -- a courier's own
     * token is the whole point of it. It is read for this census's real question and does NOT enter
     * the state-writer set below: it writes `cod_collection_events` only, never
     * `orders.delivered_status`, so it cannot reach a return. Its own three-principal verdict is
     * `Tests\Feature\Commerce\CodCourierConfirmationTest`, including the two cases that matter
     * here -- a merchant's token and a shopper's token both pass `custom.auth` and must still
     * write nothing.
     *
     * **200 -> 201 ON 2026-12-05**, for the same `J270` ruling and read the same way:
     * `api/admin/orders/cod-collection` (`Api\CodCollectionRecordingController::store()`) is the
     * MERCHANT recording door, declared with `custom.auth`, so it enters this safe set whatever
     * its own gate decides. The reading this census exists for: it does NOT enter the state-writer
     * set below, because `delivered_status` appears nowhere in that controller -- it writes
     * `cod_collection_events` only, so no courier can reach a return through it. A `DeliveryBoy`
     * token is in fact refused outright at it, which is asserted rather than assumed by
     * `Tests\Feature\Commerce\CodCollectionApiDoorTest::test_a_driver_token_passes_the_middleware_and_is_still_refused()`
     * -- the case name states the trap: the token PASSES the middleware and must still write
     * nothing, so a census that stopped at the middleware would have mis-read this door.
     *
     * THE TWO COD ROUTES ARRIVED IN SEPARATE CHANGES AND ONLY THE FIRST UPDATED THIS FIGURE, which
     * is why this red landed on the integrator rather than in the lane: `tests/Feature/Security`
     * is in no lane's per-slice set.
     */
    /*
     * 201 -> 203 on 2026-12-05 [`INV-008`, owner Decision 8]: `POST api/admin/orders/shipment`
     * and `POST api/admin/orders/shipment-state`, both inside `routes/api.php`'s single admin
     * group and both carrying `custom.auth`.
     *
     * READ FOR THIS CENSUS'S OWN QUESTION BEFORE BEING COUNTED, which is what the failure message
     * asks for. A `DeliveryBoy` token DOES pass `custom.auth` at both -- that is why they belong in
     * the safe set at all -- and both then refuse it, because `shipmentGate()` reads `Auth::user()`
     * (the DEFAULT guard, where a driver never lands) and establishes `$actor instanceof User`
     * BEFORE `Order::find()` runs. So neither door lets a courier declare, imply or compose a
     * RETURN, which is `J21`'s subject: a shipment row carries units, a carrier and a waybill, it
     * writes no column of `orders`, and `cancelled` on a parcel is the parcel's own state and
     * restocks nothing.
     *
     * `Inv008ShipmentApiDoorTest::test_a_delivery_driver_token_passes_the_middleware_and_is_still_refused`
     * drives that principal at BOTH of these doors -- it was extended to cover the second one in
     * the same change as this count, because it drove only the recording door when written and a
     * citation true of one door is not a reading of two. The driver there is ASSIGNED to the order
     * it attacks, so nothing about the fixture makes the refusal easy.
     */
    /*
     * 203 -> 207 on 2026-12-06, AND NOT ONE ROUTE ARRIVED. The figure was WRONG WHEN IT WAS
     * WRITTEN, which is a different fact from drift and has a different remedy.
     *
     * MEASURED, by running this census's own reachable-set builder at four commits and DIFFING THE
     * SETS rather than comparing the counts:
     *
     *     5c1a02d29  declared 201   measured 207   (red)
     *     6594b0dd0  declared 203   measured 207   (red; this is the commit that wrote 203)
     *     e1009576a  declared 203   measured 207   (red; the account-transfer START POINT)
     *     HEAD       declared 203   measured 207   (red)
     *
     * and the sorted "METHOD uri" lists at 6594b0dd0 and at HEAD are **byte-identical**. So no
     * driver-reachable route arrived across the whole of this integration, there is nothing for a
     * reader to classify, and the assertion above's instruction -- "a route arriving here must be
     * read for whether a courier can reach a return through it" -- has an empty subject.
     *
     * HOW IT WENT WRONG IS THE PART WORTH KEEPING. `6594b0dd0` registered `INV-008`'s two admin
     * API doors and moved the figure 201 -> 203: it added ITS OWN TWO to a figure that was already
     * stale by six. The arithmetic was right about the two and the result was wrong by four, and
     * the commit shipped with this census red -- verified by checking out that commit and running
     * this very assertion, which fails there with the same 207 against 203. That is exactly the
     * failure `PlatformOperatorOnly`'s own docblock records for the operator blast radius, where
     * the integrator's arithmetic said 42 and the ratchet measured 45: a figure you increment is a
     * figure you have not measured, and incrementing cannot see what arrived without conflicting.
     *
     * AND THE COUNT ASSERTION HID THE HALF THAT MATTERS. PHPUnit stops at the first failed
     * assertion, and the order-writer classification is in the SAME method, below this one -- so
     * for as long as the count was wrong the substantive security property was NEVER EVALUATED.
     * It passes over all 207 now that the count is right. The tripwire's purpose is to force a
     * human read; its side effect was to suppress the check the reading is for.
     */
    /*
     * 210 -> 213 on 2026-12-13 [`MKT-005` + `ORD-008`, the segment-tier and pick-list admin APIs,
     * lane `m-parity`]: `GET api/admin/customer-segments`,
     * `GET api/admin/customer-segments/{id}/tier` and `GET api/admin/orders/pick-list`, the three
     * routes `CustomerSegmentTierApiController` and `OrderPickListApiController` serve inside
     * `routes/api.php`'s single admin group, each carrying `custom.auth`.
     *
     * MEASURED, NOT INCREMENTED, and the measurement caught something an increment would have got
     * wrong. `git diff 46c3efedb..HEAD -- routes/` (that commit is the one which set 210) adds
     * FOURTEEN route declarations, and a FOURTH of them carries `custom.auth`:
     * `POST api/admin/createOrderViaApi`. Counting additions would therefore have said +4 against a
     * measured +3. The same diff REMOVES that identical declaration, and `git show 46c3efedb` holds
     * it already -- it was MOVED, not added, so it was in the 210 all along. The other ten are
     * `web`-session routes (the support console, the price-list screens, the tier POST) or
     * guest-capable storefront routes, and carry no `custom.auth`; the net delta of exactly +3
     * confirms it, since were any of them token-gated the measured count would exceed 213.
     *
     * READ FOR THIS CENSUS'S OWN QUESTION BEFORE BEING COUNTED. A `DeliveryBoy` token DOES pass
     * `custom.auth` at all three -- which is why they belong in the safe set, and each door test
     * drives exactly that principal (`test_a_driver_token_passes_custom_auth_and_is_still_refused`)
     * -- and NONE can reach a RETURN. Re-measured here rather than taken from the slice's own note:
     * `CustomerSegmentTierApiController`, `OrderPickListApiController`, `PickList` and `PackingSlip`
     * together hold no `save()`, `update()`, `delete()`, `insert()`, `create()`, `increment()`,
     * `decrement()` or `forceFill()`, and no occurrence of `delivered_status`, `return_status` or
     * `return_request`. The wave READS `orders` -- it is the only one of the three that touches that
     * table at all -- and reads `id` and `reference` only. So the HALF-TWO classification below
     * gains no entry, which it then proves, since it now runs.
     *
     * 207 -> 210 on 2026-12-07 [`INV-002`, the stock-hold admin API, lane `p-b-inv003`]:
     * `GET api/admin/stock-holds`, `POST api/admin/stock-holds` and
     * `POST api/admin/stock-holds/{hold}/release`, the three routes `StockHoldApiController` serves
     * inside `routes/api.php`'s single admin group, each carrying `custom.auth` (the GET index and
     * the POST place share the URI and do not collide, so they are two distinct method+uri entries
     * in the reachable set, which is why three routes move the figure by three).
     *
     * MEASURED, NOT INCREMENTED, which this docblock's 203 -> 207 entry is the standing argument
     * for: `git diff` from the commit that set 207 (`dec50d9a1`) names the stock-hold trio as the
     * ONLY additions to a `custom.auth`-bearing group. The many other route additions across this
     * integration -- the subscription, analytics, platform-operator, support-team and stocktake
     * screens, and the storefront bundle / complement / personalise / favourite doors -- are either
     * `web`-session routes or guest-capable storefront routes and carry NO `custom.auth`, which the
     * net delta of exactly +3 confirms: were any of them token-gated the measured count would exceed
     * 210.
     *
     * READ FOR THIS CENSUS'S OWN QUESTION BEFORE BEING COUNTED. A `DeliveryBoy` token DOES pass
     * `custom.auth` at all three -- which is why they belong in the safe set -- and NONE can reach a
     * RETURN: `StockHoldApiController` writes `stock_holds` and the `products` stock columns only and
     * touches no column of `orders`, so `delivered_status`, `return_status` and the return
     * vocabulary are all unreachable through it, and the HALF-TWO classification below gains no
     * entry (which it then proves, since it now runs). The three doors' own three-principal verdicts
     * -- including a driver token that passes the middleware and is still refused -- live in
     * `Inv002StockHoldPlaceDoorTest` and `Inv002StockHoldReleaseDoorTest`.
     *
     * 213 -> 216 on 2026-12-15, AND THE DELTA IS THREE WHERE THE CHANGE IN FRONT OF ME ADDED TWO.
     * **THE PREDICTION WAS +2, THIS CENSUS MEASURED +3, AND THE THIRD ROUTE HAD ALREADY BEEN PUSHED
     * WITH THIS FIGURE LEFT AT 213 -- so the branch was carrying a red test before today's work
     * touched it.** That is the whole argument for the docblock above saying MEASURED, NOT
     * INCREMENTED, arriving as a correction to the person writing the next entry.
     *
     *   +1  `POST api/admin/customer-segments/{id}/tier` [`MKT-005`, commit `a67724222`]. The segment
     *       tier WRITE door. Its own commit did not re-run `tests/Feature/Security` -- CLAUDE.md
     *       records the same shape for `tests/Feature/Tenancy` ("the red landed on the integrator two
     *       merges later, because it is in no lane's per-slice set") and this is that paragraph's
     *       sibling. Attributed by execution: `git show a67724222 -- routes/api.php` adds exactly one
     *       `Route::post` and nothing else.
     *   +2  `GET api/admin/warehouses` and `GET api/admin/warehouses/stock` [`INV-001` / `INV-002`,
     *       `P04-P4-02` gap (b)], each declared with `['custom.auth', 'AdminApiLog']`.
     *
     * READ FOR THIS CENSUS'S OWN QUESTION, ALL THREE, before being counted. The tier door writes four
     * columns of `customer_segments` through one `$segment->save()` and names `orders`,
     * `delivered_status` and `return_status` ZERO times, so a courier reaches no return through it
     * either; it joins the safe set for the same reason the stock-hold trio did, not by being a GET.
     *
     * READ FOR THIS CENSUS'S OWN QUESTION BEFORE BEING COUNTED, which is the discipline the 203 -> 207
     * entry above argues for. A `DeliveryBoy` token DOES pass `custom.auth` at both -- which is why
     * they belong in the safe set and why `Inv001WarehouseApiContractTest` and `WarehouseApiDoorTest`
     * each drive one -- and NEITHER can reach a return. `Api\WarehouseApiController` is read-only: it
     * holds no `update`, `insert`, `save` or `delete` anywhere, names the `orders` table nowhere, and
     * its only writes-adjacent dependency, `App\Services\WarehouseInventory`, touches
     * `warehouses`, `product_warehouse_stock`, `products` and `product_variants` and no column of
     * `orders` at all -- so `delivered_status`, `return_status` and the whole return vocabulary are
     * unreachable through it. The HALF-TWO classification below therefore gains no entry, which it
     * then proves by running.
     *
     * 216 -> 218 on 2026-12-15, AND THE SENTENCE ABOVE IS NO LONGER TRUE OF THAT CONTROLLER.
     * **THE ENTRY ABOVE CALLS IT "read-only" AND IT NOW CARRIES TWO WRITE DOORS** -- the two the
     * `104 -> 106` manifest entry records, declared later the same day after the argument for
     * withholding them was found not to follow from its own premises:
     *
     *   +2  `POST api/admin/warehouses/stock/{product}` (the allocation SET) and
     *       `POST api/admin/warehouses/transfer/{product}` (the `INV-003` MOVE), each declared with
     *       `['custom.auth', 'AdminApiLog']`.
     *
     * **MEASURED, NOT INCREMENTED, and this time the prediction and the measurement agreed: +2
     * predicted, 218 measured** (the entry above records the run where they did not, and why).
     *
     * AND RE-READ FOR THIS CENSUS'S OWN QUESTION RATHER THAN INHERITED FROM THE PARAGRAPH ABOVE,
     * because the premise that paragraph rested on has changed. What survives verbatim is the part
     * that matters and it is the SERVICE's, not the controller's: with comments stripped by
     * `token_get_all()`, `App\Services\WarehouseInventory` names `orders` **0** times,
     * `delivered_status` **0**, `return_status` **0** and `order_id` **0** -- it touches
     * `warehouses`, `product_warehouse_stock`, `products` and `product_variants` and no column of
     * `orders` at all. The controller still holds no `update`, `insert`, `save` or `delete` of its
     * own (**0** each, measured); its writes go through that service's `allocate()` and `transfer()`,
     * which preserve the product's own stock figure by construction and never touch an order. Its
     * single occurrence of the string `orders` is docblock prose. **So a `DeliveryBoy` token passing
     * `custom.auth` at either write door still reaches no return**, and the HALF-TWO classification
     * gains no entry -- now for a reason about what the writes DO rather than about there being none.
     *
     * **218 -> 221, 2026-12-15, FOR `INV-003`'S STOCKTAKE AND ADJUSTMENT DOORS.** Three declarations
     * in `routes/api.php`, each `['custom.auth', 'AdminApiLog']`:
     *
     *   +1  `GET  api/admin/stocktake` -- the READ: every tracked line with its recorded, free and
     *       reserved figures, paged.
     *   +2  `POST api/admin/stocktake/count` (a counted figure filed against the shelf) and
     *       `POST api/admin/stocktake/adjust` (a signed correction carrying a reason).
     *
     * **PREDICTED +3 AND MEASURED 221, AND THE TWO READINGS CAME FROM OPPOSITE DIRECTIONS.** The +3
     * was counted off the three route declarations before any suite ran; the 221 is this census's
     * own count inside its own process. The warehouse entry above records the run where prediction
     * and measurement did NOT agree, which is why both are taken.
     *
     * AND RE-READ FOR THIS CENSUS'S OWN QUESTION -- *can a courier reach a return through this
     * door* -- rather than inherited from the paragraph above it. Measured with `token_get_all()`
     * stripping comments, so this paragraph's own prose cannot satisfy it:
     * `Api\StocktakeApiController` names `orders` **0** times, `delivered_status` **0**,
     * `return_status` **0** and `order_id` **0**, and holds **0** each of `->update(`, `->insert(`,
     * `->save(` and `->delete(`. Its writes go through `ProductStockService::applyCountedStock()`
     * and `::adjustStock()`, which name `delivered_status`, `return_status`, `order_status_change`
     * and `product_return` **0** times each -- that service's five occurrences of
     * `orders`/`order_id` are a constant name and log context, and the TABLE name `'orders'`
     * appears **0** times in it -- and the history goes to `StockCorrections`, which names no order
     * column at all. **So a `DeliveryBoy` token passing `custom.auth` at any of the three reaches
     * no return**, and HALF TWO gains no entry.
     *
     * **HALF TWO AGREEING IS EVIDENCE HERE AND NOT A FORMALITY, because the two halves failed
     * apart.** The run that produced the 221 reported the COUNT assertion red and the writer-set
     * assertion GREEN -- so the three doors were put to the `delivered_status =`,
     * `order_status_change(` and `product_return(` needles by the instrument itself and matched
     * none of them, reaching the same conclusion as the source census above without being told it.
     *
     * There is a door-level control as well, and it is the one this file's subject matter is really
     * about: the controller refuses any principal that is not a `User` BEFORE it resolves a store,
     * read from the NAMED `web` guard -- so a driver's token, which `custom.auth` logs into
     * `deliveryboy`, finds `auth('web')->user()` null and is answered `NOT_AUTHORISED`.
     * `Inv003StocktakeApiDoorTest` drives that arm rather than assuming it.
     *
     * **221 -> 223, 2026-12-17, FOR `GAP-1045`'S RELEASE-NOTES AND FEATURE-AVAILABILITY DOORS.**
     * Two declarations in `routes/api.php`, each `['custom.auth', 'AdminApiLog']`:
     *
     *   +1  `GET api/admin/merchant-release-notes` -- what the platform has told its merchants,
     *       published notes only.
     *   +1  `GET api/admin/my-features` -- which disclosed features this account has.
     *
     * **PREDICTED +2 AND MEASURED 223**, the two readings taken from opposite directions as the
     * entries above prescribe: the +2 off the route declarations before any suite ran, the 223 from
     * this census's own count inside its own process. **AND THE RED CAME AFTER THE COMMIT, WHICH IS
     * THE PART WORTH RECORDING:** the lane had `tests/Feature/Security` in its per-slice set and the
     * run that would have caught this was killed twice by a container restart, so the figure was
     * stale across a commit made on targeted evidence. The entry at 213 -> 216 above records the
     * same shape from the other side -- a branch carrying a red census before its own work started.
     *
     * AND RE-READ FOR THIS CENSUS'S OWN QUESTION -- *can a courier reach a return through this
     * door* -- rather than inherited. Measured with `token_get_all()` stripping comments, so this
     * paragraph's own prose cannot satisfy it: `Api\MerchantReleaseNotesApiController` and
     * `Api\MerchantFeatureAvailabilityApiController` each name `orders` **0** times,
     * `delivered_status` **0**, `return_status` **0** and `order_id` **0**, and hold **0** each of
     * `->update(`, `->insert(`, `->save(` and `->delete(`. Both are GET-only readers with no write
     * arm at all. Their two sinks measure the same: `MerchantFeatureExplanations` holds 0 of every
     * needle, and `ReleaseNotes` holds 0 order needles and its only two `->update(` calls are in
     * `save()` and the publish/withdraw tail -- against `platform_release_notes`, not `orders` --
     * neither of which this door reaches, because it calls `published()` and nothing else.
     * **So a `DeliveryBoy` token passing `custom.auth` at either door reaches no return**, and
     * HALF TWO gains no entry.
     *
     * There is a door-level control as well: each handler refuses any principal that is not a
     * `User`, read from the NAMED `web` guard, before anything else -- so a driver's token, which
     * `custom.auth` logs into `deliveryboy`, finds `auth('web')->user()` null and is answered the
     * same refusal sentence this file calls `REFUSED_BY_J21`. `Gap1045MerchantSurfaceApiTest`
     * drives that arm on both paths with a driver token and a shopper token rather than assuming it.
     */
    private const DECLARED_DRIVER_REACHABLE_ROUTE_COUNT = 318; // 317 -> 318 [2026-12-22]: +1, `api/v1/{slug}/checkout/quote`, what a basket would cost. It carries `v1.customer`, which refuses a courier's token before the handler, and `CheckoutController::quote()` writes nothing. PRIOR: 278 -> 317 [2026-12-21, PHASE 07 Streams A/C/D integration]: +39 custom.auth routes, measured on the merged tree. (a) +27 the api/v1 customer API (Stream A, AB-08/09): the authenticated api/v1/{slug}/... routes (session, auth/logout, profile get+put, addresses get/post/put/delete, wishlist get/post/delete, products/{id}/reviews POST, cart get/post/qty/check, cart/apply-coupon, shipping-methods, shipping-charge, payment-methods, orders, orders/returns, orders/detail, orders/cancel, loyalty, loyalty/reward, checkout). Each carries custom.auth THEN `v1.customer`, which refuses a non-Customer principal (a DeliveryBoy token passes custom.auth but v1.customer returns 200 status:0 `forbidden` BEFORE any handler) — so a courier cannot reach ANY api/v1 handler, including the ones delegating to place_order/orderCancel; none is a courier-reachable order-write. (b) +4 the AB-04 merchant workspace build/export/download doors (Stream C: generate, exports, exports/{export}, exports/{export}/download) and (c) +8 the AB-06 operator ops doors (Stream D: operator/template-versions GET+POST, operator/health, operator/jobs, operator/artifacts, operator/audit, operator/commercial-activation GET+POST); all carry `['custom.auth','AdminApiLog']`, resolve the principal via auth('web')->User and refuse a non-User (DeliveryBoy/Customer) token 200 status:0, and operate only on app_studio_* tables / FeatureControl — never `orders` or `order_refunds` — so none is a courier-reachable order-write. The order-writer classification half below did NOT move (verified: this run's HALF TWO is green). PRIOR: 270 -> 278 [2026-12-21, PHASE 07 APP BUILDER, Amendment 04]: +8 custom.auth routes, the App Builder admin-API doors in routes/api.php (`app-studio`, `app-studio/project`, `app-studio/draft`, `app-studio/operator/overview`, `app-studio/assets` GET+POST, `app-studio/validate`, `app-studio/capabilities`), each declared `['custom.auth','AdminApiLog']`. Every one derives its principal from `auth('web')->user()` and refuses a non-User (DeliveryBoy/Customer) token 200 `status:0`; NONE touches `orders` or `order_refunds` at all — they operate only on `app_studio_*` tables — so none is a courier-reachable order-write and the order-writer classification half below did not move. PRIOR: 223 -> 270 [2026-12-19, Wave-09 gate reconciliation]: +47 custom.auth routes accumulated from prior-batch admin-API doors (analytics, price-lists, warehouses, segments, etc.); each derives its principal from auth(web)->user() and refuses a non-User token, so none is a new courier-reachable order-write — confirmed by the order-writer classification half of this census below, which did not move.

    /** The sentence J21 answers — the one the three gated doors already carried. */
    private const REFUSED_BY_J21 = 'You do not have permission to perform this action.';

    /** The ownership refusal. A J21 case that got this never reached the courier rule. */
    private const NOT_YOURS = 'Order not found.';

    /**
     * EVERY `custom.auth` ROUTE WHOSE HANDLER CAN WRITE `orders.delivered_status`, and how a
     * `DeliveryBoy` is kept out of each. The census below rebuilds this from the router and the
     * handlers' own source; this array is the declared answer it must equal.
     */
    private const DECLARED_DRIVER_REACHABLE_STATE_WRITERS = [
        /*
         * ONE LINE PER ROUTE, AND THE CLASSIFICATION IS MEASURED. Each was read by printing the
         * matching line of the handler's own comment-stripped source, not inferred from the route
         * name — which mattered: the first draft of this list had FOUR entries and the census found
         * ELEVEN, and three of the seven extras are not writes at all.
         *
         * `can-land-a-return` is the only class J21 has to gate, and it is exactly three.
         */

        // --- CAN LAND A RETURN. Gated by `OrderStateChangeAuthorization::courierMayNotSay()`. ----
        'api/admin/status-change' => 'J21: `delivered=return` through the shared writer',
        'api/{slug}/order-status-change' => 'J21: `order_status=return` through the shared writer',
        'api/{slug}/product-return' => 'J21: the line-level return, stock and money',

        // --- REACHES `delivered_status = 3` BY NUMBER, refused by the guard mismatch, not J21. ---
        'api/admin/orders/update-status' => 'guard: `case 3` writes 3 and `return_status = 1`, but '
            . '`getCurrentStore()` reads the `web` guard and answers null for a driver',

        // --- CANCEL, NOT RETURN. `delivered_status = 2`. Deliberately not gated by `J21`, whose
        //     rule is about a courier declaring a RETURN. `GAP-255`/`H4` -- the courier cancelling
        //     an order still in transit -- WAS an open owner question when this census was written
        //     and is NOT one now: the owner ruled `H4` on 2026-12-02 and it is built. Corrected
        //     2026-12-05, because a stale "the owner's" here invites a reader to re-open a settled
        //     question. The closure needs no rule at THESE doors: both URIs share one handler,
        //     `Api\DashboardController::orderCancel`, gated on `$order->delivered_status == '0'`,
        //     so neither can act on an in-flight order at all; what made the waypoint reachable
        //     was a move TO Pending at the two integer doors, now refused by
        //     `FulfilmentStateMachine::UNWRITABLE_TARGETS`. ---------------------------------------
        'api/admin/order-cancel' => 'cancel: writes 2, never 3 — Pending-only; GAP-255 closed by H4',
        'api/{slug}/order-cancel' => 'cancel: writes 2, never 3 — Pending-only; GAP-255 closed by H4',

        // --- ORDER BIRTH. Writes the INITIAL state (0, or the literal `-`), so it cannot express
        //     a return at all; `FulfilmentStateMachine::BIRTH_PERMITTED` is the rule there. ------
        'api/{slug}/place-order' => 'birth: `delivered_status = 0`',
        'api/{slug}/place-order-guest' => 'birth: `delivered_status = 0`',
        'api/{slug}/order-save' => 'birth: `delivered_status = \'-\'`, the one shipped writer of '
            . 'that literal (GAP-258)',

        // --- NOT WRITES AT ALL. Declared because the needle is coarse in the admitting direction
        //     ON PURPOSE, and a reader who finds them here learns that rather than re-deriving it.
        'api/{slug}/return-order-list' => 'read: `whereRaw(\'( delivered_status = 3 OR '
            . 'return_price > 0 )\')`, the platform\'s wider settled test',
        'api/admin/orders/fulfilment-stage' => 'not a write: the needle matched the COMPARISON '
            . '`$order->delivered_status === null ? ...` in the response cast. `ORD-008` writes '
            . '`order_fulfilment_stages` and never touches `orders`, which is its whole '
            . 'compatibility argument',

        // --- PHASE 07 api/v1 customer API (Amendment 04, Stream A). Same handlers as the legacy
        //     {slug} doors above, under the new api/v1/{slug} paths, but each carries `v1.customer`
        //     AFTER `custom.auth`: a DeliveryBoy token passes custom.auth and is then refused 200
        //     status:0 by v1.customer (not a Customer of the store) BEFORE the handler runs — so a
        //     courier cannot reach the order write through any of them. Same coarse needle. --------
        'api/v1/{slug}/checkout' => 'v1.customer: birth `delivered_status = 0` via place_order; a '
            . 'courier (DeliveryBoy) is refused by v1.customer before the handler',
        'api/v1/{slug}/orders/cancel' => 'v1.customer: cancel (writes 2, Pending-only) via '
            . 'order_status_change with the word fixed; a courier is refused by v1.customer first',
        'api/v1/{slug}/orders/detail' => 'not a write: the needle matched the COMPARISON '
            . '`(int) $order->delivered_status === 0` behind `can_cancel`; the door reads one order',
        'api/v1/{slug}/orders/returns' => 'v1.customer + read: return_order_list, the same wider '
            . 'settled test as api/{slug}/return-order-list; a courier is refused by v1.customer',

        /*
         * `api/delivery-syria/orders/update-status` IS DELIBERATELY ABSENT, and an earlier draft of
         * this list had it — removed by measurement rather than by argument. It does write
         * `orders.delivered_status = 3` with `return_status = 1`, but it carries **no middleware at
         * all**: it is declared above `Route::prefix('admin')` with no `custom.auth`, so it is not
         * in the set this census covers, and its path is `api/delivery-syria/...` and not
         * `api/admin/delivery-syria/...` as the prefix would suggest. Its principal is whoever holds
         * the merchant's `deliverysyria_secret`, checked inside the handler, and not a
         * `DeliveryBoy`. The `J21` entry reports it to the owner and reserves the decision; it is
         * named here so a reader of this list does not conclude it was overlooked.
         */
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::forget('admin_details');
    }

    // ---------------------------------------------------------------------------------------------
    //  FIXTURES — the same shapes `J21CourierReturnRefusedTest` uses, so the two agree
    // ---------------------------------------------------------------------------------------------

    private function productIn(Store $store, User $owner, int $stock): Product
    {
        return Product::forceCreate([
            'name' => 'j21c-' . uniqid(), 'slug' => 'j21c-' . uniqid(),
            'product_stock' => $stock, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 50, 'sale_price' => 50, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $owner->id,
        ]);
    }

    private function orderAt(Store $store, Product $product, int $state): Order
    {
        return $this->makeOrder($store, [
            'customer_id' => 0,
            'is_guest' => 1,
            'payment_status' => 'Paid',
            'delivered_status' => $state,
            'product_price' => 100,
            'final_price' => 100,
            'product_json' => json_encode([[
                'product_id' => $product->id, 'variant_id' => 0, 'qty' => 2, 'final_price' => 50,
            ]]),
        ]);
    }

    /** @return array{0: User, 1: Store, 2: DeliveryBoy, 3: Product} */
    private function tenantWithDriver(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Driver', 'email' => 'j21c-drv-' . uniqid() . '@example.test',
            'password' => bcrypt('driver-password-not-a-credential'),
            'created_by' => $merchant->id, 'store_id' => $store->id,
        ]);

        return [$merchant, $store, $driver, $this->productIn($store, $merchant, 5)];
    }

    private function assignTo(Order $order, DeliveryBoy $driver): Order
    {
        $order->deliveryboy_id = $driver->id;
        $order->save();

        return $order;
    }

    private function token($principal): string
    {
        return $principal->createToken('j21-census')->plainTextToken;
    }

    private function row(Order $order): object
    {
        return DB::table('orders')->where('id', $order->id)->first();
    }

    private function stockOf(Product $product): int
    {
        return (int) DB::table('products')->where('id', $product->id)->value('product_stock');
    }

    private function adminStatusChange($orderId, $word, string $bearer)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $bearer])
            ->postJson('/api/admin/status-change', ['id' => $orderId, 'delivered' => $word]);
    }

    /** The row is exactly where it was: no state, no marker, no stamp, no stock, no money. */
    private function assertNoReturnHappened(Order $order, Product $product, int $state, string $because): void
    {
        $fresh = $this->row($order);

        $this->assertSame($state, (int) $fresh->delivered_status,
            $because . ' — orders.delivered_status is now ' . var_export($fresh->delivered_status, true) . '.');
        $this->assertSame(0, (int) $fresh->return_status,
            $because . ' — orders.return_status is now ' . var_export($fresh->return_status, true)
            . ', which is the column the web Approve/Reject controls are gated on.');
        $this->assertNull($fresh->return_date, $because . ' — orders.return_date was stamped.');
        $this->assertSame(5, $this->stockOf($product),
            $because . ' — products.product_stock moved, so goods were credited on the courier\'s word.');
        $this->assertSame('100.00', number_format((float) $fresh->final_price, 2, '.', ''),
            $because . ' — orders.final_price is now ' . var_export($fresh->final_price, true)
            . ', so the merchant\'s entitlement moved on the courier\'s word.');
    }

    // =============================================================================================
    //  DIMENSION ONE — the from-state axis, enumerated from the machine's own matrix
    // =============================================================================================

    /**
     * THE PREMISE: the matrix really does admit `return` from more than the two states that were
     * driven. Read from `matrix()` rather than typed out, so this premise cannot go stale quietly.
     */
    public function test_the_premise_the_matrix_admits_a_return_from_six_states(): void
    {
        $admitting = [];

        foreach (SM::matrix() as $state => $words) {
            if (in_array(SM::RETURNED, $words, true)) {
                $admitting[] = (int) $state;
            }
        }

        sort($admitting);

        $this->assertSame([
            SM::STATE_DELIVERED,        // 1
            SM::STATE_CONFIRMED,        // 4
            SM::STATE_PICKED_UP,        // 5
            SM::STATE_SHIPPED,          // 6
            SM::STATE_PARTIALLY_PAID,   // 7
            SM::STATE_PRE_ORDER,        // 8
        ], $admitting,
            'The set of states `PERMITTED` admits a `return` from has changed. The courier case '
            . 'below enumerates exactly this set, so it must be re-read rather than assumed: if a '
            . 'state was ADDED, the courier is reachable from a row nothing drives; if one was '
            . 'REMOVED, the order\'s shared vocabulary changed and the merchant lost a transition.');
    }

    /**
     * THE RULING, FROM EVERY STATE THE ORDER'S OWN VOCABULARY ADMITS IT FROM.
     *
     * The safe set, not the dangerous one. `refusalForDriver()` is from-state independent by design
     * and this is the measurement of that design — including `STATE_PARTIALLY_PAID` and
     * `STATE_PRE_ORDER`, the two module states a hand-written list forgets.
     */
    public function test_the_couriers_return_is_refused_from_every_state_the_matrix_admits_it_from(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();

        foreach (SM::matrix() as $state => $words) {
            if (! in_array(SM::RETURNED, $words, true)) {
                continue;
            }

            $state = (int) $state;
            $order = $this->assignTo($this->orderAt($store, $product, $state), $driver);

            $because = 'J21: the assigned COURIER declared goods returned out of '
                . 'delivered_status ' . $state . ', which `PERMITTED[' . $state . ']` admits as a '
                . 'transition. The ruling is "No -- the courier may not declare a return", not '
                . '"not out of SHIPPED"';

            $response = $this->adminStatusChange($order->id, SM::RETURNED, $this->token($driver));

            $this->assertNotSame(404, $response->getStatusCode(),
                $because . ' -- the door answered 404, so nothing here is evidence about the gate.');
            $this->assertNotSame(401, $response->getStatusCode(),
                $because . ' -- a 401 force-clears the session in the shipped Flutter app.');
            $this->assertSame(403, $response->getStatusCode(),
                $because . ' -- Body: ' . substr((string) $response->getContent(), 0, 300));

            $message = (string) ($response->json('message') ?? '');

            $this->assertNotSame(self::NOT_YOURS, $message,
                $because . ' -- the answer was the OWNERSHIP refusal, so this driver never reached '
                . 'the courier rule and the case measures the wrong control.');
            $this->assertNotSame((string) __(SM::MESSAGE_NOT_PERMITTED), $message,
                $because . ' -- the answer was the MACHINE\'s own transition refusal, so this row '
                . 'was out of reach anyway and `refusalForDriver()` was never consulted. The '
                . 'courier rule must be what refuses, or a later narrowing of it is invisible here.');
            $this->assertSame(self::REFUSED_BY_J21, $message,
                $because . ' -- expected the J21 sentence and got '
                . var_export($response->json('message'), true) . '.');

            $this->assertNoReturnHappened($order, $product, $state, $because);
        }
    }

    /**
     * AND THE CONTROL: the merchant keeps the return from every one of those states.
     *
     * Without this the case above is satisfied by a gate that refused everybody, which is the
     * failure this project has shipped twice. The store owner is admitted by
     * `OrderStateChangeAuthorization::callerOwnsStore()` and holds no permission, so this also
     * re-measures that the courier rule does not see a non-courier.
     */
    public function test_the_merchant_keeps_the_return_from_every_one_of_those_states(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();

        foreach (SM::matrix() as $state => $words) {
            if (! in_array(SM::RETURNED, $words, true)) {
                continue;
            }

            $state = (int) $state;
            $order = $this->assignTo($this->orderAt($store, $product, $state), $driver);

            $response = $this->adminStatusChange($order->id, SM::RETURNED, $this->token($merchant));

            $this->assertSame(200, $response->getStatusCode(),
                'The STORE OWNER was refused a return out of delivered_status ' . $state
                . '. J21 narrows the COURIER only; a gate that reaches the merchant is a defect '
                . 'and not a fix. Body: ' . substr((string) $response->getContent(), 0, 300));
            $this->assertSame(SM::STATE_RETURN, (int) $this->row($order)->delivered_status,
                'The store owner\'s return out of delivered_status ' . $state . ' did not land.');
        }
    }

    // =============================================================================================
    //  DIMENSION TWO — the door axis
    // =============================================================================================

    /**
     * THE FOURTH WRITER, DRIVEN. `api/admin/orders/update-status` reaches `delivered_status = 3`
     * with `return_status = 1` through a NUMBER rather than a word, so no vocabulary rule applies
     * to it at all.
     *
     * The refusal is asserted together with the column that answered it, because the control is
     * incidental: it is the `web`-guard read inside `getCurrentStore()`, not anything about
     * couriers. Recording WHICH sentence answers is the point — if this assertion ever has to
     * change, somebody is changing what a driver can reach on this handler.
     */
    public function test_the_numeric_status_door_refuses_a_driver_before_its_return_arm(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();
        $order = $this->assignTo($this->orderAt($store, $product, SM::STATE_SHIPPED), $driver);

        $because = 'J21 is a WORD rule and this door takes a NUMBER: `delivered_status = 3` is the '
            . 'same row the owner refused (`case 3` also writes `return_status = 1`), reached '
            . 'without saying `return`. If a driver is ever admitted here, the ruling is bypassed '
            . 'with every J21 case still green';

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->token($driver)])
            ->postJson('/api/admin/orders/update-status', [
                'product_order_id' => (string) $this->row($order)->product_order_id,
                'delivered_status' => SM::STATE_RETURN,
            ]);

        $this->assertNotSame(401, $response->getStatusCode(),
            $because . ' -- a 401 force-clears the session in the shipped Flutter app.');
        $this->assertSame(403, $response->getStatusCode(),
            $because . ' -- Body: ' . substr((string) $response->getContent(), 0, 300));

        $this->assertSame('Current store could not be resolved.', (string) ($response->json('message') ?? ''),
            $because . ' -- the refusal came from somewhere else than measured. `getCurrentStore()` '
            . 'reads `auth()->user()`, the DEFAULT (`web`) guard, which `custom.auth` leaves null '
            . 'for a `DeliveryBoy`; the `! $actor instanceof User` test sits behind it for the same '
            . 'reason. BOTH are guard-shaped and neither mentions a courier, so if this sentence '
            . 'has changed, re-read whether a driver now reaches `case 3`.');

        $this->assertNoReturnHappened($order, $product, SM::STATE_SHIPPED, $because);
    }

    /**
     * AND ITS CONTROL: a PERMITTED merchant's numeric return still lands on this handler, so the
     * case above is not satisfied by a door that is simply broken.
     *
     * `grantMerchantGlobalRole(..., ['Manage Order'])` AND NOT THE BARE STORE OWNER, which is a
     * measurement and not a copied fixture: the first version of this case drove the owner, and the
     * door answered **403 `You do not have permission to perform this action.`**. `OrderPolicy::
     * updateStatus` has an operator limb and a Laratrust limb and NO store-owner limb, so an
     * ownerless-of-roles merchant is refused their own order here — unlike `api/admin/status-change`
     * above, where `OrderStateChangeAuthorization::callerOwnsStore()` admits them. The two doors
     * genuinely disagree about the store owner, and a control that had not been driven would have
     * recorded the J21 case beside it as meaningful when the door refuses everybody.
     */
    public function test_the_numeric_status_door_still_serves_a_permitted_merchant(): void
    {
        [$merchant, $store, $driver, $product] = $this->tenantWithDriver();
        $order = $this->assignTo($this->orderAt($store, $product, SM::STATE_SHIPPED), $driver);

        $permitted = $this->grantMerchantGlobalRole(User::find($merchant->id), ['Manage Order']);

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->token($permitted)])
            ->postJson('/api/admin/orders/update-status', [
                'product_order_id' => (string) $this->row($order)->product_order_id,
                'delivered_status' => SM::STATE_RETURN,
            ]);

        $this->assertSame(200, $response->getStatusCode(),
            'A merchant holding `Manage Order` was refused their own numeric return on '
            . '`api/admin/orders/update-status`, so the driver case beside this one proves nothing '
            . 'about the principal. Body: ' . substr((string) $response->getContent(), 0, 300));
        $this->assertSame(SM::STATE_RETURN, (int) $this->row($order)->delivered_status,
            'The permitted merchant\'s `delivered_status = 3` did not land on this door, so the '
            . '`case 3` arm the driver case guards against is unreachable and that case is vacuous.');
        $this->assertSame(1, (int) $this->row($order)->return_status,
            'The permitted merchant\'s numeric return did not set `return_status`, so `case 3` is '
            . 'not the return arm this census claims a courier must be kept out of.');
    }

    /**
     * THE CENSUS, IN TWO HALVES, BECAUSE ONE HALF IS A DENY-LIST AND CLAUDE.md FORBIDS TRUSTING ONE.
     *
     * *"When a census hunts for something dangerous, enumerate the safe set instead. A list of
     * dangerous spellings is always short by the one nobody thought of"* — measured at fifteen
     * dynamic-SQL sites reported as one. The order-state write has the same problem: `delivered_status
     * =`, `order_status_change(` and `product_return(` are three spellings of it and a fourth
     * (`update(['delivered_status' => …])`, a module arm, a new shared writer) would be invisible.
     *
     * So the detection below is NOT load-bearing on its own. The load-bearing half is the first
     * assertion: the COMPLETE set of `custom.auth` routes is enumerable from the booted router, and
     * its size is declared. A `DeliveryBoy` token passes `custom.auth` — that is the whole reason
     * `J21` was reachable at three doors rather than the one the decision named — so a route ARRIVING
     * in that set is the event that matters, whether or not any needle matches its handler. The
     * second assertion then says which of them can reach the return and how each keeps a courier out.
     *
     * COMMENTS ARE STRIPPED FIRST, with the project's own instrument. This is not caution: the three
     * J21 gates are one-line conditions carrying long trailing comments that quote
     * `delivered_status = 3`, `product_return()` and `order_status_change` as PROSE, and
     * `DashboardController::updateStatus`'s docblock quotes them too. A census reading raw source
     * would match the comment rather than the code — the failure CLAUDE.md records **eight** times,
     * four of them in one day. `sourceWithoutComments()` replaces each comment with its own
     * newlines, so the reflection line range still lines up after stripping.
     */
    public function test_the_set_of_driver_reachable_routes_is_declared_and_its_order_writers_are_classified(): void
    {
        $reachable = [];
        $writers = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array('custom.auth', $route->gatherMiddleware(), true)) {
                continue;
            }

            $reachable[$route->methods()[0] . ' ' . $route->uri()] = true;

            $action = $route->getActionName();

            if (! str_contains($action, '@')) {
                continue;
            }

            [$class, $method] = explode('@', $action, 2);

            if (class_exists($class) && method_exists($class, $method)
                && $this->methodCanWriteTheOrderState($class, $method)) {
                $writers[$route->uri()] = true;
            }
        }

        // ---- HALF ONE: the safe set. Every route a driver token can reach, counted. -------------
        $this->assertSame(self::DECLARED_DRIVER_REACHABLE_ROUTE_COUNT, count($reachable),
            'The number of routes carrying `custom.auth` has changed from '
            . self::DECLARED_DRIVER_REACHABLE_ROUTE_COUNT . ' to ' . count($reachable) . '. A '
            . '`DeliveryBoy` token passes that middleware and lands in the `deliveryboy` guard, '
            . 'which is why owner decision `J21` had to be asked at three doors rather than the one '
            . 'it named. This figure is the SAFE-SET half of this census and the half that does not '
            . 'depend on guessing how an order write is spelled: a route arriving here must be read '
            . 'for whether a courier can reach a return through it, and then counted. Update the '
            . 'figure in the same change as the reading — do not delete the assertion.');

        // ---- HALF TWO: of those, the ones that can reach the return, and their answer. ----------
        $found = array_keys($writers);
        sort($found);

        $declared = array_keys(self::DECLARED_DRIVER_REACHABLE_STATE_WRITERS);
        sort($declared);

        $this->assertSame($declared, $found,
            'The set of `custom.auth` routes whose handler can write `orders.delivered_status` has '
            . 'changed. Every route in this set needs a stated answer to "what keeps a courier out '
            . 'of the return here", and the declared list in this file carries one each: `J21` for '
            . 'the three doors the decision gates, and `guard` for the numeric door (where the '
            . 'control is the `web`-guard read in `getCurrentStore()` and NOT anything about '
            . 'couriers). The DeliverySyria writer is named in that list\'s comment as deliberately '
            . 'outside this set, because it carries no `custom.auth` at all. Add the new route WITH '
            . 'its answer and drive it, rather than deleting this assertion.');
    }

    /**
     * Can this handler reach a write of `orders.delivered_status`?
     *
     * Three spellings, over the method's own COMMENT-STRIPPED source plus the two shared writers it
     * may delegate to. Deliberately coarse in the admitting direction — a false positive costs one
     * declared line — and deliberately NOT the only thing standing between a new door and this
     * census: see the first assertion above for why.
     */
    private function methodCanWriteTheOrderState(string $class, string $method): bool
    {
        $source = $this->codeOfMethod($class, $method);

        foreach (['delivered_status =', 'order_status_change(', 'product_return(', '->place_order('] as $needle) {
            if (str_contains($source, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * One method's source with every comment removed.
     *
     * `sourceWithoutComments()` substitutes a comment with its own newlines, so the file keeps its
     * line numbering and the reflection range still selects the right method after stripping.
     */
    private function codeOfMethod(string $class, string $method): string
    {
        try {
            $reflection = new \ReflectionMethod($class, $method);
        } catch (\ReflectionException) {
            return '';
        }

        $file = $reflection->getFileName();

        if ($file === false || ! str_starts_with($file, base_path())) {
            return '';
        }

        $relative = ltrim(substr($file, strlen(base_path())), DIRECTORY_SEPARATOR);
        $lines = explode("\n", $this->sourceWithoutComments($relative));

        return implode("\n", array_slice(
            $lines,
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1
        ));
    }
}
