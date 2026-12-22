<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\Request;

/**
 * api/v1 shopper orders: history, one order, cancel.
 *
 * Phase 07 (Amendment 04), Stream A / A10. The shopper is the token's and the store is the route's.
 * Reading one order and cancelling are the existing storefront doors, so their ownership, stock and
 * entitlement rules are the ones that apply.
 */
class OrderController extends V1Controller
{
    /** The app's three tabs over `orders.delivered_status`; anything not settled is still going on. */
    private const DELIVERED = [1];

    private const CLOSED = [2, 3];

    /** History, newest first. `status` = ongoing | delivered | canceled; without it, every order. */
    public function index(Request $request)
    {
        $orders = Order::query()
            ->select('id', 'product_order_id', 'order_date', 'delivery_date', 'final_price', 'delivery_id',
                'delivered_status', 'return_status', 'reward_points', 'payment_type', 'payment_status', 'store_id', 'product_json')
            ->where('store_id', $this->store($request)->id)
            ->where('customer_id', $this->customer($request)->id);

        switch ($request->query('status')) {
            case 'delivered':
                $orders->whereIn('delivered_status', self::DELIVERED);
                break;
            case 'canceled':
                $orders->whereIn('delivered_status', self::CLOSED);
                break;
            case 'ongoing':
                $orders->where(fn ($q) => $q->whereNull('delivered_status')
                    ->orWhereNotIn('delivered_status', array_merge(self::DELIVERED, self::CLOSED)));
                break;
        }

        // A copy: the page may be the model cache's own object, and rewriting that would hand the
        // next reader rows instead of orders.
        $page = clone $orders->orderByDesc('id')->paginate(10);
        $page->setCollection($page->getCollection()->toBase()->map(fn (Order $order) => [
            'id' => $order->id,
            'product_order_id' => $order->product_order_id,
            'order_date' => $order->order_date,
            'date' => $order->order_date,
            'delivery_date' => $order->delivery_date,
            'amount' => (float) $order->final_price,
            'delivery_id' => $order->delivery_id,
            'delivered_status' => (int) $order->delivered_status,
            'return_status' => (int) $order->return_status,
            'reward_points' => $order->reward_points,
            'payment_type' => $order->payment_type,
            'payment_status' => $order->payment_status,
            'items_count' => $this->lineCount($order->product_json),
        ]));

        return $this->success($page, __('Orders get successfully.'));
    }

    /**
     * One order: the storefront's own document, plus the recorded figures and dates as plain values
     * under `summary` (the document carries them only as formatted text, or not at all).
     */
    public function detail(Request $request, $slug)
    {
        if (($id = $this->orderId($request)) === null) {
            return $this->error(['code' => 'not_found'], __('Order not found.'), 200);
        }

        $response = app(ApiController::class)->order_detail($request, $slug);
        $body = $response->getData(true);
        $order = ($body['status'] ?? 0) === 1 ? Order::find($id) : null;

        if ($order !== null) {
            $body['data']['summary'] = [
                'customer_id' => (int) $order->customer_id,
                'placed_at' => $order->order_date,
                'payment_type' => $order->payment_type,
                'subtotal' => (float) $order->product_price,
                'coupon_discount' => (float) $order->coupon_price,
                'shipping' => (float) $order->delivery_price,
                'tax' => (float) $order->tax_price,
                'total' => (float) $order->final_price,
                'can_cancel' => (int) $order->delivered_status === 0 && (int) $order->is_guest === 0,
                'dates' => [
                    'confirmed' => $order->confirmed_date,
                    'picked' => $order->picked_date,
                    'shipped' => $order->shipped_date,
                    'delivered' => $order->delivery_date,
                    'canceled' => $order->cancel_date,
                    'returned' => $order->return_date,
                ],
            ];
            // The app opens a product by its slug; a product since removed has none.
            $lines = is_array($body['data']['product'] ?? null) ? $body['data']['product'] : [];
            $slugs = Product::query()->where('store_id', $order->store_id)
                ->whereIn('id', array_filter(array_column($lines, 'product_id')))->pluck('slug', 'id');
            foreach ($lines as $i => $line) {
                $body['data']['product'][$i]['slug'] = $slugs[$line['product_id'] ?? 0] ?? null;
            }
            $response->setData($body);
        }

        return $response;
    }

    /**
     * Cancel the shopper's own pending order (GAP-V1-10).
     *
     * The route used to reach the merchant's handler, which knows only a driver, a merchant and the
     * operator, so every shopper was told their order did not exist. The word is fixed here: a request
     * cannot ask this door for any other change.
     */
    public function cancel(Request $request, $slug)
    {
        if ($this->orderId($request) === null) {
            return $this->error(['code' => 'not_found'], __('Order not found.'), 200);
        }
        $request->merge(['order_status' => 'cancel']);

        return app(ApiController::class)->order_status_change($request, $slug);
    }

    /** Lines on the order; a legacy row holds one bare line rather than a list. */
    private function lineCount($json): int
    {
        $lines = json_decode((string) $json, true);

        return is_array($lines) ? (isset($lines['id']) || isset($lines['product_id']) ? 1 : count($lines)) : 0;
    }

    /** A positive whole id; an array would make `Order::find()` answer a collection. */
    private function orderId(Request $request): ?int
    {
        $id = $request->input('order_id');

        return is_scalar($id) && preg_match('/^[1-9]\d{0,17}$/D', (string) $id) === 1 ? (int) $id : null;
    }
}
