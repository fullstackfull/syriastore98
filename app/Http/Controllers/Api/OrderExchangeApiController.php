<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderExchange;
use App\Support\Api\AdminApiStore;
use App\Support\Api\ExchangeOutcomes;
use App\Support\Api\ExchangePayload;
use App\Support\Api\StockHoldPayload;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * `RET-003` / `RET-004` — RECORDING AND READING AN EXCHANGE FROM THE PHONE.
 * =================================================================================================
 *
 * The merchant web panel has recorded exchanges against a delivered order since `RET-003`
 * ({@see \App\Http\Controllers\OrderController::order_exchange()}), and the admin API had NO door and
 * the admin app NO screen — the one surface a merchant actually uses to serve a return in the shop.
 * This is that door, built on the existing commercial engine and inventing nothing: the gate, the
 * money and every refusal are {@see OrderExchange}'s, exactly as the web handler calls them.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ORDER IS THE ANCHOR AND THE POLICY IS THE GATE — THERE IS NO SEPARATE STORE RESOLUTION
 * -------------------------------------------------------------------------------------------------
 *
 * Unlike the stock doors, which resolve a store from the principal, an exchange is ABOUT one order.
 * `Order` is in neither `config/tenancy.php`'s `scoped_models` nor under any global scope, so
 * `Order::find()` reaches every tenant's orders and the scope is NOT the control. The control is
 * {@see \App\Policies\OrderPolicy::updateStatus()} — operator-first (there is no super-admin bypass;
 * `isAbleTo()` ALONE refuses the platform operator), then `Manage Order`, then `sameStore`. That is
 * the same ability the web handler authorises with and the same one {@see OrderExchange::record()}
 * re-checks internally, so the merchant's button, the web JSON client and this door cannot drift
 * apart on who may act.
 *
 *   - `store()` lets `record()` be the gate: it resolves the order, then hands it to the engine,
 *     which refuses a non-owner with `REFUSED_NOT_AUTHORISED` BEFORE reading anything about the
 *     order, so a caller who may not act learns nothing about it.
 *   - `index()` re-checks the SAME ability itself before listing, because {@see OrderExchange::forOrder()}
 *     is a raw read with no gate of its own.
 *
 * A foreign order (exists, not owned) is `not_authorised`; a missing order is `order_not_found` —
 * the same two different answers the web handler gives (403 vs 404), on both surfaces.
 *
 * -------------------------------------------------------------------------------------------------
 * NEVER A 401, AND THE OUTCOME IS THE DISCRIMINATOR
 * -------------------------------------------------------------------------------------------------
 *
 * Every refusal is {@see ApiResponser::error()} — HTTP 200 with `status: 0` — because the shipped
 * Flutter admin app force-clears its session on any 401. A client branches on `data.outcome`, never
 * on the translated sentence: a `status: 0` from a gate and one from a line that was never returned
 * are the same envelope and opposite facts. The sentence is the merchant's, in the merchant's
 * language, through {@see AdminApiStore::locale()} — `__()` here would answer `config('app.locale')`
 * because `SetLocate` is on the `web` group only.
 *
 * -------------------------------------------------------------------------------------------------
 * `custom.auth` IS NOT THE GATE
 * -------------------------------------------------------------------------------------------------
 *
 * `custom.auth` logs a token's owner into the guard matching the TOKENABLE CLASS, so a `Customer`'s
 * and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null. The principal is read from
 * the NAMED `web` guard and checked `instanceof User` before the gate, because `isAbleTo()` on a
 * `Customer` or `DeliveryBoy` is a fatal, and because a shopper's token takes the SAFE branch of the
 * shape that produced thirty-one measured defects in this codebase. All three kinds are driven by
 * `Tests\Feature\Commerce\OrderExchangeApiDoorTest`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE REPLACEMENT VARIANT PICKER IS THE OWNER'S, AND THIS DOOR ADDS NO SCREEN FOR IT
 * -------------------------------------------------------------------------------------------------
 *
 * The register's O3 reserves *"the exchange variant-picker limb"* to the owner: *"reachable from no
 * screen; exposing or fencing it is a money-path behaviour choice."* This door is a faithful
 * TRANSPORT mirror of the web handler and therefore accepts the same `replacement_*` inputs the web
 * form already accepts and the engine already validates — it introduces no new behaviour and makes
 * no money-path choice. What is PARKED, per O3, is the SCREEN: the Flutter journey does not add a
 * replacement-variant picker, exactly as the web panel does not surface one. Transport parity is not
 * the reserved decision; a new picker UI would be, and none is built.
 *
 * @see \App\Http\Controllers\OrderController::order_exchange()  the web twin this mirrors
 * @see \App\Services\OrderExchange                              the engine; the gate, the money, the refusals
 * @see \App\Support\Api\ExchangeOutcomes                        the sentence a state carries, shared with the web twin
 * @see \App\Support\Api\ExchangePayload                         the row shape, shared between index() and store()
 */
class OrderExchangeApiController extends Controller
{
    use ApiResponser;

    /** A refusal that belongs to this door rather than to the engine: no such order. */
    private const ORDER_NOT_FOUND = 'order_not_found';

    /**
     * `GET api/admin/order-exchanges` — the exchanges already recorded against one delivered order.
     *
     *     order_id  required; the order (`id` is accepted as an alias of the web handler's key).
     *     lang      optional; the language the sentences come back in.
     *
     * The list is the order's own: {@see OrderExchange::forOrder()} keys on `store_id` AND
     * `original_order_id`, and the `store_id` passed is the authorised order's own, never the
     * request's. `may_write` says whether the record form should be offered at all, so the app does
     * not present a form a submit would refuse.
     */
    public function index(Request $request): JsonResponse
    {
        $resolved = $this->resolveOrder($request);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$order] = $resolved;

        $rows = OrderExchange::forOrder((int) $order->store_id, (int) $order->id);

        return $this->success([
            'order_id' => (int) $order->id,
            'store_id' => (int) $order->store_id,
            /* So the screen can say whether the feature is installed at all. A READ. */
            'available' => OrderExchange::available(),
            /*
             * Past the gate `index()` just applied, the only remaining precondition on a write is the
             * table — `record()` re-runs the same `updateStatus` ability. So `may_write` is
             * `available()` here, and the app hides the form rather than offering one that fails.
             */
            'may_write' => OrderExchange::available(),
            /*
             * `array_values` SO THIS IS A JSON ARRAY AND NEVER AN OBJECT — the hazard
             * `ShipmentPayload::forOrder()` measured, where a PHP array with non-sequential keys
             * emits a JSON object and a client is handed two types for one field.
             */
            'exchanges' => array_values(array_map(
                static fn ($row): array => ExchangePayload::row($row),
                $rows
            )),
        ], 'order_exchange');
    }

    /**
     * `POST api/admin/order-exchange` — record one exchange against a delivered order.
     *
     *     order_id                    required; the order (`id` accepted as an alias).
     *     product_id                  required; a RETURNED line of the order.
     *     variant_id                  optional; the line's variant, or absent for a simple product.
     *     replacement_product_id      optional; the item going out in its place.
     *     replacement_variant_id      optional; see the class docblock on O3 — transport only.
     *     replacement_price           required; quoted, never taken from the catalogue (`J41`).
     *     replacement_shipping_charge optional; absent is 0.00, unusable is refused (`J332`).
     *     units                       optional; bounded to the returned quantity.
     *     notes                       optional.
     *     lang                        optional.
     *
     * Every value is FORWARDED to {@see OrderExchange::record()} exactly as the web handler forwards
     * it. This method resolves no figure and trusts no identifier as a predicate — the engine
     * validates each against the order and the order's own store.
     */
    public function store(Request $request): JsonResponse
    {
        $principal = $this->principal();

        /* The non-`User` principal learns nothing: refused before the order is even resolved. */
        if (! $principal instanceof User) {
            return $this->refuse($request, OrderExchange::REFUSED_NOT_AUTHORISED);
        }

        $order = $this->order($request);

        if ($order === null) {
            return $this->refuse($request, self::ORDER_NOT_FOUND);
        }

        [$state, $exchange] = OrderExchange::record($order, [
            'product_id' => $request->input('product_id'),
            'variant_id' => $request->input('variant_id'),
            'replacement_product_id' => $request->input('replacement_product_id'),
            'replacement_variant_id' => $request->input('replacement_variant_id'),
            'replacement_price' => $request->input('replacement_price'),
            'replacement_shipping_charge' => $request->input('replacement_shipping_charge'),
            'units' => $request->input('units'),
            'notes' => $request->input('notes'),
        ], $principal);

        if ($state !== OrderExchange::EXCHANGED || ! is_object($exchange)) {
            return $this->refuse($request, $state);
        }

        $data = ExchangePayload::row($exchange);
        $data['message'] = StockHoldPayload::phraseFor(
            ExchangeOutcomes::RECORDED_KEY,
            AdminApiStore::locale($request, $principal)
        );

        return $this->success($data, 'order_exchange');
    }

    // =============================================================================================

    /**
     * The order this principal may act on, or a refusal.
     *
     * The gate is re-applied here for the READ, because {@see OrderExchange::forOrder()} has none;
     * `store()` leaves it to {@see OrderExchange::record()} so a non-owner cannot distinguish a
     * refusal from a read.
     *
     * @return array{0: Order}|JsonResponse
     */
    private function resolveOrder(Request $request)
    {
        $principal = $this->principal();

        if (! $principal instanceof User) {
            return $this->refuse($request, OrderExchange::REFUSED_NOT_AUTHORISED);
        }

        $order = $this->order($request);

        if ($order === null) {
            return $this->refuse($request, self::ORDER_NOT_FOUND);
        }

        if (! Gate::forUser($principal)->allows('updateStatus', $order)) {
            return $this->refuse($request, OrderExchange::REFUSED_NOT_AUTHORISED);
        }

        return [$order];
    }

    /**
     * The order named by the request, or null.
     *
     * `AdminApiStore::integer()` so `?order_id[]=1` is a refusal rather than a `(string)`-on-array
     * TypeError, and `'5abc'` is rejected where MySQL would coerce it to row 5. `order_id` first,
     * then `id` — the web handler's own key — so a client may send either.
     */
    private function order(Request $request): ?Order
    {
        $id = AdminApiStore::integer($request->input('order_id') ?? $request->input('id'));

        if ($id === null) {
            return null;
        }

        return Order::query()->whereKey($id)->first();
    }

    /** The signed-in merchant, or null. The NAMED `web` guard, in one place. */
    private function principal(): ?User
    {
        $principal = auth('web')->user();

        return $principal instanceof User ? $principal : null;
    }

    /**
     * A refusal naming its reason in a field as well as in a sentence.
     *
     * The constant travels because a client must not branch on translated prose; the sentence is the
     * merchant's own, re-translated for the `api` group. `ORDER_NOT_FOUND` is this door's own
     * outcome and gets the web handler's own "not found" sentence; every other state is the engine's
     * and gets its shared key.
     */
    private function refuse(Request $request, string $state): JsonResponse
    {
        $key = $state === self::ORDER_NOT_FOUND
            ? 'Something was wrong.'
            : ExchangeOutcomes::keyFor($state);

        return $this->error(
            ['outcome' => $state],
            StockHoldPayload::phraseFor($key, AdminApiStore::locale($request, $this->principal()))
        );
    }
}
