<?php

namespace App\Services;

use App\Events\AddRewardClubPoint;
use Illuminate\Http\Request;
use Stripe;
use App\Events\AddAdditionalFields;
use Obydul\LaraSkrill\SkrillClient;
use Obydul\LaraSkrill\SkrillRequest;
use App\Http\Controllers\CartController;
use App\Models\Store;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Utility;
use App\Models\Cart;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\State;
use App\Models\ShippingMethod;
use App\Models\Order;
use App\Models\User;
use App\Models\City;
use App\Models\OrderBillingDetail;
use App\Models\ActivityLog;
use App\Models\OrderNote;
use App\Models\AppSetting;
use App\Models\TaxMethod;
use App\Models\Coupon;
use App\Models\ProductVariant;
use App\Models\{OrderTaxDetail, OrderCouponDetail, UserCoupon};
use Paytabscom\Laravel_paytabs\paypage;
use PaytmWallet;
use GuzzleHttp\Client;
use YooKassa\Client as YooKassaClient;
use App\Coingate\Coingate;
use App\Events\GetProductStatus;
use Srmklive\PayPal\Services\PayPal as PayPalClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Cookie;
use App\Xendit\Xendit;
use App\Xendit\Invoice;
use App\Http\Controllers\Api\ApiController;
use Lahirulhr\PayHere\PayHere;
use App\Package\Payment;
use Dipesh79\LaravelPhonePe\LaravelPhonePe;
use App\Facades\ModuleFacade as Module;
use App\Models\Senangpay;
use Easebuzz\Easebuzz;
use Dipesh79\LaravelEsewa\LaravelEsewa as eSewa;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Stripe\Checkout\Session as StripeSession;
use Illuminate\Support\Facades\Cache;
use App\Traits\ApiResponser;


use Illuminate\Support\Facades\Log;
use App\Support\Catalogue\CustomisationCheckoutHandover;
use App\Support\Money\RewardPointDiscount;

class PaymentService
{
    use ApiResponser;

    /*
     * THE SHARED BASKET-OWNERSHIP SEAM, P01-COMMERCE-SEC-03 FOLLOW-UP.
     *
     * Used for basketHasForeignProduct() only -- the same predicate the seven checkout writers
     * in app/Http/Controllers/ run, rather than a ninth copy of it here. The trait's members do
     * not collide with anything in this class (verified member by member: this class's own
     * payment verifier is paymentVerifier(), the trait's is gatewayReturnVerifier()), and the
     * gateway-return helpers it also carries are simply unused on this path.
     */
    use \App\Http\Controllers\Concerns\GuardsGatewayReturn;
    /* P1-ORD-02: a pending balance is flipped to paid only for the customer who owes it. */
    use \App\Http\Controllers\Concerns\ResolvesPendingPartialPayment;

    /**
     * Server-authoritative tax resolution. See App\Services\OrderTaxResolver:
     * the tax component of a charged total is derived from the existing cart and
     * shipping-method computations and never read from client input.
     */
    private ?OrderTaxResolver $taxResolver = null;

    /** Exact-decimal reconciliation of a persisted total against its components. */
    private ?OrderTotalReconciler $totalReconciler = null;

    /** Derives an order's payment_status from a verification result. */
    private ?PaymentVerificationService $paymentVerifier = null;

    /** Atomic stock decrement, replacing the read-modify-write pattern. */
    private ?ProductStockService $stockService = null;

    /**
     * Lazily resolved rather than constructor-injected: this service is both
     * container-resolved and `new`-ed at several call sites, and neither
     * collaborator has dependencies of its own.
     */
    private function taxResolver(): OrderTaxResolver
    {
        return $this->taxResolver ??= new OrderTaxResolver();
    }

    private function totalReconciler(): OrderTotalReconciler
    {
        return $this->totalReconciler ??= new OrderTotalReconciler();
    }

    private function paymentVerifier(): PaymentVerificationService
    {
        return $this->paymentVerifier ??= new PaymentVerificationService();
    }

    private function stockService(): ProductStockService
    {
        return $this->stockService ??= new ProductStockService();
    }

    /**
     * Decrement stock atomically, remembering it so it can be given back.
     *
     * @param  array  $applied  Accumulator of applied decrements, by reference.
     * @param  string $kind     'variant' or 'product'.
     * @param  mixed  $model    The loaded ProductVariant or Product.
     * @param  mixed  $qty      The cart quantity.
     * @return array|null  null on success; a `['message' => ...]` payload when
     *                     the caller must abandon the order. Any decrements
     *                     already applied in this cart are given back first.
     */
    /**
     * E13-C residual / F237 F4 — this service's own correlation token.
     *
     * `PaymentService` does NOT use `AppliesCartStockChanges`; it carries a private copy of that
     * trait's decrement-and-compensate pair. The copy passed **no evidence context**, so
     * `ProductStockService::recordMovement()` returned without writing and **nothing this service
     * did to stock was recorded at all** -- which is why the stock_movements migration's claim
     * that "absent now means absent" had to be withdrawn. Routing every write through one service
     * is necessary and not sufficient: the service only records when its caller supplies a context.
     *
     * Minted lazily and once per request, exactly as the trait does, so every line of one basket
     * shares a token.
     */
    private function paymentStockEvidenceToken(): string
    {
        if (empty($this->ssPaymentStockToken)) {
            $this->ssPaymentStockToken = \App\Services\StockMovement::newToken();
        }

        return $this->ssPaymentStockToken;
    }

    /** @var string|null Set by {@see paymentStockEvidenceToken()}; one token per request. */
    private $ssPaymentStockToken = null;

    /** The evidence context for a stock call made by this service. */
    private function paymentStockEvidence($model, string $reason): array
    {
        return [
            'store_id' => is_object($model) ? ($model->store_id ?? null) : null,
            'correlation_token' => $this->paymentStockEvidenceToken(),
            'reason' => $reason,
        ];
    }

    private function decrementStockOrFail(
        array &$applied,
        string $kind,
        $model,
        $qty,
        bool $rejectOnShortfall = true
    ): ?array {
        $evidence = $this->paymentStockEvidence($model, \App\Services\StockMovement::REASON_ORDER_PLACE);

        $result = $kind === 'variant'
            ? $this->stockService()->decrementVariantStock($model, $qty, false, false, $evidence)
            : $this->stockService()->decrementProductStock($model, $qty, false, false, $evidence);

        if ($result['applied']) {
            $applied[] = [
                'kind' => $kind,
                'id' => $model->id,
                /* Carried so the compensation below can name its tenant, exactly as the trait's
                   copy does. The model is the row just decremented, so this is its own store and
                   not a caller's claim. */
                'store_id' => $model->store_id ?? null,
                'quantity' => $result['quantity'],
            ];

            return null;
        }

        /*
         * NOT `=== INSUFFICIENT`: ask the service which reasons mean *the sale was refused*.
         * `ProductStockService::refusedTheSale()` carries the measurement -- a new refusal reason
         * took this *carry on* exit and would have placed an order with the units never taken off
         * the shelf, while this comment read the refusal as "nothing to decrement".
         *
         * WHAT HAS ALREADY MOVED WHEN WE GET HERE, NAMED RATHER THAN ASSUMED, because
         * *"nothing is written yet"* is the sentence that failed in the coupon-cap guard this
         * convention was re-checked against:
         *
         *   * STOCK for the lines processed BEFORE this one -- yes, decremented, outside any
         *     transaction. `$applied` is the accumulator and the caller's
         *     `restoreStockDecrements($applied)` is the compensator; every refusing exit below
         *     calls it, and that is the only reason a refusal here is safe.
         *   * STOCK for THIS line -- no. The refusal IS the conditional `UPDATE` affecting zero
         *     rows, so there is nothing to give back for the line that refused; the check and the
         *     write are one statement rather than a read followed by a write.
         *   * CART rows -- deleted for earlier lines on some of these paths, and NOT restorable.
         *     That is why `$rejectOnShortfall` is false in exactly those writers: past that point
         *     the refusal is converted into a forced decrement below rather than an abandonment.
         *   * The HOLD this sale would consume -- untouched. `releaseConsumedHolds()` runs only
         *     after a decrement is applied, so a refused sale leaves the promise standing, which is
         *     the correct direction: a hold must outlive a sale that did not happen.
         */
        if (! ProductStockService::refusedTheSale($result['reason'])) {
            // Nothing to decrement (no quantity, or no row). Previously this
            // subtracted zero and saved, so carrying on matches the old
            // behaviour exactly.
            return null;
        }

        // PAST THE POINT OF NO RETURN.
        //
        // $rejectOnShortfall is false in every writer that has already done
        // irreversible work by the time this line runs. In those methods the cart
        // rows of the lines processed BEFORE this one have already been deleted,
        // `new Order()` has not been reached yet, and no transaction wraps any of
        // it -- and on the payment-return paths the gateway has already captured
        // the money. Returning an error there abandoned the checkout with no order
        // row, a partly destroyed cart and nothing refunded.
        //
        // The pre-existing code had no availability test at all on these paths: it
        // simply subtracted and saved, so stock could go negative. Overselling and
        // reporting it is therefore the SAME outcome the platform always had, and
        // strictly better than losing the order. The shortfall is a merchant
        // operations problem, not a reason to discard a paid basket.
        if (!$rejectOnShortfall) {
            $forcedEvidence = $this->paymentStockEvidence($model, \App\Services\StockMovement::REASON_ORDER_PLACE);

            $forced = $kind === 'variant'
                ? $this->stockService()->decrementVariantStock($model, $qty, true, false, $forcedEvidence)
                : $this->stockService()->decrementProductStock($model, $qty, true, false, $forcedEvidence);

            if ($forced['applied']) {
                $applied[] = [
                    'kind' => $kind,
                    'id' => $model->id,
                    'store_id' => $model->store_id ?? null,
                    'quantity' => $forced['quantity'],
                ];
            }

            Log::critical('Insufficient stock on an order path that cannot refuse; order kept, stock oversold', [
                'kind' => $kind,
                'model_id' => $model->id ?? null,
                'requested_quantity' => $qty,
                'outcome' => $forced['reason'] ?? null,
                /* `INV-002`, 2026-12-06: WHICH REFUSAL WAS FORCED THROUGH. This line's message says
                   *oversold*, and for a hold-bound refusal nothing is oversold at all -- the units
                   were on the shelf and promised to somebody else, and forcing past the promise is
                   correct here because money may already be taken. The message is a row in
                   `docs/security/P01-OBSERVABILITY-INVENTORY.md` and is deliberately NOT reworded;
                   the fact goes in a field instead, so an operator reading the line can tell a
                   genuine oversell from an overridden reservation. */
                'refused_because' => $result['reason'] ?? null,
            ]);

            return null;
        }

        $this->restoreStockDecrements($applied);

        /* THE SENTENCE FOLLOWS THE REASON. An empty shelf and a unit promised to somebody else are
           different facts, and `SaleAvailability::note()` owns the wording for both so the basket,
           the product page, the pre-flight and this exit cannot drift into four sentences. The
           pre-existing wording is kept byte for byte for every pre-existing refusal. */
        if ($result['reason'] === \App\Services\ProductStockService::HELD_FOR_OTHERS) {
            return [
                'message' => \App\Support\Commerce\SaleAvailability::note(
                    \App\Support\Commerce\SaleAvailability::HELD_FOR_OTHERS
                ),
                'availability' => \App\Support\Commerce\SaleAvailability::HELD_FOR_OTHERS,
            ];
        }

        return ['message' => __('Insufficient stock. Please review your cart and try again.')];
    }

    /** Give back every decrement recorded by {@see decrementStockOrFail()}. */
    private function restoreStockDecrements(array $applied): void
    {
        foreach ($applied as $change) {
            /* RECORDED, not merely performed. `movedOutFor()` nets applied outs against applied
               ins for the same line, so a decrement given back here must leave the line
               NOT_MOVED on balance -- otherwise a later cancellation would read MOVED and give
               the same units back a second time. Same token, so it joins this request's other
               movements. Mirrors `AppliesCartStockChanges::restoreStockDecrements()`. */
            $restoreEvidence = [
                'store_id' => $change['store_id'] ?? null,
                'correlation_token' => $this->paymentStockEvidenceToken(),
                'reason' => \App\Services\StockMovement::REASON_ORDER_CANCEL,
            ];

            if (($change['kind'] ?? null) === 'variant') {
                $this->stockService()->restoreVariantStock($change['id'], $change['quantity'], $restoreEvidence);
            } else {
                $this->stockService()->restoreProductStock($change['id'], $change['quantity'], $restoreEvidence);
            }
        }
    }

    /**
     * The server-side deposit amount for a PartialPayments order.
     *
     * The module's own ManageDeposit() derives the deposit from Product rows and
     * the store's deposit settings; it is called here with the SERVER-derived
     * components merged in, so neither the deposit nor its inputs come from the
     * request. Nothing inside packages/workdo is modified.
     *
     * @param  array $serverComponents Server-derived component amounts.
     * @param  mixed $fallbackTotal    Server total to fall back to. Never client input.
     * @return mixed
     */
    private function resolvePartialPaymentDeposit(
        $request,
        $slug,
        array $serverComponents,
        $fallbackTotal
    ) {
        $request->merge($serverComponents);

        try {
            $updated = \Workdo\PartialPayments\app\Http\Controllers\PartialPaymentsController::ManageDeposit(
                $request,
                $slug
            );
        } catch (\Throwable $e) {
            Log::error('PartialPayments deposit recomputation failed; using the server total', [
                'site' => __METHOD__,
                'error' => $e->getMessage(),
            ]);

            return $fallbackTotal;
        }

        return is_array($updated) && isset($updated['deposite_amount'])
            && is_numeric($updated['deposite_amount'])
                ? $updated['deposite_amount']
                : $fallbackTotal;
    }

    public function paymentConfig()
    {
        if (auth()->guard('customers')->check()) {
            $payment_setting = getAdminAllSetting();
        }

        if ($payment_setting['paypal_mode'] == 'live') {
            config([
                'paypal.live.client_id' => isset($payment_setting['paypal_client_id']) ? $payment_setting['paypal_client_id'] : '',
                'paypal.live.client_secret' => isset($payment_setting['paypal_secret']) ? $payment_setting['paypal_secret'] : '',
                'paypal.mode' => isset($payment_setting['paypal_mode']) ? $payment_setting['paypal_mode'] : '',
            ]);
        } else {
            config([
                'paypal.sandbox.client_id' => isset($payment_setting['paypal_client_id']) ? $payment_setting['paypal_client_id'] : '',
                'paypal.sandbox.client_secret' => isset($payment_setting['paypal_secret']) ? $payment_setting['paypal_secret'] : '',
                'paypal.mode' => isset($payment_setting['paypal_mode']) ? $payment_setting['paypal_mode'] : '',
            ]);
        }
    }

    /**
     * Give this checkout a one-time identifier, before any gateway branch runs.
     *
     * P1-PAY-02. The six gateway-return handlers can only refuse a replay if something on the
     * return identifies the checkout it belongs to. Nothing did: the stored state is a copy of
     * the shopper's own request, and two checkouts of the same basket are byte-identical, so a
     * hash of the state would refuse a legitimate second purchase. The identifier has to be
     * minted, and it has to be minted by the server, at initiation.
     *
     * WHY HERE AND NOT AT THE 46 `Session::put('request_data', ...)` SITES. Every one of those
     * builds its array as `$request->except('attachment','payment_receipt')`, so a key merged into
     * the request before the switch is carried into all of them for free. process() is the web
     * checkout's single entry point to the gateways -- PaymentController:1778 is its only caller
     * -- so one line here covers every arm, and there is no 46-site census to keep in step as
     * arms are added.
     *
     * THERE IS NO ARRAY LIMB, AND THAT IS A MEASURED DECISION RATHER THAN AN OVERSIGHT. Several
     * arms begin `if (is_array($request)) { $request = Request::create('/', 'POST', $request); }`
     * (:429 and :4349 among others), which reads as though an array reaches here -- so the first
     * version of this method stamped the array too. A mutation run then recorded that limb as the
     * one SURVIVOR of twelve: deleting it failed no test. A census says why. This service's
     * `process()` has exactly ONE caller, PaymentController:1778, and it passes a typed
     * `Request`; every arm is private or otherwise uncalled outside the switch, so the `is_array`
     * guards inside them are themselves legacy. And an arm reached directly WOULD bypass
     * process(), and therefore this stamp, whatever shape it was given -- so an array limb would
     * not have covered that case either. Dead defence on a money path is a liability, not a
     * safeguard, so it was removed rather than excused. (The same-named `process()` methods on
     * the LotteryPrizes, Donation and Campaigns module services ARE called with arrays; they are
     * different classes and do not reach this code.)
     *
     * The `instanceof` test stays: the parameter is untyped, matching those module services, and
     * it is what makes this method total rather than a fatal on an unexpected shape.
     *
     * See App\Http\Controllers\Concerns\GuardsGatewayReturn::claimGatewayReturn() for what the
     * return side does with it.
     *
     * @param  \Illuminate\Http\Request|mixed  $request
     * @return \Illuminate\Http\Request|mixed  the same value, stamped when it can be
     */
    private function stampCheckoutNonce($request)
    {
        if ($request instanceof Request) {
            $request->merge([self::CHECKOUT_NONCE_KEY => (string) \Illuminate\Support\Str::uuid()]);
        }

        return $request;
    }

    public function process($request, $paymentMethod, $slug, $cartList)
    {
        $request = $this->stampCheckoutGateway($this->stampCheckoutNonce($request), $paymentMethod);

        switch ($paymentMethod) {
            case 'stripe':
                return $this->processStripe($request, $slug, $cartList);
            case 'paymera':
                return $this->processPaymera($request, $slug, $cartList); 
            case 'paypal':
                return $this->processPaypal($request, $slug, $cartList);
            case 'paystack':
                return $this->processPaystack($request, $slug, $cartList);
            case 'Razorpay':
                return $this->processRazorpay($request, $slug, $cartList);
            case 'mercado':
                return $this->processMercado($request, $slug, $cartList);
            case 'skrill':
                return $this->processSkrill($request, $slug, $cartList);
            case 'paymentwall':
                return $this->processPaymentWall($request, $slug, $cartList);
            case 'flutterwave':
                return $this->processFlutterWave($request, $slug, $cartList);
            case 'paytm':
                return $this->processPayTm($request, $slug, $cartList);
            case 'mollie':
                return $this->processMollie($request, $slug, $cartList);
            case 'coingate':
                return $this->processCoingate($request, $slug, $cartList);
            case 'Sspay':
                return $this->processSspay($request, $slug, $cartList);
            case 'toyyibpay':
                return $this->processToyyibPay($request, $slug, $cartList);
            case 'Paytabs':
                return $this->processPayTabs($request, $slug, $cartList);
            case 'iyzipay':
                return $this->processIyziPay($request, $slug, $cartList);
            case 'payfast':
                return $this->processPayFast($request, $slug, $cartList);
            case 'benefit':
                return $this->processBenefit($request, $slug, $cartList);
            case 'cashfree':
                return $this->processCashFree($request, $slug, $cartList);
            case 'aamarpay':
                return $this->processAamarPay($request, $slug, $cartList);
            case 'telegram':
                return $this->processTelegram($request, $slug, $cartList);
            case 'paytr':
                return $this->processPayTr($request, $slug, $cartList);
            case 'yookassa':
                return $this->processYookassa($request, $slug, $cartList);
            case 'Xendit':
                return $this->processXendit($request, $slug, $cartList);
            case 'midtrans':
                return $this->processMidtrans($request, $slug, $cartList);
            case 'cod':
                return $this->getProductStatus($request, $slug, $cartList);
            case 'bank_transfer':
                return $this->getProductStatus($request, $slug, $cartList);
            case 'whatsapp':
                return $this->processWhatsapp($request, $slug, $cartList);
            case 'Nepalste':
                return $this->processNepalste($request, $slug, $cartList);
            case 'khalti':
                return $this->processKhalti($request, $slug, $cartList);
            case 'PayHere':
                return $this->processPayHere($request, $slug, $cartList);
            case 'AuthorizeNet':
                return $this->processAuthorizeNet($request, $slug, $cartList);
            case 'Tap':
                return $this->processTap($request, $slug, $cartList);
            case 'PhonePe':
                return $this->processPhonePe($request, $slug, $cartList);
            case 'Paddle':
                return $this->processPaddle($request, $slug, $cartList);
            case 'Paiementpro':
                return $this->processPaiementpro($request, $slug, $cartList);
            case 'FedPay':
                return $this->processFedPay($request, $slug, $cartList);
            case 'CinetPay':
                return $this->processCinetPay($request, $slug, $cartList);
            case 'SenagePay':
                return $this->processSenagePay($request, $slug, $cartList);
            case 'CyberSource':
                return $this->processCyberSource($request, $slug, $cartList);
            case 'Ozow':
                return $this->processOzow($request, $slug, $cartList);
            case 'MyFatoorah':
                return $this->processMyfatoorah($request, $slug, $cartList);
            case 'easebuzz':
                return $this->processEasebuzz($request, $slug, $cartList);
            case 'NMI':
                return $this->getNMIProductview($request, $slug, $cartList);
            case 'payu':
                return $this->processPayU($request, $slug, $cartList);
            case 'sofort':
                return $this->processSofort($request, $slug, $cartList);
            case 'esewa':
                return $this->processESewa($request, $slug, $cartList);
            case 'Paynow':
                return $this->processPaynow($request, $slug, $cartList);
            case 'DPO':
                return $this->processDPO($request, $slug, $cartList);
            case 'Braintree':
                return $this->processBraintree($request, $slug, $cartList);
            case 'PowerTranz':
                return $this->processPowerTranz($request, $slug, $cartList);
            case 'SSLCommerz':
                return $this->processSSLCommerz($request, $slug, $cartList);
            default:
                return response()->json(['error' => 'Invalid payment method'], 422);
        }
    }






private function processPaymera($request, $slug, $cartList)
{
    $store = Store::where('slug', $slug)->first();
    $terminal_id = \App\Models\Utility::GetValueByName('PAYMERA_TERMINAL_ID', $store->id);
    $username    = \App\Models\Utility::GetValueByName('PAYMERA_USERNAME', $store->id);
    $CURRENCY    = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

    $cartlist_final_price = $request['cartlist_final_price'];
    $raw_price = str_replace([' ', ',', '.'], '', str_replace($CURRENCY, '', $cartlist_final_price));
    $totalprice = (int) $raw_price;

    if ($totalprice > 0) {
        try {
            $api_url = 'https://egate-t.paymera.cc/api/create-payment';
            $base = 'https://storesyria.com';
            $orderId = uniqid('paymera_'); // معرّف مؤقت للدفعة، مش Order id حقيقي بعد

            $payload = [
                'lang'        => $request->input('lang', 'ar'),
                'terminalId'  => $terminal_id,
                'amount'      => $totalprice,
                'callbackURL' => $base . '/store/paymera/callback/' . $orderId,
                'triggerURL'  => $base . '/store/paymera/trigger/' . $orderId,
                'notes'       => 'Store Purchase - ' . $store->name,
            ];

            $paymeraResponse = Http::withHeaders([
                'Authorization' => 'Bearer ' . $username,
                'Accept'        => 'application/json',
            ])->asJson()->post($api_url, $payload);

            $responseData = $paymeraResponse->json();

            if (isset($responseData['ErrorCode']) && $responseData['ErrorCode'] == 0) {

                // ⭐ خزّن بيانات الطلب + الدفعة المعلّقة، مشان الـ callback/trigger يقدروا يكملوا
                if (is_array($request)) {
                    $request = Request::create('/', 'POST', $request);
                }
                $requestData = $request->except('attachment', 'payment_receipt');
$requestData['payment_type'] = 'paymera';
/*
 * WAS the literal 'Paid', and this one is set at payment INITIATION -- before
 * the shopper has even been redirected to Paymera, let alone paid. The pending
 * record stored immediately below says `'status' => 'P'` (Pending) about the
 * very same payment, so the two disagreed inside one array literal.
 *
 * SAFE TO CORRECT, verified rather than assumed: nothing reads this key.
 * `grep -rn "requests_data\['payment_status'\]\|request_data\['payment_status'\]"`
 * over app/, packages/, resources/ and themes/ returns no reader, and the order
 * writers derive payment_status through
 * PaymentVerificationService::resolveOrderPaymentStatus() instead
 * (PaymentController:1948, PaymentService:2539). So this value reached no
 * decision -- it was a false statement sitting in the session waiting for a
 * future reader to trust it.
 *
 * It is set to the honest value rather than deleted, so a future reader finds
 * the truth instead of nothing.
 */
$requestData['payment_status'] = PaymentVerificationService::STATUS_PENDING;
$requestData['slug'] = $slug;
$requestData['store_id'] = $store->id;
                Session::put('request_data', $requestData);

                /*
                 * F10 (found reviewing F186) -- THE RECORD'S DEADLINE IS ABSOLUTE, NOT ROLLING.
                 *
                 * Every `Cache::put('paymera_pending_<ref>', ...)` in PaymentController re-sets the
                 * TTL to two hours from now. That was harmless while the first pass stamped
                 * `processed` and every later one short-circuited: the put ran once. F186 made a
                 * failed pass leave `processed` false, so an unprocessed record reaches a put once
                 * per 60 minutes (the `paymera_claim_` lifetime) and ONE anonymous GET an hour kept
                 * it alive indefinitely. That falsifies the invariant F186's own reasoning rests
                 * on -- that the writer's 48-hour gateway-return claim outlives the record's two
                 * hours -- because at T+48h the claim lapses while the record is still there, and
                 * the next pass enters the writer for real and writes an order two days after the
                 * capture, for the signed-in branch against the LIVE cart rather than the basket
                 * that was paid for.
                 *
                 * Stored once, here, and honoured by `paymeraRecordDeadline()`. A record written
                 * before this change carries no deadline and keeps the old rolling two hours, so
                 * nothing in flight at deploy breaks; the renewal therefore persists for those
                 * until they lapse, which is stated rather than hidden.
                 */
                $ssPaymeraDeadline = now()->addHours(2);

                Cache::put('paymera_pending_' . $orderId, [
                    'ss_expires_at' => $ssPaymeraDeadline->toIso8601String(),
                    'payment_id' => $responseData['Data']['paymentId'] ?? null,
                    'slug'       => $slug,
                    'request_data' => $requestData,
                    'status'     => 'P', // Pending
                    // The amount this payment is FOR, recorded server-side at
                    // initiation so the callback can compare what Paymera says
                    // it captured against what was asked for. Without this the
                    // callback had nothing to compare against at all.
                    //
                    // Two forms are stored because the unit Paymera expects is
                    // unresolved (GATE G(3)): $raw_price above strips '.', so
                    // 1250.50 is sent as 125050 while 1250 is sent as 1250.
                    // 'expected_total' is the decimal the order is for;
                    // 'amount_sent' is the exact integer handed to the gateway.
                    'expected_total' => str_replace(
                        [' ', ','],
                        '',
                        str_replace($CURRENCY, '', (string) $cartlist_final_price)
                    ),
                    'amount_sent' => $totalprice,
                ], $ssPaymeraDeadline);

                return $responseData['Data']['url'];
            }

            throw new \Exception('Paymera API Error: ' . ($responseData['ErrorMessage'] ?? 'Unknown Error'));

        } catch (\Throwable $e) {
            /*
             * OWNER DECISION `J63` (`GAP-402`) — A PAYER IS NOT SHOWN THE GATEWAY'S OWN WORDS.
             *
             * > *"Use generic safe shopper-facing payment refusals with a correlation reference.
             * > Keep necessary sanitized diagnostic information in authorized operator logs. Never
             * > expose credentials, sensitive provider payloads or customer payment data."*
             *
             * This was two statements, and both were the finding:
             *
             *     \Log::error('PAYMERA DEBUG - Final Error: ' . $e->getMessage());
             *     return redirect()->back()->with('error', 'Paymera Error: ' . $e->getMessage());
             *
             * The throw above is `'Paymera API Error: ' . ($responseData['ErrorMessage'] ?? ...)`,
             * so that text is GATEWAY-AUTHORED and of unknown content — and a gateway that echoes
             * an invalid field back would echo `terminalId`, which with the username used as the
             * Bearer token IS this merchant's gateway credential. `GAP-402` bounded the exposure
             * rather than guessing it: `Http::post()` is called without `->throw()`, so a
             * `RequestException` carrying the response body is never raised here. **The browser was
             * the worse half** — a log is read by the operator, a flash message by the payer.
             *
             * WHY THE FUNNEL RATHER THAN A SENTENCE WRITTEN HERE. `PaymentFailure::redirectBack()`
             * already is this application's single answer to a payment that could not be started,
             * and `IntegrationFailureRecordTest` already named these two catches as the unfunnelled
             * ones — *"routing them through the funnel would change the sentence a merchant is shown
             * on a payment path, which is a user-visible change to payment behaviour rather than
             * observability, so it is reported as a finding instead of taken unilaterally."* `J63`
             * is the owner authorising that change. A second generic-refusal path beside the funnel
             * would be the divergence `J4` had just finished removing one rail along.
             *
             * THE TWO VALUES PASSED TO `$redact` ARE THE ONES THIS METHOD IS HOLDING. Nobody here
             * knows what Paymera's error field looks like, so no pattern for it could be anything
             * but a guess — but the credential that must not appear in it is in scope, and is
             * removed from the logged message by equality.
             *
             * The separate `Log::error` is gone: the funnel logs at `warning`, which is INSIDE the
             * observability inventory's floor (`error` is deliberately outside it), so the refusal
             * is now a line somebody has stated a destination and a reader for.
             */
            return \App\Services\PaymentFailure::redirectBack($e, 'paymera', [$terminal_id, $username]);
        }
    }

    return redirect()->route('checkout', $slug)->with('error', __('Invalid amount.'));
}






private function processPaymera00000($request, $slug)
{
    $store = Store::where('slug', $slug)->first();
    $terminal_id = \App\Models\Utility::GetValueByName('PAYMERA_TERMINAL_ID', $store->id);
    $username    = \App\Models\Utility::GetValueByName('PAYMERA_USERNAME', $store->id);
    $CURRENCY    = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

    // تنظيف السعر
    $cartlist_final_price = $request['cartlist_final_price'];
    $raw_price = str_replace([' ', ',', '.'], '', str_replace($CURRENCY, '', $cartlist_final_price));
    $totalprice = (int) $raw_price;

    if ($totalprice > 0) {
        try {
            $api_url = 'https://egate-t.paymera.cc/api/create-payment'; 
            $base = 'https://lynomia.com'; 
            $orderId = $request->order_id ?? uniqid('paymera_');

            $payload = [
                'lang'        => $request->input('lang', 'ar'),
                'terminalId'  => $terminal_id,
                'amount'      => $totalprice,
                'callbackURL' => $base . '/store/paymera/callback/' . $orderId,
                'triggerURL'  => $base . '/store/paymera/trigger/' . $orderId,
                'notes'       => 'Store Purchase - ' . $store->name,
            ];

            /*
             * THE OUTGOING REQUEST IS STILL RECORDED; THE CREDENTIAL IS NOT.
             *
             * This read `\Log::info('PAYMERA DEBUG - Final Payload:', $payload)`, which put the
             * WHOLE array in the log file — including `terminalId`, the merchant's Paymera terminal
             * identifier. With the username that is used as the Bearer token on the very next
             * statement, that is the merchant's gateway credential, at rest, in a file whose
             * retention nobody has reasoned about.
             *
             * MEASURED RATHER THAN ASSUMED, because the two cases carry different obligations:
             * there is NO cardholder data on this path. The shopper pays on Paymera's own page and
             * this payload carries only `lang`, `terminalId`, `amount`, two callback URLs and a
             * note. So this is a merchant credential, not a PAN — narrower than the worst case,
             * and still not something a log file may hold.
             *
             * THE PATTERN IS THIS FILE'S OWN. The Delivery Syria hand-off logs
             * `'authorization' => 'Bearer token exists'` with a `token_length` and never the
             * secret; the same shape is used here, so a MISCONFIGURED terminal id (empty, or
             * truncated by a bad copy-paste) is still diagnosable from the log without the value
             * being in it.
             *
             * THE RECORD IS KEPT rather than deleted: it is the reconciliation trail for an
             * outgoing payment request, and dropping it would trade one gap for another. Pinned by
             * `PaymentPathLoggingTest::test_the_paymera_payload_log_carries_no_credential`, in both
             * directions — a log that carried nothing at all would fail it too.
             */
            \Log::info('Paymera outgoing request', [
                'order_id' => $orderId,
                'store_id' => $store->id ?? null,
                'terminal_id_present' => $terminal_id !== null && $terminal_id !== '',
                'terminal_id_length' => strlen((string) $terminal_id),
                'lang' => $payload['lang'] ?? null,
                'amount' => $payload['amount'] ?? null,
                'callbackURL' => $payload['callbackURL'] ?? null,
                'triggerURL' => $payload['triggerURL'] ?? null,
                'notes' => $payload['notes'] ?? null,
            ]);

            // إضافة الهيدر هنا
            $paymeraResponse = \Illuminate\Support\Facades\Http::withHeaders([
                'Authorization' => 'Bearer ' . $username,
                'Accept'        => 'application/json',
            ])->asJson()->post($api_url, $payload);

            $responseData = $paymeraResponse->json();

            // التحقق من النجاح
            if (isset($responseData['ErrorCode']) && $responseData['ErrorCode'] == 0) {
                return $responseData['Data']['url'];
            }
            
            throw new \Exception('Paymera API Error: ' . ($responseData['ErrorMessage'] ?? 'Unknown Error'));

        } catch (\Throwable $e) {
            /*
             * THE SAME REPAIR AS THE LIVE ARM ABOVE — owner decision `J63` (`GAP-402`), whose row
             * names this copy explicitly: *"and the dead `processPaymera00000()` does the same."*
             *
             * `PaymentPathLoggingTest` pins the premise that this method is unreachable, so fixing
             * it changes no behaviour today. It is fixed anyway, for the reason the register row
             * gives: a leak left in a dormant copy is a leak that comes back the day somebody
             * revives the method, and it would come back without the paragraph explaining why it
             * was wrong.
             */
            return \App\Services\PaymentFailure::redirectBack($e, 'paymera', [$terminal_id, $username]);
        }
    }
    
    return redirect()->route('checkout', $slug)->with('error', __('Invalid amount.'));
}


    private function processStripe($request, $slug, $response)
    {
        $slug = $request['slug'];
        $store = Store::where('slug', $request['slug'])->first();
        $stripe_secret = \App\Models\Utility::GetValueByName('stripe_secret_key', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        $orderID = $request['customer_id'] . date('YmdHis');
        $cartlist_final_price = $request['cartlist_final_price'];
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($CURRENCY, '', $cartlist_final_price)));

        if ($totalprice > 0.0) {
            $l_name = $store->slug;
            $stripe_formatted_price = in_array(
                $CURRENCY_NAME,
                [
                    'MGA',
                    'BIF',
                    'CLP',
                    'PYG',
                    'DJF',
                    'RWF',
                    'GNF',
                    'UGX',
                    'JPY',
                    'VND',
                    'VUV',
                    'XAF',
                    'KMF',
                    'KRW',
                    'XOF',
                    'XPF',
                ]
            ) ? number_format($totalprice, 2, '.', '') : \App\Support\Money\StripeMinorUnits::nonZeroDecimalAmount($totalprice, $CURRENCY_NAME);

            $return_url_parameters = function ($return_type) {
                return '&return_type=' . $return_type . '&payment_processor=stripe';
            };

            Stripe\Stripe::setApiKey($stripe_secret);
            $data = \Stripe\Checkout\Session::create(
                [
                    'payment_method_types' => ['card'],
                    'line_items' => [
                        [
                            'price_data' => [
                                'currency' => $CURRENCY_NAME,
                                'unit_amount' => (int) $stripe_formatted_price,
                                'product_data' => [
                                    'name' => $store->name,
                                    'description' => 'Stipe payment',
                                ],
                            ],
                            'quantity' => 1,
                        ],
                    ],

                    'mode' => 'payment',
                    'success_url' => route(
                        'store.payment.status',
                        [
                            $slug,
                            $return_url_parameters('success'),
                        ]
                    ),
                    'cancel_url' => route(
                        'store.payment.status',
                        [
                            $slug,
                            $return_url_parameters('cancel'),
                        ]
                    ),
                ]

            );

            /*
             * `P04-P6-05` -- KEEP THE IDENTIFIER STRIPE JUST MINTED, so a refund can name the
             * capture later.
             *
             * `$data->id` is Stripe's `cs_...` and it was used for exactly one thing -- `$data->url`
             * below -- and then dropped. `RefundDriverRegistry` measured the consequence: this
             * platform had no refund rail for ANY gateway, and the blocking half was not a missing
             * SDK but that *"not one of the ten gateways whose refund contract is in this
             * repository records the provider's own capture identifier"*. `RefundDriver` rule 1
             * requires the PROVIDER's identifier; what the storefront rails record is
             * `checkout:<nonce>`, this server's own uuid, which names no payment at Stripe.
             *
             * NOTHING IS ASKED OF STRIPE HERE AND NOTHING IS INVENTED: a value the provider already
             * returned is kept instead of discarded. It goes into the SERVER session rather than
             * into the `success_url` as `{CHECKOUT_SESSION_ID}` -- see
             * `App\Services\Payments\Refunds\StripeCaptureHandoff` for why a reference that
             * arrives in the shopper's redirect must not be the one a refund acts on.
             *
             * IT CANNOT AFFECT THIS CHARGE: the call is total, writes one session key, and sits
             * after the session has been created, so nothing here can stop the shopper reaching
             * Stripe.
             */
            app(\App\Services\Payments\Refunds\StripeCaptureHandoff::class)->remember(
                is_object($data) && isset($data->id) ? (string) $data->id : null,
                $store->id ?? null,
                is_array($request)
                    ? ($request[self::CHECKOUT_NONCE_KEY] ?? null)
                    : $request->input(self::CHECKOUT_NONCE_KEY)
            );
            if (is_array($request)) {
                // Convert the array to an Illuminate\Http\Request object
                $request = Request::create('/', 'POST', $request);
            }
            $requestData = $request->except('attachment','payment_receipt');
            Session::put('request_data', $requestData);
            if (module_is_active('CheckoutAttachment')) {
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
            }
            $data = $data ?? false;
            try {
                $place_order_data = ($data);
                return $place_order_data->url;
            } catch (\Exception $e) {
                return redirect()->route('checkout', $slug)->with('error', __('Transaction has been failed!'));
            }
        }
        return response()->json(['message' => 'Payment processed using Stripe']);
    }

    private function processPaystack($request, $slug, $response)
    {
        $data = $request->all();
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        $store = Store::where('slug', $request->slug)->first();
        $admin_payment_setting = getAdminAllSetting();
        return view('payment.paystack', compact('data', 'admin_payment_setting', 'store'));
    }

    private function processRazorpay($request, $slug, $response)
    {
        $data = $request->all();
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        $store = Store::where('slug', $request->slug)->first();
        $admin_payment_setting = getAdminAllSetting();
        return view('payment.razorpay', compact('data', 'admin_payment_setting', 'store'));
    }

    private function processMercado($request, $slug, $response)
    {
        // Get the store details
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);

        

        // Retrieve the billing info from request
        $billing_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        // Retrieve Mercado Pago settings and other configurations
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);
        $mercado_mode = \App\Models\Utility::GetValueByName('mercado_mode', $store->id);
        $mercado_access_token = \App\Models\Utility::GetValueByName('mercado_access_token', $store->id);

        // Generate unique order ID based on customer_id and current date-time
        $orderID = $request->customer_id . date('YmdHis');

        // Clean the cart total price (remove any currency symbols and commas)
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($CURRENCY, '', $request->cartlist_final_price)));

        // Prepare the payment data for Mercado Pago API request
        $success_url = route('store.payment.status', ['flag' => 'success', $slug,]);
        $failure_url = route('checkout', [$slug, 'flag' => 'failure',]);
        $pending_url = route('checkout', [$slug, 'flag' => 'pending',]);
        try {


            $paymentData = [
                'items' => [
                    [
                        'title' => "E-com_Product",
                        'quantity' => 1,
                        'unit_price' => (float) $totalprice,
                        'currency_id' => $CURRENCY,
                    ],
                ],
                'back_urls' => [
                    'success' => $success_url,
                    'failure' => $failure_url,
                    'pending' => $pending_url,
                ],
                'auto_return' => 'approved',
                'payer' => [
                    'name' => "name",
                    'surname' => '',
                    'email' => "email@gmail.com",
                    'address' => [
                        'street_name' => '',
                        'street_number' => '',
                        'zip_code' => '',
                    ],
                    'identification' => [
                        'type' => 'CPF',
                        'number' => '19119119100',
                    ],
                ],
            ];
            $response = \Http::withToken($mercado_access_token)->post('https://api.mercadopago.com/checkout/preferences', $paymentData);

            // \Log::info('Mercado Pago Response: ' . $response->body());
            // Check if the API response is successful
            if ($response->successful() || $response->statusCode() === 201) {
                // Use the correct URL based on mode (live or sandbox)
                $initPoint = $mercado_mode === 'live' ? $response->json()['init_point'] : $response->json()['sandbox_init_point'];
                return $initPoint;


            } else {
                // Handle errors based on response code
                if (!empty($response->json()['code']) && $response->json()['code'] === 'unauthorized') {
                    return redirect()->route('checkout', $slug)->with('error', __('Invalid access token'));
                } else if (!empty($response->json()['status']) && $response->json()['status'] == 400) {
                    return redirect()->route('checkout', $slug)->with('error', __('Currency not supported'));

                } else {

                    return redirect()->route('checkout', $slug)->with('error', __('Something went wrong'));

                }
            }

        } catch (\Exception $e) {
            // Catch any exceptions and return the error message
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    private function processSkrill($request, $slug, $response)
    {
        $payment = getAdminAllSetting();
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $skrill_email = \App\Models\Utility::GetValueByName('skrill_email', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        $orderID = $request->customer_id . date('YmdHis');
        if (\Auth::check($slug)) {
            $customer_data = auth(guard: 'customers')->user();
            $pdata['phone'] = $request->billing_info["mobile"] ?? "";
            $pdata['email'] = $request->billing_info["email"] ?? "";
            $pdata['customer_id'] = $request->billing_info["id"] ?? "";
        } else {
            $pdata['phone'] = '';
            $pdata['email'] = '';
            $pdata['customer_id'] = '';
        }

        $cartlist_final_price = $request->cartlist_final_price;
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($CURRENCY, '', $cartlist_final_price)));

        $skill = new SkrillRequest();
        $skill->pay_to_email = $skrill_email;
        $skill->return_url = route('store.payment.status', $store->slug);
        /*
         * P4-F044, SECOND PASS. A PROPERTY ASSIGNMENT rather than an array key, which is why both
         * of the first ratchet's regexes were blind to it -- they keyed on `=>`.
         *
         * LOWER CONSEQUENCE THAN COINGATE, AND THE DIFFERENCE IS WORTH RECORDING RATHER THAN
         * ASSUMING: `processSkrill` never reaches its own `Session::put('request_data', ...)`,
         * because both arms of the `isset($matches[1])` branch above return first, so that line is
         * dead. A Skrill return therefore finds no stored state and is refused by
         * `storedCheckoutState()` ABOVE the cancel reader -- no order, no stock movement. The
         * marker is added anyway for two reasons: a stale `request_data` left by an earlier
         * abandoned checkout in the same session WOULD carry it through, and the dead code is a
         * bug that someone will eventually fix, at which point this would become live.
         */
        $skill->cancel_url = route('store.payment.status', [$store->slug, '&return_type=cancel&payment_processor=skrill']);

        // Create a unique transaction ID for Skrill
        $skill->transaction_id = md5(uniqid($request['transaction_id'], true));

        $skill->amount = $totalprice;
        $skill->currency = $CURRENCY_NAME;
        $skill->language = 'EN';
        $skill->prepare_only = '0';
        $skill->merchant_fields = 'site_name, customer_email';
        $skill->site_name = $store->name;
        $skill->customer_email = $pdata['email'];

        $client = new SkrillClient($skill);
        $sidResponse = $client->generateSID(); // HTML response

        // Extract the session ID from the HTML response
        preg_match('/url=([^"]+)/', $sidResponse, $matches);

        if (isset($matches[1])) {
            $redirectUrl = $matches[1];

            // Store session data for later use
            if ($request['transaction_id']) {
                $data = [
                    'amount' => $cartlist_final_price,
                    'trans_id' => md5($request['transaction_id']),
                    'currency' => 'USD',
                    'slug' => $store->slug,
                ];
                session()->put('skrill_data', $data);
            }

            // Redirect user to Skrill payment page
            return redirect()->away($redirectUrl);

        } else {
            // Handle the error if SID is not found in the response
            \Log::error('Skrill response did not contain a valid redirect URL. Response: ' . $sidResponse);
            return redirect()->back()->with('error', __('Failed to initiate Skrill payment. Please try again.'));
        }

        // If it's needed to store additional request data
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);

        // If the CheckoutAttachment module is active, store the checkout attachment
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
    }


    private function processPaymentWall($request, $slug, $response)
    {
        $data = $request->all();
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        ;
        $store = Store::where('slug', $request->slug)->first();
        $admin_payment_setting = getAdminAllSetting();
        return view('payment.paymentwall', compact('data', 'admin_payment_setting', 'store'));
    }

    private function processPayPal($request, $slug, $response)
    {
        $payment = getAdminAllSetting();

        $slug = !empty($request->slug) ? $request->slug : '';

        $store = getStore($slug);
        

        $paypal_secret = \App\Models\Utility::GetValueByName('paypal_secret_key', $store->id);
        $paypal_client_id = \App\Models\Utility::GetValueByName('paypal_client_id', $store->id);
        $paypal_mode = \App\Models\Utility::GetValueByName('paypal_mode', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        if ($paypal_mode == 'live') {
            config(
                [
                    'paypal.live.client_id' => isset($paypal_client_id) ? $paypal_client_id : '',
                    'paypal.live.client_secret' => isset($paypal_secret) ? $paypal_secret : '',
                    'paypal.mode' => isset($paypal_mode) ? $paypal_mode : '',

                ]
            );
        } else {
            config(
                [
                    'paypal.sandbox.client_id' => isset($paypal_client_id) ? $paypal_client_id : '',
                    'paypal.sandbox.client_secret' => isset($paypal_secret) ? $paypal_secret : '',
                    'paypal.mode' => isset($paypal_mode) ? $paypal_mode : '',

                ]
            );
        }
        $provider = new PayPalClient;

        $provider->setApiCredentials(config('paypal'));
        $provider->getAccessToken();
        $objUser = \Auth::user();
        $orderID = $request->user_id . date('YmdHis');
        $cartlist_final_price = $request->cartlist_final_price;
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($CURRENCY, '', $cartlist_final_price)));

        $return_url_parameters = function ($return_type) {
            return '&return_type=' . $return_type . '&payment_processor=stripe';
        };

        try {

            $response = $provider->createOrder([
                "intent" => "CAPTURE",
                "purchase_units" => [
                    0 => [
                        "amount" => [
                            "currency_code" => $CURRENCY_NAME,
                            "value" => $request->cartlist_final_price
                        ]
                    ]
                ],
                /*
                 * P4-F044. THE TWO URLS WERE BYTE-IDENTICAL, so a shopper who cancelled at PayPal
                 * came back indistinguishable from one who paid -- and the storefront return's
                 * new `return_type` reader had nothing to read. Marking the cancel leg is the
                 * whole of PayPal's half of that fix; a stricter reader could not have done it,
                 * because refusing an UNMARKED return would also refuse this provider's success
                 * leg and every other unverified gateway's reconciliation path.
                 *
                 * The success leg stays unmarked on purpose: that is the shape every other
                 * provider that returns here already uses, and the reader keys on `cancel`.
                 */
                "application_context" => [
                    "return_url" => route('store.payment.status', $slug),
                    "cancel_url" => route(
                        'store.payment.status',
                        [
                            $slug,
                            '&return_type=cancel&payment_processor=paypal',
                        ]
                    ),
                ],

            ]);

            if (isset($response['id']) && $response['id'] != null) {
                // redirect to approve href
                if (is_array($request)) {
                    // Convert the array to an Illuminate\Http\Request object
                    $request = Request::create('/', 'POST', $request);
                }
                $requestData = $request->except('attachment','payment_receipt');
                Session::put('request_data', $requestData);
                if (module_is_active('CheckoutAttachment')) {
                    \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
                }
                foreach ($response['links'] as $links) {
                    if ($links['rel'] == 'approve') {
                        return $links['href'];
                    }
                }
                return $response;

                return redirect()
                    ->route('checkout', $slug)
                    ->with('error', __('Something went wrong.'));
            } else {
                return redirect()
                    ->route('checkout', $slug)
                    ->with('error', $response['message'] ?? 'Something went wrong.');
            }
        } catch (\Exception $e) {
            return redirect()->route('checkout', $slug)->with('error', __('Unknown error occurred'));
        }
    }

    private function processFlutterWave($request, $slug, $response)
    {
        if (is_array($request->get('billing_info'))) {
            $email = $request->get('billing_info')['email'];
        } else {
            $email = json_decode($request->get('billing_info'), true)['email'];
        }

        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);

        $flutterwave_secret = \App\Models\Utility::GetValueByName('flutterwave_secret_key', $store->id);
        $public_key = \App\Models\Utility::GetValueByName('flutterwave_public_key', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        $orderID = $request->customer_id . date('YmdHis');
        $cartlist_final_price = $request->cartlist_final_price;
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($CURRENCY, '', $cartlist_final_price)));

        $res_data['total_price'] = $cartlist_final_price;
        $res_data['currency'] = $CURRENCY_NAME;
        $res_data['flag'] = 1;
        $res_data['public_key'] = $public_key;
        $res_data['store'] = $store->slug;
        $res_data['orderID'] = $orderID;
        $res_data['email'] = $email;

        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        return view('payment.flutterwave', compact('res_data'));

    }

    private function processPayTm($request, $slug, $response)
    {
        if (is_array($request->get('billing_info'))) {
            $email = $request->get('billing_info')['email'];
            $firstname = $request->get('billing_info')['firstname'];
            $billing_user_telephone = $request->get('billing_info')['billing_user_telephone'];
        } else {
            $email = json_decode($request->get('billing_info'), true)['email'];
            $firstname = json_decode($request->get('billing_info'), true)['firstname'];
            $billing_user_telephone = json_decode($request->get('billing_info'), true)['billing_user_telephone'];
        }

        $slug = !empty($slug) ? $slug : '';
        $store = getStore($slug);

        $paytm_mode = \App\Models\Utility::GetValueByName('paytm_mode', $store->id);
        $paytm_merchant_id = \App\Models\Utility::GetValueByName('paytm_merchant_id', $store->id);
        $paytm_merchant_key = \App\Models\Utility::GetValueByName('paytm_merchant_key', $store->id);
        $paytm_industry_type = \App\Models\Utility::GetValueByName('paytm_industry_type', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        $cutomer = Customer::where('type', 'customer')->where('store_id', $store->id)->get()->count();
        $user = $cutomer + 1;

        $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
        $cartlist_final_price = $request->cartlist_final_price;
        config(
            [
                'services.paytm-wallet.env' => isset($paytm_mode) ? $paytm_mode : '',
                'services.paytm-wallet.merchant_id' => isset($paytm_merchant_id) ? $paytm_merchant_id : '',
                'services.paytm-wallet.merchant_key' => isset($paytm_merchant_key) ? $paytm_merchant_key : '',
                'services.paytm-wallet.merchant_website' => 'WEBSTAGING',
                'services.paytm-wallet.channel' => 'WEB',
                'services.paytm-wallet.industry_type' => isset($paytm_industry_type) ? $paytm_industry_type : '',
            ]
        );

        try {

            $payment = PaytmWallet::with('receive');
            $payment->prepare(
                [
                    'order' => date('Y-m-d') . '-' . strtotime(date('Y-m-d H:i:s')),
                    'user' => $firstname,
                    'mobile_number' => $billing_user_telephone,
                    'email' => $email,
                    'amount' => $cartlist_final_price,
                    'callback_url' => route('store.payment.status', $slug),

                ]
            );
            if (is_array($request)) {
                // Convert the array to an Illuminate\Http\Request object
                $request = Request::create('/', 'POST', $request);
            }
            $requestData = $request->except('attachment','payment_receipt');
            Session::put('request_data', $requestData);
            if (module_is_active('CheckoutAttachment')) {
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
            }
            return $payment->receive();
        } catch (\Exception $e) {
            return redirect()->route('checkout', $slug)->with('error', __($e->getMessage()));
        }
    }

    private function processMollie(Request $request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);

        $mollie_api_key = \App\Models\Utility::GetValueByName('mollie_api_key', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        $orderID = $request->customer_id . date('YmdHis');
        $cartlist_final_price = $request->cartlist_final_price;
        $request = $request->all();
        $mollie = new \Mollie\Api\MollieApiClient();
        $mollie->setApiKey($mollie_api_key);
        $payment = $mollie->payments->create(
            [
                "amount" => [
                    "currency" => "$CURRENCY_NAME",
                    "value" => str_replace(",", "", number_format($cartlist_final_price, 2)),
                ],
                "description" => "payment for product",
                /*
                 * P4-F143 -- DELIBERATELY NOT MARKED, AND THIS IS THE DANGEROUS ONE.
                 *
                 * This is the ONLY url Mollie is given. It receives the shopper back whether the
                 * payment was paid, canceled, expired or failed. Adding `return_type=cancel` here
                 * would make the P4-F044 reader refuse EVERY successful Mollie payment -- a
                 * shopper charged with no order written, which is far worse than the defect it
                 * would be trying to fix, and is exactly the "reconciliation path" the recorded
                 * owner decision protects.
                 *
                 * SO MOLLIE NEEDS A FINALITY CHECK, NOT A MARKER: a provider branch in
                 * `getProductStatus` beside PhonePe, toyyibpay and Tap, polling the payment with
                 * the id this method already stores as `mollie_payment_id` below. The material
                 * exists; it is simply unread on the storefront return. Recorded as P4-F143 rather
                 * than attempted here, because adding a gateway poll that can refuse an order is
                 * new integration work, not a one-line correction.
                 */
                "redirectUrl" => route(
                    'store.payment.status',
                    [
                        $store->slug,
                    ]
                ),

            ]
        );
        session()->put('mollie_payment_id', $payment->id);

        /*
         * `P04-P6-05` -- THE SAME IDENTIFIER, CARRIED WHERE A REFUND CAN READ IT.
         *
         * The line above has always run, and `mollie_payment_id` is Mollie's own `tr_...`. What it
         * lacks is a reader on the storefront return: the only reader of that key is
         * `MolliePaymentController::getPaymentStatus()`, the PLAN purchase path, which writes its
         * own value on its own initiation leg. So the blocking half of `RefundDriverRegistry`'s
         * axis B was not a missing identifier here -- it was this one, persisted and unread.
         *
         * A SEPARATE KEY AND NOT A REUSE OF THAT ONE. `App\Services\Payments\Refunds\CaptureHandoff`
         * forgets its record on every return whatever the verdict, which would delete a value the
         * plan path expects to find; and the handoff record carries the store and the checkout
         * nonce, which the bare id does not. {@see \App\Services\Payments\Refunds\MollieCaptureHandoff}
         * has the whole measurement, including why the shared key is not an activation vector.
         *
         * IT CANNOT AFFECT THIS CHARGE: the call is total, writes one session key, and sits after
         * the payment has been created at Mollie, so nothing here can stop the shopper reaching the
         * checkout url this method returns.
         */
        app(\App\Services\Payments\Refunds\MollieCaptureHandoff::class)->remember(
            isset($payment->id) ? (string) $payment->id : null,
            $store->id ?? null,
            is_array($request)
                ? ($request[self::CHECKOUT_NONCE_KEY] ?? null)
                : $request->input(self::CHECKOUT_NONCE_KEY)
        );

        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }

        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);

        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }

        return $payment->getCheckoutUrl();

    }

    private function processCoingate($request, $slug, $response)
    {
        $slug = !empty($slug) ? $slug : '';
        $store = getStore($slug);
       
        $coingate_mode = \App\Models\Utility::GetValueByName('coingate_mode', $store->id);
        $coingate_auth_token = \App\Models\Utility::GetValueByName('coingate_auth_token', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        $orderID = $request->user_id . date('YmdHis');
        $cartlist_final_price = $request->cartlist_final_price;
        try {
            CoinGate::config(
                array(
                    'environment' => $coingate_mode,
                    // sandbox OR live
                    'auth_token' => $coingate_auth_token,
                    /*
                     * `#137` / owner ruling 2026-12-04: "Require valid certificate verification for
                     * payment and settlement channels. Do not disable certificate validation as a
                     * compatibility workaround."
                     *
                     * This passed FALSE, and the comment beside it -- "default is false" -- was wrong
                     * about the library it configures: `app/Coingate/Coingate.php` declares
                     * `public static $curlopt_ssl_verifypeer = true`. So the application was overriding
                     * a SAFE default with an unsafe one on a payment-initiation path. The request
                     * carries the store's `coingate_auth_token` in an Authorization header and the
                     * response's `payment_url` is where the buyer is redirected, so an interceptor could
                     * read the credential and send the buyer elsewhere while this application believed a
                     * CoinGate order had been created.
                     *
                     * Passed explicitly rather than omitted: this census exists to say that a default is
                     * not evidence. `CURLOPT_SSL_VERIFYHOST` is asserted at the one transport site every
                     * CoinGate caller shares.
                     */
                    'curlopt_ssl_verifypeer' => true
                )
            );

            $post_params = array(
                // 'order_id' => $order->id,
                'order_id' => time(),
                'price_amount' => $cartlist_final_price,
                'price_currency' => $CURRENCY_NAME,
                'receive_currency' => $CURRENCY_NAME,

                'callback_url' => route(
                    'store.payment.status',
                    [
                        $store->slug,
                    ]
                ),
                /*
                 * P4-F044, SECOND PASS. This was byte-identical to `callback_url` above and
                 * `success_url` below, so a shopper who pressed Cancel on the hosted CoinGate page
                 * came back indistinguishable from one who paid -- and `processCoingate` DOES
                 * store the checkout state, so the generic writer then wrote a phantom Pending
                 * order, took the stock with nothing to claim it, emptied the cart and consumed
                 * the 48-hour return claim.
                 *
                 * MISSED BY THE FIRST PASS, AND BY THE RATCHET WRITTEN WITH IT. That ratchet
                 * matched two literal spellings -- a double-quoted key with a scalar `$slug`, and
                 * the array form `[$slug]` -- and this site is `[$store->slug]`, which contains no
                 * `$slug` substring at all. Found by an adversarial sweep, not by the test whose
                 * name claims to cover EVERY cancellable initiation. The ratchet is rebuilt in the
                 * same change to assert the property positively instead.
                 */
                'cancel_url' => route(
                    'store.payment.status',
                    [
                        $store->slug,
                        '&return_type=cancel&payment_processor=coingate',
                    ]
                ),

                'success_url' => route(
                    'store.payment.status',
                    [
                        $store->slug,
                    ]
                ),
                'title' => 'Order #' . time(),
            );

            if (is_array($request)) {
                // Convert the array to an Illuminate\Http\Request object
                $request = Request::create('/', 'POST', $request);
            }

            $requestData = $request->except('attachment','payment_receipt');
            Session::put('request_data', $requestData);
            if (module_is_active('CheckoutAttachment')) {
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
            }
            $order       = Coingate::coingatePayment($post_params, 'POST');
            if($order['status_code'] === 200) {
                $response = $order['response'];
                return (object)$response;
            }else{
                return redirect()->back()->with('error', __('opps something wren wrong.'));
            }


        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

    }

    private function processSspay($request, $slug, $response)
    {
        try {
            if (auth('customers')->user()) {
                $products = Product::find($request->cartlist['product_list'][0]->product_id);
            } else {
                $products = Product::find($request->product[0]['product_id']);
            }

            $slug = $request->slug;
            $store = getStore($slug);
            $sspay_secret_key = \App\Models\Utility::GetValueByName('sspay_secret_key', $store->id);
            $sspay_category_code = \App\Models\Utility::GetValueByName('sspay_category_code', $store->id);
            $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);
            if (is_array($request->get('billing_info'))) {
                $email = $request->get('billing_info')['email'];
                $firstname = $request->get('billing_info')['firstname'];
                $billing_user_telephone = $request->get('billing_info')['billing_user_telephone'];
            } else {
                $email = json_decode($request->get('billing_info'), true)['email'];
                $firstname = json_decode($request->get('billing_info'), true)['firstname'];
                $billing_user_telephone = json_decode($request->get('billing_info'), true)['billing_user_telephone'];
            }
            $cartlist_final_price = $request->cartlist_final_price;
            $billContentEmail = "Thank you for purchasing our product!";
            $Date = date('d-m-Y');
            $billExpiryDays = 3;
            $billExpiryDate = date('d-m-Y', strtotime($Date . ' + 3 days'));

            $this->callBackUrl = route('store.payment.status', $store->slug);
            $this->returnUrl = route('store.payment.status', $store->slug);
            $some_data = array(
                'userSecretKey' => $sspay_secret_key,
                'categoryCode' => $sspay_category_code,
                'billName' => $products->name,
                'billDescription' => $products->description,
                'billPriceSetting' => 1,
                'billPayorInfo' => 1,
                'billAmount' => 100 * $cartlist_final_price,
                'billReturnUrl' => $this->returnUrl,
                'billCallbackUrl' => $this->callBackUrl,
                'billExternalReferenceNo' => 'AFR341DFI',
                'billTo' => $firstname,
                'billEmail' => $email,
                'billPhone' => $billing_user_telephone,
                'billSplitPayment' => 0,
                'billSplitPaymentArgs' => '',
                'billPaymentChannel' => '0',
                'billContentEmail' => $billContentEmail,
                'billChargeToCustomer' => 1,
                'billExpiryDate' => $billExpiryDate,
                'billExpiryDays' => $billExpiryDays
            );
            $curl = curl_init();
            curl_setopt($curl, CURLOPT_POST, 1);
            curl_setopt($curl, CURLOPT_URL, 'https://sspay.my/index.php/api/createBill');
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, $some_data);
            $result = curl_exec($curl);
            $info = curl_getinfo($curl);
            curl_close($curl);
            $obj = json_decode($result);
            return redirect('https://sspay.my/' . $obj[0]->BillCode);
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', __($e->getMessage()));
        }
    }

    private function processToyyibPay($request, $slug, $response)
    {
        try {

            if (auth('customers')->user()) {
                $products = Product::find($request->cartlist['product_list'][0]->product_id);
            } else {
                $products = Product::find($request->product[0]['product_id']);
            }

            $slug = $request->slug;
            $store = getStore($slug);
            
            $toyyibpay_secret_key = \App\Models\Utility::GetValueByName('toyyibpay_secret_key', $store->id);
            $toyyibpay_category_code = \App\Models\Utility::GetValueByName('toyyibpay_category_code', $store->id);
            $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);
            if (is_array($request->get('billing_info'))) {
                $email = $request->get('billing_info')['email'];
                $firstname = $request->get('billing_info')['firstname'];
                $billing_user_telephone = $request->get('billing_info')['billing_user_telephone'];
            } else {
                $email = json_decode($request->get('billing_info'), true)['email'];
                $firstname = json_decode($request->get('billing_info'), true)['firstname'];
                $billing_user_telephone = json_decode($request->get('billing_info'), true)['billing_user_telephone'];
            }
            $cartlist_final_price = $request->cartlist_final_price;
            $billContentEmail = "Thank you for purchasing our product!";
            $Date = date('d-m-Y');
            $billExpiryDays = 3;
            $billExpiryDate = date('d-m-Y', strtotime($Date . ' + 3 days'));

            $this->callBackUrl = route('store.payment.status', $store->slug);
            $this->returnUrl = route('store.payment.status', $store->slug);
            $some_data = array(
                'userSecretKey' => $toyyibpay_secret_key,
                'categoryCode' => $toyyibpay_category_code,
                'billName' => $products->name,
                'billDescription' => 'Description',
                'billPriceSetting' => 1,
                'billPayorInfo' => 1,
                'billAmount' => 100 * $cartlist_final_price,
                'billReturnUrl' => $this->returnUrl,
                'billCallbackUrl' => $this->callBackUrl,
                'billExternalReferenceNo' => 'AFR341DFI',
                'billTo' => $firstname,
                'billEmail' => $email,
                'billPhone' => $billing_user_telephone,
                'billSplitPayment' => 0,
                'billSplitPaymentArgs' => '',
                'billPaymentChannel' => '0',
                'billContentEmail' => $billContentEmail,
                'billChargeToCustomer' => 1,
                'billExpiryDate' => $billExpiryDate,
                'billExpiryDays' => $billExpiryDays
            );

            $curl = curl_init();
            curl_setopt($curl, CURLOPT_POST, 1);
            curl_setopt($curl, CURLOPT_URL, 'https://toyyibpay.com/index.php/api/createBill');
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, $some_data);
            $result = curl_exec($curl);

            $info = curl_getinfo($curl);
            curl_close($curl);
            $obj = json_decode($result);
            if (is_array($request)) {
                // Convert the array to an Illuminate\Http\Request object
                $request = Request::create('/', 'POST', $request);
            }
            $requestData = $request->except('attachment','payment_receipt');
            Session::put('request_data', $requestData);
            if (module_is_active('CheckoutAttachment')) {
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
            }
            return redirect('https://toyyibpay.com/' . $obj[0]->BillCode);
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', __($e->getMessage()));
        }
    }

    private function processPayTabs($request, $slug, $response)
    {
        if (empty($slug)) {
            $slug = $request->slug;
        }
        $store = getStore($slug);
        $paytabs_profile_id = \App\Models\Utility::GetValueByName('paytabs_profile_id', $store->id);
        $paytabs_server_key = \App\Models\Utility::GetValueByName('paytabs_server_key', $store->id);
        $paytabs_region = \App\Models\Utility::GetValueByName('paytabs_region', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        if ($CURRENCY_NAME != 'INR') {
            return redirect()->back()->with('error', __('Currency Not Supported.Contact To Your Site Admin'));
        } else {

            config(
                [
                    'paytabs.profile_id' => $paytabs_profile_id,
                    'paytabs.server_key' => $paytabs_server_key,
                    'paytabs.region' => $paytabs_region,
                    'paytabs.currency' => $CURRENCY_NAME,
                ]
            );



            $cartlist_final_price = $request->cartlist_final_price;
            $user = \Auth::user();
            $cart_list = Cart::cart_list_cookie($request->all(), $store->id);
            $paytabs = new paypage();
            $pay = $paytabs->sendPaymentCode('all')
                ->sendTransaction('sale', 'ecom')
                ->sendCart(1, $cartlist_final_price, 'plan payment')
                ->sendCustomerDetails(isset($user->name) ? $user->name : "", isset($user->email) ? $user->email : '', '', '', '', '', '', '', '')
                ->sendURLs(
                    route('store.payment.status', $slug),
                    route('store.payment.status', $slug)
                )
                ->sendLanguage('en')
                ->sendFramed($on = false)
                ->create_pay_page();

            if (is_array($request)) {
                // Convert the array to an Illuminate\Http\Request object
                $request = Request::create('/', 'POST', $request);
            }

            $requestData = $request->except('attachment','payment_receipt');
            Session::put('request_data', $requestData);
            if (module_is_active('CheckoutAttachment')) {
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
            }
            return $pay;
        }
    }

    private function processIyziPay($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';

        $store = getStore($slug);
        

        $iyzipay_mode = \App\Models\Utility::GetValueByName('iyzipay_mode', $store->id);
        $iyzipay_secret_key = \App\Models\Utility::GetValueByName('iyzipay_secret_key', $store->id);
        $iyzipay_private_key = \App\Models\Utility::GetValueByName('iyzipay_private_key', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $adminPaymentSettings = getAdminAllSetting();
        $currency = $adminPaymentSettings['CURRENCY_NAME'] ?? ($CURRENCY_NAME ?? '$');
        $cart_list = Cart::cart_list_cookie($request->all(), $store->id);
        $request_data = $request->except('attachment','payment_receipt');
        session(['cart_list' => $cart_list, 'request_data' => $request_data]);
        $objUser = \Auth::user();
        $orderID = $request->customer_id . date('YmdHis');
        $cartlist_final_price = $request->cartlist_final_price;
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));

        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
        $address = !empty($other_info->billing_address) ? $other_info->billing_address : '';
        $setBaseUrl = ($iyzipay_mode == 'sandbox') ? 'https://sandbox-api.iyzipay.com' : 'https://api.iyzipay.com';
        $options = new \Iyzipay\Options();
        $options->setApiKey($iyzipay_private_key);
        $options->setSecretKey($iyzipay_secret_key);
        $options->setBaseUrl($setBaseUrl); // or "https://api.iyzipay.com" for production
        $ipAddress = Http::get('https://ipinfo.io/?callback=')->json();
        $address = ($address) ? $address : 'Nidakule Göztepe, Merdivenköy Mah. Bora Sok. No:1';
        /*
         * `P04-P6-05` -- THE CHECKOUT NONCE, READ BEFORE `$request` STOPS BEING THE SHOPPER'S.
         *
         * The next line REPLACES `$request` with iyzico's own request object, so the `remember()`
         * call below -- which has to sit after the provider call, because the token only exists
         * there -- can no longer reach the shopper's input. Without this local,
         * `App\Services\Payments\Refunds\CaptureHandoff`'s first agreement would silently degrade
         * to "no nonce present", which does not refuse: it merely stops protecting against the
         * abandoned-checkout case, and nothing would have said so.
         */
        $checkoutNonceForTheCaptureHandoff = is_array($request)
            ? ($request[self::CHECKOUT_NONCE_KEY] ?? null)
            : $request->input(self::CHECKOUT_NONCE_KEY);
        // create a new payment request
        $request = new \Iyzipay\Request\CreateCheckoutFormInitializeRequest();
        $request->setLocale('en');
        $request->setPrice($totalprice);
        $request->setPaidPrice($totalprice);
        $request->setCurrency($currency);
        $request->setCallbackUrl(route('store.payment.status', $slug));
        $request->setEnabledInstallments(array(1));
        $request->setPaymentGroup(\Iyzipay\Model\PaymentGroup::PRODUCT);
        $buyer = new \Iyzipay\Model\Buyer();
        $buyer->setId(!empty($objUser['id']) ? $objUser['id'] : '0');
        $buyer->setName(!empty($objUser['name']) ? $objUser['name'] : 'Guest');
        $buyer->setSurname(!empty($objUser['name']) ? $objUser['name'] : 'Guest');
        $buyer->setGsmNumber(!empty($objUser['mobile']) ? $objUser['mobile'] : '9999999999');
        $buyer->setEmail(!empty($objUser['email']) ? $objUser['email'] : 'test@gmail.com');
        $buyer->setIdentityNumber(rand(0, 99999));
        $buyer->setLastLoginDate("2023-03-05 12:43:35");
        $buyer->setRegistrationDate("2023-04-21 15:12:09");
        $buyer->setRegistrationAddress($address);
        $buyer->setIp($ipAddress['ip']);
        $buyer->setCity($ipAddress['city']);
        $buyer->setCountry($ipAddress['country']);
        $buyer->setZipCode($ipAddress['postal']);
        $request->setBuyer($buyer);
        $shippingAddress = new \Iyzipay\Model\Address();
        $shippingAddress->setContactName(!empty($objUser['name']) ? $objUser['name'] : 'Guest');
        $shippingAddress->setCity($ipAddress['city']);
        $shippingAddress->setCountry($ipAddress['country']);
        $shippingAddress->setAddress($address);
        $shippingAddress->setZipCode($ipAddress['postal']);
        $request->setShippingAddress($shippingAddress);
        $billingAddress = new \Iyzipay\Model\Address();
        $billingAddress->setContactName(!empty($objUser['name']) ? $objUser['name'] : 'Guest');
        $billingAddress->setCity($ipAddress['city']);
        $billingAddress->setCountry($ipAddress['country']);
        $billingAddress->setAddress($address);
        $billingAddress->setZipCode($ipAddress['postal']);
        $request->setBillingAddress($billingAddress);
        $basketItems = array();
        $firstBasketItem = new \Iyzipay\Model\BasketItem();
        $firstBasketItem->setId("BI101");
        $firstBasketItem->setName("Binocular");
        $firstBasketItem->setCategory1("Collectibles");
        $firstBasketItem->setCategory2("Accessories");
        $firstBasketItem->setItemType(\Iyzipay\Model\BasketItemType::PHYSICAL);
        $firstBasketItem->setPrice($totalprice);
        $basketItems[0] = $firstBasketItem;
        $request->setBasketItems($basketItems);

        $checkoutFormInitialize = \Iyzipay\Model\CheckoutFormInitialize::create($request, $options);

        /*
         * `P04-P6-05` -- KEEP THE CHECKOUT-FORM TOKEN, so a refund of this order has something to
         * name.
         *
         * `getToken()` is on the resource this call returns and was read by nobody: the handler
         * below uses only `getpaymentPageUrl()`. The token is not itself a capture reference --
         * iyzico's refund endpoint takes a `paymentTransactionId` -- but it is the handle that
         * resolves one, and the transaction does not exist until the shopper has paid, so the token
         * is the only thing this leg CAN keep. `App\Services\Payments\Refunds\IyzipayCaptureHandoff`
         * carries why that is the correct choice rather than a convenience, and
         * `App\Services\Payments\Refunds\IyzipayRefundDriver` the hop that spends it. The bind
         * happens at the storefront return (`getProductStatus`), where
         * `App\Services\Payments\Refunds\CaptureHandoffRegistry` offers the order to every handoff.
         *
         * IT CANNOT AFFECT THIS CHARGE: the call is total, writes one session key, and sits after
         * the checkout form has been created, so nothing here can stop the shopper reaching the
         * payment page this method returns.
         */
        app(\App\Services\Payments\Refunds\IyzipayCaptureHandoff::class)->remember(
            $checkoutFormInitialize->getToken(),
            $store->id ?? null,
            $checkoutNonceForTheCaptureHandoff
        );

        if ($checkoutFormInitialize->getpaymentPageUrl() != null) {
            return $checkoutFormInitialize->getpaymentPageUrl();
        } else {
            return redirect()->route('checkout', $slug)->with('error', __('Something went wrong, Please try again'));
        }
        return $checkoutFormInitialize->getpaymentPageUrl();

    }

    private function processPayFast($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;


        $payfast_merchant_id = \App\Models\Utility::GetValueByName('payfast_merchant_id', $store->id);
        $payfast_salt_passphrase = \App\Models\Utility::GetValueByName('payfast_salt_passphrase', $store->id);
        $payfast_merchant_key = \App\Models\Utility::GetValueByName('payfast_merchant_key', $store->id);
        $payfast_mode = \App\Models\Utility::GetValueByName('payfast_mode', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);


        $order_id = $request['customer_id'] . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($CURRENCY_NAME, '', $cartlist_final_price)));
        $name = 'test';
        $order_id = time();
        $success = Crypt::encrypt([
            'order_id' => $order_id
        ]);
        $data = array(
            // Merchant details
            'merchant_id' => !empty($payfast_merchant_id) ? $payfast_merchant_id : '',
            'merchant_key' => !empty($payfast_merchant_key) ? $payfast_merchant_key : '',
            'return_url' => route('store.payment.status', $slug),
            /* P4-F044. Byte-identical to `return_url`, so a PayFast cancellation arrived at the
               storefront return looking exactly like a payment. `notify_url` is deliberately NOT
               marked: it is the server-to-server payment notification, not the shopper's return. */
            'cancel_url' => route(
                'store.payment.status',
                [
                    $slug,
                    '&return_type=cancel&payment_processor=payfast',
                ]
            ),
            'notify_url' => route('store.payment.status', $slug),
            // Buyer details
            'name_first' => isset($other_info->firstname) ? $other_info->firstname : '',
            'name_last' => isset($other_info->lastname) ? $other_info->lastname : '',
            'email_address' => isset($other_info->email) ? $other_info->email : '',
            // Transaction details
            'm_payment_id' => $order_id,
            'amount' => $cartlist_final_price,
            'item_name' => 'test',
        );
        $passphrase = !empty($payfast_salt_passphrase) ? $payfast_salt_passphrase : '';
        $signature = $this->generateSignature($data, $passphrase);
        $data['signature'] = $signature;
        $checkouthtml = '';
        foreach ($data as $name => $value) {
            $checkouthtml .= '<input name="' . $name . '" type="hidden" value=\'' . $value . '\' />';
        }

        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        $msg = [
            'success' => true,
            'inputs' => $checkouthtml
        ];
        return $msg;
    }

    public function generateSignature($data, $passPhrase = null)
    {

        $pfOutput = '';
        foreach ($data as $key => $val) {
            if ($val !== '') {
                $pfOutput .= $key . '=' . urlencode(trim($val)) . '&';
            }
        }

        $getString = substr($pfOutput, 0, -1);
        if ($passPhrase !== null) {
            $getString .= '&passphrase=' . urlencode(trim($passPhrase));
        }
        return md5($getString);
    }

    /**
     * The allowlisted half of a provider error object: its CODE, never its description.
     *
     * `GAP-1189`. Tap returns `errors: [{code, description}]` both in a 4xx body and in a 200 that
     * carries an error instead of a charge. The code is an enumerated constant that identifies the
     * failure; the description is free text and has carried a card-holder name on this rail. The
     * owner's 2026-12-14 ruling asks for bounded, allowlisted logging without sensitive response
     * bodies, so this takes the code and drops everything else.
     *
     * It allowlists rather than denylists: anything that is not a scalar `code` on an object is
     * discarded, so a shape nobody anticipated yields nothing instead of leaking. Bounded on both
     * axes -- at most 10 codes, each at most 32 characters -- because a provider that returns a
     * thousand errors should not be able to fill the log either.
     */
    private static function benefitErrorCodes(mixed $errors): array
    {
        if (! is_array($errors)) {
            return [];
        }

        $codes = [];

        foreach ($errors as $error) {
            if (count($codes) >= 10) {
                break;
            }

            $code = is_object($error) ? ($error->code ?? null) : null;

            if (is_scalar($code) && trim((string) $code) !== '') {
                $codes[] = mb_substr((string) $code, 0, 32);
            }
        }

        return $codes;
    }

    private function processBenefit($request, $slug, $response)
    {

        $products = Product::find($request->product[0]['product_id']);

        $name = $products->name;
        $slug = !empty($request->slug) ? $request->slug : '';

        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
        $benefit_secret_key = \App\Models\Utility::GetValueByName('benefit_secret_key', $store->id);
        $benefit_private_key = \App\Models\Utility::GetValueByName('benefit_private_key', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        $orderID = $request->customer_id . date('YmdHis');
        $cartlist_final_price = $request->cartlist_final_price;
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($CURRENCY, '', $cartlist_final_price)));
        $customerData =
            [
                "amount" => $cartlist_final_price,
                "currency" => !empty($CURRENCY_NAME) ? $CURRENCY_NAME : 'BHD',
                "customer_initiated" => true,
                "threeDSecure" => true,
                "save_card" => false,
                "description" => !empty($name) ? $name : '',
                "metadata" => ["udf1" => "Metadata 1"],
                "reference" => ["transaction" => "txn_01", "order" => "ord_01"],
                "receipt" => ["email" => true, "sms" => true],
                // P4-F046(d): `last_name` was `$other_info['firstname']` -- the first name sent twice, so Tap
                // received, stored and receipted every Benefit shopper under a surname that is their
                // own given name. A copy-paste, found by independent review of the finding rather
                // than by any test, and corrected here because it is a plain data-quality bug with
                // no policy question attached: `lastname` is the key the sibling writers already use
                // (PaymentController::processBillingInfo and the three order writers' billing rows).
                "customer" => ["first_name" => $other_info['firstname'], "middle_name" => "", "last_name" => $other_info['lastname'] ?? '', "email" => $other_info['email'], "phone" => ["country_code" => 965, "number" => 51234567]],
                "source" => ["id" => "src_bh.benefit"],
                /*
                 * P4-F046 -- THE PUBLIC BIN IS GONE. Owner decision: "remove webhook.site".
                 *
                 * `post.url` is Tap's SERVER-TO-SERVER notification destination. It pointed at
                 * `https://webhook.site/fd8b0712-...`, a PUBLIC bin whose URL was committed in this
                 * repository, so for every real Benefit shopper Tap was asked to POST the charge --
                 * amount, currency, the first product's name, the customer's name and email, and
                 * the charge id this platform's return paths treat as proof of payment -- to a page
                 * anyone holding that URL can read.
                 *
                 * `''` IS THE SHAPE ALREADY SHIPPED ON THE WIRE BY EVERY OTHER TAP FLOW IN THIS
                 * REPOSITORY, and this comment used to say `null` was, then to admit that it was
                 * not and leave it. processTap and TapPaymnetController pass PHP `null` into
                 * App\Package\Payment::charge(), which builds its JSON by string concatenation and
                 * so sends `"post":{"url":""}`. This method json_encode()s an array, so `null`
                 * would have reached Tap as `"url":null`. Whether Tap treats the two alike is NOT
                 * VERIFIED from here -- no credential exists in this container -- so the choice
                 * that adds no unknown is the one the card flows already prove: `''`. Both mean
                 * "no callback"; only one has ever been sent.
                 *
                 * This removes the bin WITHOUT choosing a new destination -- choosing one is a
                 * separate open owner decision (P1-SEC-55), which this deliberately does not
                 * pre-empt.
                 *
                 * WHAT IS LOST BY SENDING NO CALLBACK URL: nothing this application was using. No route in
                 * this repository receives a Tap server-to-server callback -- measured, the only
                 * credential-authenticated provider-callback receiver is the delivery one. The
                 * shopper's return is `redirect.url` below, which is unchanged.
                 */
                "post" => ["url" => ''],
                "redirect" => ["url" => route('store.payment.status', $slug)],

            ];
        $requestData = $request->except('attachment','payment_receipt');
        session(['request_data' => $requestData]);
        $responseData = json_encode($customerData);
        $client = new Client();
        try {
            $response = $client->request('POST', 'https://api.tap.company/v2/charges', [
                'body' => $responseData,
                'headers' => [
                    'Authorization' => 'Bearer ' . $benefit_secret_key,
                    'accept' => 'application/json',
                    'content-type' => 'application/json',
                ],
            ]);
            /*
             * P4-F046 -- THE UNWRAP IS INSIDE THE TRY NOW, and it was the second half of the bug.
             *
             * It used to sit below the catch, so a 200 carrying an error body -- which Tap does
             * send -- left `$res->transaction` null. Reading a property on null is a WARNING in
             * PHP 8, which Laravel's HandleExceptions converts to an ErrorException (an earlier
             * wording here said "\Error", which names the wrong mechanism; the outcome is the
             * same). Either way the shopper got a white page from a response the server had
             * successfully received.
             */
            $res = json_decode($response->getBody());

            if (! isset($res->transaction->url) || ! is_string($res->transaction->url)) {
                Log::warning('Benefit charge returned no redirect url', [
                    'store_id' => $store->id,
                    /*
                     * `GAP-1189` -- was `'provider_error' => $res->errors ?? null`, the PARSED
                     * `errors` array of a 200-carrying-an-error body. Tap's error objects hold
                     * `code` AND `description`, and the description is free text which on this
                     * rail has carried the card-holder name, so logging the array whole is the
                     * same defect as logging the body -- in the SUCCESS path, which is why
                     * neither the funnel census nor a review of the catch arms saw it. The CODE
                     * is an enumerated provider constant and is the half that identifies the
                     * failure, so it is allowlisted and the description is not.
                     */
                    'provider_error_codes' => self::benefitErrorCodes($res->errors ?? null),
                ]);

                return redirect()->back()->with(
                    'error',
                    __('The payment provider did not return a payment page. Please try again or contact the store.')
                );
            }

            return $res->transaction->url;

        /*
         * P4-F046 -- THE CATCH IS NARROWED, as the owner's decision asks.
         *
         * It was a single `catch (\Throwable)` answering EVERY failure with "Currency Not
         * Supported.Contact To Your Site Admin" -- a wrong credential, an unreachable provider, a
         * malformed body and a genuine currency rejection all produced the same sentence, and the
         * real reason was recorded NOWHERE. A merchant chasing "currency not supported" could not
         * learn that their secret key was wrong.
         *
         * Each arm logs what actually happened, with the store and Tap's own error payload, and
         * says something true to the shopper. The currency message survives only where it may
         * really be a currency rejection -- a 4xx from the provider.
         *
         * `\Throwable` is kept LAST on purpose. Narrowing a catch that currently swallows
         * everything must not turn a previously-handled failure into a 500 on a payment path; the
         * final arm preserves the old behaviour for anything the three named arms do not match,
         * while still logging it.
         */
        } catch (\GuzzleHttp\Exception\ConnectException $e) {
            Log::error('Benefit charge could not reach the provider', [
                'store_id' => $store->id,
                /* `GAP-1189` -- was `$e->getMessage()`, which on a connect failure is
                   "cURL error 28: ... for <the full request URL>", query string included. */
                'diagnostic' => \App\Services\PaymentFailure::safeDiagnostic($e, [$benefit_secret_key, $benefit_private_key]),
            ]);

            return redirect()->back()->with(
                'error',
                __('The payment provider could not be reached. Please try again shortly.')
            );
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            // 4xx -- a rejected request. A currency the account cannot take is one of these, and so
            // is a bad credential, so the message stays the historical one while the LOG tells the
            // operator which it was.
            Log::error('Benefit charge was rejected by the provider', [
                'store_id' => $store->id,
                'status' => $e->getResponse()?->getStatusCode(),
                /*
                 * `GAP-1189` -- was `'provider_body' => (string) $e->getResponse()?->getBody()`,
                 * the ENTIRE untruncated 4xx body, which on this rail is Tap's own JSON and can
                 * carry the shopper's e-mail and card-holder name. The owner's 2026-12-14 ruling
                 * asks for "safe, bounded, allowlisted API logging without sensitive response
                 * bodies", so the body goes and the structural line replaces it. `status` above
                 * already carries the half the comment below relies on, and that comment's promise
                 * -- that the LOG tells the operator which failure it was -- is kept: a bad
                 * credential and a currency rejection differ by status and reason phrase, which
                 * the diagnostic names.
                 */
                'diagnostic' => \App\Services\PaymentFailure::safeDiagnostic($e, [$benefit_secret_key, $benefit_private_key]),
            ]);

            return redirect()->back()->with('error', __('Currency Not Supported.Contact To Your Site Admin'));
        } catch (\GuzzleHttp\Exception\ServerException $e) {
            Log::error('Benefit charge failed inside the provider', [
                'store_id' => $store->id,
                'status' => $e->getResponse()?->getStatusCode(),
            ]);

            return redirect()->back()->with(
                'error',
                __('The payment provider reported an error. Please try again shortly.')
            );
        } catch (\Throwable $th) {
            Log::error('Benefit charge failed for an unclassified reason', [
                'store_id' => $store->id,
                'exception' => $th::class,
                /* `GAP-1189` -- this arm catches ANYTHING, including an SDK that embeds a response
                   body in a plain `\Exception` message, so the raw message cannot be logged here
                   either. An exception with no PSR-7 request or response is passed through
                   unchanged by `allowlistedMessage()`, so an application-authored sentence still
                   reaches the log -- bounded and with the credentials removed by value. */
                'diagnostic' => \App\Services\PaymentFailure::safeDiagnostic($th, [$benefit_secret_key, $benefit_private_key]),
            ]);

            return redirect()->back()->with('error', __('Currency Not Supported.Contact To Your Site Admin'));
        }
    }

    private function processCashFree($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';

        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
        $cashfree_secret_key = \App\Models\Utility::GetValueByName('cashfree_secret_key', $store->id);
        $cashfree_key = \App\Models\Utility::GetValueByName('cashfree_key', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);
        $orderID = $request->customer_id . date('YmdHis');
        $cartlist_final_price = $request->cartlist_final_price;
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($CURRENCY, '', $cartlist_final_price)));
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        config(
            [
                'services.cashfree.key' => isset($cashfree_key) ? $cashfree_key : '',
                'services.cashfree.secret' => isset($cashfree_secret_key) ? $cashfree_secret_key : '',
            ]
        );
        $url = config('services.cashfree.url');
        $headers = array(
            "Content-Type: application/json",
            "x-api-version: 2022-01-01",
            "x-client-id: " . config('services.cashfree.key'),
            "x-client-secret: " . config('services.cashfree.secret')
        );
        $data = json_encode([
            'order_id' => $orderID,
            'order_amount' => round($cartlist_final_price),
            "order_currency" => !empty($CURRENCY_NAME) ? $CURRENCY_NAME : 'USD',
            "order_name" => $other_info->firstname ?? 'Test',
            "customer_details" => [
                    "customer_id" => 'customer_' . $request['customer_id'],
                    "customer_name" => $other_info->firstname ?? $other_info['firstname'],
                    "customer_email" => $other_info->email ?? $other_info['email'],
                    "customer_phone" => '1234567890',
                ],
            "order_meta" => [
                "return_url" => route('store.payment.status', $slug)
            ]
        ]);
        try {

            $curl = curl_init($url);
            curl_setopt($curl, CURLOPT_URL, $url);
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($curl, CURLOPT_POSTFIELDS, $data);

            $resp = curl_exec($curl);
            curl_close($curl);
            $redirect_url = json_decode($resp)->payment_link;
            return $redirect_url;
        } catch (\Throwable $th) {
            return redirect()->route('checkout', $slug)->with('error', __('Currency Not Supported.Contact To Your Site Admin'));
        }

    }

    private function processAamarPay($request, $slug, $response)
    {
        $url = 'https://sandbox.aamarpay.com/request.php';
        $slug = !empty($request->slug) ? $request->slug : '';

        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
        $aamarpay_signature_key = \App\Models\Utility::GetValueByName('aamarpay_signature_key', $store->id);
        $aamarpay_description = \App\Models\Utility::GetValueByName('aamarpay_description', $store->id);
        $aamarpay_store_id = \App\Models\Utility::GetValueByName('aamarpay_store_id', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);
        $orderID = $request->user_id . date('YmdHis');
        $response = Cart::cart_list_cookie($request->all(), $store->id);
        $response = json_decode(json_encode($response));
        $cartlist = (array) $response->data;
        $cartlist_final_price = $request->cartlist_final_price;
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($CURRENCY, '', $cartlist_final_price)));
        $requestData = $request->except('attachment','payment_receipt');
        session(['request_data' => $requestData]);
        try {

            $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
            $fields = array(
                'store_id' => $aamarpay_store_id,
                'amount' => $cartlist_final_price,
                'payment_type' => '',
                'currency' => $CURRENCY_NAME,
                'tran_id' => $orderID,
                'cus_name' => $other_info['firstname'],
                'cus_email' => $other_info['email'],
                'cus_add1' => '',
                'cus_add2' => '',
                'cus_city' => '',
                'cus_state' => '',
                'cus_postcode' => '',
                'cus_country' => '',
                'cus_phone' => '1234567890',
                'success_url' => route('store.payment.status', [
                            $slug,
                            'request_data' => $request->all(),
                            'cart_data' => $cartlist
                        ]),
                //your success route
                /*
                 * P4-F142. BOTH AAMARPAY NOT-PAID LEGS NOW CARRY THE QUERY MARKER, in addition to
                 * the encrypted payload they already passed.
                 *
                 * THE ENCRYPTED PAYLOAD IS NOT A MARKER, which an earlier version of the ratchet
                 * assumed without checking: `Crypt::decrypt` appears ZERO times in
                 * `PaymentController.php`, so nothing on the storefront return has ever read
                 * `['response' => 'cancel']` or `['response' => 'failure']`.
                 *
                 * These legs also pass the blob as the SLUG segment, so the store does not resolve
                 * and the handler fails before the order write -- a 500 rather than the phantom
                 * order P4-F044 describes. The marker is still worth adding, and it is an
                 * improvement rather than cosmetic: the P4-F044 reader sits ABOVE
                 * `getStore($slug)`, so a marked return is answered with "your payment was
                 * cancelled" instead of crashing. The broken slug is its own defect and is
                 * recorded separately rather than fixed here on a guess.
                 */
                'fail_url' => route('store.payment.status', [Crypt::encrypt(['response' => 'failure', 'slug' => $slug, 'price' => $cartlist_final_price, 'order_id' => $orderID]), '&return_type=cancel&payment_processor=aamarpay']),
                //your fail route
                'cancel_url' => route('store.payment.status', [Crypt::encrypt(['response' => 'cancel']), '&return_type=cancel&payment_processor=aamarpay']),
                //your cancel url
                'signature_key' => $aamarpay_signature_key,
                'desc' => $aamarpay_description,
            ); //signature key will provided aamarpay, contact integration@aamarpay.com for test/live signature key

            $fields_string = http_build_query($fields);
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_VERBOSE, true);
            curl_setopt($ch, CURLOPT_URL, $url);

            curl_setopt($ch, CURLOPT_POSTFIELDS, $fields_string);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            /*
             * TLS VERIFICATION IS ON, AND BOTH HALVES ARE PASSED EXPLICITLY. `#137` audit; owner
             * ruling 2026-12-04: *"Require valid certificate verification for payment and settlement
             * channels. Do not disable certificate validation as a compatibility workaround. Use
             * provider-supported trust configuration."* This site set `CURLOPT_SSL_VERIFYPEER, false`, so any interceptor
             * could present their own certificate and both read the merchant's credential and REWRITE
             * the answer. libcurl's defaults are already these two values, but a default is not
             * evidence: `Tests\Unit\Security\OutboundTlsVerificationCensusTest` reads this source, and
             * `VERIFYHOST` is the half that would otherwise be silently absent. No `CURLOPT_CAINFO` is
             * set, so the trust anchor is the operating system's own store -- the provider-supported
             * configuration, and the one thing a deployment can manage without a code change.
             */
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            $url_forward = str_replace('"', '', stripslashes(curl_exec($ch)));
            curl_close($ch);
            $this->redirect_to_merchant($url_forward);
        } catch (\Exception $e) {
            /*
             * `GAP-1189` -- THE CREDENTIALS THIS HANDLER IS HOLDING. The storefront twin of
             * `AamarpayController::paywithaamarpay()`, and the same pair, except that these are
             * read per STORE (`Utility::GetValueByName(..., $store->id)`) rather than from the
             * platform settings -- so the value redacted here is the merchant's own.
             */
            return \App\Services\PaymentFailure::redirectBack($e, 'processAamarPay', [$aamarpay_signature_key, $aamarpay_store_id]);
        }

    }

    function redirect_to_merchant($url)
    {

        $token = csrf_token();
        ?>
        <html xmlns="http://www.w3.org/1999/xhtml">

        <head>
            <script type="text/javascript">
                function closethisasap() { document.forms["redirectpost"].submit(); }
            </script>
        </head>

        <body onLoad="closethisasap();">

            <form name="redirectpost" method="post" action="<?php echo 'https://sandbox.aamarpay.com/' . $url; ?>">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
            </form>
        </body>

        </html>
        <?php
        exit;
    }

    private function processTelegram($request, $slug, $response)
    {
        $data = $request->all();
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        return view('payment.telegram', compact('data'));
    }

    private function processPayTr($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);

        

        $paytr_merchant_id = \App\Models\Utility::GetValueByName('paytr_merchant_id', $store->id);
        $paytr_merchant_key = \App\Models\Utility::GetValueByName('paytr_merchant_key', $store->id);
        $paytr_salt_key = \App\Models\Utility::GetValueByName('paytr_salt_key', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);

        $cartlist_final_price = $request->cartlist_final_price;
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($CURRENCY, '', $cartlist_final_price)));
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;


        try {

            $merchant_id = $paytr_merchant_id;
            $merchant_key = $paytr_merchant_key;
            $merchant_salt = $paytr_salt_key;
            $orderID = $request->user_id . date('YmdHis');


            $email = $other_info['email'];
            $payment_amount = $cartlist_final_price;
            $merchant_oid = $orderID;
            $user_name = $other_info['firstname'];
            $user_address = 'no address';
            $user_phone = '0000000000';

            $user_basket = base64_encode(json_encode(array(
                array("Plan", $payment_amount, 1),
            )));

            if (isset($_SERVER["HTTP_CLIENT_IP"])) {
                $ip = $_SERVER["HTTP_CLIENT_IP"];
            } elseif (isset($_SERVER["HTTP_X_FORWARDED_FOR"])) {
                $ip = $_SERVER["HTTP_X_FORWARDED_FOR"];
            } else {
                $ip = $_SERVER["REMOTE_ADDR"];
            }

            $user_ip = $ip;
            $timeout_limit = "30";
            $debug_on = 1;
            $test_mode = 0;
            $no_installment = 0;
            $max_installment = 0;
            $currency = isset($CURRENCY) ? $CURRENCY : 'USD';
            $payment_amount = $payment_amount * 100;
            $hash_str = $merchant_id . $user_ip . $merchant_oid . $email . $payment_amount . $user_basket . $no_installment . $max_installment . $currency . $test_mode;
            $paytr_token = base64_encode(hash_hmac('sha256', $hash_str . $merchant_salt, $merchant_key, true));

            $request['orderID'] = $orderID;
            $request['amount'] = $payment_amount;
            $request['payment_status'] = 'failed';
            $payment_failed = $request->all();
            $request['payment_status'] = 'success';
            $payment_success = $request->all();
            if (is_array($request)) {
                // Convert the array to an Illuminate\Http\Request object
                $request = Request::create('/', 'POST', $request);
            }
            $requestData = $request->except('attachment','payment_receipt');
            Session::put('request_data', $requestData);
            if (module_is_active('CheckoutAttachment')) {
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
            }
            $post_vals = array(
                'merchant_id' => $merchant_id,
                'user_ip' => $user_ip,
                'merchant_oid' => $merchant_oid,
                'email' => $email,
                'payment_amount' => $payment_amount,
                'paytr_token' => $paytr_token,
                'user_basket' => $user_basket,
                'debug_on' => $debug_on,
                'no_installment' => $no_installment,
                'max_installment' => $max_installment,
                'user_name' => $user_name,
                'user_address' => $user_address,
                'user_phone' => $user_phone,
                'merchant_ok_url' => route('store.payment.status', $slug, ),
                /*
                 * P4-F142. PayTR's FAIL url was byte-identical to its OK url above, so a declined
                 * or abandoned PayTR payment came back indistinguishable from a paid one and the
                 * generic writer wrote a phantom Pending order, took the stock with nothing to
                 * claim it, emptied the cart and consumed the 48-hour return claim.
                 *
                 * MISSED BY BOTH VERSIONS OF THE RATCHET, because both enumerated by the literal
                 * token `cancel_url` and this key is `merchant_fail_url`. The rewrite that claimed
                 * a new shape would be "caught by construction" still scanned 10 of this file's 47
                 * return-URL sites. Found by a second adversarial sweep over that rewrite.
                 */
                'merchant_fail_url' => route('store.payment.status', [$slug, '&return_type=cancel&payment_processor=paytr']),
                'timeout_limit' => $timeout_limit,
                'currency' => $currency,
                'test_mode' => $test_mode
            );
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, "https://www.paytr.com/odeme/api/get-token");
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post_vals);
            curl_setopt($ch, CURLOPT_FRESH_CONNECT, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 20);


            $result = @curl_exec($ch);

            if (curl_errno($ch)) {
                die("PAYTR IFRAME connection error. err:" . curl_error($ch));
            }

            curl_close($ch);

            $result = json_decode($result, 1);

            if ($result['status'] == 'success') {
                $token = $result['token'];
            } else {
                return redirect()->back()->with('error', $result['reason']);
            }
            return view('payment.pay_tr', compact('token'));
        } catch (\Throwable $e) {
            /*
             * `GAP-1189` -- THE CREDENTIALS THIS HANDLER IS HOLDING.
             *
             * `$paytr_merchant_key` and `$paytr_salt_key` are the store's PayTR secrets and
             * `$paytr_merchant_id` its identifier at the provider; all three are read before the
             * `try` and so are in scope however this method fails. `$paytr_token` is the base64
             * HMAC computed FROM the first two and posted as a field, so it is a credential for
             * this one transaction -- `?? ''` because the throw can happen before it is assigned,
             * and an empty string is dropped by the funnel rather than blanking the message.
             */
            return \App\Services\PaymentFailure::redirectBack($e, 'processPayTr', [$paytr_merchant_key, $paytr_salt_key, $paytr_merchant_id, $paytr_token ?? '']);
        }

    }

    private function processYookassa($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);

        $yookassa_shop_id_key = \App\Models\Utility::GetValueByName('yookassa_shop_id_key', $store->id);
        $yookassa_secret_key = \App\Models\Utility::GetValueByName('yookassa_secret_key', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        $orderID = $request->customer_id . date('YmdHis');
        $cartlist_final_price = $request->cartlist_final_price;
        try {
            if (is_int((int) $yookassa_shop_id_key)) {
                $client = new YooKassaClient();
                $client->setAuth((int) $yookassa_shop_id_key, $yookassa_secret_key);
                $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
                $payment = $client->createPayment(
                    array(
                        'amount' => array(
                            'value' => $cartlist_final_price,
                            'currency' => !empty($CURRENCY_NAME) ? $CURRENCY_NAME : 'USD',
                        ),
                        'confirmation' => array(
                            'type' => 'redirect',
                            'return_url' => route('store.payment.status', $slug),
                        ),

                        'capture' => true,
                        'description' => 'Заказ №1',
                    ),
                    uniqid('', true)
                );


                $type = 'Subscription';

                Session::put('payment_id', $payment['id']);
                if (is_array($request)) {
                    // Convert the array to an Illuminate\Http\Request object
                    $request = Request::create('/', 'POST', $request);
                }
                $requestData = $request->except('attachment','payment_receipt');
                Session::put('request_data', $requestData);
                if (module_is_active('CheckoutAttachment')) {
                    \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
                }
                if ($payment['confirmation']['confirmation_url'] != null) {
                    return $payment['confirmation']['confirmation_url'];
                } else {
                    return redirect()->route('checkout', $slug)->with('error', __('Something went wrong, Please try again'));
                }
            } else {
                return redirect()->back()->with('error', 'Please Enter  Valid Shop Id Key');
            }

        } catch (\Exception $e) {
            return redirect()->back()->with('error', __('Incorrect currency of payment.'));
        }

    }

    private function processXendit($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);

        

        $xendit_api = \App\Models\Utility::GetValueByName('Xendit_api_key', $store->id);
        $Xendit_token_key = \App\Models\Utility::GetValueByName('Xendit_token_key', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        $orderID = $request->customer_id . date('YmdHis');
        $cartlist_final_price = $request->cartlist_final_price;
        Xendit::setApiKey($xendit_api);

        $params = [
            'external_id' => $orderID,
            'description' => 'Payment for order ' . $orderID,
            'amount' => $cartlist_final_price,
            'callback_url' => route('store.payment.status', $slug),
            'success_redirect_url' => route('store.payment.status', [$slug, 'request_data' => $request->all()]),
            /* P4-F142. Separable from `success_redirect_url` above, and unmarked -- same defect,
               same fix. Xendit gives distinct success and failure URLs, so marking this one
               cannot affect a paid invoice. */
            'failure_redirect_url' => route('store.payment.status', [$slug, '&return_type=cancel&payment_processor=xendit']),
        ];
        $invoice = Invoice::create($params);
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        Session()->put('invoice', $invoice);

        /*
         * `P04-P6-05` -- THE SAME IDENTIFIER, CARRIED WHERE A REFUND CAN READ IT.
         *
         * The line above has always run, and `$invoice['id']` is Xendit's own invoice id, minted in
         * the server-to-server `Invoice::create()` a few lines up. What it lacks is a reader on the
         * storefront return: the only reader of that key is
         * `XenditPaymentController::planGetXenditStatus()`, the PLAN purchase path. So the blocking
         * half of `RefundDriverRegistry`'s axis B was not a missing identifier here -- it was this
         * one, persisted and unread, which is Mollie's shape exactly.
         *
         * A SEPARATE KEY AND NOT A REUSE OF THAT ONE. `App\Services\Payments\Refunds\CaptureHandoff`
         * forgets its record on every return whatever the verdict, which would delete a value the
         * plan path expects to find -- and NOTHING forgets `invoice` today (`GAP-440` measured that
         * and called it the longest-lived of the three). The handoff record also carries the store
         * and the checkout nonce, which the bare array does not.
         * {@see \App\Services\Payments\Refunds\XenditCaptureHandoff} has the whole measurement,
         * including the `GAP-449` defect the shared key really did carry.
         *
         * IT CANNOT AFFECT THIS CHARGE: the call is total, writes one session key, and sits after
         * the invoice has been created at Xendit, so nothing here can stop the shopper reaching the
         * url this method returns.
         */
        app(\App\Services\Payments\Refunds\XenditCaptureHandoff::class)->remember(
            is_array($invoice) ? ($invoice['id'] ?? null) : null,
            $store->id ?? null,
            $request->input(self::CHECKOUT_NONCE_KEY)
        );

        return $invoice['invoice_url'];
    }

    private function processMidtrans($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);

        

        $midtrans_secret_key = \App\Models\Utility::GetValueByName('midtrans_secret_key', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        $orderID = $request->customer_id . date('YmdHis');
        $cartlist_final_price = $request->cartlist_final_price;
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
        try {
            \Midtrans\Config::$serverKey = $midtrans_secret_key;
            \Midtrans\Config::$isProduction = false;
            \Midtrans\Config::$isSanitized = true;
            \Midtrans\Config::$is3ds = true;

            $params = array(
                'transaction_details' => array(
                    'order_id' => $orderID,
                    'gross_amount' => ceil($cartlist_final_price),
                ),
                'customer_details' => array(
                    'first_name' => $other_info['firstname'],
                    'last_name' => $other_info['lastname'],
                    'email' => $other_info['email'],
                    'phone' => '8787878787',
                ),
            );
            $snapToken = \Midtrans\Snap::getSnapToken($params);

            /*
             * `P04-P6-05` -- KEEP THE ORDER ID MIDTRANS ACCEPTS AS A REFUND REFERENCE, so a refund
             * of this order has something to name.
             *
             * `$orderID` is the value this server mints and sends Midtrans as
             * `transaction_details.order_id`, and `Midtrans\Transaction::refund()` documents its id
             * as "Order ID or transaction ID". It was used to build this checkout and then dropped;
             * remembering it is the whole of what axis B needs for this rail -- nothing is caught
             * from a provider. The bind happens at the storefront return (`getProductStatus`), where
             * `App\Services\Payments\Refunds\CaptureHandoffRegistry` offers the order to every
             * handoff; see `App\Services\Payments\Refunds\MidtransCaptureHandoff` for why the server
             * session and not the return URL, and why its three agreements still matter for a
             * reference that is partly caller-derived.
             *
             * IT CANNOT AFFECT THIS CHARGE: the call is total, writes one session key, and sits
             * after the Snap token has been created, so nothing here can stop the shopper reaching
             * the payment page this method returns.
             */
            app(\App\Services\Payments\Refunds\MidtransCaptureHandoff::class)->remember(
                $orderID,
                $store->id ?? null,
                is_array($request)
                    ? ($request[self::CHECKOUT_NONCE_KEY] ?? null)
                    : $request->input(self::CHECKOUT_NONCE_KEY)
            );
            if (is_array($request)) {
                // Convert the array to an Illuminate\Http\Request object
                $request = Request::create('/', 'POST', $request);
            }
            $requestData = $request->except('attachment','payment_receipt');
            Session::put('request_data', $requestData);
            if (module_is_active('CheckoutAttachment')) {
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
            }
            $data = [
                'snap_token' => $snapToken,
                // P1-SEC-17 F2: the SERVER key is no longer handed to the view. It was printed as
                // `data-client-key` and, through route($fallback_url, $data), into the form action URL.
                'order_id' => $orderID,
                'slug' => $slug,
                'amount' => $cartlist_final_price,
                'fallback_url' => 'store.payment.status',
                $slug
            ];
            return view('midtras.order_payment', compact('data'));
        } catch (\Exception $e) {
            /*
             * `GAP-1189` -- THE CREDENTIAL THIS HANDLER IS HOLDING, and a stated residual beside
             * it, because a silent one is worse than an open one.
             *
             * `$midtrans_secret_key` is assigned to `\Midtrans\Config::$serverKey` above and is
             * the whole of this rail's credential, so it is passed and removed by equality.
             *
             * WHAT THAT DOES NOT REACH: `\Midtrans\ApiRequestor::remoteCall()` throws a plain
             * `\Exception` whose MESSAGE embeds the provider's response body as prose --
             * `'Midtrans API is returning API error. HTTP status code: ' . $code . ' API response:
             * ' . $result` -- at BOTH of its reachable arms, the `status_code >= 401` one and the
             * `$httpCode >= 400` one. There is no PSR-7 response object on it, so the funnel's
             * structural path cannot see the body and only a pattern over that vendored sentence
             * could find it. A pattern would fail SILENTLY on an SDK upgrade, which is the hazard
             * `GAP-402` bounded, so it is REPORTED for an owner decision rather than guessed at
             * here. The body Midtrans returns to a Snap token request is its own field-validation
             * report on the `$params` this method sent, which includes the shopper's name and
             * email.
             *
             * TWO ARMS AND NOT THREE, WHICH IS A CORRECTION TO THIS COMMENT'S OWN FIRST FORM. The
             * SDK has a third body-carrying throw, `'API Request Error unable to json_decode API
             * response: ' . $result . ' | Request url: ' . $url`, and it is NOT reachable: it sits
             * in a `catch (Exception)` around `json_decode($result)`, which returns `null` rather
             * than throwing unless `JSON_THROW_ON_ERROR` is passed, and it is not. Counting it
             * would have overstated the residual by one site -- and it is the only one of the
             * three that also carries the request URL.
             */
            return \App\Services\PaymentFailure::redirectBack($e, 'processMidtrans', [$midtrans_secret_key]);
        }
    }

    public function getProductStatus($request, $slug, $response)
    {
        $requests_data = $request->all();

        if($requests_data['payment_type'] && $requests_data['payment_type'] == "bank_transfer"){
            $validator = \Illuminate\Support\Facades\Validator::make($requests_data, [
                'payment_receipt' => 'required|image',
            ]);
            if ($validator->fails()) {
                return redirect()->back()->with('error',__('The payment receipt field is required.'));
            }

            if ($requests_data['payment_receipt']) {
                $dir = 'uploads/receipt';
                if($requests_data['payment_receipt']) {
                    // P1-SEC-73. The stored name is PlatformUploadPolicy::receiptName(): the client's name reduced to plain characters, the time, a random
                    // part, and the extension LAST. It was `<client name>_<time>` -- `icon.png_1783941141` -- which no server maps to an image type, whose
                    // inner extensions survived, and which two shoppers in one second shared (the folder is one for every store). This door needs no
                    // account, and the six-argument call below used to run no validator at all: it runs the policy now, with the types this door's own gate
                    // (`required|image`) admits MINUS SVG -- a receipt is a raster image, and a shopper's SVG is script on the store's origin that the
                    // merchant opens from a link.
                    $receiptFile = $requests_data['payment_receipt'];
                    $fileName = \App\Services\PlatformUploadPolicy::receiptName($receiptFile);
                    $path = Utility::upload_file($requests_data, 'payment_receipt', $fileName, $dir, \App\Services\PlatformUploadPolicy::imageRules(['bmp']), $receiptFile);
                }
                if ($path['flag'] == 1) {
                    $payment_receipt = $path['url'];
                } else {
                    return redirect()->back()->with('error', __($path['msg']));
                }
            }
        }
        
        $slug = !empty($requests_data['slug']) ? $requests_data['slug'] : '';
        $store = getStore($slug);
        // Session::forget('request_data');
        $customer_id = $requests_data['customer_id'];

        if (!empty($requests_data['method_id'])) {

            $request['method_id'] = $requests_data['method_id'];
        }
        /*
         * P4-F014 / P4-F024. THE STORE'S OWN OWNER, not `User::where('type','admin')->first()`
         * -- which is the first merchant in the shared database, by lowest id, and was cached
         * under one global key for an hour. One arbitrary tenant's plan decided whether every
         * other tenant's orders carry a delivery charge, while the shopper was QUOTED from the
         * right plan (CartController::cart_list_sidebar:38-40,
         * PaymentController::processOrder:1845-1846) -- a divergence inside one request.
         * The predicate's TEXT is unchanged but its MEANING is not -- see the plan note below. See App\Support\Commerce\StorePlan.
         */
        $user = \App\Support\Commerce\StorePlan::ownerOf($store);
        // `$plan` is assigned only inside the owner's `type == 'admin'` test, so it must start null and
        // shipping is read through `$planShippingMethod` (no plan => 'off', the rule `processOrder` and
        // `processShipping` already apply). Without this a store whose owner has no resolvable plan dies
        // here. Held by Tests\Feature\Commerce\ReturnHandlerPlanInitialiserTest (LANDED).
        $plan = null;
        if ($user && $user->type == 'admin') {
            $plan = Plan::find($user->plan_id);
        }
        $planShippingMethod = $plan->shipping_method ?? 'off';
        if (module_is_active('PartialPayments')) {
            if ($plan && strpos($plan->modules, 'PartialPayments') !== false && \Auth::guard('customers')->user()) {
                /*
                 * `&&`, WHERE IT USED TO SAY `||` -- and `isset()` alone is true for ANY value of a
                 * caller-supplied key, so posting `partial_payment_type=x` on an ORDINARY checkout
                 * diverted the gateway return into the settle-a-balance branch. That branch answers
                 * redirect()->back() without writing an order, and its first statement is
                 * `OrderPartialPayments::find($requests_data['partial_payment_id'])`, which is
                 * find(NULL) when the state holds no such key -- a fatal on the next line. Either
                 * way the shopper is charged and no order row exists. P1-ORD-02 criterion 2.
                 *
                 * AND THE PREDICATE READS THE STORED STATE, not the live request. `Request::merge()` only
                 * overwrites keys the state HOLDS (GuardsGatewayReturn:174-176), so an ordinary checkout's
                 * state -- which carries no `partial_payment_type` -- let a posted one survive the merge and
                 * divert the return. By then the replay claim is consumed and the state forgotten, so the
                 * shopper's payment stands with no order and no retry.
                 *
                 * AND THE ROW IS CHECKED BEFORE IT IS FLIPPED. ManagePartialPayment() is three
                 * statements of vendored code with no store_id and no customer_id predicate, on a
                 * model that is in no scoped_models entry -- so without this, a signed-in shopper
                 * could mark ANY tenant's pending balance paid by naming its id. The initiation path
                 * validates the same row (prepareFinalRequestData), and this is the half that holds
                 * when the store has `enable_partial_payment` off, where that limb never runs.
                 *
                 * WHAT THIS GUARD DOES NOT ANSWER, stated so the next reader is not misled: it proves the
                 * balance is THIS customer's and still owed. It does NOT prove it was PAID. Pre-existing,
                 * not closed here, and recorded in
                 * docs/security/P01-ORD-02-PARTIAL-PAYMENT-TOTAL-SOURCE.md section 5.
                 */
                if (($requests_data['partial_payment_type'] ?? null) === 'pending_payment') {
                    /* `GAP-407`: the row is KEPT, not discarded. It is the server's own statement of
                       which balance and which store this payment settles, and
                       reconcileCaptureAgainstSettledBalance() compares its store against the capture
                       claim's rather than assuming they agree. */
                    $pendingBalance = $this->pendingPartialPaymentRow(
                        $requests_data['partial_payment_id'] ?? null,
                        $store->id ?? null,
                        \Auth::guard('customers')->id()
                    );

                    if ($pendingBalance === null) {
                        \Illuminate\Support\Facades\Log::warning('Pending partial payment refused: the balance named does not belong to this customer.', [
                            'store_id' => $store->id ?? null,
                            'customer_id' => \Auth::guard('customers')->id(),
                            'partial_payment_id' => $requests_data['partial_payment_id'] ?? null,
                        ]);

                        return redirect()->back()->with('error', __('This payment could not be verified.'));
                    }

                    $return = \Workdo\PartialPayments\app\Models\PartialPayments::ManagePartialPayment($requests_data, $slug);
                    if ($return['status'] == 'success') {
                        /*
                         * `GAP-407` / `J67`. THIS BRANCH WRITES NO ORDER, so OrderObserver::created() never
                         * fires and nothing binds the capture claimed above it -- which left one permanent,
                         * unclearable row in the merchant's review queue per online part payment. The
                         * capture is reconciled HERE instead, as having settled a balance on an order that
                         * already existed: order_id stays NULL, so the record still says no order came of
                         * it. ON SUCCESS ONLY -- a refused settlement must stay in the queue, because then
                         * money may have arrived with nothing recorded against it, which is what the queue
                         * is for. See ResolvesPendingPartialPayment::reconcileCaptureAgainstSettledBalance().
                         */
                        $this->reconcileCaptureAgainstSettledBalance($pendingBalance);

                        return redirect()->back()->with('success', __($return['message']));
                    }
                }
            }
        }
        /*
         * `P4-F064` — THE GUEST PER-USER COUPON CAP CRASHED THIS WRITER IN BOTH DIRECTIONS, AND
         * COULD THEREFORE NEVER ACTUALLY REFUSE ANYTHING.
         * =========================================================================================
         *
         * This block enforces `coupon_limit_user` for a guest, who has no principal to count uses
         * on. It read:
         *
         *     $coupon = Coupon::where('id', $request->coupon_info['coupon_id'])
         *         ->where('store_id', $store->id)->first();
         *     $coupon_email = $coupon->PerUsesCouponCount();
         *     ...
         *     return $this->error(['message' => __('This coupon has expired.')]);
         *
         * **CRASH 1 — THE EMPTY ARRAY.** `coupon_info` is NOT the caller's here:
         * `PaymentController::processCoupon()` discards the posted one and substitutes the server's
         * resolution (`P1-ORD-02` criterion 2), and its REFUSAL arm returns `'coupon_info' => []`
         * precisely so the caller's array cannot survive a declined coupon. `processOrder()` merges
         * that, and `$request->coupon_code` is still the code the shopper typed — so this block ran
         * with a non-null code and an EMPTY `coupon_info`, and `[]['coupon_id']` is
         * `Undefined array key`, which Laravel raises as an `ErrorException`. Measured: **HTTP 500,
         * no order, basket intact**, for a guest typing a code the store does not have, an expired
         * one, or one whose `minimum_spend` they do not meet. `Coupon::where('id', null)` then
         * resolves nothing and `PerUsesCouponCount()` is a call on null a line later.
         *
         * **CRASH 2 — THE REFUSAL ITSELF.** `$this->error()` returns a `JsonResponse`, and the
         * `cod`/`bank_transfer` arm of `PaymentController::processPayment()` does
         * `new RedirectResponse($response->getTargetUrl())`. Measured:
         * `BadMethodCallException: Method Illuminate\Http\JsonResponse::getTargetUrl does not
         * exist` — **so on the one path where the cap fires, the shopper got a 500 instead of the
         * message, and the cap has never been able to refuse an order as a refusal.** This one is
         * now `redirect()->back()->with('error', ...)` and the message string is unchanged, so no
         * shopper-visible text or translation moves.
         *
         * **CORRECTED BY THE INDEPENDENT REVIEW: THIS PARAGRAPH SAID "EVERY OTHER REFUSAL IN THIS
         * METHOD IS A REDIRECT", WHICH IS FALSE -- AND THE TRUE STATEMENT IS WORSE.** The review
         * found further `$this->error()` returns in this method, each handed to the
         * `cod`/`bank_transfer` arm that calls `getTargetUrl()`, i.e. the exact
         * `BadMethodCallException` fixed above; three of them sit INSIDE the stock loop and ABOVE
         * `DB::beginTransaction()`, while `restoreStockDecrements()` runs only from that
         * transaction's catch -- so lines already decremented were never given back. **Stock
         * consumed, no order, HTTP 500.** That was registered as `GAP-413` (1) rather than widened
         * into this fix.
         *
         * **`GAP-413` (1) IS NOW CLOSED, AND THE REVIEW'S OWN COUNT WAS WRONG BY ONE.** It said SIX
         * remained while its breakdown enumerated 3 + 1 + 3; re-counted with `token_get_all()`, so
         * that this very paragraph is not counted, there were **SEVEN**. Re-measured reachability,
         * which is what the fix's shape rested on:
         *
         *   * THREE ARE DEAD -- the `if ($stockFailure = $this->decrementStockOrFail(..., false))`
         *     sites. Every return path of that method answers `null` while `$rejectOnShortfall` is
         *     false, DRIVEN against a product at zero stock rather than read off the source. They
         *     therefore get NO give-back added: the service makes it itself before answering a
         *     payload, and a second one would return the same units twice.
         *   * TWO ARE REACHABLE ONLY BY A RACE, not by a stale basket as the sentence above implied.
         *     Both cart readers DROP a line whose product or variant row is gone
         *     (`Cart::cart_list_cookie()`, `ApiController::cart_list()`), and `foreignBasketLines()`
         *     refuses a variant belonging to another product above the loop -- so the two
         *     `'Product not found .'` exits need the row to vanish BETWEEN the priced basket and
         *     this loop, which is a merchant deleting a product while a shopper checks out.
         *   * TWO ARE EFFECTIVELY UNREACHABLE: `'Please fill proper product json field .'` needs a
         *     priced line with `product_id` 0 or empty, which both readers drop for the same reason;
         *     and `'Somthing went wrong.'` sits after `DB::commit()`, whose catch rethrows.
         *
         * All seven now answer `redirect()->back()->with('error', ...)` with their message strings
         * byte-for-byte unchanged, and the three in-loop exits that the service has NOT already
         * compensated give the basket's earlier decrements back first.
         * `Tests\Feature\Commerce\Gap413StockLoopRefusalTest` drives the window end to end -- 500
         * and a unit gone before, 302 with the message and the shelf restored after -- and ratchets
         * both halves on this method's comment-stripped body.
         *
         * **THE COUPON IS RESOLVED FROM THE CODE, WHICH IS WHAT THE RULE IS ABOUT.**
         * `Coupon::findByExactCode()` is the resolver `apply_coupon()` itself uses — store-scoped,
         * exact match, and portable (`P01-SEC-14 C4`: a `BINARY` comparison was MySQL-only and
         * returned 500 on SQLite). Keying the cap on the code rather than on a parallel id means
         * the cap and the discount cannot disagree about which coupon is in play, and the block no
         * longer depends on a key whose emptiness is a legitimate server answer.
         *
         * **NO COUPON MEANS NO CAP, DELIBERATELY.** A code that resolves to nothing in this store
         * skips the block: there is no per-user limit to enforce on a coupon that does not exist,
         * `processCoupon()` has already decided not to discount it, and the shopper pays full price
         * and gets their order. Refusing the checkout there would be a new business rule.
         *
         * **THE E-MAIL COMPARISON IS NOW CASE-INSENSITIVE AND TRIMMED, matching the signed-in arm.**
         * `Coupon::usesByCustomer()` already normalises both sides; this arm compared raw strings, so
         * `A@b.test` and `a@b.test` were different shoppers to the guest cap and the same shopper to
         * the signed-in one. That asymmetry IS the evasion, and the remedy is to make the two arms
         * agree rather than to invent a third rule.
         */
        if (!auth('customers')->user()) {
            if ($request->coupon_code != null) {
                $coupon = Coupon::findByExactCode(
                    trim((string) $request->coupon_code),
                    fn ($query) => $query->where('store_id', $store->id)
                );

                if ($coupon !== null && !empty($coupon->coupon_limit_user)) {
                    /* `billing_info` arrives as an array from the storefront form and as a JSON
                       string from some callers; `handleCustomerRegistration()` normalises the same
                       way. A missing e-mail counts as no prior use rather than crashing. */
                    $billing = is_string($request->billing_info)
                        ? (array) json_decode($request->billing_info, true)
                        : (array) $request->billing_info;
                    $buyerEmail = strtolower(trim((string) ($billing['email'] ?? '')));

                    $i = 0;
                    if ($buyerEmail !== '') {
                        foreach ($coupon->PerUsesCouponCount() as $used) {
                            if (strtolower(trim((string) $used)) === $buyerEmail) {
                                $i++;
                            }
                        }
                    }

                    if ($i >= $coupon->coupon_limit_user) {
                        return redirect()->back()->with('error', __('This coupon has expired.'));
                    }
                }
            }
        }
        /*
         * `P04-P2-02`, SECOND SLICE -- **OBSERVE, BECAUSE THIS HANDLER'S RULE IS "REFUSE THE DISCOUNT, NOT
         * THE ORDER", AND AN EXISTING TEST SAYS SO.**
         *
         * This site was classified PRE-capture and given a refusal, which was right about safety and wrong
         * about the action. `WebCheckoutCouponRedemptionTest::
         * test_a_one_per_shopper_coupon_cannot_be_used_twice_through_the_web_checkout` states the rule in
         * its own premise: the second checkout *"wrote an order too -- this case is about the DISCOUNT being
         * refused, not the order"*, with `orders.coupon_price` 0. A refusal here turned that into no order
         * at all and the test went red, which is the kinder rule being broken by a stricter guard -- the
         * exact hazard `CouponRedemptionGuard`'s own header warns about in the other direction.
         *
         * So the verdict is RECORDED and not acted on, which still buys the three things the comparison
         * above does not do: the TOTAL cap (compared nowhere on this path), a signed-in shopper's cap (the
         * wrapper above is guest-only), and a normalised e-mail. The discount itself is dropped downstream,
         * where it already was.
         */
        if (!empty($store) && $request->coupon_code != null) {
            app(\App\Services\CouponRedemptionGuard::class)->observe(
                $store,
                is_scalar($request->coupon_code) ? trim((string) $request->coupon_code) : null,
                auth('customers')->id(),
                is_array($request->billing_info) ? ($request->billing_info['email'] ?? null) : null,
                null,
                'PaymentService::getProductStatus'
            );
        }
        if (!auth('customers')->user()) {
            $rules = [
                'billing_info' => 'required',
                'payment_type' => 'required',
                // 'delivery_id' => 'required',
            ];
        } else {
            $rules = [
                'customer_id' => 'required',
                'billing_info' => 'required',
                'payment_type' => 'required',
                //'delivery_id' => 'required',
            ];
        }


        $validator = \Validator::make($requests_data, $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            Utility::error([
                'message' => $messages->first()
            ]);
        }

        $cartlist_final_price = 0;
        $final_price = 0;
        $tax_price = 0;
        // cart list api call


        $cartlist_final_price = !empty($response['final_price']) ? $response['final_price'] : 0;
        $product_price = !empty($response['total_final_price']) ? $response['total_final_price'] : 0;
        $final_price = $response['total_final_price'];
        $total_sub_price = $response['total_sub_price'];
        // SERVER-DERIVED tax. This used to prefer `$requests_data['tax_price']`,
        // i.e. the value the customer posted, and only fall back to the cart's
        // own figure — so the tax component of the charged total was client
        // controlled. $response is the server-built cart payload.
        $tax_price = $this->taxResolver()->resolve(is_array($response) ? $response : []);
        $this->taxResolver()->recordClientSuppliedTax(
            $requests_data['tax_price'] ?? null,
            $tax_price,
            __METHOD__
        );
        $billing = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
        $products = $response['product_list'];

        /*
         * THIS BASKET MUST BELONG TO THE STORE THIS ORDER IS BEING WRITTEN INTO.
         * P01-COMMERCE-SEC-03 FOLLOW-UP. This is the `cod` and `bank_transfer` order writer and
         * it had no ownership check of any kind: its product lookup is
         * `Product::where('id', $product_id)->first()` (no store predicate), its variant lookup
         * is built from the caller's own two values, and its plain-product arm decrements
         * `Product::find($product_id)`. A cart line naming another merchant's product moved that
         * merchant's `products.product_stock` and wrote the order here.
         *
         * `$store` IS THE ONE THIS METHOD WILL ACTUALLY WRITE WITH -- resolved at the top of this
         * method from the request's own `slug`, not from the route. PaymentController::processOrder
         * now pins that `slug` to the route's store before calling, and this check is what makes
         * the pin self-enforcing: if the pin were ever removed, a basket from store A arriving
         * with `slug` for store B is refused HERE, because the products would not belong to the
         * store named. That is why this is not redundant with the caller's copy.
         *
         * The refusal is written out rather than delegated to
         * GuardsGatewayReturn::gatewayReturnForeignProductRefusal() because that message tells
         * the shopper their payment has not been applied to an order -- on a cash-on-delivery or
         * bank-transfer checkout nothing has been charged, so it would be false.
         */
        if ($this->basketHasForeignProduct($products, $store)) {
            Log::warning('cod/bank_transfer order writer refused: basket names a product from another store', [
                'store_id' => $store->id ?? null,
                'customer_id' => $customer_id ?: null,
                'payment_type' => $requests_data['payment_type'] ?? null,
            ]);

            return redirect()->back()->with('error', __('Your cart contains an item this store does not sell.'));
        }

        /*
         * AND NO LINE QUANTITY IS ABSURD -- the same correction, measured on this writer too.
         * `PaymentController::processOrder` refuses `qty <= 0` before dispatching here, which is a
         * FLOOR and not a CEILING: a line of 2147483647 drove a 50-unit product to
         * -2147483597 and wrote an order for 21474836470.0 marked 'Paid', HTTP 302, no error.
         * GuardsGatewayReturn::MAX_SANE_LINE_QUANTITY existed and was wired into none of the three
         * cash-on-delivery writers. The message matches the one processOrder already uses for the
         * floor, so nothing new reaches the shopper.
         */
        if ($this->basketHasUnusableQuantity($products)) {
            Log::warning('cod/bank_transfer order writer refused: basket holds an unusable quantity', [
                'store_id' => $store->id ?? null,
                'customer_id' => $customer_id ?: null,
            ]);

            return redirect()->back()->with('error', __('Your cart contains an invalid quantity.'));
        }

        $coupon_price = 0;
        // coupon api call
        if (!empty($requests_data['coupon_code'])) {
            if (isset($requests_data['coupon_info']) && $requests_data['coupon_info']) {
                $coupon_price = $requests_data['coupon_info']['coupon_discount_amount'] ?? 0;
                /* `GAP-1401` / `P01-C2`: AND THE FIGURE THE SERVER'S OWN CART APPLIED, which is NOT the
                   line above. `$coupon_price` here is `coupon_info.coupon_discount_amount` -- request-
                   writable (`GAP-413`) and, on a percentage coupon, the configured RATE: 10.00 beside
                   22.00 really taken off. This column lowers a refund-withholding cap, so it reads
                   `total_coupon_price` off the payload THIS handler was handed, which the server built
                   and which is the figure the charge reflects -- AppliedCouponDiscount::fromServerCart().
                   This branch is the live web route: processOrder() merges a `coupon_info` in before we
                   are called, so the `else` below -- which has its own apply_coupon() answer -- is not
                   reached there, and these two columns were NULL and 0.00 on every cod order. */
                $ssAppliedCouponDiscount = \App\Support\Commerce\AppliedCouponDiscount::fromServerCart($response);
                /* And the total the coupon LEFT TO PAY, by the SAME definition the `else` branch gets from
                   `apply_coupon()`: that method's `final_price` is
                   `SetNumber($cart->final_price - $cart->total_coupon_price)`, written identically in both of
                   its arms (Api\ApiController::apply_coupon()), over the same cart payload this handler holds.
                   Derived here rather than copied as a figure: the first draft of this line recorded the
                   cart's raw `final_price` on the belief the two were "measured identical", and
                   CodAppliedCouponDiscountCoverageTest refused it -- 220.00 against a real 198.00, i.e. the
                   coupon's own 22.00, which is the one quantity the column is about. */
                $ssCouponFinalAmount = $ssAppliedCouponDiscount !== null
                    && isset($response['final_price']) && is_numeric($response['final_price'])
                        ? max(0.0, (float) $response['final_price'] - $ssAppliedCouponDiscount)
                        : null;
            } else {
                $coupon_data = $requests_data['coupon_code'];
                $apply_coupon = [
                    'coupon_code' => $coupon_data,
                    'sub_total' => $product_price,
                    'slug' => $requests_data['slug']

                ];
                $request->merge($apply_coupon);

                $couponss = new ApiController();
                $apply_coupon_response = $couponss->apply_coupon($request, $slug);
                $apply_coupon = (array) $apply_coupon_response->getData()->data;
                $order_array['coupon']['message'] = $apply_coupon['message'];
                $order_array['coupon']['status'] = false;
                if (!empty($apply_coupon['final_price'])) {
                    $cartlist_final_price = $apply_coupon['final_price'];
                    $coupon_price = $apply_coupon['amount'];
                    /* `GAP-1401` / `P01-C2`: the SERVER's own figure for what the coupon took off, from this
                       handler's own `apply_coupon()` call, carried to the `order_coupon_details` writer below.
                       A SEPARATE VARIABLE rather than `$coupon_price`, because that one is also assigned
                       from `$requests_data['coupon_info']` on two of these handlers and a refund ceiling must
                       not read a figure a caller can post. */
                    $ssAppliedCouponDiscount = (float) $apply_coupon['amount'];
                    /* `P01-C2`: and the total the coupon LEFT TO PAY, from the same answer, for the writer
                       below -- `coupon_final_amount` was written from a cart key this path does not set, so
                       it was 0.00 on every web order and the order screen's "price" row read zero. Guarded
                       identically to the figure above, for the same reason. */
                    $ssCouponFinalAmount = (float) $apply_coupon['final_price'];
                    $order_array['coupon']['status'] = true;
                }
            }
        } elseif (!empty($requests_data['cartlist']['coupon_code'])) {
            /* `P4-F064`. `cartlist` CAN CARRY A `coupon_code` AND NO `coupon_info`, and the read was
               unguarded. `PaymentController::processCoupon()`'s refusal arm returns
               `'coupon_info' => []` (`P1-ORD-02` criterion 2) and the cart payload keeps the code
               the shopper typed, so a DECLINED coupon reaches here with the key absent or empty:
               `Undefined array key "coupon_info"`, raised as an `ErrorException`. The guard below
               makes an absent key mean the same as an empty one, which is the branch already
               written for it. */
            $coupon_info = $requests_data['cartlist']['coupon_info'] ?? null;
            $coupon_info = is_object($coupon_info) ? (array) $coupon_info : $coupon_info;
            if (isset($coupon_info) && $coupon_info) {
                $coupon_price = ($coupon_info['coupon_final_amount'] ?? 0);
            } else {
                $coupon_data = $requests_data['cartlist']['coupon_code'];
                $apply_coupon = [
                    'coupon_code' => $coupon_data,
                    'sub_total' => $product_price,
                    'slug' => $requests_data['slug']

                ];
                $request->merge($apply_coupon);

                $couponss = new ApiController();
                $apply_coupon_response = $couponss->apply_coupon($request, $slug);
                $apply_coupon = (array) $apply_coupon_response->getData()->data;
                $order_array['coupon']['message'] = $apply_coupon['message'];
                $order_array['coupon']['status'] = false;
                if (!empty($apply_coupon['final_price'])) {
                    $cartlist_final_price = $apply_coupon['final_price'];
                    $coupon_price = $apply_coupon['amount'];
                    /* `GAP-1401` / `P01-C2`: the SERVER's own figure for what the coupon took off, from this
                       handler's own `apply_coupon()` call, carried to the `order_coupon_details` writer below.
                       A SEPARATE VARIABLE rather than `$coupon_price`, because that one is also assigned
                       from `$requests_data['coupon_info']` on two of these handlers and a refund ceiling must
                       not read a figure a caller can post. */
                    $ssAppliedCouponDiscount = (float) $apply_coupon['amount'];
                    /* `P01-C2`: and the total the coupon LEFT TO PAY, from the same answer, for the writer
                       below -- `coupon_final_amount` was written from a cart key this path does not set, so
                       it was 0.00 on every web order and the order screen's "price" row read zero. Guarded
                       identically to the figure above, for the same reason. */
                    $ssCouponFinalAmount = (float) $apply_coupon['final_price'];
                    $order_array['coupon']['status'] = true;
                }
            }
        }
        $delivery_price = 0;
        if ($planShippingMethod == 'on') {
            // The client short-circuit that used to sit here
            // (`if (isset($requests_data['shipping_final_price'])) $delivery_price = ...`)
            // is DELETED: it let the posted shipping price become the charged
            // shipping price. Control now always falls through to the server
            // computation below.
            if (!empty($request->method_id)) {
                $del_charge = new CartController();
                $delivery_charge = $del_charge->get_shipping_method($request, $slug);
                $content = $delivery_charge->getContent();

                $data = json_decode($content, true);
                $delivery_price = $data['total_final_price'];
                // SERVER-DERIVED tax; previously preferred the posted value.
                // Note the old fallback read `$content['final_tax_price']` from
                // the raw JSON STRING rather than from the decoded $data, so it
                // could never fire.
                $tax_price = $this->taxResolver()->resolve(
                    is_array($response) ? $response : [],
                    is_array($data) ? $data : null
                );
            }
            // else {
            //     return $this->error(['message' => 'Shipping Method not found']);
            // }

            if (isset($requests_data['shipping_final_price'])
                && !OrderTotalReconciler::amountsMatch(
                    (string) $requests_data['shipping_final_price'],
                    (string) $delivery_price
                )
            ) {
                Log::warning('Checkout: client-supplied shipping_final_price discarded (server value used)', [
                    'site' => __METHOD__,
                    'client_shipping_final_price' => (string) $requests_data['shipping_final_price'],
                    'server_shipping_final_price' => (string) $delivery_price,
                ]);
            }
        } else {
            if (!empty($tax_price)) {
                $tax_price = $tax_price;
            } else {
                $tax_price = 0;
            }
        }

        $settings = Setting::where('store_id', $store->id)->pluck('value', 'name')->toArray();

        /*
         * `GAP-387` / `GAP-388` -- THE ONE READING OF THIS STORE'S STOCK-NOTIFICATION SETTINGS.
         *
         * This pluck merges no defaults (a raw `Setting::where()`, not `Utility::Setting()`), and
         * the stock loop below used to answer two questions out of the array by hand, in this
         * file's own spelling. Both are now the accessor's, for a measured reason each.
         *
         *   - THE NOTIFICATION SET. `GAP-380` gave the hand-rolled decode a `?? '[]'`, which
         *     answers ABSENCE and not SHAPE. A merchant who stored a bare scalar through the Stock
         *     settings panel has a row that IS present, the decode hands back a string rather than
         *     an array, and `in_array()` raises a **TypeError** -- an `Error`, not an `Exception`,
         *     so no `catch` on this path catches it. Measured end state: HTTP 500, no order, the
         *     unit gone from `product_stock`, the basket intact -- `GAP-380`'s exactly, inside
         *     `GAP-386`'s uncompensated window. `wants()` reads an unusable shape as the
         *     platform's own declared empty set instead, and rewrites nobody's stored row.
         *
         *   - THE OUT-OF-STOCK THRESHOLD. This writer tested the key with `isset()` while
         *     `PaymentController` and `ApiController::ordersave()` substitute the platform's
         *     declared default -- `GAP-388`, measured on a store that never saved its Stock tab:
         *     the relay rail enters the customer "Stock Status" branch and this one does not, for
         *     the same store and the same basket. `outOfStockThreshold()` IS this writer's reading,
         *     preserved exactly: `null` for an absent row, which is what `isset()` tested.
         *     **DO NOT move these call sites to `outOfStockThresholdOrPlatformDefault()`.** It
         *     would start sending a shopper an e-mail this rail has never sent, which `GAP-388` and
         *     `CLAUDE.md` §2 both reserve to the owner, and `Gap388ThresholdReadDivergenceTest`
         *     will say so rather than let it land as a refactor.
         */
        $stockSettings = \App\Support\Settings\StockNotificationSettings::fromStoreSettings($settings);

        // Order stock decrease start
        $prodduct_id_array = [];
        // Stock decrements applied in this loop, so they can be given back if
        // a later product in the same cart cannot be fulfilled and the order is
        // therefore never written. Without this, a rejected checkout would
        // silently consume the inventory of the products it got through first.
        $appliedStockChanges = [];

        // Cart lines to empty once the order has COMMITTED -- see the
        // accumulation site inside the loop below.
        $cartLinesToClear = [];
        if (!empty($products)) {

$products_weight_array = [];
            foreach ($products as $key => $product) {
                $prodduct_id_array[] = $product->product_id;

                $product_id = $product->product_id;
                $variant_id = $product->variant_id;
                $qtyy = !empty($product->qty) ? $product->qty : 0;

                $Product = Product::where('id', $product_id)->first();


$products_weight_array[] = [
    'product_id'   => $product_id,
    'variant_id'   => $variant_id,
    'qty'          => $qtyy,
    'weight'       => !empty($Product->product_weight) ? $Product->product_weight : 0,
];


                $datas = Product::find($product_id);
                if (isset($settings['stock_management']) && $settings['stock_management'] == 'on') {
                    if (!empty($product_id) && !empty($variant_id) && $product_id != 0 && $variant_id != 0) {
                        $ProductStock = ProductVariant::where('id', $variant_id)->where('product_id', $product_id)->first();
                        $variationOptions = explode(',', (string) ($ProductStock->variation_option ?? ''));   // P1-PAY-01: null-safe; a bare deref here throws ErrorException
                        $option = in_array('manage_stock', $variationOptions);
                        if (!empty($ProductStock)) {
                            if ($option == true) {
                                // ATOMIC. This was a read-modify-write (`$remain_stock = $ProductStock->stock - $qtyy; ... ->save()`),
                                // i.e. a lost update: two concurrent checkouts both wrote
                                // `stock - qty` and the second overwrote the first, so the shop
                                // oversold by the quantity it processed concurrently, and the
                                // subtraction could also drive a SIGNED stock column negative.
                                /* `GAP-413` (1)(a): A REDIRECT, BECAUSE THIS METHOD'S RETURN IS STRINGIFIED.
                                   And NO give-back in front of it, which is the half a reader is most likely
                                   to "correct": `decrementStockOrFail()` calls `restoreStockDecrements()`
                                   ITSELF before it answers a payload, so a second one here would return the
                                   same units twice. See the GAP-413 note in this method's own header. */
                                if ($stockFailure = $this->decrementStockOrFail($appliedStockChanges, 'variant', $ProductStock, $qtyy, false)) {
                                    return redirect()->back()->with('error', $stockFailure['message']);
                                }

                                if ($ProductStock->stock <= $ProductStock->low_stock_threshold) {
                                    if ($stockSettings->wants('enable_low_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_low_stock_threshold($product, $ProductStock, $settings);
                                        }

                                    }
                                }
                                if ($stockSettings->outOfStockThreshold() !== null && $ProductStock->stock <= $stockSettings->outOfStockThreshold()) {
                                    if ($stockSettings->wants('enable_out_of_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_out_of_stock($product, $ProductStock, $settings);
                                        }
                                    }
                                }
                            } else {
                                // ATOMIC. This was a read-modify-write (`$remain_stock = $datas->product_stock - $qtyy; ... ->save()`),
                                // i.e. a lost update: two concurrent checkouts both wrote
                                // `stock - qty` and the second overwrote the first, so the shop
                                // oversold by the quantity it processed concurrently, and the
                                // subtraction could also drive a SIGNED stock column negative.
                                /* `GAP-413` (1)(a). A redirect, and no give-back in front of it -- the
                                   service has already made it. Same reasoning as the variant arm above. */
                                if ($stockFailure = $this->decrementStockOrFail($appliedStockChanges, 'product', $datas, $qtyy, false)) {
                                    return redirect()->back()->with('error', $stockFailure['message']);
                                }
                                if ($datas->product_stock <= $datas->low_stock_threshold) {
                                    if ($stockSettings->wants('enable_low_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_low_stock_threshold($product, $datas, $settings);
                                        }

                                    }
                                }
                                if ($stockSettings->outOfStockThreshold() !== null && $datas->product_stock <= $stockSettings->outOfStockThreshold()) {
                                    if ($stockSettings->wants('enable_out_of_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_out_of_stock($product, $datas, $settings);
                                        }
                                    }
                                }
                                if ($stockSettings->outOfStockThreshold() !== null && $datas->product_stock <= $stockSettings->outOfStockThreshold() && $datas->stock_order_status == 'notify_customer') {
                                    //Stock Mail
                                    $order_email = $billing['email'];
                                    $owner = User::find($store->created_by);
                                    $ProductId = '';

                                    try {
                                        $dArr = [
                                            'item_variable' => $Product->id,
                                            'product_name' => $Product->name,
                                            'customer_name' => $billing['firstname'],
                                        ];

                                        // Send Email
                                        $resp = Utility::sendEmailTemplate('Stock Status', $order_email, $dArr, $owner, $store, $ProductId);
                                    } catch (\Exception $e) {
                                        $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
                                    }
                                    try {
                                        $mobile_no = $request['billing_info']['billing_user_telephone'];
                                        $customer_name = $request['billing_info']['firstname'];
                                        $msg = __("Dear,$customer_name .Hi,We are excited to inform you that the product you have been waiting for is now back in stock.Product Name: :$Product->name. ");
                                        $resp = Utility::SendMsgs('Stock Status', $mobile_no, $msg);
                                    } catch (\Exception $e) {
                                        $smtp_error = __('Invalid OAuth access token - Cannot parse access token');
                                    }
                                }
                            }
                        } else {
                            /*
                             * `GAP-413` (1). THE VARIANT ROW IS GONE, AND THE BASKET'S EARLIER LINES
                             * HAVE ALREADY BEEN TAKEN OFF THE SHELF.
                             *
                             * This loop runs ABOVE `DB::beginTransaction()`, so the give-back in that
                             * transaction's `catch` is not reached by a `return`. Before this line the
                             * refusal left every line processed before it decremented, with no order to
                             * show for it -- stock consumed, no order -- and answered `$this->error()`,
                             * a `JsonResponse` that `PaymentController::processPayment()`'s
                             * `cod`/`bank_transfer` arm hands to `getTargetUrl()`: a
                             * `BadMethodCallException`, i.e. HTTP 500 instead of this sentence.
                             *
                             * The remedy is the one seven sibling handlers already carry and
                             * `GatewayStockDecrementRoutingTest` already pins for them -- a give-back
                             * immediately before every in-loop exit. The MESSAGE IS UNCHANGED, bare
                             * literal and all: `GAP-413` repairs how this writer refuses and what it
                             * gives back, never what it says. Wrapping it in `__()` would mint a key
                             * that has to exist in both language files, which is new product text and
                             * an owner question (`CLAUDE.md` §2).
                             */
                            $this->restoreStockDecrements($appliedStockChanges);

                            return redirect()->back()->with('error', 'Product not found .');
                        }
                    } elseif (!empty($product_id) && $product_id != 0) {

                        if (!empty($Product)) {
                            // ATOMIC. This was a read-modify-write (`$remain_stock = $Product->product_stock - $qtyy; ... ->save()`),
                            // i.e. a lost update: two concurrent checkouts both wrote
                            // `stock - qty` and the second overwrote the first, so the shop
                            // oversold by the quantity it processed concurrently, and the
                            // subtraction could also drive a SIGNED stock column negative.
                            /* `GAP-413` (1)(a). A redirect, and no give-back in front of it -- the service
                               has already made it. Same reasoning as the variant arm above. */
                            if ($stockFailure = $this->decrementStockOrFail($appliedStockChanges, 'product', $Product, $qtyy, false)) {
                                return redirect()->back()->with('error', $stockFailure['message']);
                            }
                            if ($Product->product_stock <= $Product->low_stock_threshold) {
                                if ($stockSettings->wants('enable_low_stock')) {
                                    if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                        Utility::low_stock_threshold($Product, $settings);
                                    }
                                }
                            }

                            if ($stockSettings->outOfStockThreshold() !== null && $Product->product_stock <= $stockSettings->outOfStockThreshold()) {
                                if ($stockSettings->wants('enable_out_of_stock')) {
                                    if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                        Utility::out_of_stock($Product, $settings);
                                    }
                                }
                            }

                            if ($stockSettings->outOfStockThreshold() !== null && $Product->product_stock <= $stockSettings->outOfStockThreshold() && $Product->stock_order_status == 'notify_customer') {
                                //Stock Mail
                                $order_email = $billing['email'];
                                $owner = User::find($store->created_by);
                                $ProductId = '';

                                try {
                                    $dArr = [
                                        'item_variable' => $Product->id,
                                        'product_name' => $Product->name,
                                        'customer_name' => $billing['firstname'],
                                    ];

                                    // Send Email
                                    $resp = Utility::sendEmailTemplate('Stock Status', $order_email, $dArr, $owner, $store, $ProductId);
                                } catch (\Exception $e) {
                                    $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
                                }
                                try {
                                    $mobile_no = $request['billing_info']['billing_user_telephone'];
                                    $customer_name = $request['billing_info']['firstname'];
                                    $msg = __("Dear,$customer_name .Hi,We are excited to inform you that the product you have been waiting for is now back in stock.Product Name: :$Product->name. ");
                                    $resp = Utility::SendMsgs('Stock Status', $mobile_no, $msg);
                                } catch (\Exception $e) {
                                    $smtp_error = __('Invalid OAuth access token - Cannot parse access token');
                                }
                            }

                        } else {
                            /* `GAP-413` (1). The product row is gone. Give-back first, redirect second,
                               message byte-for-byte -- the reasoning is on the variant arm above. This is
                               the exit the regression test drives
                               (`Gap413StockLoopRefusalTest`): a two-line basket whose second product is
                               deleted the instant the first line's units are taken. */
                            $this->restoreStockDecrements($appliedStockChanges);

                            return redirect()->back()->with('error', 'Product not found .');
                        }
                    } else {
                        /* `GAP-413` (1). A priced line with no usable `product_id`. Measured as
                           EFFECTIVELY UNREACHABLE -- both cart readers drop a line whose
                           `Product::find()` answers null, which `product_id` 0 or empty always does --
                           and repaired anyway, because (a) is a property of the CALLER's arm: any
                           `JsonResponse` returned from this method is a 500 wherever it comes from. */
                        $this->restoreStockDecrements($appliedStockChanges);

                        return redirect()->back()->with('error', 'Please fill proper product json field .');
                    }
                }
                /*
                 * CART ROWS ARE NO LONGER DESTROYED BY A FAILED CHECKOUT.
                 *
                 * THE DEFECT. This was a `Cart::...->delete()` executed HERE,
                 * per line, inside the stock loop -- while `new Order()` does
                 * not happen until after the loop. So a failure part-way through
                 * (a product that cannot be found, a stock shortfall, a thrown
                 * exception) had already deleted the lines processed so far, and
                 * left the rest. The shopper got no order AND a half-empty cart,
                 * with no way to recover what was in it: nothing restored those
                 * rows, and the loop's own `return $this->error(...)` paths skip
                 * any cleanup.
                 *
                 * THE FIX is to defer rather than to compensate. The line's
                 * identity is remembered and the delete happens AFTER the order
                 * has committed, so the cart is emptied only once there is an
                 * order to show for it. Deferring is strictly better than
                 * restoring: nothing has to reconstruct cart state that this
                 * method no longer holds.
                 *
                 * FAILURE DIRECTION, stated because it is a deliberate choice:
                 * if the deferred delete itself fails, the order exists and the
                 * cart still holds its rows -- the shopper may re-see items they
                 * have bought. That is a visible, recoverable annoyance. The
                 * previous direction -- cart gone, no order -- destroyed data.
                 *
                 * The predicate is unchanged, including `store_id`, so no row
                 * outside the shopper's own cart in this store is touched.
                 */
                // P1-SEC-23/24. The AUTHENTICATED customer's id, or the guest's own cart cookie -- not
                // `$request->customer_id`, which for a guest is the id of the Customer found or created from the
                // billing e-mail they typed (see PaymentController::clearCartLines()).
                $cartLinesToClear[] = [
                    'customer_id' => auth('customers')->id(),
                    'cookie_session_id' => Cookie::get('cart'),
                    'product_id' => $product_id,
                    'variant_id' => $variant_id,
                    'store_id' => $store->id,
                ];
            }
        }
        // Order stock decrease end
        if (!empty($prodduct_id_array)) {
            $prodduct_id_array = $prodduct_id_array = array_unique($prodduct_id_array);
            $prodduct_id_array = implode(',', $prodduct_id_array);
        } else {
            $prodduct_id_array = '';
        }

        $product_reward_point = 1;

        /*
         * F46. THE AUTHENTICATED CUSTOMER'S OWN ID, NEVER `$request->customer_id`.
         *
         * Both the reference and the ledger's `customer_id` were built from request input for a
         * caller `auth('customers')->check()` had ALREADY authenticated -- so a signed-in shopper
         * could attribute their order to anyone by posting another id, and because
         * `orders.product_order_id` is a STRING column the posted value was carried whole into
         * the reference that the merchant's order list renders. `config/database.php:55` sets
         * `'strict' => false`, so the `unsignedBigInteger` `customer_id` coerced to 0 rather than
         * rejecting a non-numeric value, which is why the obvious objection -- "the insert would
         * refuse it" -- does not hold. The rendering half was fixed and pinned earlier
         * (OrderListCellEscapingTest); this is the input half.
         *
         * THE GUEST PATH IS UNCHANGED, deliberately. For a guest there is no authenticated
         * customer, and `$request->customer_id` there is the id of the Customer the handler found
         * or created from the billing info -- which is legitimate and is what the P1-SEC-23/24
         * comment above records. So the id is taken from the session ONLY on the branch where a
         * session exists, and the guest branch keeps the value and the `'0'` reference prefix it
         * had before. No payment behaviour, price or status changes.
         */
        $orderCustomerId = ! empty($request->customer_id) ? $request->customer_id : 0;
        $product_order_id = '0' . date('YmdHis');
        $is_guest = 1;
        if (auth('customers')->check()) {
            $orderCustomerId = auth('customers')->id();
            $product_order_id = $orderCustomerId . date('YmdHis');
            $is_guest = 0;
        }
        // add in  Order table  start
        $order = new Order();
        $order->order_source = Order::SOURCE_STOREFRONT;
        $order->product_order_id = $product_order_id;
        $order->order_date = date('Y-m-d H:i:s');
        $order->customer_id = $orderCustomerId;   // F46: the session's id when there is one
        $order->is_guest = $is_guest;
        $order->product_id = $prodduct_id_array;
        $order->product_json = json_encode($products);
        /* GAP-143 (a): `orders.product_price` was assigned here from `$product_price`
           (`$response['total_final_price']`, the cart's tax-inclusive merchandise figure). It is
           now derived below the `final_price` branches -- see the note there. */
        $order->coupon_price = $coupon_price;
        $order->delivery_price = $delivery_price;
        $order->tax_price = $tax_price;
        /* GAP-1394 / GAP-1395: the total owed for the BASKET, which is `final_price` on every arm
           where that IS the amount owed, and the arm's own pre-reduction figure on the reward and
           partial-payment arms, where it is not. Null means "final_price is the basket total".
           Declared before the branches so a new arm has to choose. */
        $basketTotalOwed = null;
        if (!auth('customers')->user()) {
            if ($planShippingMethod == "on") {
                $order->final_price = $total_sub_price + $delivery_price;
            } else {
                $order->final_price = $total_sub_price;
            }

        } elseif (module_is_active('PartialPayments') && \Auth::guard('customers')->user() && (isset($settings['enable_partial_payment']) && $settings['enable_partial_payment'] == 'on')) {
            // Was `$requests_data['cartlist_final_price']` — with this module
            // active the order TOTAL came from the client. Recomputed through
            // the module's own server-side ManageDeposit(); see
            // PaymentController::resolvePartialPaymentAmounts() for the same
            // repair on the storefront path.
            /* GAP-1395: `final_price` on this arm is the module's DEPOSIT, not the amount owed for
               the basket -- the remainder lives in the PartialPayments module's own tables. The
               basket total is what the plain arm of this writer would have charged. */
            $basketTotalOwed = $planShippingMethod == "on" ? $total_sub_price + $delivery_price : $total_sub_price;
            $order->final_price = $this->resolvePartialPaymentDeposit(
                $request,
                $slug,
                [
                    'tax_price' => $tax_price,
                    /* `P01-C2` ITEM (d): THE DEPOSIT'S COUPON COMPONENT IS THE APPLIED MONETARY
                       DISCOUNT, NOT `$coupon_price`. On this handler's live branch that local is
                       `coupon_info.coupon_discount_amount` -- on a percentage coupon the configured
                       RATE (10.00 beside 22.00 really taken off) and request-writable (`GAP-413`).
                       `ManageDeposit()` subtracts it from the money a shopper is asked for, so the
                       deposit CHARGED disagreed with the deposit QUOTED by `cart_list()`, which uses
                       the allocator's figure: measured 55.00 against 43.00 on the cash-on-delivery
                       rail, a 12.00 overcharge per order. Nothing else moves --
                       PartialPaymentDepositCoupon::componentFor() states why the correction is here
                       and not at `processCoupon()`, which an independent financial review refused. */
                    'coupon_price' => \App\Support\Commerce\PartialPaymentDepositCoupon::componentFor(
                        $ssAppliedCouponDiscount ?? null,
                        $coupon_price
                    ),
                    'shipping_price' => $delivery_price,
                    'total_sub_price' => $total_sub_price,
                ],
                $total_sub_price
            );
            \Workdo\PartialPayments\app\Models\OrderPartialPayments::OrderPartialPayments($order, $slug, $request);

            /*
             * D6 STAGE 1. THIS ARM PRICES THE ORDER FROM THE MODULE'S DEPOSIT AND NEVER EVALUATES THE REWARD BRANCH BELOW, so
             * no discount is in this total. The flag has already been withdrawn for exactly this configuration at the
             * initiation (`PaymentController::prepareFinalRequestData()`, same module / signed-in / setting conditions), so it
             * is `'off'` in `$requests_data` here and the event takes its accrual branch. It is NOT removed again in this
             * arm: a second removal could never disagree with the first, and a check that cannot fail is a trap. If this arm
             * is ever reachable without that step, the shopper's points are spent for nothing -- the test that pins the first
             * is `RewardRedemptionCheckoutGateTest::test_an_eligible_redemption_is_not_spent_when_the_order_is_priced_by_partial_payments`.
             */
        } else {

            /*
             * D6 STAGE 1. THIS WRITER CONSUMES A DECISION; IT DOES NOT MAKE ONE.
             *
             * Whether this shopper may redeem is decided once, earlier in this same request, by
             * `PaymentController::processRewardPoints()` -- the only way here is `processOrder()` ->
             * `getCartData()` -> `processPayment()` -> `process()` -- and that decision is written onto the request
             * as `'on'` or `'off'`, which is what `$requests_data` was copied from. So the `== 'on'` test below IS the
             * gate. It is deliberately NOT repeated with `forOrder()`: this writer runs in the quote's own request,
             * with the quote's own principal, basket and settings, so a second evaluation could only agree with the
             * first, and a check that cannot disagree cannot fail a test -- which this codebase's own rule
             * (`RewardPointDiscount::for()`) calls a trap, not depth. The WhatsApp writer is different and DOES
             * re-check, because a direct POST reaches it without any quote.
             *
             * DO NOT "TIDY" THE NEXT LINE TO `$orderCustomerId`, and this is the reason it is spelled this way.
             * `$customer_id` is `$requests_data['customer_id']`, a request-bag key; `processOrder()` has already refused
             * any request whose bag disagrees with the signed-in customer about it (see
             * `customerIdTheIntakeCannotTrust()`), so here it equals the principal. The first version of this
             * slice read the principal directly and an independent review found the consequence: a multipart FILE part
             * named `customer_id` replaces the merged id in `Request::all()`, the discount was then priced from the
             * principal, and the post-commit `OrderNote` inserts -- whose `customer_id` is a foreign key -- failed on the
             * file's temporary path AFTER the order was committed and BEFORE the event that debits the points. A
             * discount with no debit, repeatable at will (executed: RewardRedemptionCheckoutGateTest). Read from the bag,
             * a tampered request prices from nobody and is no worse than before; with the intake guard it never gets here.
             */
            if (module_is_active('RewardClubPoint') && isset($requests_data['club_point_is_active']) && $requests_data['club_point_is_active'] == 'on') {
                $customerDetail = Customer::find($customer_id);
                $rewardSetting = getAdminAllSetting($store->created_by, $store->id) ?? null;
                $saveRewardPrice = RewardPointDiscount::for((float) ($customerDetail->total_club_point ?? 0), $rewardSetting);
                if ($planShippingMethod == "on") {
                    /* GAP-1394: the reward discount is taken off `final_price` and recorded in NO order
                       component -- `orders.reward_discount` is written by nothing in `app/`. So the total
                       owed for the BASKET is this arm's pre-discount figure, and `product_price` must come
                       from that or the stored merchandise (and the vendored reward accrual that reads it)
                       shrinks by the discount. See OrderPriceComponents' docblock. */
                    $basketTotalOwed = $total_sub_price + $delivery_price;
                    $order->final_price = RewardPointDiscount::applyTo($total_sub_price + $delivery_price, $saveRewardPrice);
                } else {
                    /* GAP-1394: the reward discount is taken off `final_price` and recorded in NO order
                       component -- `orders.reward_discount` is written by nothing in `app/`. So the total
                       owed for the BASKET is this arm's pre-discount figure, and `product_price` must come
                       from that or the stored merchandise (and the vendored reward accrual that reads it)
                       shrinks by the discount. See OrderPriceComponents' docblock. */
                    $basketTotalOwed = $total_sub_price;
                    $order->final_price = RewardPointDiscount::applyTo($total_sub_price, $saveRewardPrice);
                }
            } else {
                if ($planShippingMethod == "on") {
                    $order->final_price = $total_sub_price + $delivery_price;
                } else {
                    $order->final_price = $total_sub_price;
                }
            }
        }
        event(new AddAdditionalFields($order, $request->all(), $store));
        /*
         * GAP-143 (a) / owner ruling 2026-12-03 §1 Q2 -- `orders.product_price` IS THE NET
         * MERCHANDISE, DERIVED SO THE ROW RECONCILES BY IDENTITY.
         * See `App\Support\Commerce\OrderPriceComponents::productPriceFor()` for why it is
         * derived rather than threaded through the cart payload, and for exactly what it equals when
         * a discount is recorded. It cannot move a charge: `final_price` is already decided.
         */
        $order->product_price = \App\Support\Commerce\OrderPriceComponents::productPriceFor(
            $basketTotalOwed ?? $order->final_price,
                $order->tax_price, $order->delivery_price, $order->coupon_price
        );
        $order->payment_comment = !empty($requests_data['payment_comment']) ? $requests_data['payment_comment'] : '';
        $order->payment_type = $requests_data['payment_type'];
        // DERIVED, not asserted — see App\Services\PaymentVerificationService.
        // This was the literal `'Paid'`.
        $order->payment_status = $this->paymentVerifier()->resolveOrderPaymentStatus(
            $requests_data['payment_type'] ?? null,
            $this->paymentVerifier()->consumeVerification(),
            $order->final_price,
            __METHOD__,
            // P1-PAY-03. WHICH CHECKOUT THIS WRITER IS SETTLING. A verification record now names
            // the checkout that produced it, and this is the shared storefront writer -- the one
            // a record planted by an aborted capture on another route was measured being redeemed
            // at. Presenting the nonce is also what keeps a LEGITIMATE record usable here:
            // without it every bound record would be refused, which is an outage, not a control.
            $this->checkoutNonceOf($requests_data)
        );
        $order->delivery_id = \App\Support\Shipping\OrderShippingMethod::idForStore($requests_data['method_id'] ?? 0, $store->id ?? 0, 'PaymentService::order_place'); // P04-RET-01: the posted method_id, judged against the store this order is written for. Twelve writers stored it unvalidated, so an order could record another tenant's shipping method -- CarrierPerformance's header measured it and F263 closed only the quote paths. OrderShippingMethodOwnershipTest.
        $order->delivery_comment = !empty($requests_data['delivery_comment']) ? $requests_data['delivery_comment'] : '';
        if (module_is_active('PreOrder') && \Auth::guard('customers')->user() && isset($requests_data['order_type']) && $requests_data['order_type'] == 'pre_order') {
            $order->delivered_status = 8;
        }else{
            $order->delivered_status = 0;
        }
        $order->reward_points = SetNumber($product_reward_point);
        $order->additional_note = $request->additional_note;
        $order->payment_receipt = $payment_receipt ?? null;
        $order->store_id = $store->id;
        // Reconcile the total against its own components before it is
        // persisted. WARN-ONLY on purpose: the two pricing branches above build
        // final_price from different bases (one adds tax and subtracts the
        // coupon, the other takes the cart's own pre-summed total), so a
        // rejecting assertion here would fail legitimate orders in the second
        // branch. Logging the mismatch is what produces the evidence for the
        // cutover; App\Services\OrderTotalReconciler::assertConsistent() is the
        // rejecting variant and is ready for the write paths whose component
        // maps are unambiguous.
        $this->totalReconciler()->warnIfInconsistent(
            [
                'product_price' => $order->product_price,
                'tax_price' => $order->tax_price,
                'delivery_price' => $order->delivery_price,
                'coupon_price' => $order->coupon_price,
            ],
            $order->final_price,
            __METHOD__
        );
        // TRANSACTION BOUNDARY -- OPENS HERE. See the twin boundary in
        // PaymentController::getProductStatus() for the full rationale; this is
        // the same defect in the service-side writer, which is the one that
        // actually runs for 'cod' and 'bank_transfer'
        // (PaymentService::process() cases at :315 and :317).
        //
        // THE DEFECT. No DB::transaction existed anywhere in this method. The
        // Order row, OrderBillingDetail, OrderCouponDetail, the UserCoupon
        // consumption row and the OrderTaxDetail rows were each saved alone, so
        // a failure part-way left an order without its billing address, or a
        // coupon consumed with nothing recording what for, or recorded against
        // the order but never marked used -- redeemable a second time.
        //
        // COVERS: every local write from the order row to the last tax row.
        // DOES NOT COVER: the stock loop and the per-line cart deletion above,
        // which stay outside because that loop makes SMTP and SMS calls on its
        // low-stock branches; inventory is compensated in the catch instead.
        // Cart rows deleted by that loop are still not restored -- pre-existing
        // behaviour, reported rather than hidden.
        //
        // The exception is RE-THROWN, so the failure response is unchanged.
        $attachments = module_is_active('CheckoutAttachment'); \Illuminate\Support\Facades\DB::beginTransaction(); // asked first: the answer is kept in the shared cache table, and written in here it would stay locked for every shop until the commit

        try {
            // The last use of a coupon goes to one shopper. Nothing has been paid yet, so the others can be told.
            if ($ssCouponGone = app(\App\Services\CouponRedemptionGuard::class)->refusalForDiscountedOrder($store, $order->coupon_price, $requests_data, auth('customers')->id())) {
                \Illuminate\Support\Facades\DB::rollBack();
                $this->restoreStockDecrements($appliedStockChanges);

                return redirect()->back()->with('error', $ssCouponGone);
            }

            $order->save();
       
            // add in  Order table end
            if ($attachments) {
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachment($order, $slug, $request);
            }
            // Utility::paymentWebhook($order);

            // P1-ORD-15: the posted values are IDS and this looked the city up by NAME. One resolver,
            // which also keeps a posted NAME out of cities.state_id / country_id (foreign keys).
            $billing_city_id = \App\Services\BillingGeography::resolveCityId(
                $billing['billing_city'] ?? null,
                $billing['billing_state'] ?? null,
                $billing['billing_country'] ?? null
            );

            // P1-ORD-15: the posted values are IDS and this looked the city up by NAME. One resolver,
            // which also keeps a posted NAME out of cities.state_id / country_id (foreign keys).
            $delivery_city_id = \App\Services\BillingGeography::resolveCityId(
                $billing['delivery_city'] ?? null,
                $billing['delivery_state'] ?? null,
                $billing['delivery_country'] ?? null
            );

            $OrderBillingDetail = new OrderBillingDetail();
            $OrderBillingDetail->order_id = $order->id;
            $OrderBillingDetail->product_order_id = $order->product_order_id;
            $OrderBillingDetail->first_name = !empty($billing['firstname']) ? $billing['firstname'] : '';
            $OrderBillingDetail->last_name = !empty($billing['lastname']) ? $billing['lastname'] : '';
            $OrderBillingDetail->email = !empty($billing['email']) ? $billing['email'] : '';
            $OrderBillingDetail->telephone = !empty($billing['billing_user_telephone']) ? $billing['billing_user_telephone'] : '';
            $OrderBillingDetail->address = !empty($billing['billing_address']) ? $billing['billing_address'] : '';
            $OrderBillingDetail->postcode = !empty($billing['billing_postecode']) ? $billing['billing_postecode'] : '';
            $OrderBillingDetail->country = !empty($billing['billing_country']) ? $billing['billing_country'] : '';
            $OrderBillingDetail->state = !empty($billing['billing_state']) ? $billing['billing_state'] : '';
            $OrderBillingDetail->city = $billing_city_id;
        
            $OrderBillingDetail->delivery_address = !empty($billing['delivery_address']) ? $billing['delivery_address'] : '';
            $OrderBillingDetail->delivery_city = $delivery_city_id;
            $OrderBillingDetail->delivery_postcode = !empty($billing['delivery_postcode']) ? $billing['delivery_postcode'] : '';
            $OrderBillingDetail->delivery_country = !empty($billing['delivery_country']) ? $billing['delivery_country'] : '';
            $OrderBillingDetail->delivery_state = !empty($billing['delivery_state']) ? $billing['delivery_state'] : '';
            $OrderBillingDetail->save();
       

            // add in Order Coupon Detail table start
            /*
             * `GAP-413`. `coupon_info` IS THE CALLER'S WHEN NO `coupon_code` IS POSTED, AND THIS
             * BLOCK WROTE A FOREIGN STORE'S COUPON INTO `user_coupons`.
             * =========================================================================================
             *
             * FOUND BY THE INDEPENDENT REVIEW OF THE `P4-F064` FIX, AND IT CONTRADICTS WHAT THAT FIX
             * ASSERTS 700 LINES UP. The guest-cap block's comment says *"`coupon_info` is NOT the
             * caller's here: `processCoupon()` discards the posted one"*. True -- **only when
             * `coupon_code` is non-empty.** `PaymentController::processCoupon()` returns EARLY with
             * two keys and **no `coupon_info` at all** when the code is absent, so
             * `$request->merge((array) $couponData)` has nothing to overwrite it with, the caller's
             * posted array survives in the request bag, and `$request->all()` at the top of this
             * method carries it here. The refutation was narrower than its name, which is the
             * "negative that passes for the wrong reason" shape -- and the test that claimed it
             * posted a `coupon_code` in every case.
             *
             * `Coupon::find()` CARRIED NO STORE PREDICATE and `Coupon` is not in
             * `config/tenancy.php`'s `scoped_models`, so it reached every tenant's coupons.
             *
             * WHAT IT COST, BOUNDED, because the bound decides the severity: **no money moved on the
             * attacker's own order** -- `$coupon_price` stays 0 on this branch and `final_price`
             * derives from the server-built `total_sub_price`, so they could not discount themselves.
             * What they could do is spend ANOTHER STORE'S promotion: exhaust store B's `coupon_limit`
             * so it reads as used up for every legitimate shopper, and -- with a named store-B
             * shopper's address in `billing_info`, since `PerUsesCouponCount()` has no store
             * predicate either -- consume that shopper's `coupon_limit_user`.
             *
             * THE IDENTITY FIELDS NOW COME FROM THE RESOLVED ROW, NOT FROM THE REQUEST, so a caller
             * cannot label their own store's coupon with another's name or code either.
             *
             * **THE TWO MONEY COLUMNS DELIBERATELY STILL READ THE REQUEST, GUARDED, AND THAT IS A
             * BOUNDARY RATHER THAN AN OVERSIGHT.** On the applied branch `coupon_info` IS the
             * server's own resolution, so those values are correct there; redefining what
             * `order_coupon_details.coupon_discount_amount` and `coupon_final_amount` MEAN is
             * `P4-F120`'s subject ("`orders.coupon_price` records the coupon's headline amount, not
             * the discount given"), which is an open owner decision on another lane's path. So a
             * caller can still write their own figures into those two columns **for a coupon their
             * own store owns**, while `orders.coupon_price` stays 0 -- recorded in `GAP-413` rather
             * than fixed by inventing a money rule here.
             */
            if (!empty($requests_data['coupon_info'])) {
                $coupon_data = (array) $requests_data['coupon_info'];
                $Coupon = !empty($coupon_data['coupon_id'])
                    ? Coupon::where('id', $coupon_data['coupon_id'])
                        ->where('store_id', $store->id)
                        ->first()
                    : null;
                if ($Coupon) {
                    // coupon stock decrease end

                    // Order Coupon history
                    $OrderCouponDetail = new OrderCouponDetail();
                    $OrderCouponDetail->order_id = $order->id;
                    $OrderCouponDetail->product_order_id = $order->product_order_id;
                    $OrderCouponDetail->coupon_id = $Coupon->id;
                    /*
                     * THE IDENTITY FIELDS COME FROM THE RESOLVED ROW, **THROUGH THE SAME
                     * EXPRESSIONS `apply_coupon()` USES TO BUILD `coupon_info` IN THE FIRST
                     * PLACE** — `ApiController`'s `$coupon->coupon_name ?? '-'`,
                     * `$coupon->coupon_type ?? 'percentage'`, `SetNumber($coupon->discount_amount
                     * ?? 0)`.
                     *
                     * **THESE FOUR FIELDS CLOSE A MONEY PATH, AND AN EARLIER VERSION OF THIS NOTE
                     * CALLED THE CHANGE TIDYING. IT IS NOT** — corrected by the independent
                     * review, which pointed out that I had UNDER-claimed my own fix.
                     * `coupon_discount_type` and `coupon_discount_number` are **inputs to the
                     * REFUND ARITHMETIC**: `Order::returnedAmountOf()` reads the number and
                     * branches on `$detail->coupon_discount_type == 'percentage'` to compute
                     * `$returned * number / 100`, and the return writer does the same. So before
                     * this change an anonymous visitor could post
                     * `coupon_discount_type=percentage` with any `coupon_discount_number` beside
                     * their OWN store's `coupon_id` -- no cross-tenant step needed -- and change
                     * what a later return subtracts from `final_price`. **And nothing failed when
                     * these four lines were reverted**, because the applied-branch case drives the
                     * branch where row and request agree and the foreign-coupon case never reaches
                     * the assignments;
                     * `GuestCouponRecheckTest::test_posted_identity_fields_cannot_steer_the_recorded_coupon`
                     * is what closes that, and reverting them now reds three cases.
                     *
                     * **THE FORMATTING, SEPARATELY, IS COPIED FOR READABILITY AND NOT FOR
                     * CORRECTNESS — MEASURED IN BOTH DIRECTIONS.** The
                     * first version of this fix read the RAW columns, and I suspected that changed
                     * the record, because `coupon_info['coupon_discount_number']` is
                     * `SetNumber(...)`. **It does not.**
                     * `2024_02_07_090758_create_order_coupon_details_table.php` declares
                     * `$table->float('coupon_discount_number')`, so the column numericises
                     * whatever string it is handed -- `'10.00'` and `10` store identically, on
                     * MySQL too (`CLAUDE.md`: `float()` emits a `double`). The suspicion is
                     * recorded because an unfounded hazard in a comment costs the next reader the
                     * same as an over-claimed safety does.
                     *
                     * So these expressions mirror `apply_coupon()`'s so that a reader comparing
                     * the two sites sees one shape, and
                     * `GuestCouponRecheckTest::test_an_applied_coupon_records_the_same_figures_it_always_did`
                     * pins the figures NUMERICALLY -- which is what the column stores, and what
                     * `WebCheckoutCouponRedemptionTest` does not cover (it checks that a posted
                     * payload cannot steer the ROW, not what the row's number is).
                     *
                     * So on the applied branch these are byte-identical to the request's values,
                     * and on the caller-supplied branch they are the row's own — which is the half
                     * that matters: a caller can no longer label a coupon with another's name.
                     */
                    $OrderCouponDetail->coupon_name = $Coupon->coupon_name ?? '-';
                    $OrderCouponDetail->coupon_code = $Coupon->coupon_code ?? '-';
                    $OrderCouponDetail->coupon_discount_type = $Coupon->coupon_type ?? 'percentage';
                    $OrderCouponDetail->coupon_discount_number = SetNumber($Coupon->discount_amount ?? 0);
                    $OrderCouponDetail->coupon_discount_amount = \App\Support\Commerce\RecordedRedemptionAmount::forLegacyDiscountColumn($coupon_data['coupon_discount_amount'] ?? 0);
                    /* `PRICE-007` residual, owner ruling 2026-12-13: the server's figure wherever this
                       handler established one, and 0.00 -- the value the honest paths already store -- where
                       it did not. The fallback this replaced read `coupon_info.coupon_final_amount`, which
                       `apply_coupon()` publishes as a HARD-WIRED 0.00 (measured) and the caller supplies on
                       the no-stored-state branches. {@see \App\Support\Commerce\RecordedCouponTotal} */
                    $OrderCouponDetail->coupon_final_amount = \App\Support\Commerce\RecordedCouponTotal::fromServerFigure(
                        $ssCouponFinalAmount ?? null
                    );
                    /* `GAP-1401` / `P01-C2`: the money this handler really took off, when it derived it
                       itself. `isset` and not `?? 0`: NULL means "not established" and leaves every
                       existing figure alone, and the two writers whose `$coupon_price` can come from
                       request input never set this variable at all -- see
                       {@see \App\Support\Commerce\AppliedCouponDiscount}. */
                    $OrderCouponDetail->applied_discount_amount = isset($ssAppliedCouponDiscount)
                        ? max(0.0, (float) $ssAppliedCouponDiscount)
                        : null;
                
                    $OrderCouponDetail->save();

                    // Coupon history
                    $UserCoupon = new UserCoupon();
                    $UserCoupon->user_id = !empty($request->customer_id) ? $request->customer_id : null;
                    $UserCoupon->coupon_id = $Coupon->id;
                    /* `P01-C2`: the money the server really gave away, when this handler derived it
                       itself -- the same figure as the `order_coupon_details` writer beside this one, for
                       the reasons in {@see \App\Support\Commerce\AppliedCouponDiscount}. The fallback is
                       what this line said before, so a path that establishes nothing keeps its own figure.
                       `max(0.0, ...)` for the reason `capFor()` floors its own answer: a negative is not a
                       discount. */
                    $UserCoupon->amount = \App\Support\Commerce\RecordedRedemptionAmount::forHistoryRow(
                        $ssAppliedCouponDiscount ?? null,
                        $coupon_data['coupon_discount_amount'] ?? 0
                    );
                    $UserCoupon->order_id = $order->id;
                    $UserCoupon->date_used = now();
                
                    $UserCoupon->save();
                }


                /* `P4-F064`. THE DISPLAY BLOCK IS OUTSIDE `if ($Coupon)` AND READ THREE KEYS
                   UNGUARDED, so it ran for a DECLINED coupon too — `coupon_data` is then the empty
                   array `processCoupon()` substitutes, and `['coupon_discount_amount']` is
                   `Undefined array key`: HTTP 500 after the order row had already been written.
                   This was the LAST of the three crash sites on that one path and the only one past
                   the writer.

                   The keys are still set when there is no coupon, with harmless values rather than
                   left absent, because a consumer reading `coupon.price` unguarded would merely
                   move the crash. When the keys ARE present the strings are byte-for-byte what they
                   were. */
                $CURRENCY = Utility::GetValueByName('CURRENCY');
                $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME');

                if (!empty($coupon_data)) {
                    /* `P01-C2`: ONE DEFINITION OF WHICH FIGURE CARRIES THE `%`, and the figures come from the
                       columns that hold them. This read `'-' . $coupon_data['coupon_discount_amount']` and
                       appended `'%'` for every type but `flat` -- so `fixed product discount` printed a per-item
                       CURRENCY amount as a percentage, and on `apply_coupon()`'s free-shipping arm, which
                       overwrites that key with the cart's allocated MONEY, a 10% coupon printed "-22%".
                       {@see \App\Support\Commerce\PrintedCouponFigures} holds the decision for all twenty-one
                       copies of it; the configured value comes from the store-scoped coupon row this handler
                       already resolved, never from the request. */
                    $discount_string = \App\Support\Commerce\PrintedCouponFigures::discountString(
                        $coupon_data['coupon_discount_type'] ?? null,
                        $Coupon->discount_amount ?? ($coupon_data['coupon_discount_number'] ?? 0),
                        $ssAppliedCouponDiscount ?? ($coupon_data['coupon_discount_amount'] ?? 0),
                        (string) $CURRENCY,
                    );

                    $discount_string .= ' ' . __('for all products');
                } else {
                    $discount_string = null;
                }

                $order_array['coupon']['code'] = $coupon_data['coupon_code'] ?? null;
                $order_array['coupon']['discount_string'] = $discount_string;
                $order_array['coupon']['price'] = SetNumber($coupon_data['coupon_final_amount'] ?? 0.00);
            } elseif (!empty($requests_data['cartlist']['coupon_code'])) {
                /* `P4-F064`, and THIS is the site a guest actually reached: with `coupon_info` an
                   empty array from `processCoupon()`'s refusal, the `if` above is false, this
                   `elseif` is true because the cart payload still holds the code, and BOTH
                   `['coupon_info']` and `['coupon_id']` were read unguarded — `Undefined array key`,
                   i.e. HTTP 500 on an ordinary guest COD checkout with a coupon the server had
                   already declined. Measured through `POST {slug}/process-order` for an unknown
                   code, an expired coupon and an unmet `minimum_spend`.

                   No coupon id means no coupon record, which is the correct outcome for a declined
                   coupon and is what the existing `if ($Coupon)` already does for an id that
                   resolves to nothing. */
                $coupon_data = $requests_data['cartlist']['coupon_info'] ?? null;
                $coupon_data = (array) (is_object($coupon_data) ? (array) $coupon_data : $coupon_data);
                /* `GAP-410`. THE MIRROR ARM, AND IT WAS MY OWN BLIND SPOT: the `P4-F064` fix added
                   the id guard here and NOT the store predicate, so the `GAP-413` hole stayed open
                   on the `cartlist` branch of the same method. Same shape, same remedy. */
                $Coupon = !empty($coupon_data['coupon_id'])
                    ? Coupon::where('id', $coupon_data['coupon_id'])->where('store_id', $store->id)->first()
                    : null;
                if ($Coupon) {
                    // coupon stock decrease end

                    // Order Coupon history
                    $OrderCouponDetail = new OrderCouponDetail();
                    $OrderCouponDetail->order_id = $order->id;
                    $OrderCouponDetail->product_order_id = $order->product_order_id;
                    /*
                     * `GAP-410`, THIRD PASS ON THESE FIVE LINES, AND THE THIRD TIME THIS ARM WAS
                     * MISSED BY A CHANGE THAT FIXED ITS FIFTEEN SIBLINGS.
                     *
                     * `GAP-413` added the id guard here and not the store predicate. `GAP-410`
                     * added the predicate here and not the identity fields. So the row's claim
                     * that *"the recorded identity fields now come off the resolved row at all
                     * fifteen sites"* was FALSE of exactly the arm its own note labels *"MY OWN
                     * BLIND SPOT"*. Made identical to its siblings now.
                     *
                     * **AND THE "LIVE HOLE" CLAIM FOR THIS ARM IS RETRACTED, which is the honest
                     * resolution of two of my own statements that could not both be true.**
                     * `$requests_data['cartlist']` is SERVER-BUILT -- `prepareFinalRequestData()`
                     * merges the server's own array and this method has no other caller, which is
                     * what the `GAP-413` note itself relied on when it declined to widen that fix.
                     * So `GAP-410`'s sentence *"the GAP-413 hole stayed open on the cartlist
                     * branch"* OVER-CLAIMED: the predicate here is **defence in depth**, not the
                     * closing of a reachable cross-tenant write. The identity fields are brought
                     * into line for consistency and for the `??` guards, not because a caller can
                     * reach them today.
                     *
                     * The `??` guards are the P4-F064 crash shape fifteen lines above this: five
                     * unguarded reads meant a resolvable `coupon_id` arriving without a
                     * `coupon_name` was an `Undefined array key` -- **a 500 AFTER the order row was
                     * written.**
                     */
                    $OrderCouponDetail->coupon_id = $Coupon->id;
                    $OrderCouponDetail->coupon_name = $Coupon->coupon_name ?? '-';
                    $OrderCouponDetail->coupon_code = $Coupon->coupon_code ?? '-';
                    $OrderCouponDetail->coupon_discount_type = $Coupon->coupon_type ?? 'percentage';
                    $OrderCouponDetail->coupon_discount_number = SetNumber($Coupon->discount_amount ?? 0);
                    $OrderCouponDetail->coupon_discount_amount = \App\Support\Commerce\RecordedRedemptionAmount::forLegacyDiscountColumn($coupon_data['coupon_discount_amount'] ?? 0);
                    /* `PRICE-007` residual, owner ruling 2026-12-13: the server's figure wherever this
                       handler established one, and 0.00 -- the value the honest paths already store -- where
                       it did not. The fallback this replaced read `coupon_info.coupon_final_amount`, which
                       `apply_coupon()` publishes as a HARD-WIRED 0.00 (measured) and the caller supplies on
                       the no-stored-state branches. {@see \App\Support\Commerce\RecordedCouponTotal} */
                    $OrderCouponDetail->coupon_final_amount = \App\Support\Commerce\RecordedCouponTotal::fromServerFigure(
                        $ssCouponFinalAmount ?? null
                    );
                    /* `GAP-1401` / `P01-C2`: the money this handler really took off, when it derived it
                       itself. `isset` and not `?? 0`: NULL means "not established" and leaves every
                       existing figure alone, and the two writers whose `$coupon_price` can come from
                       request input never set this variable at all -- see
                       {@see \App\Support\Commerce\AppliedCouponDiscount}. */
                    $OrderCouponDetail->applied_discount_amount = isset($ssAppliedCouponDiscount)
                        ? max(0.0, (float) $ssAppliedCouponDiscount)
                        : null;
                
                    $OrderCouponDetail->save();

                    // Coupon history
                    $UserCoupon = new UserCoupon();
                    $UserCoupon->user_id = !empty($request->customer_id) ? $request->customer_id : null;
                    $UserCoupon->coupon_id = $Coupon->id;
                    /* `P01-C2`: the money the server really gave away, when this handler derived it
                       itself -- the same figure as the `order_coupon_details` writer beside this one, for
                       the reasons in {@see \App\Support\Commerce\AppliedCouponDiscount}. The fallback is
                       what this line said before, so a path that establishes nothing keeps its own figure.
                       `max(0.0, ...)` for the reason `capFor()` floors its own answer: a negative is not a
                       discount. */
                    $UserCoupon->amount = \App\Support\Commerce\RecordedRedemptionAmount::forHistoryRow(
                        $ssAppliedCouponDiscount ?? null,
                        $coupon_data['coupon_discount_amount'] ?? 0
                    );
                    $UserCoupon->order_id = $order->id;
                    $UserCoupon->date_used = now();
                
                    $UserCoupon->save();
                }


                /* `P4-F064`. THE DISPLAY BLOCK IS OUTSIDE `if ($Coupon)` AND READ THREE KEYS
                   UNGUARDED, so it ran for a DECLINED coupon too — `coupon_data` is then the empty
                   array `processCoupon()` substitutes, and `['coupon_discount_amount']` is
                   `Undefined array key`: HTTP 500 after the order row had already been written.
                   This was the LAST of the three crash sites on that one path and the only one past
                   the writer.

                   The keys are still set when there is no coupon, with harmless values rather than
                   left absent, because a consumer reading `coupon.price` unguarded would merely
                   move the crash. When the keys ARE present the strings are byte-for-byte what they
                   were. */
                $CURRENCY = Utility::GetValueByName('CURRENCY');
                $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME');

                if (!empty($coupon_data)) {
                    /* `P01-C2`: ONE DEFINITION OF WHICH FIGURE CARRIES THE `%`, and the figures come from the
                       columns that hold them. This read `'-' . $coupon_data['coupon_discount_amount']` and
                       appended `'%'` for every type but `flat` -- so `fixed product discount` printed a per-item
                       CURRENCY amount as a percentage, and on `apply_coupon()`'s free-shipping arm, which
                       overwrites that key with the cart's allocated MONEY, a 10% coupon printed "-22%".
                       {@see \App\Support\Commerce\PrintedCouponFigures} holds the decision for all twenty-one
                       copies of it; the configured value comes from the store-scoped coupon row this handler
                       already resolved, never from the request. */
                    $discount_string = \App\Support\Commerce\PrintedCouponFigures::discountString(
                        $coupon_data['coupon_discount_type'] ?? null,
                        $Coupon->discount_amount ?? ($coupon_data['coupon_discount_number'] ?? 0),
                        $ssAppliedCouponDiscount ?? ($coupon_data['coupon_discount_amount'] ?? 0),
                        (string) $CURRENCY,
                    );

                    $discount_string .= ' ' . __('for all products');
                } else {
                    $discount_string = null;
                }

                $order_array['coupon']['code'] = $coupon_data['coupon_code'] ?? null;
                $order_array['coupon']['discount_string'] = $discount_string;
                $order_array['coupon']['price'] = SetNumber($coupon_data['coupon_final_amount'] ?? 0.00);
            }

            // add in Order Coupon Detail table end
            if ($response['tax_id']) {
                $taxes = TaxMethod::where('tax_id', $response['tax_id'])->where('store_id', $store->id)->orderBy('priority', 'asc')->get();
                $other_info = is_string($requests_data['billing_info']) ? (array) json_decode($requests_data['billing_info']) : $requests_data['billing_info'];
                $country = !empty($other_info->delivery_country) ? $other_info->delivery_country : $other_info['delivery_country'];
                $state_id = !empty($other_info->delivery_state) ? $other_info->delivery_state : $other_info['delivery_state'];
                $city_id = !empty($other_info->delivery_city) ? $other_info->delivery_city : $other_info['delivery_city'];
                foreach ($taxes as $tax) {
                    $countryMatch = (!$tax->country_id || $country == $tax->country_id);
                    $stateMatch = (!$tax->state_id || $state_id == $tax->state_id);
                    $cityMatch = (!$tax->city_id || $city_id == $tax->city_id);

                    if ($countryMatch && $stateMatch && $cityMatch) {
                        $OrderTaxDetail = new OrderTaxDetail();
                        $OrderTaxDetail->order_id = $order->id;
                        $OrderTaxDetail->product_order_id = $order->product_order_id;
                        $OrderTaxDetail->tax_id = $response['tax_id'];
                        $OrderTaxDetail->tax_name = $tax->name;
                        $OrderTaxDetail->tax_discount_amount = $tax->tax_rate;
                        // The tax ledger row records the SERVER-DERIVED tax, the same
                        // figure persisted on the order, not the posted one.
                        $OrderTaxDetail->tax_final_amount = $tax_price;
                    
                        $OrderTaxDetail->save();
                    }
                }
            }
            \Illuminate\Support\Facades\DB::commit();

            /*
             * `PRD-004` — THE ANSWERS MOVE BEFORE THE ROWS THAT CARRY THEM GO.
             *
             * `ProductCustomisations::attachCartToOrder()` had NO caller in `app/` until this
             * slice, so a shopper's engraving was recorded against a basket line the next
             * statement deleted and the merchant was never told what to make. The position is
             * forced from both sides — after the commit, because the destination order has to
             * exist; before the delete, because `$cartLinesToClear` holds identity tuples rather
             * than cart ids and `product_customisation_values` has no foreign key.
             * `App\Support\Catalogue\CustomisationCheckoutHandover` carries the argument,
             * resolves the ids with this method's own predicate, and never throws.
             */
            CustomisationCheckoutHandover::fromCartLines($cartLinesToClear, $order);

            // The order exists now, so the cart may be emptied. Inside the
            // try but after the commit: a cart row that will not delete must
            // not roll back an order whose money has already moved, which is
            // why clearCartLines() swallows and logs per line.
            $this->clearCartLines($cartLinesToClear);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\DB::rollBack();

            // Give back the inventory this request consumed before the boundary
            // opened; otherwise a failed order write silently ate stock.
            $this->restoreStockDecrements($appliedStockChanges);

            Log::critical('Order write failed and was rolled back; stock decrements were given back', [
                'store_id' => $store->id ?? null,
                'payment_type' => $requests_data['payment_type'] ?? null,
                'restored_lines' => count($appliedStockChanges),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        //activity log
        ActivityLog::order_entry([
            'customer_id' => $order->customer_id,
            'order_id' => $order->product_order_id,
            'order_date' => $order->order_date,
            'products' => $order->product_id,
            'final_price' => $order->final_price,
            'payment_type' => $order->payment_type,
            'store_id' => $order->store_id
        ]);
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        //Order Mail
        //$order_email = !empty($other_info->email) ? $other_info->email : '';
        $order_email = $OrderBillingDetail->email ?? (!empty($other_info->email) ? $other_info->email : '');
        $owner = User::find($store->created_by);
        $owner_email = $owner->email;
        $order_id = Crypt::encrypt($order->id);
        
        event(new GetProductStatus($OrderBillingDetail,$order,$owner));

        if (module_is_active('PreOrder') && \Auth::guard('customers')->user() && isset($requests_data['order_type']) && $requests_data['order_type'] == 'pre_order') {
            \Workdo\PreOrder\app\Models\PreOrderHistory::PreOrderHistory($order, $store, $request, $order_email);
        } else {
            try {
                $dArr = [
                    'order_id' => $order->product_order_id,
                ];

                // Send Email
                $resp = Utility::sendEmailTemplate('Order Created', $order_email, $dArr, $owner, $store, $order_id);
                $resp1 = Utility::sendEmailTemplate('Order Created For Owner', $owner_email, $dArr, $owner, $store, $order_id);
            } catch (\Exception $e) {
                $smtp_error = __('E-Mail has been not sent due to SMTP configuration');
            }
        }

        foreach ($products as $product) {
            $product_data = Product::find($product->product_id);

            if ($product_data) {
                if ($product_data->variant_product == 0) {
                    if ($product_data->track_stock == 1) {
                        OrderNote::order_note_data([
                            'customer_id' => !empty($request->customer_id) ? $request->customer_id : '0',
                            'order_id' => $order->id,
                            'product_name' => !empty($product_data->name) ? $product_data->name : '',
                            'variant_product' => $product_data->variant_product,
                            'product_stock' => !empty($product_data->product_stock) ? $product_data->product_stock : '',
                            'status' => 'Stock Manage',
                            'store_id' => $order->store_id,
                        ]);
                    }
                } else {
                    $variant_data = ProductVariant::find($product->variant_id);
                    $variationOptions = explode(',', (string) ($variant_data->variation_option ?? ''));   // P1-PAY-01: null-safe; a bare deref here throws ErrorException
                    $option = in_array('manage_stock', $variationOptions);
                    if ($option == true) {
                        OrderNote::order_note_data([
                            'customer_id' => !empty($request->customer_id) ? $request->customer_id : '0',
                            'order_id' => !empty($order->id) ? $order->id : '',
                            'product_name' => !empty($product_data->name) ? $product_data->name : '',
                            'variant_product' => $product_data->variant_product,
                            'product_variant_name' => !empty($variant_data->variant) ? $variant_data->variant : '',
                            'product_stock' => !empty($variant_data->stock) ? $variant_data->stock : '',
                            'status' => 'Stock Manage',
                            'store_id' => $order->store_id,
                        ]);
                    }
                }
            }
        }

        OrderNote::order_note_data([
            'customer_id' => !empty($request->customer_id) ? $request->customer_id : '0',
            'order_id' => $order->id,
            'product_order_id' => $order->product_order_id,
            'delivery_status' => 'Pending',
            'status' => 'Order Created',
            'store_id' => $order->store_id
        ]);

        try {
            $msg = __("Hello, Welcome to $store->name .Hi,your order id is $order->product_order_id, Thank you for Shopping We received your purchase request, we'll be in touch shortly!. ");
            $mess = Utility::SendMsgs('Order Created', $OrderBillingDetail->telephone, $msg);
        } catch (\Exception $e) {
            $smtp_error = __('Invalid OAuth access token - Cannot parse access token');
        }
        if (auth('customers')->user() && module_is_active('ProductAffiliate')) {
            Utility::affiliateTransaction($order);
        }
        // add in Order Tax Detail table end
        if (!empty($order) && !empty($OrderBillingDetail)) {
            $cart = Cookie::get('cart');

            /*
             * GAP-280. THE ONE LINE THIS BLANKET DELETE MUST NOT TAKE WITH IT.
             * =====================================================================================
             *
             * This statement empties the GUEST's whole cart for the cookie, and until GAP-280 that
             * was harmless here: a basket naming another store's product was REFUSED above by this
             * method's own `basketHasForeignProduct()` call,
             * so this line was only ever reached for a basket every line of which had just been
             * ordered. GAP-280's ruling changes that -- a foreign line is now EXCLUDED from the
             * priced basket and the own lines are ordered -- so a mixed guest basket reaches this
             * statement with a row that was never ordered, and a blanket delete would remove it.
             *
             * THE RULING SAYS NOT TO: the shopper is told the line is unavailable and left able to
             * remove it. Deleting it here would do the opposite -- it would disappear silently,
             * which is precisely the "behind the shopper's back" outcome the ruling names, and the
             * shopper would have no way to tell a line they chose to drop from one the platform
             * dropped for them.
             *
             * WHY THE ROWS ARE READ RATHER THAN JOINED OUT. `products` is not scoped and `carts`
             * is, so the obvious `whereNotIn('product_id', <subquery on products>)` would compose a
             * scoped query with an unscoped one and read against whichever tenant happened to
             * resolve. The ids are gathered with the SAME shared predicate as the readers and the
             * checkout gate instead -- one definition of "provably foreign", not a fourth.
             *
             * `clearCartLines()` has already removed every line the order WAS built from, so
             * for an ordinary basket this statement now deletes what it always did (nothing that
             * matters) and for a mixed one it leaves exactly the row the shopper still needs.
             */
            $ssForeignGuestRows = [];

            foreach (Cart::forGuestCookie($cart)->get(['id', 'product_id']) as $ssGuestRow) {
                if (empty($ssGuestRow->product_id) || ! is_numeric($ssGuestRow->product_id)) {
                    continue;
                }

                $ssGuestOwner = \App\Models\Product::withoutGlobalScopes()
                    ->whereKey($ssGuestRow->product_id)
                    ->value('store_id');

                if (\App\Support\Commerce\CartLineProduct::provablyForeign($ssGuestOwner, $store->id ?? null)) {
                    $ssForeignGuestRows[] = (int) $ssGuestRow->id;
                }
            }

            $ssGuestCartQuery = Cart::forGuestCookie($cart);

            if ($ssForeignGuestRows !== []) {
                $ssGuestCartQuery->whereNotIn('id', $ssForeignGuestRows);
            }

            $cart = $ssGuestCartQuery->delete();
            // $order_array['order_id'] = $order->id;
            // $cart_array = [];
            // $cart_json = json_encode($cart_array);
            // Cookie::queue('cart', $cart_json, 1440);

            if (auth('customers')->user()) {
                event(new AddRewardClubPoint($requests_data, $order, $slug));
            }




try {
    app(\App\Services\StoreNotificationService::class)
        ->orderPaid($order);
} catch (\Throwable $e) {
    \Log::error('Failed to send store notification', [
        'order_id' => $order->id,
        'message' => $e->getMessage(),
    ]);
}




$r=$request->all();







$selectedMethodId = $requests_data['method_id'] ?? null;

if ($selectedMethodId) {
    $selectedShippingMethod = ShippingMethod::query()
        ->where('id', $selectedMethodId)
        ->where('store_id', $store->id)
        ->first();

    /*
     * `GAP-262` — A DECLARED IDENTITY ALSO DISPATCHES, **IN ADDITION TO** THE NAME TEST.
     *
     * `CartController::get_shipping_method()` now prices the weight-based arm from
     * `shipping_methods.method_type`, so a merchant may legitimately hold a `delivery_syria` method
     * under a name of their own — in Arabic, say. Without this limb that method would be PRICED as
     * carriage and no parcel would ever be created: a state this slice would have introduced.
     *
     * **ADDITIVE ON PURPOSE.** The existing `trim()`-ed name test is kept exactly as it is, so every
     * row that dispatches today still dispatches — including one named `' Delivery Syria'`, which
     * `ShippingMethodKind`'s byte-exact legacy map would NOT resolve. Replacing the test with the
     * identity would have silently stopped dispatching for such a row, which is a fulfilment
     * regression wearing a refactor's clothes. Only a row that DECLARES the kind is newly admitted,
     * and no such row exists until a merchant creates one.
     */
    if (
        $selectedShippingMethod && (
            trim((string) $selectedShippingMethod->method_name) === 'Delivery Syria'
            || \App\Support\Shipping\ShippingMethodKind::fromDeclaredType(
                $selectedShippingMethod->method_type
            ) === \App\Support\Shipping\ShippingMethodKind::DELIVERY_SYRIA
        )
    ) {
        $deliverySyriaResult = $this->webhook(
            $order,
            $OrderBillingDetail,
            $request->all(),
            $products_weight_array,
            $owner
        );

        if (!($deliverySyriaResult['success'] ?? false)) {
            Log::error('Delivery Syria parcel was not created', [
                'order_id' => $order->id ?? null,
                'method_id' => $selectedMethodId,
                'result' => $deliverySyriaResult,
            ]);
        }
    }
}














            // P1-ORD-13: the thank-you page resolves the PRIMARY KEY this session placed, because
            // `product_order_id` is a bare timestamp two same-second orders in one store share --
            // the number alone showed one buyer the other's order, and after P1-ORD-08 refused both.
            \App\Services\OrderCompleteBinding::remember($order->id);
            return redirect()->route('order.complete', $slug)->with('data', $order->product_order_id);
        } else {
            /* `GAP-413` (1)(a). Measured EFFECTIVELY UNREACHABLE -- this sits after `DB::commit()`,
               whose `catch` rethrows, so `$order` and `$OrderBillingDetail` are both set by the time
               the test above runs -- and converted anyway, for the reason given at the json-field exit:
               a `JsonResponse` from this method is a 500 at the caller whichever branch produced it.
               No give-back here: the order has COMMITTED, so the stock belongs to it. */
            return redirect()->back()->with('error', 'Somthing went wrong.');
        }
    }










/**
 * How much cash the courier must collect on delivery.
 *
 * The amount owed is the order total for a cash-on-delivery order and nothing
 * for an order that was settled online. The Delivery Syria payload used to send
 * the literal '0' in every case, so a COD parcel was dispatched with an
 * instruction to collect nothing.
 *
 * The format matches `selling_price` in the same payload, which is the order
 * total cast to string, so the two figures are expressed identically.
 *
 * @param  \App\Models\Order $order
 */
private function codCashCollectionAmount($order): string
{
    $paymentType = strtolower(trim((string) ($order->payment_type ?? '')));

    if (!in_array($paymentType, ['cod', 'cash_on_delivery', 'cash'], true)) {
        return '0';
    }

    $amount = $order->final_price ?? 0;

    if (!is_numeric($amount) || (float) $amount <= 0) {
        // A COD order with no collectable total is a data problem, not a
        // zero-value delivery: say so rather than silently shipping '0'.
        Log::error('COD order has no collectable total; courier told to collect 0', [
            'order_id' => $order->id ?? null,
            'payment_type' => $paymentType,
            'final_price' => (string) $amount,
        ]);

        return '0';
    }

    return (string) $amount;
}

private function webhook(
    $order,
    $billing,
    array $requestData,
    array $productsWeight,
    $owner
): array {
    $secret = trim((string) ($owner->deliverysyria_secret ?? ''));

    if ($secret === '') {
        throw new \RuntimeException(
            'Delivery Syria token is not configured for the store owner.'
        );
    }

    // الوزن الإجمالي = وزن المنتج × الكمية.
    $weight = collect($productsWeight)->sum(function ($item) {
        if (!is_array($item)) {
            return 0;
        }

        $itemWeight = (float) ($item['weight'] ?? 0);
        $quantity = (float) ($item['qty'] ?? 1);

        return $itemWeight * $quantity;
    });

    if ($weight <= 0) {
        $weight = (float) ($requestData['weight'] ?? 1);
    }

    $customerName = trim(
        (string) ($billing->first_name ?? '') . ' ' .
        (string) ($billing->last_name ?? '')
    );

    if ($customerName === '') {
        $customerName = (string) (
            $requestData['customer_name']
            ?? 'Customer'
        );
    }

    $customerAddress = !empty($billing->delivery_address)
        ? (string) $billing->delivery_address
        : (string) ($billing->address ?? '');

    $customerPhone = (string) (
        $billing->telephone
        ?? $requestData['customer_phone']
        ?? ''
    );

    $note = (string) (
        $order->additional_note
        ?: $order->delivery_comment
        ?: ($requestData['note'] ?? '')
    );

    $latitude = $requestData['lat'] ?? null;
    $longitude = $requestData['long'] ?? null;

    /*
     * المحافظة والمدينة موجودتان فعليًا
     * داخل OrderBillingDetail.
     */
    $governorate = State::where('id', $billing->delivery_state)
    ->value('name') ?? '';
    $hubId = (string) ($billing->delivery_city ?? '');

    $chargeDetails = [
        'vatTex'                    => 15,
        'VatAmount'                 => '10.00',
        'deliveryChargeAmount'      => '50.00',
        'codChargeAmount'           => '20.00',
        'totalDeliveryChargeAmount' => '80.00',
        'currentPayable'            => '60.00',
        'packagingAmount'           => '5.00',
        'liquidFragileAmount'       => '10.00',
    ];

    $encodedChargeDetails = json_encode(
        $chargeDetails,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    if ($encodedChargeDetails === false) {
        throw new \RuntimeException(
            'Could not encode chargeDetails: ' . json_last_error_msg()
        );
    }

    $payload = [
        'shop_id' => (string) $order->store_id,

        // البيانات الجديدة.
        'Governorate' => $governorate,
        'hub_id' => $hubId,

        'weight' => (string) $weight,
        'invoice_no' => (string) $order->product_order_id,
        // The courier is now told how much to collect. This was the literal
        // '0', so for a cash-on-delivery order Delivery Syria was dispatched
        // with an instruction to collect NOTHING: the parcel was handed over and
        // no cash was ever asked for. For an order already settled online it
        // stays 0, which is correct.
        'cash_collection' => $this->codCashCollectionAmount($order),
        'selling_price' => (string) $order->final_price,
        'customer_name' => $customerName,
        'customer_address' => $customerAddress,
        'lat' => $latitude !== null ? (string) $latitude : null,
        'long' => $longitude !== null ? (string) $longitude : null,
        'customer_phone' => $customerPhone,
        'note' => $note,
        'parcel_bank' => 'on',
        'fragileLiquid' => 'on',
        'cod_amount2' => '1',
        'chargeDetails' => $encodedChargeDetails,
    ];

    /*
     * نحذف null فقط ونبقي "0" والقيم الفارغة
     * إن كان الـAPI يحتاج وجود الحقل.
     */
    $payload = array_filter(
        $payload,
        static fn ($value) => $value !== null
    );

    Log::info('Delivery Syria outgoing request', [
        'order_id' => $order->id ?? null,
        'authorization' => 'Bearer token exists',
        'token_length' => strlen($secret),
        'x_platform' => 'storesyria',
        'Governorate' => $governorate,
        'hub_id' => $hubId,
        'payload' => $payload,
    ]);

    try {
        $response = Http::acceptJson()
            ->asJson()
            ->withToken($secret)
            ->withHeaders([
                'X-Platform' => 'storesyria',
            ])
            ->connectTimeout(10)
            ->timeout(30)
            ->retry(
                times: 2,
                sleepMilliseconds: 500,
                when: null,
                throw: false
            )
            ->post(
                /*
                 * GAP-447. This was the tunnel URL written out here. The destination now comes
                 * from `config('delivery_syria.base_url')` through ONE resolver shared with
                 * `DeliverySyriaController`, which warns on every push that still uses the
                 * tunnel fallback -- see `App\Support\Delivery\DeliverySyriaEndpoint`. The
                 * payload below is the customer's name, phone, address and the order's value,
                 * sent under the merchant's own bearer token, which is why the destination of
                 * this one line is worth a class.
                 */
                \App\Support\Delivery\DeliverySyriaEndpoint::url('/api/parcel/create-with-security'),
                $payload
            );
    } catch (\Illuminate\Http\Client\ConnectionException $e) {
        Log::error('Delivery Syria connection failed', [
            'order_id' => $order->id ?? null,
            'message' => $e->getMessage(),
        ]);

        return [
            'success' => false,
            'status' => 0,
            'message' => 'Could not connect to Delivery Syria API.',
        ];
    } catch (\Throwable $e) {
        Log::error('Delivery Syria request failed unexpectedly', [
            'order_id' => $order->id ?? null,
            'exception' => get_class($e),
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        return [
            'success' => false,
            'status' => 0,
            'message' => $e->getMessage(),
        ];
    }

    $responseData = $response->json();

    if ($response->failed()) {
        Log::error('Delivery Syria API returned an error', [
            'order_id' => $order->id ?? null,
            'status' => $response->status(),
            'response' => $response->body(),
            'response_json' => $responseData,
            'payload' => $payload,
        ]);

        return [
            'success' => false,
            'status' => $response->status(),
            'message' => is_array($responseData)
                ? ($responseData['message'] ?? $response->body())
                : $response->body(),
            'data' => $responseData,
        ];
    }

    Log::info('Delivery Syria parcel created successfully', [
        'order_id' => $order->id ?? null,
        'response' => $responseData,
    ]);

    return [
        'success' => true,
        'status' => $response->status(),
        'data' => $responseData,
    ];
}




/*
 * P4-F046 -- `webhook_backup()` WAS DELETED HERE, 2026-11-16.
 *
 * It POSTed the whole `$order` model, the raw request and the basket's weights to
 * `https://webhook.site/c331de9b-...`, a PUBLIC bin whose URL is committed in this repository and
 * in its git history -- so anyone holding it reads whatever is sent. It had ZERO callers:
 * `grep -rn 'webhook_backup' app/ packages/ routes/ resources/ tests/` returned only its own
 * declaration, which `P1-SEC-55-OUTBOUND-SENDER-CENSUS.md:147` had already established.
 *
 * DELETED RATHER THAN RE-POINTED, because there is nothing to re-point it AT. It implements no
 * requirement, nothing calls it, and leaving it was one call site away from exfiltrating every
 * order on the platform. That is the whole of its risk and the whole of its value.
 *
 * THIS IS NOT THE P4-F046 FIX AND MUST NOT BE READ AS ONE. The LIVE site is
 * `processBenefit()`'s `"post" => ["url" => "https://webhook.site/fd8b0712-..."]`, which is the
 * server-to-server callback destination for a real storefront payment method. Changing where a
 * payment callback goes is an owner decision -- it is the escalation P1-SEC-55 raised and it is
 * still open -- so that line is untouched and is DECLARED, with its exact reason, by
 * `tests/Feature/Commerce/GatewayCallbackDestinationTest`.
 */












    /**
     * THE WHATSAPP BRIDGE PAGE -- `GAP-1399`: THE VALUE IT PRINTS IS MADE PRINTABLE, NOT DEMANDED.
     *
     * This method does not write an order and takes no money. It renders
     * `resources/views/payment/whatsapp.blade.php`, whose JavaScript opens a WhatsApp URL and then
     * posts to the real relay writer, `POST {slug}/whatsapp` -> `PaymentController::whatsapp()`,
     * which is where `App\Support\Commerce\RelayChannel` judges whether the store offers the
     * channel at all.
     *
     * THE DEFECT, measured 2026-12-03 and re-measured 2026-12-16: the view reads
     * `$data['wts_number']` unconditionally, so `POST {slug}/process-order` with
     * `payment_type=whatsapp` and no such key answered **HTTP 500**
     * (`Undefined array key "wts_number"`), writing no order. One line above fixes it by making the
     * value the view prints always a string.
     *
     * **THE STORE'S CONFIGURATION IS NOT THE VARIABLE, AND `GAP-1399` SAID IT WAS.** The row read
     * *"for any store with no WhatsApp number configured"*. Measured both ways in
     * `Feature\Commerce\RelayBridgeMissingPhoneNumberTest`: with `is_whatsapp_enabled = on`
     * AND the relay `whatsapp_number` stored -- the setting `PaymentSettingController` requires
     * before this method can be enabled -- the page still printed no number, and with no setting at
     * all but a `wts_number` in the body it printed that one. `wts_number` is the SHOPPER's own
     * number, out of the request body.
     *
     * **IT DEFAULTS AND DOES NOT REFUSE, AND A TEST THAT ALREADY EXISTED DECIDED THAT.** Three
     * drafts of this fix refused a missing number instead, each narrower than the last, and the one
     * that was committed refused only an ABSENT key -- with the refusal above
     * `Session::put('request_data', ...)`, which is where a refusal belongs, because that session
     * entry is the checkout state `GuardsGatewayReturn`'s stored-state reader later trusts for
     * `payment_type` and a refused checkout must not leave one behind. That is exactly what broke:
     * NINE cases of `Feature\Commerce\RewardRedemptionCheckoutGateTest` post here through what its
     * own helper calls *the WhatsApp arm* with no `wts_number` and then assert
     * `session('request_data')` is an array, and all nine failed with *"Failed asserting that null
     * is of type array"*. So this door IS reached without the key by something other than the
     * checkout form, and it must still write the state. The full argument, and why a default costs
     * nothing (no first-party code ever reads the value), is on
     * {@see \App\Support\Commerce\RelayChannel::printableRelayNumber()}.
     *
     * THE NORMALISATION IS PLACED WHERE THE REFUSAL WAS, above everything else this method does, so
     * `$data` is printable by the time it reaches `view('payment.whatsapp', compact('data'))`. It
     * does NOT touch what is stored: `Session::put()` below stores `$request->except(...)`, not
     * `$data`, so the stored checkout state is byte-for-byte what it was before this change.
     *
     * WHAT IS NOT CHANGED: the channel flag is still judged only on the writer door, so a caller who
     * posts a number to a store with the channel switched OFF still gets this page and is refused by
     * `RelayChannel` when the page's AJAX reaches the writer. No order is written either way. That
     * residual is stated in the test's docblock and left to its own change.
     */
    public function processWhatsapp($request, $slug, $response)
    {
        $data = $request->all();

        $data['wts_number'] = \App\Support\Commerce\RelayChannel::printableRelayNumber($data['wts_number'] ?? null);

        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        //Session::put('request_data', $request->all());
        return view('payment.whatsapp', compact('data'));
    }

    private function processNepalste($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
        /*
         * P1-SEC-26: READ THE SETTINGS OF THE STORE BEING PAID, NOT THE CALLER'S.
         *
         * {storeSlug}/process-order carries no `auth` and processOrder() treats a web principal as a guest, so a merchant, staff
         * user or super admin with a `web` session is admitted here. A no-argument getAdminAllSetting() then takes its FIRST
         * branch -- Setting::where('created_by', $user->id)->where('store_id', $user->current_store) -- and answers with THAT
         * user's own store. For an anonymous or `customers`-guard shopper it is already correct, via P1-SEC-18 F4's
         * getRouteStoreId() fallback.
         *
         * WHY NOT getAdminAllSetting AT ALL, which took two attempts to get right and is the whole point of this comment:
         *   - getAdminAllSetting() with no arguments is the defect above.
         *   - getAdminAllSetting(null, $storeId) returns an EMPTY array, measured: the first branch still filters
         *     `created_by = $user->id`, so a foreign store id matches no rows.
         *   - getAdminAllSetting($store->created_by, $storeId) looked right and is ALSO wrong, found by the read-only review of this
         *     fix. `settings.created_by` is not the store's owner -- it is WHOEVER SAVED LAST: PaymentSettingController::saveSettings
         *     keys updateOrCreate on ['name','store_id'] only and rewrites `created_by` to auth()->user()->id (:162-173), and
         *     StoreSettingsAccess admits a STAFF member holding the permission. So for a store whose payment tab was last saved by
         *     staff, that pair matches no rows either.
         * The `created_by` limb buys nothing here in any case: every settings writer already scopes `store_id` to its own tenant, so
         * a row carrying this store's id can only have been written by an insider of this store. Dropping it is exactly the predicate
         * the canonical per-store reader uses (Utility::GetValueByName, app/Models/Utility.php:181-196) and that Setting::paymentList
         * and the admin API already use for these same keys -- so the storefront's "SSLCommerz is enabled" and this read now agree.
         * StorelessCredentialReadTest pins every form side by side.
         *
         * Resolved from getRouteStoreId() and not from $store: the line below overwrites this method's own $slug parameter with the
         * request body's `slug`, which the checkout form does not post, so $store is null on the legitimate flow. With no resolvable
         * store (a job, a console run) the ternary falls back to the previous behaviour, which is the right answer there.
         *
         * SCOPE, stated so the next reader is not misled: because of that same $slug overwrite the method dies at the CURRENCY_NAME
         * read below for EVERY caller unless the body carries `slug`, so this correction is live only for that request shape -- which
         * is also the only shape that reaches the gateway, and the shape the original defect needed. Fixing the overwrite is a
         * separate change (it moves currency resolution) and is recorded on #99, not done here. Note also that credentials now come
         * from the PATH store while the currency and success_url still come from the BODY store; previously the pair was (caller's
         * store, body store).
         */
        $sec26Store = \App\Models\Store::find(getRouteStoreId());
        $admin_payment_setting = $sec26Store
            ? \App\Models\Setting::where('store_id', $sec26Store->id)->pluck('value', 'name')->toArray()
            : getAdminAllSetting();

        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $api_key = isset($admin_payment_setting['nepalste_public_key']) ? $admin_payment_setting['nepalste_public_key'] : '';
        $nepalste_mode = isset($admin_payment_setting['nepalste_mode']) ? $admin_payment_setting['nepalste_mode'] : '';

        $orderID = $request->customer_id . date('YmdHis');
        $cartlist_final_price = $request->cartlist_final_price;
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));

        $requests_data = $request->all();


        $parameters = [
            'identifier' => 'DFU80XZIKS',
            'currency' => $currency,
            'amount' => $cartlist_final_price,
            'details' => 'test',
            'ipn_url' => route('store.payment.status', $slug),
            'cancel_url' => route('nepalste.cancel'),
            'success_url' => route('store.payment.status', $slug),
            'public_key' => $api_key,
            'site_logo' => 'https://nepalste.com.np/assets/images/logoIcon/logo.png',
            'checkout_theme' => 'dark',
            'customer_name' => 'John Doe',
            'customer_email' => 'john@mail.com',
        ];

        if ($nepalste_mode == 'live') {
            //live end point
            $url = "https://nepalste.com.np/payment/initiate";
        } else {
            //test end point
            $url = "https://nepalste.com.np/sandbox/payment/initiate";
        }
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        \Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        $ch = curl_init();
        /*
         * TLS VERIFICATION IS ON, AND BOTH HALVES ARE PASSED EXPLICITLY. `#137` audit; owner
         * ruling 2026-12-04: *"Require valid certificate verification for payment and settlement
         * channels. Do not disable certificate validation as a compatibility workaround. Use
         * provider-supported trust configuration."* This site set `CURLOPT_SSL_VERIFYHOST, false`, so any interceptor
         * could present their own certificate and both read the merchant's credential and REWRITE
         * the answer. libcurl's defaults are already these two values, but a default is not
         * evidence: `Tests\Unit\Security\OutboundTlsVerificationCensusTest` reads this source, and
         * `VERIFYHOST` is the half that would otherwise be silently absent. No `CURLOPT_CAINFO` is
         * set, so the trust anchor is the operating system's own store -- the provider-supported
         * configuration, and the one thing a deployment can manage without a code change.
         */
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $parameters);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $result = curl_exec($ch);
        curl_close($ch);

        $result = json_decode($result, true);
        if (isset($result['success'])) {
            return redirect($result['url']);
        }else{
            return redirect()->back()->with('error',isset($result['message']) ? $result['message'] : 'Something went wrong');
        }
    }

    private function processKhalti($request, $slug, $response)
    {
        $data = $request->all();
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        $store = Store::where('slug', $request->slug)->first();
        $admin_payment_setting = getAdminAllSetting();
        return view('payment.khalti', compact('data', 'admin_payment_setting', 'store'));
    }

    private function processPayHere($request, $slug, $response)
    {
        // PAYHERE IS RETIRED BY OWNER DECISION. REFUSE DELIBERATELY, NOT INCIDENTALLY.
        //
        // The owner's closure decision is that PayHere is not needed, so the integration is
        // withdrawn rather than merely broken: lahirulhr/laravel-payhere has been removed from
        // composer.json and composer.lock, and this path is closed on purpose and permanently.
        //
        // This refusal is FIRST and UNCONDITIONAL. It does not ask whether the SDK happens to
        // be loadable, because "the class is missing" is a symptom of the removal, not the
        // reason for it -- and a future tree that somehow vendored the SDK back in must still
        // refuse, instead of quietly resuming charges through a gateway the owner retired.
        // The class_exists() check below is kept as a SECOND line of defence only.
        //
        // It returns the SAME redirect-with-error this method already produces for other
        // failures, and it runs BEFORE $store/$admin_payment_setting are read and before the
        // try block's Session::put('request_data') and CheckoutAttachmentStore() writes, so a
        // refused checkout leaves no row, no session state and no attachment behind.
        //
        // NOT the plan-activation gate: that is assertPlanActivationEnabled('payhere') driven
        // by config/payments.php, and it stays where it is. See docs/BUILD-REPRODUCIBILITY.md.
        \Log::warning('PayHere storefront checkout refused: the integration is retired (owner decision).', [
            'store_slug' => is_object($request) ? ($request->slug ?? null) : null,
        ]);

        return redirect()->back()->with('error', __('PayHere is currently unavailable. Please choose another payment method.'));

        // Second line of defence. Unreachable while the refusal above stands; it is retained so
        // that deleting the refusal does not silently re-expose a call to a class that the
        // committed lock does not install. Calling a missing class raises \Error, which
        // `catch (\Exception)` would NOT catch, which is how this path used to 500.
        if (!class_exists(PayHere::class)) {
            \Log::error('PayHere checkout refused: package lahirulhr/laravel-payhere is not installed (' . PayHere::class . ' missing). See docs/BUILD-REPRODUCIBILITY.md.');

            return redirect()->back()->with('error', __('PayHere is currently unavailable. Please choose another payment method.'));
        }

        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
        $admin_payment_setting = getAdminAllSetting(null, $store->id);

        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $orderID = $request->customer_id . date('YmdHis');
        $cartlist_final_price = $request->sub_total;
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));

        $requests_data = $request->all();
        try {
            $config = [
                'payhere.api_endpoint' => $admin_payment_setting['payhere_mode'] === 'sandbox'
                    ? 'https://sandbox.payhere.lk/'
                    : 'https://www.payhere.lk/',
            ];

            $config['payhere.merchant_id'] = $admin_payment_setting['payhere_merchant_id'] ?? '';
            $config['payhere.merchant_secret'] = $admin_payment_setting['payhere_merchant_secret'] ?? '';
            $config['payhere.app_secret'] = $admin_payment_setting['payhere_app_secret'] ?? '';
            $config['payhere.app_id'] = $admin_payment_setting['payhere_app_id'] ?? '';
            config($config);

            $hash = strtoupper(
                md5(
                    $admin_payment_setting['payhere_merchant_id'] .
                    $orderID .
                    number_format($cartlist_final_price, 2, '.', '') .
                    'LKR' .
                    strtoupper(md5($admin_payment_setting['payhere_merchant_secret']))
                )
            );

            $data = [
                'first_name' => $other_info['firstname'],
                'last_name' => $other_info['lastname'],
                'email' => $other_info['email'],
                'phone' => $other_info['billing_user_telephone'],
                'address' => $other_info['billing_address'],
                'city' => $other_info['billing_city'],
                'country' => $other_info['billing_country'],
                'order_id' => $orderID,
                'items' => 'test',
                'currency' => $currency,
                'amount' => $cartlist_final_price,
                'hash' => $hash,
            ];
            if (is_array($request)) {
                // Convert the array to an Illuminate\Http\Request object
                $request = Request::create('/', 'POST', $request);
            }
            $requestData = $request->except('attachment','payment_receipt');
            Session::put('request_data', $requestData);
            if (module_is_active('CheckoutAttachment')) {
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
            }
            return PayHere::checkOut()
                ->data($data)
                ->successUrl(route('store.payment.status', $slug))
                ->failUrl(route('store.payment.status', $slug))
                ->renderView();
        } catch (\Throwable $e) {
            /*
             * RAISED FROM `debug`, AND THE CONTROL FLOW IS UNTOUCHED.
             *
             * This read `\Log::debug($e->getMessage())`. `debug` is BELOW the observability
             * inventory's floor — `SecurityLogInventoryTest::LEVELS` is literally
             * `['critical', 'warning']` — so a PayHere checkout that failed on this server left no
             * record any census reads or any operator looks at, while the payer was redirected
             * back with the gateway's own message. A payment that fails invisibly is the worst
             * shape on this path.
             *
             * `warning` AND NOT `critical`: nothing was captured and no order was written, so this
             * is a failed attempt rather than money in an unknown state. The exception is still
             * SWALLOWED and the redirect is byte-identical — raising a log level is not a licence
             * to change what a payer sees, and that would be a payment-path change rather than an
             * observability one.
             *
             * THE MESSAGE IS THE CONTEXT, NOT THE TITLE, so the inventory keys on a stable
             * sentence rather than on whatever the gateway said this time.
             */
            \Log::warning('PayHere checkout could not be started; the payer was returned to the checkout.', [
                'slug' => $slug ?? null,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->with('error', __($e->getMessage()));
        }
    }

    private function processAuthorizeNet($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
        /*
         * P1-SEC-26: READ THE SETTINGS OF THE STORE BEING PAID, NOT THE CALLER'S.
         *
         * {storeSlug}/process-order carries no `auth` and processOrder() treats a web principal as a guest, so a merchant, staff
         * user or super admin with a `web` session is admitted here. A no-argument getAdminAllSetting() then takes its FIRST
         * branch -- Setting::where('created_by', $user->id)->where('store_id', $user->current_store) -- and answers with THAT
         * user's own store. For an anonymous or `customers`-guard shopper it is already correct, via P1-SEC-18 F4's
         * getRouteStoreId() fallback.
         *
         * WHY NOT getAdminAllSetting AT ALL, which took two attempts to get right and is the whole point of this comment:
         *   - getAdminAllSetting() with no arguments is the defect above.
         *   - getAdminAllSetting(null, $storeId) returns an EMPTY array, measured: the first branch still filters
         *     `created_by = $user->id`, so a foreign store id matches no rows.
         *   - getAdminAllSetting($store->created_by, $storeId) looked right and is ALSO wrong, found by the read-only review of this
         *     fix. `settings.created_by` is not the store's owner -- it is WHOEVER SAVED LAST: PaymentSettingController::saveSettings
         *     keys updateOrCreate on ['name','store_id'] only and rewrites `created_by` to auth()->user()->id (:162-173), and
         *     StoreSettingsAccess admits a STAFF member holding the permission. So for a store whose payment tab was last saved by
         *     staff, that pair matches no rows either.
         * The `created_by` limb buys nothing here in any case: every settings writer already scopes `store_id` to its own tenant, so
         * a row carrying this store's id can only have been written by an insider of this store. Dropping it is exactly the predicate
         * the canonical per-store reader uses (Utility::GetValueByName, app/Models/Utility.php:181-196) and that Setting::paymentList
         * and the admin API already use for these same keys -- so the storefront's "SSLCommerz is enabled" and this read now agree.
         * StorelessCredentialReadTest pins every form side by side.
         *
         * Resolved from getRouteStoreId() and not from $store: the line below overwrites this method's own $slug parameter with the
         * request body's `slug`, which the checkout form does not post, so $store is null on the legitimate flow. With no resolvable
         * store (a job, a console run) the ternary falls back to the previous behaviour, which is the right answer there.
         *
         * SCOPE, stated so the next reader is not misled: because of that same $slug overwrite the method dies at the CURRENCY_NAME
         * read below for EVERY caller unless the body carries `slug`, so this correction is live only for that request shape -- which
         * is also the only shape that reaches the gateway, and the shape the original defect needed. Fixing the overwrite is a
         * separate change (it moves currency resolution) and is recorded on #99, not done here. Note also that credentials now come
         * from the PATH store while the currency and success_url still come from the BODY store; previously the pair was (caller's
         * store, body store).
         */
        $sec26Store = \App\Models\Store::find(getRouteStoreId());
        $admin_payment_setting = $sec26Store
            ? \App\Models\Setting::where('store_id', $sec26Store->id)->pluck('value', 'name')->toArray()
            : getAdminAllSetting();

        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);

        $orderID = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }

        $requests_data = $request->all();

        $data = [
            'orderID' => $orderID,
            'customer_id' => $request->customer_id,
            'slug' => $slug,
            'get_amount' => $cartlist_final_price,
        ];

        $data = json_encode($data);
        $req_data = $request->all();
        $get_amount = $cartlist_final_price;

        try {
            return view('payment.authorizenet', compact('req_data', 'admin_payment_setting', 'slug', 'data', 'get_amount'));
        } catch (\Exception $e) {
            \Log::error($e->getMessage());
        }
    }

    public function processTap($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
        $admin_payment_setting = getAdminAllSetting();
        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $tap_secret_key = \App\Models\Utility::GetValueByName('tap_secret_key', $store->id);

        $orderID = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }

        $requests_data = $request->all();

        $TapPay = new Payment(['tap_secret_key' => $tap_secret_key]);

        return $TapPay->charge([
            'amount' => $cartlist_final_price,
            'currency' => $currency,
            'threeDSecure' => 'true',
            'description' => 'test description',
            'statement_descriptor' => 'sample',
            'customer' => [
                    'first_name' => $other_info['firstname'],
                    'email' => $other_info['email'],
                ],
            'source' => [
                'id' => 'src_card'
            ],
            'post' => [
                'url' => null
            ],
            // 'merchant' => [
            //    'id' => 'YOUR-MERCHANT-ID'  //Include this when you are going to live
            // ],
            'redirect' => [
                'url' => route('store.payment.status', $slug)
            ]
        ], true);

    }

    public function processPhonePe($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
        $admin_payment_setting = getAdminAllSetting(null, $store->id);
        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);

        $orderID = $request->customer_id .'_'. date('YmdHis');
        $cartlist_final_price = (float) $request->cartlist_final_price;

        if (is_array($request)) {
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        $requestData['order_id'] = $orderID;
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        
        try {
            $phonepe = new \App\Libraries\PhonePe\PhonePe(
                $admin_payment_setting['phonepe_client_id'] ?? '',
                $admin_payment_setting['phonepe_client_secret'] ?? '',
                $admin_payment_setting['phonepe_mode'] ?? 'sandbox'
            );

            $result = $phonepe->initiatePayment([
                'merchantOrderId' => $orderID,
                'amount' => $cartlist_final_price,
                'message' => 'Order Payment',
                'redirectUrl' => route('store.payment.status', $slug)
            ]);

            if ($result['status']) {
                return redirect()->away($result['data']);
            }
            return redirect()->back()->with('error', $result['error']);

        } catch (\Exception $e) {
            \Log::error('PhonePe Payment Error: ' . $e->getMessage());
            return redirect()->back()->with('error', __('Payment processing failed. Please try again.'));
        }
    }

    public function processPaddle($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        $admin_payment_setting = getAdminAllSetting(null, $store->id);
        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);

        $orderID = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        $requestData['order_id'] = $orderID;
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }

        if (!auth('customers')->user()) {
            $user = auth()->user();
        } else {
            $user = Customer::find($request['customer_id']);
        }
        $requests_data = $request->all();
        config(
            [
                'cashier.vendor_id' => !empty($admin_payment_setting['paddle_vendor_id']) ? $admin_payment_setting['paddle_vendor_id'] : '',
                'cashier.vendor_auth_code' => !empty($admin_payment_setting['paddle_vendor_auth_code']) ? $admin_payment_setting['paddle_vendor_auth_code'] : '',
                'cashier.public_key' => !empty($admin_payment_setting['paddle_public_key']) ? $admin_payment_setting['paddle_public_key'] : '',
                'cashier.sandbox' => !empty($admin_payment_setting['paddle_mode']) ? $admin_payment_setting['paddle_mode'] : true
            ]
        );

        try {
            $price = $cartlist_final_price;
            $paymentData = [
                "$currency:$price"
            ];
            $priceInCents = (int) ($price);
            $printID = 'Order payment';
            $paylink = $user->charge($priceInCents, $printID, [
                'quantity_variable' => 0,
                'discountable' => 0,
                'customer_email' => $other_info['email'],
                'webhook_url' => route('store.payment.status', $slug),
                'return_url' => route('store.payment.status', $slug),
            ]);
            return redirect($paylink);
        } catch (\Throwable $th) {
            return redirect()->back()->with('error', str_replace(array('\'', '"', '`', '{', "\n"), ' ', $th->getMessage()));
        }

    }

    public function processPaiementpro($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        $admin_payment_setting = getAdminAllSetting();
        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $merchant_id = \App\Models\Utility::GetValueByName('paiementpro_merchant_id', $store->id);

        $orderID = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }

        $requests_data = $request->all();

        $call_back = route('store.payment.paiementpro', $slug);

        $data = array(
            'merchantId' => $merchant_id,
            'amount' => $cartlist_final_price,
            'description' => "Api PHP",
            'channel' => $request->channel,
            'countryCurrencyCode' => !empty($currency) ? $currency : '',
            'referenceNumber' => "REF-" . time(),
            'customerEmail' => $other_info['email'],
            'customerFirstName' => $other_info['firstname'],
            'customerLastname' => $other_info['lastname'],
            'customerPhoneNumber' => $request->mobile_number,
            'notificationURL' => $call_back,
            'returnURL' => $call_back,
            'returnContext' => json_encode(["requests_data" => $requests_data])
            ,
        );

        $data = json_encode($data);
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, "https://www.paiementpro.net/webservice/onlinepayment/init/curl-init.php");
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json; charset=utf-8'));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);
        curl_setopt($ch, CURLOPT_HEADER, FALSE);
        curl_setopt($ch, CURLOPT_POST, TRUE);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        /*
         * TLS VERIFICATION IS ON, AND BOTH HALVES ARE PASSED EXPLICITLY. `#137` audit; owner
         * ruling 2026-12-04: *"Require valid certificate verification for payment and settlement
         * channels. Do not disable certificate validation as a compatibility workaround. Use
         * provider-supported trust configuration."* This site set `CURLOPT_SSL_VERIFYPEER, FALSE`, so any interceptor
         * could present their own certificate and both read the merchant's credential and REWRITE
         * the answer. libcurl's defaults are already these two values, but a default is not
         * evidence: `Tests\Unit\Security\OutboundTlsVerificationCensusTest` reads this source, and
         * `VERIFYHOST` is the half that would otherwise be silently absent. No `CURLOPT_CAINFO` is
         * set, so the trust anchor is the operating system's own store -- the provider-supported
         * configuration, and the one thing a deployment can manage without a code change.
         */
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $response = curl_exec($ch);

        curl_close($ch);
        $response = json_decode($response);

        if (isset($response->success) && $response->success == true) {
            // redirect to approve href
            return redirect($response->url);
        } else {
            return redirect()->back()->with('error', $response->message ?? 'Something went wrong.');
        }
    }

    public function processFedPay($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        $admin_payment_setting = getAdminAllSetting();
        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $fedpay_secret_key = \App\Models\Utility::GetValueByName('fedpay_secret_key', $store->id);
        $fedpay_mode = \App\Models\Utility::GetValueByName('fedpay_mode', $store->id);

        if($currency != "XOF"){
            return redirect()->back()->with('error', __('Currency is not Supported , Fedapay Support only XOF .'));
        }


        $orderID = $request->customer_id . date('YmdHis');

        $cartlist_final_price = intval($request->cartlist_final_price);

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }


        $requests_data = $request->all();

        try {
            \FedaPay\FedaPay::setApiKey($fedpay_secret_key);
            \FedaPay\FedaPay::setEnvironment($fedpay_mode);

            $transaction = \FedaPay\Transaction::create([
                "description" => "Fedapay Payment",
                "amount" => $cartlist_final_price,
                "currency" => ["iso" => $currency],
                "callback_url" => route('store.payment.status', $slug),
                /* P4-F044. Byte-identical to `callback_url` -- same defect, same fix. */
                "cancel_url" => route(
                    'store.payment.status',
                    [
                        $slug,
                        '&return_type=cancel&payment_processor=fedapay',
                    ]
                )
            ]);
            $token = $transaction->generateToken();

            return redirect($token->url);
        } catch (\Throwable $th) {
            return redirect()->back()->with('error', str_replace(array('\'', '"', '`', '{', "\n"), ' ', $th->getMessage()));
        }

    }

    public function processCinetPay($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $cinet_pay_site_id = \App\Models\Utility::GetValueByName('cinet_pay_site_id', $store->id);
        $cinet_pay_api_key = \App\Models\Utility::GetValueByName('cinet_pay_api_key', $store->id);

        $orderID = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }

        $requests_data = $request->all();

        $call_back = route('store.payment.cinetpay', $slug);

        $merchant_id = isset($cinet_pay_site_id) ? $cinet_pay_site_id : '';
        $cinet_pay_api_key = isset($cinet_pay_api_key) ? $cinet_pay_api_key : '';
        $call_back = route('store.payment.cinetpay', [$store->slug]) . '?_token=' . csrf_token();
        $returnURL = route('store.payment.cinetpay.return', [$store->slug]) . '?_token=' . csrf_token();

        $transaction_id = strtoupper(str_replace('.', '', uniqid('', true)));

        $data = [
            "amount" => (int) $cartlist_final_price,
            "currency" => 'XOF',
            "apikey" => $cinet_pay_api_key,
            "site_id" => $merchant_id,
            "transaction_id" => $transaction_id,
            "description" => "Api PHP",
            "return_url" => $returnURL,
            "notify_url" => $call_back,
            "metadata" => "REF-" . time(),
            'customer_surname' => $other_info['lastname'],
            'customer_name' => $other_info['firstname'],
            'customer_email' => $other_info['email'],
            'customer_phone_number' => $request->mobile_number,
            'customer_address' => null,
            'customer_city' => null,
            'customer_country' => null,
            'customer_state' => null,
            'customer_zip_code' => null,
        ];

        $curl = curl_init();
        curl_setopt_array($curl, array(
            CURLOPT_URL => 'https://api-checkout.cinetpay.com/v2/payment',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($data),
            /*
             * TLS VERIFICATION IS ON, AND BOTH HALVES ARE PASSED EXPLICITLY. `#137` audit; owner
             * ruling 2026-12-04: *"Require valid certificate verification for payment and settlement
             * channels. Do not disable certificate validation as a compatibility workaround. Use
             * provider-supported trust configuration."* This site set `CURLOPT_SSL_VERIFYPEER => 0`, so any interceptor
             * could present their own certificate and both read the merchant's credential and REWRITE
             * the answer. libcurl's defaults are already these two values, but a default is not
             * evidence: `Tests\Unit\Security\OutboundTlsVerificationCensusTest` reads this source, and
             * `VERIFYHOST` is the half that would otherwise be silently absent. No `CURLOPT_CAINFO` is
             * set, so the trust anchor is the operating system's own store -- the provider-supported
             * configuration, and the one thing a deployment can manage without a code change.
             */
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array(
                    "content-type:application/json"
                ),
        ));
        $response = curl_exec($curl);
        $err = curl_error($curl);
        curl_close($curl);
        $response = json_decode($response);

        if (isset($response->code) && $response->code == '201') {
            $payment_link = $response->data->payment_url; // Retrieving the payment URL
            //Recording information in the database
            //Then redirect to the payment page
            return redirect($payment_link);
        } else {
            return redirect()->back()->with('error', $response->description ?? 'Something went wrong.');
        }
    }

    public function processSenagePay($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME');

        $orderID = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }

        $requests_data = $request->all();
        $price = $requests_data['cartlist_final_price'];
        $user = [
            'name' => $requests_data['billing_info']['firstname'],
            'email' => $requests_data['billing_info']['email'],
            'contact_number' => $requests_data['billing_info']['billing_user_telephone'],
        ];

        try {
            $transactionId = uniqid();

            $senangPaySession = [
                'slug' => $slug
            ];
            $request->session()->put('senangPaySession', $senangPaySession);

            $request = [
                'full_name' => $user['name'],
                'email' => $user['email'],
                'contact_number' => $user['contact_number']
            ];
            $senangPay = new Senangpay();
            $senangPay->setSendPaymentDetails($request, $user['name'], $orderID, $price);

            return redirect($senangPay->processPayment());

        } catch (\Exception $e) {
            /*
             * RAISED FROM `debug` for the same reason as the PayHere arm above: below the
             * observability floor, a failed SenangPay checkout was invisible on the server while
             * the payer was redirected with the gateway's message. `warning`, because nothing was
             * captured; the swallow and the redirect are unchanged.
             */
            \Log::warning('SenangPay checkout could not be started; the payer was returned to the checkout.', [
                'slug' => $slug ?? null,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    public function processCyberSource($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME');

        $orderID = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }

        $requests_data = $request->all();

        $callback_url = 'store.get.cybersource.status';

        $price = $requests_data['cartlist_final_price'];

        $user = [
            'name' => $requests_data['billing_info']['firstname'],
            'email' => $requests_data['billing_info']['email'],
            'contact_number' => $requests_data['billing_info']['billing_user_telephone'],
        ];
        $data = [
            'slug' => $slug,
            'amount' => $price,
            'user' => $user
        ];
        $data = json_encode($data);

        $name = $requests_data['billing_info']['firstname'];
        try {
            return view('plans.cybersourcerequest', compact('callback_url', 'price', 'data', 'name'));
        } catch (\Exception $e) {
            \Log::error($e->getMessage());
        }
    }

    public function processOzow($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        

        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        // $currency = 'ZAR';
        $orderID = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }

        try {
            // The store's own credentials, by id -- like the currency above. A read that names no store has no store_id
            // predicate and returns the last tenant's row (P1-SEC-18 F4); the route fallback covers it, this does not depend on it.
            $siteCode = \App\Models\Utility::GetValueByName('ozow_pay_Site_key', $store->id) ?: '';
            $privateKey = \App\Models\Utility::GetValueByName('ozow_pay_private_key', $store->id) ?: '';
            $apiKey = \App\Models\Utility::GetValueByName('ozow_pay_api_key', $store->id) ?: '';
            $isTest = \App\Models\Utility::GetValueByName('ozow_mode', $store->id) == 'sandbox' ? 'true' : 'false';

            $countryCode = "ZA";
            $currencyCode = $currency;
            $amount = $cartlist_final_price;
            $bankReference = time() . 'FKU';
            $transactionReference = time();


            if ($currencyCode != 'ZAR') {
                return redirect()->back()->with('error', __('currency not supported'));
            }

            $cancelUrl = route('store.get.ozow.status');

            $errorUrl = route('store.get.ozow.status');

            $successUrl = route('store.get.ozow.status');

            $notifyUrl = route('store.get.ozow.status');

            // Calculate the hash with the exact same data being sent
            $inputString = $siteCode . $countryCode . $currencyCode . $amount . $transactionReference . $bankReference . $cancelUrl . $errorUrl . $successUrl . $notifyUrl . $isTest . $privateKey;
            $hashCheck = \App\Http\Controllers\OzowController::generate_request_hash_check($inputString);

            $data = [
                "countryCode" => $countryCode,
                "amount" => $amount,
                "transactionReference" => $transactionReference,
                "bankReference" => $bankReference,
                "cancelUrl" => $cancelUrl,
                "currencyCode" => $currencyCode,
                "errorUrl" => $errorUrl,
                "isTest" => $isTest, // boolean value here is okay
                "notifyUrl" => $notifyUrl,
                "siteCode" => $siteCode,
                "successUrl" => $successUrl,
                "hashCheck" => $hashCheck,
            ];

            $curl = curl_init();
            curl_setopt_array($curl, array(
                CURLOPT_URL => 'https://api.ozow.com/postpaymentrequest',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 0,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => json_encode($data),
                CURLOPT_HTTPHEADER => array(
                        'Accept: application/json',
                        'ApiKey: ' . $apiKey,
                        'Content-Type: application/json'
                    ),
            ));

            $response = curl_exec($curl);
            curl_close($curl);
            $json_attendance = json_decode($response, true);
            if (isset($json_attendance['url']) && $json_attendance['url'] != null) {
                $OzowPaySession = [
                    'slug' => $slug
                ];
                $request->session()->put('OzowPaySession', $OzowPaySession);
                return redirect()->away($json_attendance['url']);

            } else {
                return redirect()->back()->with('error', $response['message'] ?? 'Something went wrong.');
            }
        } catch (\Exception $e) {
            \Log::error($e->getMessage());
        }
    }

    public function processEasebuzz($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        // By the store's id (P1-SEC-18 F4): a read naming no store returns the last tenant's row.
        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $easebuzz_merchant_key = \App\Models\Utility::GetValueByName('easebuzz_merchant_key', $store->id);
        $easebuzz_salt_key = \App\Models\Utility::GetValueByName('easebuzz_salt_key', $store->id);
        $easebuzz_enviroment_name = \App\Models\Utility::GetValueByName('easebuzz_enviroment_name', $store->id);

        $orderID = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));

        if (is_array($request)) {
            // Convert the array to an Illuminate\Http\Request object
            $request = Request::create('/', 'POST', $request);
        }
        $requests_data = $request->except('attachment','payment_receipt');
        // $requests_data = $request->all();
        // $request->session()->put('easebuzz_request_data', $requests_data);
        // session(['easebuzz_request_data' => $requests_data]);
        Session::put('easebuzz_request_data', $requests_data);
        Session::save();
        $serialized_request_data = urlencode(json_encode($request->all()));
        $call_back = route('store.payment.easebuzz', ['storeSlug' => $slug]) . '?_token=' . csrf_token() . '&request_data=' . $serialized_request_data;

        // $call_back = route('store.payment.easebuzz', ['storeSlug' => $slug]) . '?_token=' . csrf_token();
        $returnURL = route('checkout', $store->slug);

        $transaction_id = strtoupper(str_replace('.', '', uniqid('', true)));
        $easebuzzObj = new Easebuzz($easebuzz_merchant_key, $easebuzz_salt_key, $easebuzz_enviroment_name);
        $price = number_format((float) $cartlist_final_price, 2, '.', '');
        $postData = array(
            "txnid" => $transaction_id,
            "amount" => $price,
            "firstname" => $other_info['firstname'] ?? 'Test',
            "email" => $other_info['email'] ?? 'test@example.com',
            "phone" => '7878787878',
            "productinfo" => 'Test',
            "surl" => $call_back,
            "furl" => $returnURL,
            "udf1" => "aaaa",
            "udf2" => "aaaa",
            "udf3" => "aaaa",
            "udf4" => "aaaa",
            "udf5" => "aaaa",
            "address1" => "aaaa",
            "address2" => "aaaa",
            "city" => "aaaa",
            "state" => "aaaa",
            "country" => "aaaa",
            "zipcode" => "123123"
        );
        $easebuzzObj->initiatePaymentAPI($postData);
        if ($easebuzzObj) {
            return redirect()->back()->with('error', __('Something went wrong.'));
        }
    }

    public function getNMIProductview($request, $slug, $response)
    {
        $requestData = $request->except('attachment','payment_receipt');
        $store = getStore($slug);
        $languages = Utility::languages();
        $currantLang = \Cookie::get('LANGUAGE') ?? $store->default_language;
        Session::put('request_data', $requestData);
        $currentTheme = $store->theme_id;
        return view('front_end.payment.nmi-payment', compact('request', 'slug', 'response', 'currentTheme', 'currantLang'));
    }

    public function processPayU($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        $merchant_key = \App\Models\Utility::GetValueByName('payu_merchant_key', $store->id);
        $salt_key = \App\Models\Utility::GetValueByName('payu_salt_key', $store->id);
        $payu_mode = \App\Models\Utility::GetValueByName('payu_mode', $store->id);

        $orderID = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;
        $pay_id = $orderID . '777';

        $txnid = $orderID;

        if (is_array($request)) {
            $request = Request::create('/', 'POST', $request);
        }

        $requestData = $request->except('attachment','payment_receipt');

        \Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        $furl = route('store.payu.status', ['data' => Crypt::encrypt(['status' => 'false', 'order_id' => $orderID])]);
        $surl = route('store.payu.status', ['data' => Crypt::encrypt(['status' => 'true', 'order_id' => $orderID])]);
        $session = ['slug' => $slug];
        $request->session()->put('\'' . $orderID . '\'', $session);
        $pay = [
            'key' => $merchant_key,
            'mode' => $payu_mode,
            'salt' => $salt_key,
            'txnid' => $txnid,
            'amount' => $cartlist_final_price,
            'firstname' => $other_info['firstname'],
            'email' => $other_info['email'],
            'surl' => $surl,
            'furl' => $furl,
            'productinfo' => 'WorkDo',
            'service_provider' => 'payu_paisa',
        ];

        // Session::put('\'' . $orderID . '\'', $pay);
        $request->session()->put('\'' . $pay_id . '\'', $pay);
        return redirect()->to(route('payu.pay', ['pay' => Crypt::encrypt($pay_id)]));
    }

    private function processSofort($request, $slug, $response)
    {
        $slug = $request['slug'];
        $store = Store::where('slug', $request['slug'])->first();
        $sofort_secret_key = \App\Models\Utility::GetValueByName('sofort_secret_key', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        $orderID = $request['customer_id'] . date('YmdHis');
        $cartlist_final_price = $request['cartlist_final_price'];
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($CURRENCY, '', $cartlist_final_price)));
        if ($totalprice > 0.0) {
            $l_name = $store->slug;
            $stripe_formatted_price = in_array(
                $CURRENCY_NAME,
                [
                    'MGA',
                    'BIF',
                    'CLP',
                    'PYG',
                    'DJF',
                    'RWF',
                    'GNF',
                    'UGX',
                    'JPY',
                    'VND',
                    'VUV',
                    'XAF',
                    'KMF',
                    'KRW',
                    'XOF',
                    'XPF',
                ]
            ) ? number_format($totalprice, 2, '.', '') : \App\Support\Money\StripeMinorUnits::nonZeroDecimalAmount($totalprice, $CURRENCY_NAME);

            $return_url_parameters = function ($return_type) {
                return '&return_type=' . $return_type . '&payment_processor=stripe';
            };

            Stripe\Stripe::setApiKey($sofort_secret_key);

            $data = StripeSession::create([
                'payment_method_types' => ['sofort'],
                'line_items' => [
                    [
                        'price_data' => [
                            'currency' => $CURRENCY_NAME,
                            'product_data' => [
                                'name' => $store->name,
                            ],
                            'unit_amount' => (int) $stripe_formatted_price,
                        ],
                        'quantity' => 1,
                    ]
                ],
                'mode' => 'payment',
                'success_url' => route(
                    'store.payment.status',
                    [
                        $slug,
                        $return_url_parameters('success'),
                    ]
                ),
                /* P4-F044. This carried the slug and nothing else, so a Sofort cancellation
                   arrived at the storefront return looking exactly like a payment. The success
                   leg above already used the marker; this one simply never did. */
                'cancel_url' => route(
                    'store.payment.status',
                    [
                        $slug,
                        $return_url_parameters('cancel'),
                    ]
                ),
            ]);
            if (is_array($request)) {
                // Convert the array to an Illuminate\Http\Request object
                $request = Request::create('/', 'POST', $request);
            }
            $requestData = $request->except('attachment','payment_receipt');
            Session::put('request_data', $requestData);
            if (module_is_active('CheckoutAttachment')) {
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
            }
            $data = $data ?? false;
            try {
                $place_order_data = ($data);
                return $place_order_data->url;
            } catch (\Exception $e) {
                return redirect()->route('checkout', $slug)->with('error', __('Transaction has been failed!'));
            }
        }
        return response()->json(['message' => 'Payment processed using Stripe']);
    }

    private function processESewa($request, $slug, $response)
    {
        $slug = $request['slug'];
        $store = Store::where('slug', $request['slug'])->first();
        $esewa_merchant_key = \App\Models\Utility::GetValueByName('esewa_merchant_key', $store->id);
        $esewa_mode = \App\Models\Utility::GetValueByName('esewa_mode', $store->id);
        $CURRENCY_NAME = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', $store->id);

        $orderID = $request['customer_id'] . date('YmdHis');
        $cartlist_final_price = $request['cartlist_final_price'];
        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($CURRENCY, '', $cartlist_final_price)));

        if ($totalprice > 0.0) {
            config([
                'esewa.scd' => isset($esewa_merchant_key) ? $esewa_merchant_key : '',
                'esewa.env' => ucfirst(isset($esewa_mode) ? $esewa_mode : 'Sandbox'),
            ]);
            $payment = new eSewa();
            $successURL = route('store.payment.status', $slug);
            $faildURL = route('esewa.transaction.failure', $slug);
            $pay = $payment->esewaCheckout($cartlist_final_price, 0, 0, 0, $orderID, $successURL, $faildURL);
            $requestData = $request->except('attachment','payment_receipt');
            Session::put('request_data', $requestData);
            if (module_is_active('CheckoutAttachment')) {
                \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
            }
            try {
                return redirect()->away($pay);
            } catch (\Exception $e) {
                return redirect()->route('checkout', $slug)->with('error', __('Transaction has been failed!'));
            }
        }
        return response()->json(['message' => 'Payment processed using Stripe']);
    }

    public function processPaynow($request, $slug, $response)
    {
		$slug = !empty($request->slug) ? $request->slug : '';
		$store = getStore($slug);
		
		$other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

		$currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);

		$orderID = $request->customer_id . date('YmdHis');

		$cartlist_final_price = $request->cartlist_final_price;

		$totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
		$requestData = $request->except('attachment','payment_receipt');
		Session::put('request_data', $requestData);

		if (module_is_active('CheckoutAttachment')) {
		    \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
		}

		try {
		    $requests_data = $request->all();
		    $user =[
		        'name' => $requests_data['billing_info']['firstname'],
		        'email' => $requests_data['billing_info']['email'],
		        'contact_number' => $requests_data['billing_info']['billing_user_telephone'],
		    ];

		        $integration_id =  \App\Models\Utility::GetValueByName('paynow_pay_integration_id', $store->id) ? \App\Models\Utility::GetValueByName('paynow_pay_integration_id', $store->id) : '';
		        $integration_key = \App\Models\Utility::GetValueByName('paynow_pay_integration_key', $store->id) ? \App\Models\Utility::GetValueByName('paynow_pay_integration_key', $store->id) : '';
		        $merchant_email = \App\Models\Utility::GetValueByName('paynow_pay_merchant_email', $store->id) ? \App\Models\Utility::GetValueByName('paynow_pay_merchant_email', $store->id) : '';
		        $mode = \App\Models\Utility::GetValueByName('paynow_mode', $store->id) && \App\Models\Utility::GetValueByName('paynow_mode', $store->id) == 'sandbox'  ? 'sandbox' : 'production';

		        $data =[
		            'slug'=>$slug,
		            'amount' => $cartlist_final_price,
		            'store_id' =>  $store->id,
		            'order_id' => $orderID,
		            'email' => $user['email'],
		        ];

		        $success_url = route('store.get.Paynow.status',['data'=> $data]);

		        $faild_url = route('store.get.Paynow.status',['data'=> $data]);

		        if($mode == 'sandbox'){
		            $email = $merchant_email;
		        }elseif($mode == 'production'){
		            $email = $user['email'];
		        }

		        $pay=[
		            'integration_id'=>$integration_id,
		            'integration_key'=>$integration_key,
		            'success_url'=>$success_url,
		            'faild_url'=>$faild_url,
		            'email'=>$email,
		            'order_id' => $orderID,
		            'item' => 'Item Order',
		            'amount' => $cartlist_final_price,
		        ];

		        $response= \App\Http\Controllers\PaynowController::paynowPayment($pay);
		        return $response;

		} catch (\Exception $ex) {
		    $exMessage = __('Paynow.' . $ex->getMessage());
		    return redirect()->route('checkout', $slug)->with('error', $ex->getMessage() ?? 'Something went wrong.');
		}
    }

    public function processMyfatoorah($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);

        $orderId = $request->customer_id . date('YmdHis') . strtoupper(bin2hex(random_bytes(4))); // unique: the way back compares it

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        $requestData = $request->except('attachment','payment_receipt');
        \Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        try {
            $allowedCurrencies = ['SAR', 'QAR', 'OMR', 'KWD', 'BHD', 'JOD', 'AED', 'USD'];

            if (!in_array($currency, $allowedCurrencies)) {
                return redirect()->back()->with('error', __('Selected currency is not supported for MyFatoorah payment.'));
            }

            $mfConfig = [
                'apiKey' => \App\Models\Utility::GetValueByName('myfatoorah_pay_api_key', $store->id) ? \App\Models\Utility::GetValueByName('myfatoorah_pay_api_key', $store->id) : '',
                'isTest' => \App\Models\Utility::GetValueByName('myfatoorah_mode', $store->id) == 'sandbox' ? true : false,
                'countryCode' => \App\Models\Utility::GetValueByName('myfatoorah_pay_country_iso', $store->id) ? \App\Models\Utility::GetValueByName('myfatoorah_pay_country_iso', $store->id) : '',
            ];

            //For example: pmid=0 for MyFatoorah invoice or pmid=1 for Knet in test mode
            $paymentId = request('pmid') ?: 0;
            $sessionId = request('sid') ?: null;
            $requests_data = $request->all();
            $callbackURL = route('store.myfatoorah.call_back');

            $curlData = [
                'CustomerName' => $requests_data['billing_info']['firstname'],
                'InvoiceValue' => $request->cartlist_final_price,
                'DisplayCurrencyIso' => $currency,
                'CustomerEmail' => $requests_data['billing_info']['email'],
                'CallBackUrl' => $callbackURL,
                'ErrorUrl' => $callbackURL,
                'MobileCountryCode' => '+965',
                'CustomerMobile' => $requests_data['billing_info']['billing_user_telephone'],
                'Language' => 'en',
                'CustomerReference' => $orderId,
                'SourceInfo' => 'Laravel ' . app()::VERSION . ' - MyFatoorah Package ' . MYFATOORAH_LARAVEL_PACKAGE_VERSION
            ];

            $mfObj = new \MyFatoorah\Library\API\Payment\MyFatoorahPayment($mfConfig);
            $payment = $mfObj->getInvoiceURL($curlData, $paymentId, $orderId, $sessionId);

            $MyFatoorahSession = [
                'slug' => $slug,
                'store_id' => $store->id, 'order_id' => $orderId,
            ];
            $request->session()->put('MyFatoorahSession', $MyFatoorahSession);

            return redirect($payment['invoiceURL']);
        } catch (\Exception $ex) {
            $exMessage = __('myfatoorah.' . $ex->getMessage());
            return redirect()->back()->with('error', $ex->getMessage() ?? 'Something went wrong.');
        }
    }

    public function processDPO($request, $slug, $response)
    {
        $slug = ! empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);

        $orderId = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);

        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }

        try {
            $currantLang = \Cookie::get('LANGUAGE') ?? $store->default_language;
            $requests_data = $request->all();
            $user = [
                'name' => $requests_data['billing_info']['firstname'],
                'email' => $requests_data['billing_info']['email'],
                'contact_number' => $requests_data['billing_info']['billing_user_telephone'],
            ];

            return redirect()->route('store.dpo.view', [
                'slug' => $slug,
                'store_id' => $store->id,
                'total_price' => $totalprice,
                'user' => $user,
                'action' => route('store.pay.with.dpo')
            ]);
        } catch (\Exception $ex) {
            $exMessage = __('DPO.' . $ex->getMessage());

            return redirect()->route('checkout', $slug)->with('error', $ex->getMessage() ?? 'Something went wrong.');
        }
    }

    public function processBraintree($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);

        $orderId = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);

        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }

        try {
            $BraintreeSession = [
                'amount' => $cartlist_final_price,
                'slug' => $slug,
                'store_id' => $store->id,
            ];
            $request->session()->put('\'' . $orderId . '\'', $BraintreeSession);

            $config = new \Braintree\Configuration([
                'environment' => \App\Models\Utility::GetValueByName('braintree_mode', $store->id) ?? 'sandbox',
                'merchantId' => \App\Models\Utility::GetValueByName('braintree_pay_merchant_id', $store->id) ?? '',
                'publicKey' => \App\Models\Utility::GetValueByName('braintree_pay_public_key', $store->id) ?? '',
                'privateKey' => \App\Models\Utility::GetValueByName('braintree_pay_private_key', $store->id) ?? '',
            ]);
            $gateway = new \Braintree\Gateway($config);
            $clientToken = $gateway->clientToken()->generate();

            if (!empty($clientToken)) {
                $url = route('store.braintree.pay', [
                    'token' => $clientToken,
                    'orderID' => $orderId,
                    'action' => route('store.braintree.status'),
                    'return_url' => route('checkout', $slug),
                    'user' => ' ',
                    'amount' => $currency . ' ' . $cartlist_final_price,
                ]);
                return redirect()->away($url);
            } else {
                return redirect()->route('checkout', $slug)->with('error', __('Transaction failed'));
            }
        } catch (\Exception $ex) {
            $exMessage = __('braintree.' . $ex->getMessage());
            return redirect()->route('checkout', $slug)->with('error', $ex->getMessage() ?? 'Something went wrong.');
        }
    }

    public function processPowerTranz($request, $slug, $response)
    {
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        $currentTheme = $store->theme_id;
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;

        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);

        $orderId = $request->customer_id . date('YmdHis');

        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);

        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }

        try {
            $currantLang = \Cookie::get('LANGUAGE') ?? $store->default_language;
            $requests_data = $request->all();
            $user = [
                'name' => $requests_data['billing_info']['firstname'],
                'email' => $requests_data['billing_info']['email'],
                'contact_number' => $requests_data['billing_info']['billing_user_telephone'],
            ];

            return redirect()->route('store.Powertranz.view', [
                'slug' => $slug,
                'amount' => $cartlist_final_price,
                'store_id' => $store->id,
                'currantLang' => $currantLang,
                'currentTheme' => $currentTheme,
                'user' => $user
            ]);
        } catch (\Exception $ex) {
            $exMessage = __('Powertranz.' . $ex->getMessage());
            return redirect()->route('checkout', $slug)->with('error', $ex->getMessage() ?? 'Something went wrong.');
        }
    }
    public function processSSLCommerz($request, $slug, $response)
    {
        /*
         * P1-SEC-26: READ THE SETTINGS OF THE STORE BEING PAID, NOT THE CALLER'S.
         *
         * {storeSlug}/process-order carries no `auth` and processOrder() treats a web principal as a guest, so a merchant, staff
         * user or super admin with a `web` session is admitted here. A no-argument getAdminAllSetting() then takes its FIRST
         * branch -- Setting::where('created_by', $user->id)->where('store_id', $user->current_store) -- and answers with THAT
         * user's own store. For an anonymous or `customers`-guard shopper it is already correct, via P1-SEC-18 F4's
         * getRouteStoreId() fallback.
         *
         * WHY NOT getAdminAllSetting AT ALL, which took two attempts to get right and is the whole point of this comment:
         *   - getAdminAllSetting() with no arguments is the defect above.
         *   - getAdminAllSetting(null, $storeId) returns an EMPTY array, measured: the first branch still filters
         *     `created_by = $user->id`, so a foreign store id matches no rows.
         *   - getAdminAllSetting($store->created_by, $storeId) looked right and is ALSO wrong, found by the read-only review of this
         *     fix. `settings.created_by` is not the store's owner -- it is WHOEVER SAVED LAST: PaymentSettingController::saveSettings
         *     keys updateOrCreate on ['name','store_id'] only and rewrites `created_by` to auth()->user()->id (:162-173), and
         *     StoreSettingsAccess admits a STAFF member holding the permission. So for a store whose payment tab was last saved by
         *     staff, that pair matches no rows either.
         * The `created_by` limb buys nothing here in any case: every settings writer already scopes `store_id` to its own tenant, so
         * a row carrying this store's id can only have been written by an insider of this store. Dropping it is exactly the predicate
         * the canonical per-store reader uses (Utility::GetValueByName, app/Models/Utility.php:181-196) and that Setting::paymentList
         * and the admin API already use for these same keys -- so the storefront's "SSLCommerz is enabled" and this read now agree.
         * StorelessCredentialReadTest pins every form side by side.
         *
         * Resolved from getRouteStoreId() and not from $store: the line below overwrites this method's own $slug parameter with the
         * request body's `slug`, which the checkout form does not post, so $store is null on the legitimate flow. With no resolvable
         * store (a job, a console run) the ternary falls back to the previous behaviour, which is the right answer there.
         *
         * SCOPE, stated so the next reader is not misled: because of that same $slug overwrite the method dies at the CURRENCY_NAME
         * read below for EVERY caller unless the body carries `slug`, so this correction is live only for that request shape -- which
         * is also the only shape that reaches the gateway, and the shape the original defect needed. Fixing the overwrite is a
         * separate change (it moves currency resolution) and is recorded on #99, not done here. Note also that credentials now come
         * from the PATH store while the currency and success_url still come from the BODY store; previously the pair was (caller's
         * store, body store).
         */
        $sec26Store = \App\Models\Store::find(getRouteStoreId());
        // This is the money-bearing one of the three: sslcommerz_pay_store_id and sslcommerz_pay_secret_key below are posted to the
        // gateway as store_id/store_passwd, so the wrong row here creates the payment against the signed-in merchant's OWN account.
        $payment_setting        = $sec26Store
            ? \App\Models\Setting::where('store_id', $sec26Store->id)->pluck('value', 'name')->toArray()
            : getAdminAllSetting();
        $slug = !empty($request->slug) ? $request->slug : '';
        $store = getStore($slug);
        
        $other_info = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
        $currency = \App\Models\Utility::GetValueByName('CURRENCY_NAME', $store->id);

        $orderId = $request->customer_id . date('YmdHis');
        $cartlist_final_price = $request->cartlist_final_price;

        $totalprice = str_replace(' ', '', str_replace(',', '', str_replace($currency, '', $cartlist_final_price)));
        $requestData = $request->except('attachment','payment_receipt');
        Session::put('request_data', $requestData);
        if (module_is_active('CheckoutAttachment')) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentStore($slug, $request);
        }
        $user = \Auth::user();
        
        // `?? ''` because these two were the only unguarded dereferences of the array (their siblings all use isset), so an empty
        // read 500'd here instead of failing the gateway call. Defensive either way; the store-scoped read above is the actual fix.
        $sslcommerz_pay_store_id = $payment_setting['sslcommerz_pay_store_id'] ?? '';
        $sslcommerz_pay_secret_key = $payment_setting['sslcommerz_pay_secret_key'] ?? '';

        $sslcommerz_data = [
            "store_id"      => $sslcommerz_pay_store_id,
            "store_passwd"  => $sslcommerz_pay_secret_key,
            "total_amount"  => $totalprice,
            "currency"      => $currency,
            "tran_id"       => $orderId,
            "success_url"   => route('store.payment.status', [
                'storeSlug' => $slug,
                'return_type' => 'success',
                'payment_processor' => 'SSLCommerz'
            ]),
            "fail_url"      => route('checkout', [
                'storeSlug' => $slug,
            ]),
            "cancel_url"    => route('checkout', [
                'storeSlug' => $slug,
            ]),
            "cus_name"          => $other_info['firstname'],
            "cus_email"         => $other_info['email'],
            "cus_add1"          => $other_info['billing_address'],
            "cus_city"          => '',
            "cus_country"       => '',
            "cus_phone"         => $other_info['billing_user_telephone'],
            "product_profile"   => 'product_purchase',
            "product_name"      => $request->product_name ?? 'Product',
            "product_category"  => 'General',
            "ship_name"         => $user->last_name ?? 'User',
            'ship_add1'         => 'Dhaka',
            'ship_city'         => 'Dhaka',
            'ship_postcode'     => '1000',
            'ship_country'      => 'Bangladesh',
            'shipping_method'   => 'yes'
        ];

        try {
            $url = $payment_setting['sslcommerz_mode'] == 'sandbox' ? 'https://sandbox.sslcommerz.com/gwprocess/v4/api.php' : 
            'https://securepay.sslcommerz.com/validator/api/validationserverAPI.php';


            $client = new Client();
            $response = $client->post($url, [
                'form_params' => $sslcommerz_data,
                'timeout' => 30,
                'connect_timeout' => 30,
                /*
                 * TLS VERIFICATION IS ON, AND BOTH HALVES ARE PASSED EXPLICITLY. `#137` audit; owner
                 * ruling 2026-12-04: *"Require valid certificate verification for payment and settlement
                 * channels. Do not disable certificate validation as a compatibility workaround. Use
                 * provider-supported trust configuration."* This site set `'verify' => false`, so any interceptor
                 * could present their own certificate and both read the merchant's credential and REWRITE
                 * the answer. libcurl's defaults are already these two values, but a default is not
                 * evidence: `Tests\Unit\Security\OutboundTlsVerificationCensusTest` reads this source, and
                 * `VERIFYHOST` is the half that would otherwise be silently absent. No `CURLOPT_CAINFO` is
                 * set, so the trust anchor is the operating system's own store -- the provider-supported
                 * configuration, and the one thing a deployment can manage without a code change.
                 */
                'verify' => true,
            ]);

            $body = $response->getBody();
            $sslcz = json_decode($body, true);

            if (isset($sslcz['status']) && $sslcz['status'] === "SUCCESS") {
                return redirect()->to($sslcz['GatewayPageURL']);
            } else {
                return redirect()->route('checkout', $slug)->with('error', __('Transaction has been failed.'));
            }
        } catch (\Exception $e) {
            \Log::error($e->getMessage());
            return redirect()->route('checkout', $slug)->with('error', __('Something went wrong, Please try again.'));
        }
    } 

    /**
     * Empty the cart lines an order was built from, AFTER it has committed.
     *
     * See the block at the accumulation site for why this is deferred rather
     * than compensated. Advisory by design: a cart row that will not delete must
     * never fail a checkout whose order is already committed and whose money has
     * already moved, so each line is attempted independently and a failure is
     * logged rather than thrown.
     */
    private function clearCartLines(array $lines): void
    {
        foreach ($lines as $line) {
            try {
                $query = Cart::where('product_id', $line['product_id'])
                    ->where('variant_id', $line['variant_id'])
                    ->where('store_id', $line['store_id']);

                // A customer's lines by id, a guest's by their cart cookie, neither -> nothing (never against 0).
                if (is_numeric($line['customer_id'] ?? null) && (int) $line['customer_id'] > 0) {
                    $query->forCustomer((int) $line['customer_id']);
                } elseif (is_string($line['cookie_session_id'] ?? null) && $line['cookie_session_id'] !== '') {
                    $query->forGuestCookie($line['cookie_session_id']);
                } else {
                    continue;
                }

                $query->delete();
            } catch (\Throwable $e) {
                \Log::error('Could not clear a cart line after a committed order', [
                    'product_id' => $line['product_id'] ?? null,
                    'variant_id' => $line['variant_id'] ?? null,
                    'store_id' => $line['store_id'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Record WHICH RAIL this checkout was initiated for, so no other rail's return can claim it.
     *
     * GAP-284. Same mechanism as the nonce: one `merge()` before the switch, so all 46
     * `Session::put('request_data', ...)` sites inherit it and there is no census to keep in step.
     *
     * `$paymentMethod` AND NOT `$request->payment_type`, even though that is where it comes from:
     * it is the value this switch is about to dispatch on, so the stamp cannot disagree with the
     * arm that actually ran -- the one property the gate on the return side depends on.
     *
     * NOT a verification and NOT an authorization: the shopper chose the rail and this records the
     * choice. What it removes is the CROSS-RAIL path. See
     * GuardsGatewayReturn::stateBelongsToAnotherRail() and CrossRailCheckoutAdoptionTest.
     *
     * DEFINED AT THE END OF THE CLASS DELIBERATELY -- see that method's docblock: an insertion
     * higher up made 454 file:line citations stale across 86 files.
     *
     * @param  \Illuminate\Http\Request|mixed  $request
     * @return \Illuminate\Http\Request|mixed  the same value, stamped when it can be
     */
    private function stampCheckoutGateway($request, $paymentMethod)
    {
        if ($request instanceof Request && is_scalar($paymentMethod) && trim((string) $paymentMethod) !== '') {
            $request->merge([self::CHECKOUT_GATEWAY_KEY => (string) $paymentMethod]);
        }

        return $request;
    }
}
