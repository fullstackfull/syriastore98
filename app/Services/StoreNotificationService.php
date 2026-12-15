<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Store;
use App\Models\StoreNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class StoreNotificationService
{
    public function __construct(
        private readonly FirebaseNotificationService $firebase
    ) {
    }

    /**
     * حفظ وإرسال إشعار طلب جديد.
     */
    public function orderCreated(Order $order): ?StoreNotification
    {
        try {
            $notification = StoreNotification::create([
                'store_id' => $order->store_id,
                'user_id' => $this->getStoreOwnerId($order->store_id),

                'type' => 'order_created',
     'title' => __('New order'),

'message' => __(
    'A new order #:order_id has been received.',

                    [
                        'order_id' => $order->product_order_id,
                    ]
                ),

                'reference_type' => 'order',
                'reference_id' => $order->id,

                'data' => [
                    'order_id' => $order->id,
                    'product_order_id' => $order->product_order_id,
                    'store_id' => $order->store_id,
                    'final_price' => $order->final_price,
                    'payment_type' => $order->payment_type,
                    'payment_status' => $order->payment_status,
                    'delivered_status' => $order->delivered_status,
                    'order_date' => $order->order_date,
                ],

                'is_read' => false,
                'push_sent' => false,
            ]);

            $this->sendPushNotification($notification);

            return $notification->fresh();
        } catch (Throwable $exception) {
            Log::error('Failed to save order created notification.', [
                'order_id' => $order->id,
                'store_id' => $order->store_id,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * حفظ وإرسال إشعار دفع الطلب.
     */
    /**
     * `P4-F093` — A SHOPPER ASKED FOR A REFUND, SO TELL THE MERCHANT.
     * =============================================================================================
     *
     * A refund request submitted from the storefront wrote an `order_refunds` row with
     * `refund_status = 'Processing'` and produced **no merchant signal of any kind** — no row here,
     * no bell entry, no push, no badge — so a merchant discovered it only by opening the refund
     * list on their own initiative. That is inconsistent with `orderCreated()` twenty lines above,
     * which notifies on the comparable shopper-initiated event, and a refund request is the more
     * urgent of the two: it is a claim on money the merchant already holds.
     *
     * THE FINDING'S OWN REVIEWER CUT IT DOWN, and this method is scoped to what survived. The
     * merchant is NOT unsignalled on `Accept`, `Cancel` or `Refunded` — they are the actor there
     * and the refund screen shows a toast. And the SHOPPER-facing half is a new platform
     * capability rather than a defect: this codebase has no customer notification channel for ANY
     * order transition, because `StoreNotification` is keyed to the store owner. So this notifies
     * the merchant and nobody else.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * IT CARRIES NO MONEY FIGURE, AND THAT IS A DELIBERATE DEPARTURE FROM `orderCreated()`
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * `orderCreated()` puts `final_price` in its payload, so matching the local pattern would have
     * meant carrying the requested subtotal. It does not, because **what a refund request is worth
     * is the open owner decision `GAP-398` / `J49`**, and `RefundIntegrityService` is the only
     * thing permitted to answer it — on the path two independent financial reviews read. A figure
     * here would be a second, un-reviewed answer to a reserved question, and a merchant would read
     * it as what they owe.
     *
     * An order total is a settled fact; a requested refund amount is the question. So the payload
     * names the order the way the merchant sees it (`product_order_id`) and the refund's own id,
     * and the merchant opens the refund screen where every figure is computed server-side.
     * `RefundRequestNotifiesMerchantTest::test_the_notification_carries_no_money_figure()` asserts
     * that, so no later edit can add one without someone reading this.
     *
     * THE STORE COMES FROM THE REFUND ROW, which came from the ORDER — never from request input.
     * `StoreNotification` is NOT in `config/tenancy.php`'s `scoped_models` (checked), so no global
     * scope would catch a wrong `store_id`, and `null_tenant => 'open'` means there would be no
     * predicate even if it were registered.
     *
     * FAILURE IS SWALLOWED AND LOGGED, exactly as `orderCreated()` does it: this runs after the
     * refund row is committed, and letting a notification failure surface would tell a shopper
     * their refund request failed when it did not.
     *
     * @param  OrderRefund  $refund  the committed request this notification is about
     * @param  Order  $order  its order, for the reference a merchant recognises
     */
    public function refundRequested(OrderRefund $refund, Order $order): ?StoreNotification
    {
        try {
            $notification = StoreNotification::create([
                'store_id' => $refund->store_id,
                'user_id' => $this->getStoreOwnerId((int) $refund->store_id),

                'type' => 'refund_requested',
                'title' => __('Refund requested'),
                'message' => __(
                    'A customer has asked to return items from order #:order_id.',
                    [
                        'order_id' => $order->product_order_id,
                    ]
                ),

                'reference_type' => 'order_refund',
                'reference_id' => $refund->id,

                /*
                 * NO AMOUNT, NO STATE, NO ENTITLEMENT -- see the docblock. What is here is what
                 * identifies the request: enough for the merchant to open it, and nothing that
                 * asserts what it is worth.
                 */
                'data' => [
                    'refund_id' => $refund->id,
                    'order_id' => $order->id,
                    'product_order_id' => $order->product_order_id,
                    'store_id' => $refund->store_id,
                ],

                'is_read' => false,
                'push_sent' => false,
            ]);

            $this->sendPushNotification($notification);

            return $notification->fresh();
        } catch (Throwable $exception) {
            Log::error('Failed to save refund requested notification.', [
                'refund_id' => $refund->id ?? null,
                'order_id' => $order->id ?? null,
                'store_id' => $refund->store_id ?? null,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public function orderPaid(Order $order): ?StoreNotification
    {
        try {
            $existingNotification = StoreNotification::where(
                'store_id',
                $order->store_id
            )
                ->where('type', 'order_paid')
                ->where('reference_type', 'order')
                ->where('reference_id', $order->id)
                ->first();

            if ($existingNotification) {
                /*
                 * إذا كان الإشعار محفوظًا لكن لم يُرسل Push،
                 * نحاول إرساله مجددًا.
                 */
                if (!$existingNotification->push_sent) {
                    $this->sendPushNotification($existingNotification);
                }

                return $existingNotification->fresh();
            }

            $notification = StoreNotification::create([
                'store_id' => $order->store_id,
                'user_id' => $this->getStoreOwnerId($order->store_id),

                'type' => 'order_paid',
                'title' => __('Order paid'),
                'message' => __(
                    'Order #:order_id has been paid.',
                    [
                        'order_id' => $order->product_order_id,
                    ]
                ),

                'reference_type' => 'order',
                'reference_id' => $order->id,

                'data' => [
                    'order_id' => $order->id,
                    'product_order_id' => $order->product_order_id,
                    'store_id' => $order->store_id,
                    'final_price' => $order->final_price,
                    'payment_type' => $order->payment_type,
                    'payment_status' => $order->payment_status,
                ],

                'is_read' => false,
                'push_sent' => false,
            ]);

            $this->sendPushNotification($notification);

            return $notification->fresh();
        } catch (Throwable $exception) {
            Log::error('Failed to save order paid notification.', [
                'order_id' => $order->id,
                'store_id' => $order->store_id,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * إرسال الإشعار إلى جميع أجهزة المتجر النشطة.
     */
    /**
     * D-22 — A CAPTURE THAT PRODUCED NO ORDER, recorded where the merchant can see it.
     *
     * THE HALF OF D-22 THAT WAS OPEN. The pre-collection half closed on 2026-10-28: a basket
     * naming a deleted `products` or `product_variants` row now gets a structured refusal at the
     * gateway return instead of `ErrorException: Attempt to read property "id" on null`. What
     * stayed open was *"after proof, do not lose the paid order"* — a customer whose product was
     * deleted mid-checkout still gets no order, and all the merchant had was a `critical` line in
     * a log file nobody reads.
     *
     * The register costed three options. **(A)** write the order from the surviving `carts` facts
     * — the only one that satisfies the instruction literally, and the one that changes what an
     * order line contains, a shape the merchant UI, the invoice modules and the **Flutter** app
     * all read. **(B)** make the capture a first-class record the merchant can settle from.
     * **(C)** prevent the cause by refusing to delete a product that sits in a live basket.
     *
     * **(B) IS WHAT THIS IS**, and (A) stays BLOCKED: the owner's standing rule is that a
     * financial path whose safety cannot be proved stays blocked, and (A)'s safety is a claim
     * about a second repository's rendering of a line with no product.
     *
     * (B) COSTS NO SCHEMA AND NO CONTRACT. `store_notifications` already carries every column
     * this needs, it is already read by the merchant web bell
     * (`MerchantNotificationController`) and by the shipped app (`GET api/admin/notification`),
     * and the app tolerates an unknown `type` — READ FROM ITS SOURCE, not assumed:
     * `notification_screen.dart`'s `_getTypeColor` and `_getNotificationIcon` both end in a
     * `default:` branch, and its order footer and tap-to-navigate are both gated on
     * `referenceType == 'order'`. So `reference_type` here is `'payment'`, and the app renders
     * the title and message with its default bell and does nothing on a tap.
     *
     * WHAT IT DOES NOT DO, so nobody reads more into it than is there: it creates no order, moves
     * no stock, and changes no money. It records that a capture happened and produced nothing, so
     * a merchant can settle or refund it deliberately rather than discovering it in a support
     * ticket.
     *
     * @param string|null $captureState 'confirmed' when a verifier said so, 'unknown' when the
     *                                  gateway has no verifier at all (Easebuzz, PaiementPro and
     *                                  CinetPay have none, so every return there is unproven by
     *                                  construction). A REJECTED capture must not reach this: no
     *                                  money was taken and there is nothing to settle.
     */
    public function captureWithoutOrder(
        int $storeId,
        string $gateway,
        ?string $amount = null,
        ?string $captureState = null,
        ?string $cause = null
    ): ?StoreNotification {
        try {
            /*
             * A SHOPPER WHO REFRESHES THE RETURN PAGE MUST NOT SPAM THE BELL. The gateway return
             * is a GET on three of the four handlers, so a reload re-runs the refusal.
             *
             * THE AMOUNT IS PART OF THE KEY ONLY WHEN THE CAPTURE IS CONFIRMED, and that
             * asymmetry is the whole point of this block. The independent review traced a real
             * path by which a shopper can reach the `unknown` state at will: `getValidPaymentTypes`
             * is a static list of ~50 gateway names rather than the store's enabled set, so
             * `payment_type=CinetPay` passes on any store; `PaymentService::processCinetPay` puts
             * the checkout state in the session BEFORE its cURL call and regardless of whether the
             * store has credentials; the return route is `Route::any`, so it is reachable by GET
             * with no gateway round trip; and a dangling `variant_id` can be planted afterwards
             * through `FrequentlyProductController::product_cartlist`, which writes
             * `$request->variant_id` verbatim. Varying the basket total would then defeat an
             * amount-keyed dedupe and multiply both rows and FCM pushes.
             *
             * For `unknown` the amount is not what the merchant acts on — the message says "check
             * the gateway" and that is one action however many totals were tried — so the key is
             * the store and the gateway, and a flood collapses to one row. For `confirmed` the
             * amount IS the action (settle or refund THIS capture), and `confirmed` cannot be
             * reached without a verifier positively answering VERIFIED, so it cannot be flooded.
             *
             * Two genuinely separate CONFIRMED captures of the same amount minutes apart still
             * collapse into one row. That is a real loss of information, accepted deliberately,
             * because the alternative is a bell the merchant stops reading — and the `critical`
             * log keeps every occurrence either way.
             */
            $existing = StoreNotification::where('store_id', $storeId)
                ->where('type', 'payment_needs_attention')
                ->where('reference_type', 'payment')
                ->where('created_at', '>=', now()->subMinutes(10))
                ->get()
                ->first(function (StoreNotification $row) use ($gateway, $amount, $captureState): bool {
                    $data = $row->data;
                    $data = is_array($data) ? $data : (array) json_decode((string) $data, true);

                    if (($data['gateway'] ?? null) !== $gateway) {
                        return false;
                    }

                    if ($captureState !== 'confirmed') {
                        return ($data['capture_state'] ?? null) !== 'confirmed';
                    }

                    return ($data['capture_state'] ?? null) === 'confirmed'
                        && (string) ($data['amount'] ?? '') === (string) $amount;
                });

            if ($existing) {
                return $existing;
            }

            $notification = StoreNotification::create([
                'store_id' => $storeId,
                'user_id' => $this->getStoreOwnerId($storeId),

                'type' => 'payment_needs_attention',
                'title' => __('A payment needs your attention'),
                'message' => $captureState === 'confirmed'
                    ? __(
                        'A :gateway payment of :amount was confirmed but no order could be created, because an item in the basket no longer exists. Settle or refund it directly with the customer.',
                        ['gateway' => $gateway, 'amount' => (string) ($amount ?? '—')]
                    )
                    : __(
                        'A :gateway checkout for :amount may have been charged but no order could be created, because an item in the basket no longer exists. Check the gateway before asking the customer to pay again.',
                        ['gateway' => $gateway, 'amount' => (string) ($amount ?? '—')]
                    ),

                /*
                 * NOT `'order'`. There is no order — that is the whole point — and the shipped
                 * app gates its order footer and its tap-to-open on exactly this value.
                 */
                'reference_type' => 'payment',
                'reference_id' => null,

                'data' => [
                    'gateway' => $gateway,
                    'amount' => $amount,
                    'capture_state' => $captureState,
                    'cause' => $cause,
                    'store_id' => $storeId,
                ],

                'is_read' => false,
                'push_sent' => false,
            ]);

            $this->sendPushNotification($notification);

            return $notification->fresh();
        } catch (Throwable $exception) {
            /*
             * THIS IS ALREADY THE ERROR PATH. The caller is refusing a gateway return; a failure
             * to record the refusal must not turn that refusal into a 500, which is the defect
             * D-22 exists to remove.
             */
            Log::error('Failed to record a capture that produced no order.', [
                'store_id' => $storeId,
                'gateway' => $gateway,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * `SAAS-002`/`SAAS-003` — THE PLATFORM DECLINED A MERCHANT'S PLAN REQUEST, SO TELL THE MERCHANT.
     * =============================================================================================
     *
     * `PlanRequestController::acceptRequest()` DELETES the request on both arms, and the refusal arm
     * wrote nothing anywhere: the merchant's request simply vanished from their account with no
     * notice, no reason and nothing to ask about. `AuditLog` closed the platform's half of that on
     * 2026-12-06 -- but `audit_logs` is the platform's record and no merchant screen reads it, so
     * the merchant still learned nothing. This is the merchant's half.
     *
     * THE MESSAGE IS WRITTEN IN THE MERCHANT'S OWN LANGUAGE, WHICH THE REST OF THIS CLASS DOES NOT
     * DO, and the difference is not stylistic. Every other method here calls `__()` with no locale,
     * which resolves against whoever is REQUESTING -- and for an order notification that is the
     * shopper or a scheduler, close enough to nobody. Here the writer is the PLATFORM OPERATOR,
     * typing in their own admin panel, while the reader is a merchant who may well have the panel
     * in Arabic. Freezing the operator's locale into the merchant's bell would be a bilingual
     * defect with a very specific victim. `__()`'s third argument takes the merchant's
     * `users.default_language`, and `PlanRequestDecisionIsRecordedTest` asserts Arabic SCRIPT in
     * the stored title rather than a key, because an undeclared key renders as English with no
     * error at all.
     *
     * THE REASON IS THE OPERATOR'S VERBATIM TEXT and is stored in `data` as well as in the message.
     * The audit record holds the same string, so a dispute is answered with the sentence the
     * merchant actually read rather than a paraphrase of it. It is escaped wherever it is rendered
     * (Blade's `{{ }}` on the web, JSON for the app) and is length-capped by the caller.
     *
     * NO STORE, NO NOTICE, AND IT RETURNS NULL RATHER THAN THROWING. `store_notifications.store_id`
     * is how every reader scopes this table, so a merchant with no store yet has nowhere for the
     * row to live -- and an operator's refusal must not 500 because of it. The audit record is
     * written either way, so the decision is never lost.
     *
     * @param  string  $reason  the operator's own words; already trimmed and capped by the caller
     */
    public function planRequestDeclined(
        \App\Models\User $merchant,
        ?int $planId,
        ?string $planName,
        string $reason
    ): ?StoreNotification {
        try {
            $storeId = $merchant->current_store;

            if (empty($storeId)) {
                $storeId = Store::where('created_by', '=', $merchant->getKey())->value('id');
            }

            if (empty($storeId)) {
                Log::warning('A declined plan request could not be shown to the merchant: no store.', [
                    'merchant_id' => $merchant->getKey(),
                ]);

                return null;
            }

            $locale = $this->localeFor($merchant);
            $plan = trim((string) $planName);

            $notification = StoreNotification::create([
                'store_id' => $storeId,
                'user_id' => $merchant->getKey(),
                'type' => 'plan_request_declined',
                'title' => __('Your plan request was declined', [], $locale),
                'message' => $plan === ''
                    ? __('The platform declined your plan request. Reason: :reason', ['reason' => $reason], $locale)
                    : __('The platform declined your request for the :plan plan. Reason: :reason', [
                        'plan' => $plan,
                        'reason' => $reason,
                    ], $locale),
                'reference_type' => 'plan_request',
                'reference_id' => null,
                'data' => [
                    'plan_id' => $planId,
                    'plan_name' => $plan === '' ? null : $plan,
                    'reason' => $reason,
                ],
                'is_read' => false,
                'push_sent' => false,
            ]);

            $this->sendPushNotification($notification);

            return $notification->fresh();
        } catch (Throwable $exception) {
            Log::error('Failed to save declined plan request notification.', [
                'merchant_id' => $merchant->getKey(),
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The language to write a merchant-facing notice in, defaulting to the application's.
     *
     * `users.default_language` is nullable and free text, so an unusable value falls back rather
     * than being passed to the translator -- which would answer the key for every key.
     */
    private function localeFor(\App\Models\User $merchant): string
    {
        $locale = trim((string) ($merchant->default_language ?? ''));

        return $locale === '' ? (string) config('app.locale') : $locale;
    }

    private function sendPushNotification(
        StoreNotification $notification
    ): void {
        $devices = DB::table('store_devices')
            ->where('store_id', $notification->store_id)
            ->where('is_active', 1)
            ->whereNotNull('fcm_token')
            ->where('fcm_token', '!=', '')
            ->where('fcm_token', '!=', 'YOUR_FIREBASE_TOKEN')
            ->get();

        if ($devices->isEmpty()) {
            Log::warning('No active Firebase devices found for store.', [
                'notification_id' => $notification->id,
                'store_id' => $notification->store_id,
            ]);

            return;
        }

        $sentCount = 0;

        foreach ($devices as $device) {
            try {
                $this->firebase->sendToToken(
                    $device->fcm_token,
                    $notification->title,
                    $notification->message,
                    $this->buildFirebaseData($notification)
                );

                $sentCount++;

                Log::info('Firebase notification sent successfully.', [
                    'notification_id' => $notification->id,
                    'store_id' => $notification->store_id,
                    'device_id' => $device->id,
                ]);
            } catch (Throwable $exception) {
                Log::error('Firebase notification sending failed.', [
                    'notification_id' => $notification->id,
                    'store_id' => $notification->store_id,
                    'device_id' => $device->id,
                    'message' => $exception->getMessage(),
                ]);

                /*
                 * عطّل التوكن إذا أصبح غير صالح.
                 */
                if ($this->isInvalidTokenError($exception->getMessage())) {
                    DB::table('store_devices')
                        ->where('id', $device->id)
                        ->update([
                            'is_active' => 0,
                            'updated_at' => now(),
                        ]);
                }
            }
        }

        /*
         * نعتبر push_sent ناجحًا إذا وصل لجهاز واحد على الأقل.
         */
        if ($sentCount > 0) {
            $notification->update([
                'push_sent' => true,
            ]);
        }
    }

    /**
     * تجهيز بيانات Firebase.
     *
     * جميع قيم FCM data يجب أن تكون Strings.
     */
    private function buildFirebaseData(
        StoreNotification $notification
    ): array {
        $notificationData = is_array($notification->data)
            ? $notification->data
            : [];

        return [
            'notification_id' => (string) $notification->id,
            'type' => (string) $notification->type,
            'store_id' => (string) $notification->store_id,
            'reference_type' => (string) $notification->reference_type,
            'reference_id' => (string) $notification->reference_id,
            'screen' => 'order_details',
            'data' => json_encode(
                $notificationData,
                JSON_UNESCAPED_UNICODE
            ),
        ];
    }

    /**
     * التحقق من أخطاء التوكن المنتهي أو غير الصالح.
     */
    private function isInvalidTokenError(string $message): bool
    {
        return str_contains($message, 'UNREGISTERED')
            || str_contains($message, 'registration-token-not-registered')
            || str_contains($message, 'Requested entity was not found')
            || str_contains($message, 'Invalid registration token');
    }

    /**
     * رقم مالك المتجر.
     */
    /**
     * ANA-009 -- a metric has fallen below the floor THE MERCHANT SET.
     *
     * Written here rather than in a new notifier so there is one place that knows how a store
     * notification is shaped and who owns a store. `$breach` is a row from
     * `MetricThreshold::breachesFor()`, which is the only thing that decides whether this is called
     * -- this method does no detection and holds no threshold of its own.
     *
     * NO PUSH, DELIBERATELY, and that is a scope statement rather than an oversight. The sibling
     * methods here push through Firebase; this slice adds the in-app record only, so it introduces
     * no new outbound traffic and nothing to configure before it is safe. Wiring push for these is
     * available through the same `$this->firebase` the others use and is left as follow-up, named on
     * the `ANA-009` row.
     *
     * DEDUPLICATED ON THE PERIOD, not on time. `reference_id` carries the breach's `period_key`
     * (metric plus the window's end date), so an hourly schedule that re-detects the same breach all
     * day writes ONE notice. Using a timestamp instead would have produced twenty-four.
     */
    public function metricThresholdBreached(int $storeId, array $breach): ?StoreNotification
    {
        try {
            $ownerId = $this->getStoreOwnerId($storeId);

            if ($ownerId === null) {
                // No owner, no addressee. A notification row nobody can read is not a notification.
                return null;
            }

            /*
             * THE DEDUP KEY IS SHAPED BY THE COLUMNS, not by what reads nicely.
             * `reference_type` is a `string(50)` and `reference_id` an `unsignedBigInteger`, with a
             * composite index over the pair. An earlier version of this method put
             * `payments_received:2026-06-15` into `reference_id`; that is green on SQLite, whose
             * affinity stores it verbatim, and WRONG on every MySQL -- see
             * `MetricThreshold::breachesFor()`, which carries the measurement. So the metric is the
             * string and the window's end day is the integer.
             */
            $existing = StoreNotification::where('store_id', $storeId)
                ->where('type', 'metric_threshold_breached')
                ->where('reference_type', $breach['period_type'])
                ->where('reference_id', $breach['period_day'])
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            return StoreNotification::create([
                'store_id' => $storeId,
                'user_id' => $ownerId,
                'type' => 'metric_threshold_breached',
                'reference_type' => $breach['period_type'],
                'reference_id' => $breach['period_day'],
                'title' => __(':metric is below the level you set', ['metric' => __($breach['label'])]),
                'message' => __(
                    ':metric over the last :days days is :actual, and the level you set is :floor.',
                    [
                        'metric' => __($breach['label']),
                        'days' => $breach['days'],
                        'actual' => number_format($breach['actual'], 2).' '.$breach['currency'],
                        'floor' => number_format($breach['floor'], 2).' '.$breach['currency'],
                    ]
                ),
                /*
                 * The machine values as well as the sentence, so a later surface can group or chart
                 * these without re-parsing prose -- and so the figures in the message can be checked
                 * against what was actually measured.
                 */
                'data' => [
                    'metric' => $breach['key'],
                    // The identity in one readable piece. It lives HERE and not in `reference_id`,
                    // which is an integer column -- the reason is in `MetricThreshold`.
                    'period' => $breach['period_key'],
                    'floor' => $breach['floor'],
                    'actual' => $breach['actual'],
                    'days' => $breach['days'],
                    'currency' => $breach['currency'],
                ],
                'is_read' => false,
                'push_sent' => false,
            ]);
        } catch (Throwable $e) {
            // Consistent with the siblings: an alert that cannot be written must not break the tick
            // that found it, or one bad store stops every other store's alerts.
            Log::warning('Metric threshold alert could not be recorded', [
                'store_id' => $storeId,
                'metric' => $breach['key'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function getStoreOwnerId(int $storeId): ?int
    {
        return Store::where('id', $storeId)
            ->value('created_by');
    }
}