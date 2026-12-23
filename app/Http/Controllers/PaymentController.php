<?php

namespace App\Http\Controllers;

use App\Events\AddRewardClubPoint;
use App\Events\CustomerOrder;
use App\Events\GetProductStatus;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use App\Models\Store;
use App\Models\Coupon;
use App\Models\User;
use App\Models\Plan;
use App\Models\Utility;
use App\Models\Setting;
use App\Models\Product;
use App\Models\Cart;
use App\Models\City;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\OrderTaxDetail;
use App\Models\OrderBillingDetail;
use App\Models\AppSetting;
use Stripe;
use App\Http\Controllers\CartController;
use Illuminate\Http\RedirectResponse;
use Session;
use App\Models\OrderNote;
use App\Models\OrderCouponDetail;
use App\Models\UserCoupon;
use App\Models\Customer;
use App\Models\DeliveryAddress;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Cookie;
use App\Events\AddAdditionalFields;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Hash;
use App\Traits\ApiResponser;
use App\Http\Controllers\Api\ApiController;
use App\Models\ProductVariant;
use App\Models\TaxMethod;
use App\Facades\ModuleFacade as Module;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use App\Http\Controllers\Concerns\GuardsGatewayReturn;
use App\Support\Catalogue\CustomisationCheckoutHandover;
use App\Support\Money\RewardPointDiscount;

class PaymentController extends Controller
{
    /* P4-F026: the F276 storefront intake claim, now shared with this web door. */
    use \App\Http\Controllers\Concerns\ClaimsCheckoutIntake;

    use ApiResponser;

    /*
     * P01-COMMERCE-SEC-02. The stock decrement/give-back pair moved verbatim to a Concern so a
     * fourth order writer (NMIPayController) could use it instead of a second copy. No body
     * changed; see App\Http\Controllers\Concerns\AppliesCartStockChanges.
     */
    use \App\Http\Controllers\Concerns\AppliesCartStockChanges;
    use GuardsGatewayReturn;
    /* P1-ORD-02: the payable of a `pending_payment` checkout comes from the recorded balance. */
    use \App\Http\Controllers\Concerns\ResolvesPendingPartialPayment;
    protected $paymentService;

    /**
     * Server-authoritative tax resolution. See App\Services\OrderTaxResolver:
     * the tax component of a charged total is derived from the existing cart and
     * shipping-method computations and never read from client input.
     */
    private ?\App\Services\OrderTaxResolver $taxResolver = null;

    /** Exact-decimal reconciliation of a persisted total against its components. */
    private ?\App\Services\OrderTotalReconciler $totalReconciler = null;

    /** Derives an order's payment_status from a verification result. */
    private ?\App\Services\PaymentVerificationService $paymentVerifier = null;

    public function __construct(PaymentService $paymentService)
    {
        $this->paymentService = $paymentService;
    }

    /**
     * Lazily resolved so that `new PaymentController(...)` call sites and the
     * container both keep working without a constructor signature change.
     */
    private function taxResolver(): \App\Services\OrderTaxResolver
    {
        return $this->taxResolver ??= new \App\Services\OrderTaxResolver();
    }

    private function totalReconciler(): \App\Services\OrderTotalReconciler
    {
        return $this->totalReconciler ??= new \App\Services\OrderTotalReconciler();
    }

    private function paymentVerifier(): \App\Services\PaymentVerificationService
    {
        return $this->paymentVerifier ??= new \App\Services\PaymentVerificationService();
    }

    /**
     * Check that a line is available WITHOUT changing any stock.
     *
     * NEW-whatsapp-url-anonymous-stock-decrement.
     *
     * `getWhatsappUrl()` (POST /{slug}/get-massage, name `get.whatsappurl`)
     * used `decrementStockOrFail()`, i.e. it permanently decremented stock. Two
     * facts make that indefensible:
     *
     *   1. The route sits in the routes/customer.php group whose only
     *      middleware is [ActiveTheme, themelanguage] — no authentication and
     *      no throttle — so ANY anonymous caller could POST a cart to it,
     *      repeatedly, and drive a store's inventory to zero. Nothing is
     *      created in exchange: `getWhatsappUrl()` builds a wa.me/Telegram URL
     *      and returns a string. It writes no Order; `new Order()` does not
     *      appear anywhere in it.
     *
     *   2. Even for a legitimate shopper it DOUBLE-COUNTED. The WhatsApp
     *      checkout page calls both endpoints —
     *      resources/views/payment/whatsapp.blade.php:42 posts to
     *      `user.whatsapp` and :84 posts to `get.whatsappurl` — and
     *      `whatsapp()` decrements the same lines again when it writes the
     *      order. So one WhatsApp order consumed each line's stock twice.
     *
     * Because this path creates no order, there is nothing for a decrement here
     * to correspond to, and no reservation record or release anywhere that
     * would make it a hold. It is therefore removed rather than guarded, which
     * is a correctness fix and not a product decision: inventory is still
     * consumed, once, by `whatsapp()`, which is the path that actually writes
     * the order.
     *
     * The availability CHECK is kept so the shopper-visible behaviour is
     * unchanged — an out-of-stock cart still gets the same error, at the same
     * point, with the same message. Only the write is gone.
     *
     * @return array|null null when the line may be ordered; an error payload
     *                    otherwise.
     */
    private function assertStockAvailable(string $kind, $model, $qty, int $bindingHeld = 0): ?array
    {
        if ($model === null || !is_numeric($qty)) {
            return null;
        }

        $quantity = (int) $qty;

        if ($quantity <= 0) {
            return null;
        }

        /*
         * `J74` / `INV-004` — THE OWNER'S RULING OF 2026-12-02, AND THIS IS THE READER THAT
         * ACTUALLY DECIDES AT THE STOREFRONT.
         *
         * This was:
         *
         *     // Only a product that forbids ordering below stock can fail here; a
         *     // backorder product is orderable at any quantity, exactly as in
         *     // ProductStockService.
         *     if (($model->stock_order_status ?? null) !== 'not_allow') {
         *         return null;
         *     }
         *
         * *"exactly as in ProductStockService"* was true and is the reason this had to move with
         * it: the two are a declared pair, and changing only the service would have left the
         * ruling unsatisfied on the one route a shopper actually uses. **MEASURED, which is how
         * this was found rather than reasoned:** after `ProductStockService::mustNotOversell()`
         * was inverted, `CommerceJourneyTest::test_a_product_with_no_oversell_choice_is_refused_beyond_its_stock` (named `test_a_product_with_no_oversell_choice_sells_its_last_unit_twice` until this change inverted it)
         * was still **green** — two `orders` rows for one unit, `products.product_stock` at −1.
         * The reason is that **ALL 36 `decrementStockOrFail()` call sites in `app/` pass
         * `$rejectOnShortfall = false`** (censused with the tokenizer, comments stripped; zero
         * honour the refusal), so the service's refusal is converted into a forced decrement and a
         * `Log::critical` at every order writer. The service is not where a checkout is refused.
         * **This method is**, and the docblock below says so in its own words: *"the rejecting
         * behaviour has to live somewhere a refusal is free. That is here."*
         *
         * **SO REFUSING HERE IS THE SAFE DIRECTION AND NOT A NEW HAZARD.** This runs before any
         * cart row is deleted, before `new Order()`, and before the shopper is handed to a gateway,
         * so a refusal costs a message and nothing else — which is precisely why the nine (now 36)
         * forcing sites are correct and must stay correct.
         *
         * `BackorderPolicy::permitsOversell()` owns the whole decision and its four answers,
         * including the clause that keeps a `track_stock = 0` product selling: its availability is
         * `stock_status`, not `product_stock`, so applying a stock comparison to it would stop
         * every sale of every untracked product. The store-level `stock_management` gate in
         * {@see assertCartAvailable()} is a second, independent compatibility layer above this one.
         */
        if (\App\Support\Commerce\BackorderPolicy::permitsOversell($model)) {
            return null;
        }

        $recorded = (int) ($kind === 'variant'
            ? ($model->stock ?? 0)
            : ($model->product_stock ?? 0));

        /*
         * `INV-002`, 2026-12-06 — THE BINDING RESERVATION IS SUBTRACTED HERE, AND THIS IS THE PLACE
         * WHERE IT ACTUALLY REFUSES A CHECKOUT.
         *
         * **MEASURED, AND IT IS THE WHOLE REASON THE FIGURE IS PASSED INTO THIS METHOD RATHER THAN
         * LEFT TO THE SERVICE.** The docblock above records that all 36 `decrementStockOrFail()`
         * call sites in `app/` pass `$rejectOnShortfall = false`, so a refusal from
         * `ProductStockService` is converted into a FORCED decrement and a `Log::critical` at every
         * order writer. A hold that bound only the service's conditional `UPDATE` would therefore
         * have refused nothing a shopper could notice: the gate would decline, the writer would
         * force it through, and the reservation would be overridden on every real checkout. The
         * ruling of 2026-12-06 is satisfied here or nowhere.
         *
         * AND THIS IS WHERE A REFUSAL IS FREE, which is the second half of the same argument and
         * the condition the coordinator set. At this point, named rather than assumed: no cart row
         * has been deleted, `new Order()` has not been reached, no gateway has been called, no
         * transaction is open, no stock has moved and no hold has been touched. The only thing a
         * refusal here costs is the message it returns. The service's own predicate stays as the
         * race backstop -- two shoppers passing this check at the same moment are separated by the
         * atomic statement -- and past that point the forced decrement is correct, because money
         * may already have been taken.
         *
         * AND THE RECOVERY QUESTION WAS ASKED OF THE CLAIM, not left to be discovered: a shopper
         * refused here recovers by LOWERING the quantity or dropping a line, so a duplicate-submit
         * claim keyed on anything that excluded that input would answer their corrected basket as
         * a replay. CHECKED, in both of the two places it could bite, and clean in both.
         * (1) ORDERING: `processOrder()` reaches this pre-flight BEFORE it takes any claim --
         * {@see \App\Http\Controllers\Concerns\ClaimsCheckoutIntake::storefrontIntakeFingerprint()}
         * is hashed and offered to `Cache::add()` further down the same method, past every arm's
         * entry, so a refusal here leaves NO claim behind and the retry is a first attempt.
         * (2) THE KEY ITSELF: that fingerprint carries `qty` per line (and the cart row id), so
         * even if the order were ever reversed, a lowered quantity hashes differently and is not a
         * replay. Both halves are stated because only the second survives a future reordering.
         *
         * `availableUnits()` IS STILL THE ONLY SUBTRACTION. `INV-009`'s clamp and this one are the
         * same method, so a negative column cannot read as availability here either.
         */
        $available = \App\Support\Commerce\InventoryQuantities::availableUnits(
            $recorded,
            max(0, $bindingHeld)
        );

        if ($available >= $quantity) {
            return null;
        }

        /*
         * WHICH REFUSAL IS IT? The shelf being empty and the units being promised are different
         * facts and the shopper must not be told the wrong one -- *"a unit held for someone else is
         * not 'out of stock'"*. The wording for both lives in `SaleAvailability::note()`, so the
         * basket, the product page and this refusal cannot drift into three sentences.
         */
        if ($recorded >= $quantity && $bindingHeld > 0) {
            return [
                'message' => \App\Support\Commerce\SaleAvailability::note(
                    \App\Support\Commerce\SaleAvailability::HELD_FOR_OTHERS
                ),
                'availability' => \App\Support\Commerce\SaleAvailability::HELD_FOR_OTHERS,
            ];
        }

        return ['message' => __('Insufficient stock. Please review your cart and try again.')];
    }

    /**
     * PRE-FLIGHT availability check for a WHOLE cart, before anything is
     * written and before the shopper is handed to a gateway.
     *
     * WHY THIS EXISTS, AND WHY IT IS THE ONLY PLACE A REFUSAL BELONGS
     * ---------------------------------------------------------------
     * `decrementStockOrFail()` above takes `bool $rejectOnShortfall = true`, and
     * ALL NINE of its production call sites pass FALSE
     * (PaymentController:1721, :1746, :1803, :2739, :2764, :2821 and
     * PaymentService:2322, :2347, :2404). That is correct and must stay correct:
     * each of those sites sits inside a product loop that has already deleted
     * the cart rows of the lines before it, has not yet reached `new Order()`,
     * and on the payment-return paths runs AFTER the gateway captured the money.
     * Refusing there abandoned a paid checkout with no order row, a partly
     * destroyed cart and nothing refunded — strictly worse than overselling.
     *
     * So the rejecting behaviour has to live somewhere a refusal is free. That
     * is here: before the destructive loop, before any cart row is deleted, and
     * before `PaymentService::process()` sends the shopper to a gateway. Nothing
     * is written and nothing is destroyed by this method — it only reads.
     *
     * WHAT IT DOES NOT DO, deliberately
     * ---------------------------------
     *  - It does NOT refuse a malformed line or a missing product row. The
     *    destructive loop has its own shopper-visible answers for those
     *    ('Product not found .', 'Please fill proper product json field .') and
     *    those answers stay the loop's to give, so this check cannot change an
     *    existing response.
     *  - It does NOT run when the store has stock management off, so it can
     *    never refuse a merchant who does not track stock.
     *  - It only ever refuses a product whose `stock_order_status` is
     *    'not_allow', which is the platform's existing marker for "do not sell
     *    when out of stock" (App\Models\Cart, ApiController, and
     *    ProductStockService::mustNotOversell()). A backorder product is still
     *    orderable at any quantity.
     *
     * It is therefore a STRICT SUBSET of what the destructive loop would check,
     * which is what makes it safe to add to a live checkout.
     *
     * @param  mixed      $products The cart's product_list (objects or arrays).
     * @param  mixed      $store    The store the cart belongs to.
     * @param  array|null $settings Already-loaded store settings, when the
     *                              caller has them, so this costs no extra query.
     * @return array|null null when every line may be ordered; an error payload
     *                    naming the first unavailable line otherwise.
     */
    private function assertCartAvailable($products, $store, ?array $settings = null): ?array
    {
        if (empty($products)) {
            return null;
        }

        $stockManaged = $settings === null
            ? $this->stockManagementIsOn($store)
            : (($settings['stock_management'] ?? null) === 'on');

        if (!$stockManaged) {
            return null;
        }

        /* `INV-002`: the store's binding figures in ONE aggregate before the loop, for the same
           reason `$stockManaged` is read once -- a ledger query per cart line on the checkout path
           is a query per basket row. Empty for a store with no holds, for a store whose policy
           binds nothing, and for an installation with no ledger table, so such a checkout runs
           exactly the comparison it ran before 2026-12-06. */
        $ssBindingHeld = \App\Services\StockHolds::bindingHeldAcross($store->id ?? null);

        foreach ($products as $line) {
            $productId = $this->cartLineValue($line, 'product_id');
            $variantId = $this->cartLineValue($line, 'variant_id');
            $qty = $this->cartLineValue($line, 'qty');

            if (empty($productId) || !is_numeric($qty) || (int) $qty <= 0) {
                continue;
            }

            $product = Product::where('id', $productId)->first();

            if ($product === null) {
                continue;
            }

            $kind = 'product';
            $row = $product;

            if (!empty($variantId) && (int) $variantId !== 0) {
                $variant = ProductVariant::where('id', $variantId)
                    ->where('product_id', $productId)
                    ->first();

                if ($variant === null) {
                    continue;
                }

                // The SAME test the destructive loop uses to decide which row
                // holds a variant line's stock: with 'manage_stock' among the
                // variation options the variant's own `stock` is decremented,
                // otherwise the parent product's `product_stock` is. Checking the
                // other row would make this guard disagree with the loop it
                // guards.
                if (in_array('manage_stock', explode(',', (string) $variant->variation_option), true)) {
                    $kind = 'variant';
                    $row = $variant;
                }
            }

            /* THE HOLD LINE IS WHICHEVER ROW HOLDS THIS LINE'S STOCK -- the same `$kind` decision
               made just above, so the reservation is read against the column the loop will
               actually decrement. Keying a variant line on the product's own hold (or the reverse)
               would make this guard disagree with the gate it guards. */
            $ssLineHeld = (int) ($ssBindingHeld[\App\Services\StockHolds::lineKey(
                (int) $productId,
                $kind === 'variant' ? (int) $variantId : \App\Services\StockHolds::NO_VARIANT
            )] ?? 0);

            if (($ssUnavailable = $this->assertStockAvailable($kind, $row, $qty, $ssLineHeld)) !== null) {
                return [
                    /* THE LINE'S OWN SENTENCE, not a fixed one. This method hard-coded
                       *"Insufficient stock"* and discarded what `assertStockAvailable()` returned,
                       so a held line would have been reported as an empty shelf -- the conflation
                       the ruling of 2026-12-06 forbids. The fallback keeps the pre-existing wording
                       for every pre-existing refusal, byte for byte. */
                    'message' => $ssUnavailable['message']
                        ?? __('Insufficient stock. Please review your cart and try again.'),
                    'product_name' => $product->name ?? null,
                    'product_id' => $product->id,
                    /* AND THE FACT BESIDE THE SENTENCE, present only when the line was refused by a
                       reservation. `stockErrorMessage()` -- all this payload's production readers
                       -- uses `message` and `product_name` only, so this key changes no response;
                       it exists so a caller can tell a promise from an empty shelf without
                       re-deriving it from the wording, and so a test can assert WHICH refusal it
                       got rather than that some refusal happened. Absent for every pre-existing
                       refusal, which keeps the two distinguishable in both directions. */
                ] + (isset($ssUnavailable['availability'])
                    ? ['availability' => $ssUnavailable['availability']]
                    : []);
            }
        }

        return null;
    }

    /**
     * Whether this store tracks stock at all.
     *
     * THE PRECEDENCE BUG THIS DOCBLOCK USED TO REPORT IS NOW FIXED, BY OWNER DECISION.
     * The note is kept rather than deleted, because the reasoning for deferring it is the
     * reasoning the owner had to overrule, and the next reader needs both halves.
     *
     * WHAT WAS WRONG. Twelve sites tested the setting as
     * `$settings['stock_management'] ?? '' == 'on'`. `??` binds LOOSER than `==`, so PHP parses
     * that as `$settings['stock_management'] ?? ('' == 'on')` — i.e. `... ?? false`. Whenever the
     * key EXISTS its own VALUE becomes the condition, and `'off'` is a non-empty string, so it is
     * truthy. A store with stock management OFF therefore had its stock decremented on every one
     * of those paths.
     *
     * AND THE COMMON CASE IS 'off', WHICH IS WHY THIS MATTERED MORE THAN THE ORIGINAL NOTE
     * ALLOWED. `Utility.php:111` ships `'stock_management' => 'off'` as the platform default, and
     * `SettingController:1094` writes `'off'` whenever the merchant's checkbox is unticked. So the
     * key is PRESENT with value `'off'` for essentially every store that has ever saved its
     * settings — which is the exact case the bug mistook for "on".
     *
     * That this was a precedence slip and not a decision was always visible from the two writers
     * that get it right: `PaymentService:2332` and `NMIPayController:580` both use
     * `isset(...) && ... == 'on'`, and this method uses `(... ?? null) === 'on'`.
     *
     * WHY IT WAS DEFERRED, AND WHAT THE OWNER DECIDED. Correcting it STOPS inventory being
     * consumed for every merchant who has the setting off — a merchant-facing behaviour change
     * rather than a reliability fix, so it was reported and left. The owner has now approved the
     * correction with the behaviour stated explicitly: OFF must not automatically deduct stock.
     * All twelve sites now use the same explicit, correctly grouped test as this method.
     *
     * EXACTLY ONE TRANSITION CHANGES. Absent key: no deduction before (the `?? false` limb) and
     * none now. Value `'on'`: deducted before and now. Value present but not `'on'`: deducted
     * before, NOT deducted now. That single transition is the fix.
     *
     * This pre-flight has always used the correct test, so it could only ever apply to FEWER
     * carts than the loop; the two now agree, which removes a second, quieter inconsistency —
     * a store with the setting off was pre-flighted as unmanaged and then decremented anyway.
     */
    private function stockManagementIsOn($store): bool
    {
        if (empty($store) || empty($store->id)) {
            return false;
        }

        return Setting::where('store_id', $store->id)
            ->where('name', 'stock_management')
            ->value('value') === 'on';
    }

    /** Read a field from a cart line, which may be an object or an array. */
    private function cartLineValue($line, string $key)
    {
        if (is_object($line)) {
            return $line->{$key} ?? null;
        }

        if (is_array($line)) {
            return $line[$key] ?? null;
        }

        return null;
    }

    /**
     * The shopper-visible text for a pre-flight refusal.
     *
     * The base sentence is the one `decrementStockOrFail()` and
     * `assertStockAvailable()` already use, so a shopper who hits the shortfall
     * at either point reads the same thing; the product name is appended only
     * when there is one, because naming the line is the difference between an
     * actionable message and a dead end.
     */
    private function stockErrorMessage(array $unavailable): string
    {
        $message = $unavailable['message'] ?? __('Insufficient stock. Please review your cart and try again.');
        $name = $unavailable['product_name'] ?? null;

        return empty($name) ? $message : $message . ' (' . $name . ')';
    }










/**
 * Sentinel returned by {@see pollPaymentStatus()} when the status call could
 * not be made authentically. It is deliberately NOT a status value: the caller
 * must branch on it explicitly rather than have "no answer" fall through the
 * `status != 'A'` test and look like an ordinary decline.
 */
public const PAYMERA_STATUS_UNAUTHENTICATED = '__paymera_status_unauthenticated';

/**
 * The bearer credential for Paymera's status API, or null when there isn't one.
 *
 * THE CONFIGURATION-SOURCE DEFECT, now corrected.
 *
 * This read `config('services.paymera.username')` and nothing else. That key
 * has never existed in any deployment -- it dates to the initial commit
 * (3c39c160) -- so the credential was always null, the poll always abandoned,
 * and PAYMERA CHECKOUT COULD NEVER COMPLETE. Not "was broken recently": could
 * not complete, ever.
 *
 * Meanwhile the credential the merchant actually fills in is a PER-STORE
 * SETTING, not an env var:
 *
 *     Utility::GetValueByName('PAYMERA_USERNAME', $store->id)
 *
 * which is what PaymentService::processPaymera() already uses to authorise the
 * CREATE-payment call (PaymentService.php:340, :428), what the settings screen
 * writes (PaymentSettingController.php:177-178 lists PAYMERA_TERMINAL_ID and
 * PAYMERA_USERNAME as Paymera's required_fields) and what Setting.php:1073-1088
 * reads back per store. A single global env var cannot express a per-store
 * credential on a shared-database multi-tenant platform, so the env key was
 * never going to be right.
 *
 * So the SOURCE is corrected: the per-store setting first, the global config key
 * only as a fallback for a single-tenant deployment that had set it. No
 * credential value is invented, written or printed here, and no live credential
 * is changed -- this reads the value the merchant already saved.
 *
 * WHY THIS CANNOT BY ITSELF CAUSE A PAID ORDER, which is the question a reviewer
 * should ask of any change to a payment path. The callback verifies in this
 * order: poll (here), then verifyPaymeraPayment() -- amount AND signature.
 * `services.paymera.require_callback_signature` defaults TRUE and the signature
 * scheme is unconfigured (GATE G(4)), so verifyPaymeraSignature() returns
 * UNVERIFIABLE and the callback is still REJECTED after this. The net effect of
 * this change is therefore that the status poll now authenticates instead of
 * sending an empty bearer token. It does not open checkout.
 *
 * NOT VERIFIED, and not claimed to be: nothing here establishes that Paymera
 * accepts this credential as a bearer token, or that PAYMERA_USERNAME is the
 * right field for the status API rather than only for the create call. No
 * Paymera host is reachable from this container. The flag
 * `services.paymera.status_credential_from_store_setting` exists so the owner
 * can switch this back to the old global-only lookup without a code change.
 *
 * Never logs or returns the credential's value -- only whether one is present.
 *
 * @param mixed $storeId The store the payment belongs to. Null falls back to the
 *                       global key only, which is the pre-existing behaviour.
 */
private function paymeraStatusCredential($storeId = null): ?string
{
    $credential = null;

    if (!empty($storeId) && (bool) config('services.paymera.status_credential_from_store_setting', true)) {
        $credential = \App\Models\Utility::GetValueByName('PAYMERA_USERNAME', $storeId);
    }

    if (!is_string($credential) || trim($credential) === '') {
        // Fallback for a single-tenant deployment that set the env var, and the
        // only source when no store is in scope.
        $credential = config('services.paymera.username');
    }

    if (!is_string($credential) || trim($credential) === '') {
        return null;
    }

    return trim($credential);
}

/**
 * Ask Paymera what happened to a payment.
 *
 * FAILS CLOSED. With no credential configured this makes no call at all and
 * returns the unauthenticated sentinel, so a missing credential can never be
 * mistaken for a successful capture. The previous behaviour — send an empty
 * bearer token and trust the reply — is gone.
 *
 * THE GATEWAY HOST. `egate-t.paymera.cc` is Paymera's TEST gateway and it was
 * HARDCODED here, so there was no way to point production at the live gateway
 * without editing this line. It now comes from
 * `services.paymera.status_base_url`, whose default is that exact host, so
 * behaviour is unchanged until the owner sets the key. Which host is correct for
 * production is Paymera's to say and is NOT guessed.
 *
 * @param mixed $storeId The store whose per-store credential to use. See
 *                       paymeraStatusCredential().
 */
public function pollPaymentStatus($paymentId, $storeId = null)
{
    $credential = $this->paymeraStatusCredential($storeId);

    if ($credential === null) {
        \Log::critical('Paymera status poll ABANDONED: no API credential is configured', [
            'payment_id' => $paymentId,
            'store_id' => $storeId,
            'sources_tried' => [
                'per-store setting PAYMERA_USERNAME',
                'config services.paymera.username',
            ],
            'note' => 'Neither source holds a credential, so the header would have been '
                . 'sent as an empty bearer token and the reply to an unauthenticated '
                . 'request treated as authoritative. No value is logged.',
        ]);

        return ['status' => self::PAYMERA_STATUS_UNAUTHENTICATED];
    }

    try {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $credential,
            'Accept'        => 'application/json',
        ])->timeout(30)->get(
            rtrim(
                (string) config('services.paymera.status_base_url', 'https://egate-t.paymera.cc'),
                '/'
            ) . '/api/payment-status/' . $paymentId
        );
    } catch (\Throwable $e) {
        // An unreachable gateway is not a successful payment.
        \Log::error('Paymera status poll failed', [
            'payment_id' => $paymentId,
            'exception' => get_class($e),
            'message' => $e->getMessage(),
        ]);

        return ['status' => self::PAYMERA_STATUS_UNAUTHENTICATED];
    }

    if (!$response->successful()) {
        \Log::error('Paymera status poll returned an unsuccessful response', [
            'payment_id' => $paymentId,
            'http_status' => $response->status(),
        ]);

        return ['status' => self::PAYMERA_STATUS_UNAUTHENTICATED];
    }

    $body = $response->json();

    return is_array($body) ? $body : ['status' => self::PAYMERA_STATUS_UNAUTHENTICATED];
}




public function handlePaymeraCallback(Request $request, string $orderId)
{
    $pending = Cache::get('paymera_pending_' . $orderId);

    if (!$pending) {
        return redirect()
            ->route('checkout', '')
            ->with('error', __('The payment session has expired.'));
    }

    /*
     * إذا الـ trigger عالج الدفع مسبقًا، لا ننشئ الطلب مرة ثانية.
     */
    if (($pending['processed'] ?? false) === true) {
        /*
         * P1-ORD-13 criterion 3. THE REPLAY BRANCH USED TO HAND THE ORDER TO WHOEVER PRESENTED THE
         * REFERENCE. `GET /store/paymera/callback/{orderId}` is anonymous and the reference is
         * `uniqid('paymera_')` -- about a million candidates per known second -- and the URL sits in
         * the buyer's history, the server log and any Referer. So a stranger replaying it was shown
         * the buyer's order number and, through the thank-you page, a minted link to the order.
         *
         * The number is now flashed only to the session that PLACED that order. A stranger gets the
         * same completion redirect with nothing flashed, which the thank-you page answers by
         * sending them to the landing page -- it does not tell them whether the reference was real.
         */
        $mine = \App\Services\OrderCompleteBinding::holds($pending['order_id'] ?? null);

        if (! $mine) {
            \Log::warning('Paymera replay refused: the session presenting the reference did not place the order', [
                'paymera_reference' => $orderId,
            ]);
        }

        return redirect()
            ->route('order.complete', $pending['slug'])
            ->with('data', $mine ? ($pending['product_order_id'] ?? '') : '');
    }

    /*
     * استخدم نفس شرط النجاح القديم الذي كان يعمل عندك.
     * لا تغيّر آلية التحقق الآن.
     */
    // The store is passed so the PER-STORE credential is used. See
    // paymeraStatusCredential(): the global config key it used to read alone has
    // never existed in any deployment.
    $statusData = $this->pollPaymentStatus(
        $pending['payment_id'],
        $pending['request_data']['store_id'] ?? null
    );

    /*
     * FAIL CLOSED on "we could not ask". An unauthenticated, unreachable or
     * unsuccessful status call is NOT a decline and must not be allowed to
     * look like one: it is the absence of an answer, and no order is created.
     * Branched on explicitly so this can never silently become the `!= 'A'`
     * path again. See pollPaymentStatus() and NEW-paymera-poll-unauthenticated.
     */
    if (($statusData['status'] ?? null) === self::PAYMERA_STATUS_UNAUTHENTICATED) {
        \Log::critical('Paymera callback REJECTED: the payment status could not be established', [
            'paymera_reference' => $orderId,
        ]);

        return redirect()
            ->route('store.payment.status', [
                $pending['slug'],
                '&return_type=cancel&payment_processor=paymera',
            ]);
    }

    if (($statusData['status'] ?? null) != 'A') {
        return redirect()
            ->route('store.payment.status', [
                $pending['slug'],
                '&return_type=cancel&payment_processor=paymera',
            ]);
    }

    /*
     * VERIFY WHAT WE ARE BEING TOLD, BEFORE creating the order.
     *
     * The status test above is a bare `!= 'A'` and is the only check this
     * callback used to perform: it never compared a captured amount against the
     * order total and never verified any inbound signature, and then marked the
     * order Paid and created it. Verification now happens here, ahead of both.
     *
     * Fails closed: an unverifiable amount or signature returns the customer to
     * the payment-status page and creates nothing.
     */
    $verification = $this->verifyPaymeraPayment($pending, $statusData, $request->all(), $orderId);

    if (!$verification->allowsPaid()) {
        return redirect()
            ->route('store.payment.status', [
                $pending['slug'],
                '&return_type=cancel&payment_processor=paymera',
            ]);
    }

    $lock = Cache::lock(
        'paymera_lock_' . $orderId,
        10
    );

    if (!$lock->get()) {
        return redirect()
            ->route('checkout', $pending['slug'])
            ->with('error', __('The order is being processed.'));
    }

    try {
        /*
         * RE-CHECK UNDER THE LOCK. See freshPaymeraPendingOrNull(): the
         * pre-lock test above and this use of the record straddled the lock,
         * so a concurrent trigger that finished first did not stop this one
         * from creating a second order.
         */
        $fresh = $this->freshPaymeraPendingOrNull($orderId);

        if ($fresh === null) {
            // Already processed, or the record is gone. Either way this request
            // must not create an order. Answering with the same completion
            // redirect the pre-lock branch above uses keeps the customer's
            // experience identical to a replay that lost the race by a wider
            // margin. (`$pending` here is only read for display values; it is
            // never used to WRITE anything, which is the whole point.)
            // P1-ORD-13: same rule as the pre-lock replay branch above -- the number is flashed
            // only to the session that placed the order.
            return redirect()
                ->route('order.complete', $pending['slug'])
                ->with('data', \App\Services\OrderCompleteBinding::holds($pending['order_id'] ?? null)
                    ? ($pending['product_order_id'] ?? '')
                    : '');
        }

        /*
         * F96. A DURABLE CLAIM, BECAUSE A TIMED LOCK CANNOT CLOSE THIS WINDOW.
         *
         * The lock above has a ten-second TTL and `processed` is not written until the ORDER
         * WRITER returns -- and that writer makes external calls, `Utility::sendEmailTemplate()`
         * and `Utility::SendMsgs()`, inside its stock loop. An SMTP or SMS timeout alone can
         * exceed ten seconds. If the writer runs long the lock LAPSES while `processed` is still
         * false, a concurrent replay acquires it, the re-check above still reads false, and a
         * second order is written for one payment.
         *
         * RAISING THE TTL DOES NOT FIX IT: no TTL is long enough if the writer is waiting on
         * SMTP. WRITING `processed = true` FIRST IS WORSE: a crash mid-write would leave a
         * payment marked processed with no order. The structural fix -- moving the notification
         * I/O out of the shared writer's stock loop -- is a restructuring that touches every
         * gateway using that writer, and is recorded as its own slice.
         *
         * THIS IS NEITHER. `Cache::add()` is atomic and has no owner to expire: the first caller
         * to add the key wins and every later one is refused for as long as the key lives,
         * whatever the first caller is doing meanwhile. It is the same primitive
         * `claimGatewayReturn()` already uses for every other gateway return -- this path was
         * using a mutex where the others use a claim.
         *
         * THE CLAIM IS RELEASED ON FAILURE **WHEN NOTHING COMMITTED**, which is what keeps today's
         * retry semantics exactly. On success it outlives the request and `processed` is set as
         * well, so a replay is refused by either. On a throw the catch below asks whether an order
         * committed -- the writer's post-commit tail can throw -- and releases the claim only if
         * none did, because a claim that survived a failed write would block a legitimate retry,
         * and releasing one after a successful write would hand a replay the second order.
         *
         * ITS LIFETIME IS DELIBERATELY SHORT. See `PAYMERA_CLAIM_MINUTES`: a `catch` cannot run
         * when the worker dies, so the TTL is the only thing that frees a stranded claim, and a
         * claim outliving `paymera_pending_<reference>` would turn a captured payment into no
         * order at all.
         */
        $ssPaymeraClaim = 'paymera_claim_' . $orderId;

        if (! Cache::add($ssPaymeraClaim, 'writing', now()->addMinutes(self::PAYMERA_CLAIM_MINUTES))) {
            \Illuminate\Support\Facades\Log::warning('Paymera callback refused: this payment is already being written.', [
                'paymera_reference' => $orderId,
            ]);

            return redirect()
                ->route('order.complete', $pending['slug'])
                ->with('data', \App\Services\OrderCompleteBinding::holds($pending['order_id'] ?? null)
                    ? ($pending['product_order_id'] ?? '')
                    : '');
        }

        /* Defined BEFORE the try, so the catch always has a value: an undefined variable read
           inside the handler for another failure would throw in the catch and skip its rethrow. */
        $ssPaymeraOrdersBefore = 0;

        try {

        $pending = $fresh;

        $requestData = $pending['request_data'] ?? [];

        /* Read under the lock and the claim, before the writer. See paymeraOrderCommittedSince(). */
        $ssPaymeraOrdersBefore = $this->paymeraOrderHighWaterMark($requestData['store_id'] ?? null);

        /*
         * هذا يحل مشكلة حفظها COD.
         */
        $requestData['payment_type'] = 'paymera';
        $requestData['slug'] = $pending['slug'];

        /*
         * The `payment_status = 'Paid'` that used to be set here is gone. The
         * order writer derives the status from the verification result instead,
         * which is recorded server-side (in the session, not in the request, so
         * it cannot be forged) and is single-use.
         */
        $this->paymentVerifier()->recordVerification(
            'paymera',
            $verification,
            $pending['expected_total'] ?? ($verification->expectedAmount ?? '')
        );

        Session::put('request_data', $requestData);

        /*
         * نستخدم Request الحالي بدل Request::create.
         */
        $request->merge($requestData);

        /*
         * مهم جدًا:
         * نعيد Response الخاصة بإنشاء الطلب مباشرة.
         */
        /*
         * P1-ORD-13 criterion 3. WHICH ORDER DID THIS CALLBACK JUST CREATE?
         *
         * It used to ask for "the latest paymera order in this store"
         * (`->where('payment_type','paymera')->latest('id')->first()`), which is a GUESS: two
         * concurrent Paymera payments in one store each record the OTHER buyer's number, and the
         * record is what the replay branch above hands back.
         *
         * `getProductStatus()` ends at the order writer, which records the order's primary key
         * against THIS session (OrderCompleteBinding::remember), so the answer comes from this very
         * request rather than from a global ordering. The buyer's browser IS the caller here, so
         * the binding stays -- that is what makes their own thank-you page resolvable. The store
         * and payment type are still checked as defence in depth.
         *
         * `orderWrittenBy()` rather than `end(bound())`: the review of the first cut showed that
         * `end()` names an EARLIER order of the same session when the writer creates nothing, which
         * writes the wrong order into the pending record. The before/after difference cannot.
         */
        $response = null;
        $createdId = $this->orderWrittenBy(function () use (&$response, $request, $pending) {
            $response = $this->getProductStatus($request, $pending['slug']);
        }, true);

        $latestOrder = $createdId === null ? null : Order::where('id', $createdId)
            ->where('store_id', $requestData['store_id'] ?? null)
            ->where('payment_type', 'paymera')
            ->first();

        /* F186. `processed` asserts that an order exists, so it is only written when one does.
           See paymeraOrderEstablished() for why this path's retry has no other backstop. */
        $ssOrderExists = $this->paymeraOrderEstablished(
            $latestOrder,
            $requestData['store_id'] ?? null,
            $ssPaymeraOrdersBefore
        );

        if ($latestOrder === null && $ssOrderExists) {
            \Log::warning('Paymera callback could not identify the order it created; the pending record names none', [
                'paymera_reference' => $orderId,
                'store_id' => $requestData['store_id'] ?? null,
            ]);
        } elseif (! $ssOrderExists && empty($pending['ss_unreconciled_capture'])) {
            /* ONCE PER RECORD, not once per refresh. The record no longer short-circuits, and the
               callback route is anonymous and unthrottled, so a per-pass critical would let a
               reference holder flood the channel this line exists to page on. */
            \Log::critical('Paymera payment verified but no order was written; the capture is unreconciled', [
                'paymera_reference' => $orderId,
                'store_id' => $requestData['store_id'] ?? null,
            ]);
        }

        $pending['status'] = 'A';
        $pending['processed'] = $ssOrderExists;
        $pending['ss_unreconciled_capture'] = ! $ssOrderExists;
        $pending['order_id'] = $latestOrder?->id;
        $pending['product_order_id'] =
            $latestOrder?->product_order_id;

        Cache::put(
            'paymera_pending_' . $orderId,
            $pending,
            $this->paymeraRecordDeadline($pending)
        );

        return $response;
        } catch (\Throwable $ssPaymeraError) {
            /*
             * THE CLAIM IS RELEASED ONLY IF NOTHING COMMITTED, and that condition is the whole
             * point of this block. An earlier version released it unconditionally and said in a
             * comment that the write "did not complete" -- which is false for every throw in the
             * writer's unguarded post-commit tail (see paymeraOrderCommittedSince()). There, the
             * order exists, `processed` is still false, and forgetting the claim hands the next
             * replay exactly the second order this guard was added to prevent. Found by the
             * mandated review, in the remedy rather than in the original defect.
             *
             * When nothing committed the claim must NOT outlive the failure: `processed` is only
             * set on success, so a retry is correct today, and a surviving claim would refuse it.
             */
            if ($this->paymeraOrderCommittedSince($requestData['store_id'] ?? null, $ssPaymeraOrdersBefore)) {
                \Illuminate\Support\Facades\Log::critical('Paymera write threw and a committed order cannot be ruled out; the claim is kept so no replay can write a second order', [
                    'paymera_reference' => $orderId,
                    'store_id' => $requestData['store_id'] ?? null,
                    'error' => $ssPaymeraError->getMessage(),
                ]);
            } else {
                Cache::forget($ssPaymeraClaim);
            }

            throw $ssPaymeraError;
        }
    } finally {
        $lock->release();
    }
}


/**
 * Re-read the pending-payment record now that the lock is held.
 *
 * THE DEFECT THIS CLOSES: a replayed callback created a SECOND ORDER.
 *
 * Both routed Paymera entry points tested `$pending['processed']` BEFORE taking
 * the lock, and then, inside the lock, went on using the `$pending` array they
 * had read before it. So the check and the use straddled the lock instead of
 * both being inside it:
 *
 *   gateway trigger            browser callback
 *   ---------------            ----------------
 *   read pending (processed=false)
 *                              read pending (processed=false)
 *   check passes
 *                              check passes
 *   acquire lock
 *   create order
 *   processed = true
 *   release lock
 *                              acquire lock   <-- succeeds, nothing stops it
 *                              create order   <-- SECOND ORDER, second stock
 *                                                 decrement, second wallet
 *                                                 credit
 *
 * A gateway retrying its callback is normal, not exceptional, and the two entry
 * points are a browser return and a server-to-server poke for the SAME payment,
 * so they race by design rather than by accident. The pre-lock check is a
 * cheap-path optimisation and is kept; this is the authoritative one, and it
 * returns the record to actually use so a caller cannot keep the stale copy by
 * mistake.
 *
 * Returns null when the payment has already been processed, which the caller
 * must treat as "done, do not create anything".
 */
private function freshPaymeraPendingOrNull(string $orderId): ?array
{
    $pending = Cache::get('paymera_pending_' . $orderId);

    if (!is_array($pending)) {
        // The record expired while we waited for the lock. Creating an order
        // from a stale copy of it is exactly what must not happen.
        \Log::warning('Paymera pending record vanished before the order was created', [
            'paymera_reference' => $orderId,
        ]);

        return null;
    }

    if (($pending['processed'] ?? false) === true) {
        \Log::info('Paymera callback replay ignored: this payment already produced an order', [
            'paymera_reference' => $orderId,
            'order_id' => $pending['order_id'] ?? null,
        ]);

        return null;
    }

    return $pending;
}


/**
 * Verify a Paymera payment: the captured amount, and the inbound signature.
 *
 * ONE copy, used by BOTH routed Paymera entry points — handlePaymeraCallback
 * (the customer's browser returning) and handlePaymeraTrigger (the gateway's
 * server-to-server poke). Both created orders and marked them paid on the same
 * unverified `status == 'A'` test, so verifying in only one of them would leave
 * the other open.
 *
 * The two unrouted copies, handlePaymeraCallback_backup and
 * handlePaymeraCallback00, are deliberately NOT wired in: they are dead code
 * reachable from no route, and "fixing" them in parallel would create a second
 * verification path to keep in step with this one.
 *
 * @param  array  $pending        The server-side pending-payment record.
 * @param  array  $statusData     The gateway's status response.
 * @param  array  $callbackPayload The inbound request parameters.
 * @param  string $reference      The Paymera payment reference, for the log.
 */
private function verifyPaymeraPayment(
    array $pending,
    array $statusData,
    array $callbackPayload,
    string $reference
): \App\Services\PaymentVerificationResult {
    $verifier = $this->paymentVerifier();

    // 1. The signature. BLOCKED on GATE G(4) — the field names, algorithm and
    //    secret delivery exist only in Paymera's integration document — so this
    //    returns "unverifiable" until it is configured. Unverifiable is treated
    //    as failure, not as success.
    $signature = $verifier->verifyPaymeraSignature($callbackPayload);

    if (!$signature->isVerified()) {
        if ($verifier->paymeraSignatureIsRequired()) {
            \Log::critical('Paymera callback REJECTED: inbound signature not verified', [
                'paymera_reference' => $reference,
                'store_id' => $pending['request_data']['store_id'] ?? null,
                'signature' => $signature->context(),
                'owner_action' => 'GATE G(4): supply the Paymera callback signature field '
                    . 'name, algorithm and secret delivery, or set '
                    . 'services.paymera.require_callback_signature to false to '
                    . 'restore the previous unverified behaviour deliberately.',
            ]);

            return $signature;
        }

        // Enforcement explicitly switched off by the owner. The callback
        // proceeds on the amount check alone, and says so every time.
        \Log::warning('Paymera callback signature NOT verified and not enforced', [
            'paymera_reference' => $reference,
            'signature' => $signature->context(),
        ]);
    }

    // 2. The captured amount against what this payment was initiated for.
    $amount = $verifier->verifyPaymeraCapture(
        $statusData,
        $pending['expected_total'] ?? null,
        $pending['amount_sent'] ?? null
    );

    if (!$amount->allowsPaid()) {
        \Log::critical('Paymera callback REJECTED: captured amount not verified', [
            'paymera_reference' => $reference,
            'store_id' => $pending['request_data']['store_id'] ?? null,
            'amount' => $amount->context(),
            'owner_action' => 'GATE G(4): supply the Paymera response field name that '
                . 'carries the captured amount (services.paymera.callback_amount_field).',
        ]);
    }

    return $amount;
}


public function handlePaymeraCallback_backup($orderId)
{
    $pending = Cache::get('paymera_pending_' . $orderId);

    if (!$pending) {
        return redirect()->route('checkout', $pending['slug'] ?? '')->with('error', __('The payment session has expired.'));
    }

    if ($pending['status'] === 'A') {
        return redirect()->route('store.payment.status', [$pending['slug'], '&return_type=success&payment_processor=paymera']);
    }

    $statusData = $this->pollPaymentStatus($pending['payment_id']);

    if (($statusData['status'] ?? null) == 'A') {
        $lock = Cache::lock('paymera_lock_' . $orderId, 10);

        if ($lock->get()) {
            try {
                $pending['status'] = 'A';
                Cache::put('paymera_pending_' . $orderId, $pending, $this->paymeraRecordDeadline($pending));

                // ⭐ نرجّع بيانات الطلب للـ Session، مشان getProductStatus يشتغل متل ما هو بالضبط
                Session::put('request_data', $pending['request_data']);
                $freshRequest = Request::create('/', 'POST', $pending['request_data']);
                $this->getProductStatus($freshRequest, $pending['slug']);
            } finally {
                $lock->release();
            }
        }

        return redirect()->route('store.payment.status', [$pending['slug'], '&return_type=success&payment_processor=paymera']);
    }

    return redirect()->route('store.payment.status', [$pending['slug'] ?? '', '&return_type=cancel&payment_processor=paymera']);
}






/**
 * Run the order writer and name the order it created -- for a caller who may not be the buyer.
 *
 * P1-ORD-13 FOLLOW-UP (tenant-authz review, B1/N2/N4). Two separate defects, one cause.
 *
 * (a) WHO HOLDS THE BINDING. `OrderCompleteBinding::remember()` lives inside the shared order
 *     writer (`getProductStatus()`), and `remember()` writes through the `session()` helper, which
 *     resolves THE CURRENT HTTP REQUEST'S session -- not the synthetic `Request::create(...)` the
 *     trigger hands the writer. The Paymera trigger
 *     (`POST /store/paymera/trigger/{orderId}`, routes/web.php:514) is CSRF-exempt
 *     (`bootstrap/app.php:420`) but **NOT anonymous** -- it sits inside the
 *     `['auth','xss','setlocate','verified']` group (`routes/web.php:400-1491`), which is F97's
 *     measurement and the premise F185 rests on. This sentence said "ANONYMOUS" until 2026-10-29,
 *     330 lines above a docblock that states the opposite, and a stale "this route is anonymous"
 *     claim IN THIS FILE is exactly what F97 records as having delayed that finding. It is a
 *     server-to-server URL given to the gateway at initiation, and the gateway is refused at the
 *     door. So
 *     an anonymous caller who POSTs it with a live `paymera_<uniqid>` reference -- a value that is
 *     in the buyer's history, the access log and any Referer, which is the threat model the replay
 *     refusal above is written against -- had the VICTIM'S order bound into THEIR OWN session, and
 *     could then read the number and the minted `/order/<encrypted>` link off the thank-you page
 *     with no query string at all. A machine caller is not a buyer and must keep no binding.
 *
 * (b) WHICH ORDER. `end(bound())` is "the most recently first-seen id in this session", which is
 *     the new order only when a new order was written. If the writer returns without creating one
 *     (its own failure arm), `end()` is an EARLIER order from the same session's earlier checkout,
 *     the store and payment-type checks both pass, and the pending record is written naming the
 *     wrong order -- so the buyer's replay shows a previous order as this payment's confirmation.
 *     The difference between the list before and after the write answers both exactly.
 *
 * `$sessionPlacedIt` is false for a machine caller: the list is restored to what it was, so the
 * writer's binding is used to identify the order and then dropped. `request_data` is restored with
 * it, because the trigger puts the BUYER'S cart and billing details into the caller's session a few
 * lines above for the writer to read.
 */
/**
 * How long a Paymera write may hold its duplicate-write claim.
 *
 * SIXTY MINUTES -- HALF THE LIFE OF `paymera_pending_<reference>`, WHICH IS TWO HOURS. The rule is
 * the largest claim that still leaves a stranded buyer as long to come back as the claim held them
 * off. It took three attempts and two review passes to get here, so the three residuals it
 * balances are written down rather than left to be rediscovered. NONE of them is closed by any
 * value; the TTL only chooses which is likeliest.
 *
 *   (A) A WRITER SLOWER THAN THE CLAIM reopens F96 itself -- the claim expires, `processed` is
 *   still false, and a replay writes a second order. The writer's slow part is outbound SMTP and
 *   SMS inside its per-line stock loop, bounded only by PHP's 60-second `default_socket_timeout`:
 *   nothing in this repository sets `request_terminate_timeout` or a web-request
 *   `max_execution_time`, and PHP's own limit does not count time blocked in stream I/O. So a
 *   large enough basket with every send timing out can exceed any TTL. A LONGER claim makes this
 *   less likely. (The first version's "a request still running after ten minutes has been killed
 *   by the platform" was an unmeasured deployment premise, and the review was right to reject it.)
 *
 *   (B) A STRANDED CLAIM refuses a legitimate retry. `catch` does not run when a WORKER DIES (an
 *   fpm `request_terminate_timeout`, a `memory_limit` E_ERROR, a SIGKILL, a deploy restart), so
 *   the claim can outlive the request with `processed` still false. The gateway's own retry cannot
 *   help: F97 measured the trigger route to sit behind `auth`, so the buyer's refresh of the
 *   anonymous callback is the ONLY retry path there is. A SHORTER claim makes this shorter.
 *
 *   BUT (B) IS MUCH NARROWER THAN THE REVIEW THAT RAISED IT ASSUMED, AND SAYING SO IS NOT A
 *   DEFENCE OF A LONGER CLAIM -- it is F186. The retry this claim is being shortened to permit is
 *   mostly refused by something else: the shared writer takes its OWN claim,
 *   `gateway-return-claim:checkout:<sha1 nonce>`, above every write, for **48 hours**
 *   (`GuardsGatewayReturn::GATEWAY_RETURN_CLAIM_TTL`), and nothing releases it when the writer
 *   throws. So once control has reached that line, a retry meets `gatewayReturnReplayRefusal()`
 *   however short this claim is -- and the callback then sets `processed = true` with no order
 *   identified, making the loss permanent. This claim's length only decides the retry's fate in
 *   the window BEFORE that one is taken, which is not negligible (it spans a database read and
 *   one outbound status poll) but is far from the whole failure.
 *
 *   WHICH IS AN ARGUMENT FOR A CLAIM AT OR BEYOND THE RECORD'S TWO HOURS, and it is deliberately
 *   NOT TAKEN. At that length the record expires first, so a replay meets "payment session
 *   expired" rather than the writer -- closing (C) outright and (A) for any writer shorter than
 *   the record. The first review called exactly that value a defect, on the premise that it
 *   stranded a recoverable payment; that premise is now known to be mostly false. Both readings
 *   are on record and neither has been DRIVEN, so the value stays where both reviews' concerns
 *   are tolerable. A money path whose safety cannot be proven does not get the braver setting.
 *
 *   (C) THE POST-COMMIT ARM IS A DELAY, NOT A CURE, and this is the one the second review
 *   surfaced. When the writer throws after committing, the catch deliberately KEEPS the claim --
 *   but `processed` was never set, and the record outlives the claim. So a replay arriving in the
 *   window between the claim expiring and the record expiring still passes the re-check and writes
 *   the second order. A LONGER claim shrinks that window (at 60 the window is 60 minutes; at 10 it
 *   was 110).
 *
 * TWO REJECTED ALTERNATIVES, both for recorded reasons. Writing `processed` BEFORE the writer: a
 * crash mid-write would leave a payment marked processed with no order. Writing `processed` in the
 * post-commit arm, once a commit is established, which would close (C) outright: the establishing
 * test is a high-water mark, not a per-payment identity (see paymeraOrderCommittedSince()), so on
 * its imprecise path it would mark ANOTHER payment processed and that buyer could then never get
 * their order. A bounded delay is an acceptable cost of imprecision; a permanent loss is not.
 *
 * (A) and (C) both want this larger and (B) wants it smaller, so the choice is where the harms are
 * not symmetric: (A) and (C) duplicate an order, its stock movement and its merchant credit, which
 * needs manual reconciliation; (B) makes a buyer wait. THE REAL FIX IS NONE OF THESE -- it is
 * moving the notification I/O out of the writer's stock loop, which is F96's open structural slice
 * and the only change that makes the post-commit tail unable to throw.
 */
private const PAYMERA_CLAIM_MINUTES = 60;

/**
 * The highest `orders.id` this store has for a paymera payment, read BEFORE the writer runs.
 *
 * Paired with paymeraOrderCommittedSince() below. See that method for why the pair exists.
 */
private function paymeraOrderHighWaterMark(mixed $storeId): int
{
    $storeId = is_numeric($storeId) ? (int) $storeId : 0;

    if ($storeId <= 0) {
        return 0;
    }

    try {
        return (int) Order::where('store_id', $storeId)
            ->where('payment_type', 'paymera')
            ->max('id');
    } catch (\Throwable $ssMarkUnreadable) {
        /* A MARK THAT CANNOT BE READ IS 0, NOT AN EXCEPTION. This read runs in the normal path,
           inside the writer's own try, so a throw here would be handled by the catch below with
           `$ssPaymeraOrdersBefore` never assigned -- an undefined variable inside the handler for
           a different failure. 0 is also the safe value: the writer has not run yet, so nothing
           can have committed, and 0 makes paymeraOrderCommittedSince() answer from the rows
           rather than from a guess. */
        return 0;
    }
}

/**
 * Did an order COMMIT for this store's paymera payments since that mark?
 *
 * WHY THIS IS ASKED OF THE DATABASE AND NOT OF THE WRITER. `getProductStatus()` commits -- its
 * `DB::commit()` -- and then runs roughly 145 lines of **unguarded** post-commit work: the store
 * notification, the activity log, the store owner's email (`$owner = User::find(...)` then
 * `$owner->email`, a null dereference when the owner row is missing), three order notes, an event
 * with synchronous listeners, the affiliate transaction. `OrderCompleteBinding::remember()` is
 * the **last** statement of that tail. So a throw anywhere in it leaves an order written,
 * `$pending['processed']` still false, and **no in-process marker of either**: not a return
 * value, not a binding, not a flag. The only witness is the row.
 *
 * (Measured anchors: all four sit inside `getProductStatus()`, and their ORDER is the claim.
 * ANCHORS, in source order: `DB::beginTransaction()` then `DB::commit()` then `$owner->email`
 * then `OrderCompleteBinding::remember()` (last statement of the tail). Each occurs exactly
 * ONCE in that method and TWICE in this file, so the method scope is what pins them -- measured
 * 2026-12-02, when the key stopped being a line number. The history is the argument: this block
 * cited four lines and went stale TEN times. F210's ownership gate moved them 71, F216's guard
 * 49 more, F237's attribution call 4, correcting THIS COMMENT another 4 (so the first correction
 * was stale the moment it was written), P4-3's notes 7 then 11, P4-F026 97, P4-F046's guard in
 * processPayment -- ABOVE this method -- 29, P5-9's loyalty slice 12, and on 2026-12-02 a merged
 * lane's 190 lines moved them by FOUR DIFFERENT amounts (+41, +68, +68, +68). Every repair was
 * correct and every one was obsolete within days, because the key was a line and the claim never
 * was. Twice the full Feature suite was the only thing that caught it: a targeted filter of
 * `Payment|Reward|Checkout|ClubPoint|Order` does not match "Paymera", and the second time the
 * sentence warning about that was already in this block. Measure AFTER.
 * ONE LESSON FROM THE TENTH REPAIR THAT THE METHOD KEY DOES NOT MAKE REDUNDANT, kept because it
 * applies to every line-keyed inventory still in the tree: the block was ALREADY STALE when that
 * change arrived -- 41 lines on the first anchor, measured against the commit's own parent -- so
 * the author who moved it inherited a red they had not caused and could have attributed to
 * somebody else and left. Correct the FULL drift, never your own delta: a correction that
 * subtracts only its own contribution leaves the inherited drift in place and the ratchet still
 * red, which is how a block reaches ten.
 * THE MARKER IS DATE-FREE ON PURPOSE: dating it is what the ratchet's own needle matches on, and
 * writing "Re-measured 2026-10-30:" here emptied that needle while all four pointers were right.
 * `PaymeraPostCommitClaimTest::test_the_cited_anchors_still_name_what_they_claim` reads the
 * order out of THIS block and the positions out of the method body, and asserts presence,
 * uniqueness and that order -- so a reordering of the tail, a removal, or a second copy of an
 * anchor each fail, while an insertion anywhere above cannot. It also fails on a line number
 * reintroduced here, in both directions, so the old key cannot come back by habit.
 * Read the structure as the claim.)
 *
 * FAIL CLOSED WHEN THE QUESTION CANNOT BE ASKED. Without a usable store id this returns `true`,
 * i.e. "assume an order committed", because the caller's only use of the answer is whether to
 * release a duplicate-write claim, and this codebase's own doctrine for a partial money claim is
 * to refuse rather than tidy up (`GuardsGatewayReturn:252-255`: *"un-refusing it to keep two
 * cache entries tidy would be the wrong direction for a money control"*). The claim's TTL bounds
 * what that costs.
 *
 * NOT A PERFECT IDENTITY, AND THE REASON IS THAT NO PER-PAYMENT WITNESS EXISTS. MEASURED, not
 * assumed: `orders` has 39 columns and not one is reference-shaped; `payment_type` is the only
 * paymera marker on the row; the writer assigns 22 columns and none of them a payment identifier;
 * no sibling table it populates carries one either (each is keyed by `order_id` /
 * `product_order_id`, both knowable only AFTER the row exists, i.e. not available here); and the
 * reference itself lives only as a cache key -- `uniqid('paymera_')`, never persisted. So "did an
 * order commit for THIS payment" is not a question the schema can answer. This asks the nearest
 * one it can: did this store gain a paymera order since the mark.
 *
 * AND NARROWING BY `customer_id` WOULD BE WORSE, WHICH IS WHY IT IS NOT DONE. The stored state's
 * `customer_id` is the un-validated checkout POST; the one the writer persists is overridden by
 * the authenticated customer whenever a `customers` session is live -- which is the live browser
 * callback. Three reachable disagreements: a guest checkout where the shopper signs in before the
 * return (persisted = auth id, stored = `''`); a posted `customer_id` that differs from the
 * signed-in one; and the guest default of `0`. On each, a narrowed predicate MISSES its own order,
 * releases the claim, and lets a replay write the second order -- the dangerous direction, where
 * the imprecision above only ever costs a delay.
 *
 * SO IT CAN READ ANOTHER PAYMENT'S ROW, over a window as long as the writer runs. Reference R2
 * takes its mark; R1's writer commits; R2's writer throws BEFORE committing; R2's catch sees R1's
 * row and keeps R2's claim. R2's buyer is then refused for the claim's lifetime although nothing
 * was written for them. This file records at orderWrittenBy() that two concurrent Paymera payments
 * in one store is a real case -- that method exists for it.
 *
 * THE TRADE IS DELIBERATE: never a second order, at the cost of a bounded delay. Which is the
 * right way round for a money control, and it is the same direction as the fail-closed branch
 * above. **It is NOT excluded by the lock**, and an earlier version of this comment claimed it
 * was: `paymera_lock_<reference>` is keyed per reference, so for two DIFFERENT references -- the
 * only case the imprecision bites -- it excludes nothing. For the same reference it is the CLAIM
 * that serialises this read, not the lock, whose ten seconds F96's whole premise says the writer
 * outlives.
 *
 * WHAT THE CALLER MUST NOT DO is report the answer as certainty. The log the callers write says a
 * committed order cannot be ruled out, not that one committed.
 */
private function paymeraOrderCommittedSince(mixed $storeId, int $highWaterMark): bool
{
    $storeId = is_numeric($storeId) ? (int) $storeId : 0;

    if ($storeId <= 0) {
        return true;
    }

    try {
        return Order::where('store_id', $storeId)
            ->where('payment_type', 'paymera')
            ->where('id', '>', $highWaterMark)
            ->exists();
    } catch (\Throwable $ssQuestionUnanswerable) {
        /* FAIL CLOSED, AND DO NOT RETHROW. This runs inside the handler's catch, and the exception
           being handled there is most plausibly a DATABASE failure -- the writer's work is
           database work -- so this query is liable to fail for the same reason. Rethrowing would
           replace the exception the handler was already raising, skip its `throw`, and skip the
           critical log that on a post-commit throw is the ONLY record the order exists. */
        return true;
    }
}

/**
 * MAY `$pending['processed']` BE SET? ONLY IF AN ORDER REALLY EXISTS. (F186)
 *
 * `processed` is not a progress marker. It is the LAST thing that refuses a second pass at the
 * Paymera writer -- `handlePaymeraCallback`'s top guard and `freshPaymeraPendingOrNull`'s in-lock
 * re-check both key on it and on nothing else -- so writing it is an assertion that the checkout
 * finished. Both entry points used to write `true` unconditionally, after a writer whose every
 * non-writing exit is a `return` rather than a throw: `'Cart is empty.'` (twice), a
 * `decrementStockOrFail()` shortfall (three times), `gatewayReturnQuantityRefusal()`,
 * `gatewayReturnForeignProductRefusal()`, `'Product not found .'` (twice) and `'User not
 * found.'`. (NO LINE NUMBERS ON PURPOSE: three successive versions of this docblock cited lines
 * that the very change writing them had already moved -- twice caught by a ratchet, once by
 * review. Only the four anchors in `paymeraOrderCommittedSince()` are ratcheted; these are not,
 * so they name symbols, which do not drift.) Each returns a refusal, nothing threw, so
 * the catch below never ran and the record was stamped `processed` with `order_id => null`.
 *
 * WHAT THAT COST -- AND A PREMISE OF THIS DOCBLOCK WAS WRONG; THE CORRECTION MATTERS MORE THAN
 * THE ORIGINAL CLAIM. An earlier version said the shared writer's 48-hour claim is **never taken**
 * for Paymera, because the Paymera `request_data` carries no `checkout_nonce`. It does carry one.
 * `PaymentService::process()` stamps it into the request at `:325` -- `stampCheckoutNonce()`
 * (`:314-321`) does `$request->merge([self::CHECKOUT_NONCE_KEY => (string) Str::uuid()])` **before**
 * the gateway switch -- and `processPaymera()` then builds `$requestData = $request->except(
 * 'attachment', 'payment_receipt')` (`:481`), which includes merged input, and stores it as
 * `request_data` (`:509`). `GuardsGatewayReturn:88-91` states that design in terms: stamping in
 * `process()` rather than at the 46 `Session::put('request_data', ...)` sites means every branch
 * inherits it.
 *
 * HOW THE WRONG VERSION HAPPENED, because the shape recurs: it rested on a grep for the literal
 * `checkout_nonce` in `PaymentService.php`, which finds **nothing** -- the key is only ever
 * written as `self::CHECKOUT_NONCE_KEY`. A census keyed on a literal cannot see a constant. The
 * correction was established by EXECUTION rather than by reading: stamp a request, take
 * `except('attachment','payment_receipt')`, hand the result to `gatewayReturnClaimKeys()`, and it
 * yields `gateway-return-claim:checkout:<sha1>`. `PaymeraCapturedWithoutOrderTest` drives exactly
 * that, so the premise can no longer be asserted in prose alone.
 *
 * SO THIS CHANGE DOES NOT RECOVER THE CAPTURE, and must not be described as if it did. The claim
 * is taken by the writer's own `claimGatewayReturn($request, 'storefront-return', $requests_data)`
 * call, **above** every refusal listed earlier, for
 * `GuardsGatewayReturn::GATEWAY_RETURN_CLAIM_TTL` = 48 hours -- longer than the record's own two.
 * A retry past the 60-minute `paymera_claim_<reference>` re-enters the writer and meets
 * `gatewayReturnReplayRefusal()`. The money is still owed and still unreconciled.
 *
 * WHAT IT DOES BUY, which is smaller than the first version claimed and still worth having:
 *
 *   - THE RECORD STOPS ASSERTING A CHECKOUT THAT DOES NOT EXIST. `processed => true` with
 *     `order_id => null` is a false statement, and it is the statement an operator reads when
 *     reconciling. It also could not be told apart from "written, but the binding lost its name".
 *   - A CAPTURED PAYMENT WITH NO ORDER IS NOW `critical`. It was a `warning` about a missing
 *     order id and said nothing about the money. That line is the only record the reconciliation
 *     is owed, and it is the paging channel.
 *   - IT IS THE PREREQUISITE for the owner's option of releasing the writer's claim: without this
 *     discipline, a release would hand the retry a record already marked processed.
 *
 * WHAT IT COSTS. A record left unprocessed no longer short-circuits at `:535`, so a repeated
 * anonymous GET re-drives the status poll and the verification, and once per 60 minutes a writer
 * pass as far as that `claimGatewayReturn()` call. No write, no second order, no disclosure --
 * but it is unauthenticated
 * repetition, so the `critical` is written ONCE per record (`ss_unreconciled_capture` on the
 * stored record) rather than once per refresh. Turning a paging line into a repeatable one would
 * be a worse defect than the one being fixed. The outbound poll repeat is left as it is: it is
 * idempotent, it already happens for every pass before `processed` was ever set, and bounding it
 * would mean a second short-circuit that a future release design would have to undo.
 *
 * AND THE PATH IS LATENT UNDER THE SHIPPED DEFAULT, which the first version also overstated.
 * `config/services.php:264` defaults `require_callback_signature` to **true** and the four
 * signature keys are env-sourced and unset, so `PaymentVerificationService` answers
 * `unverifiable('paymera_signature_scheme_not_configured')`, the callback is refused where it logs
 * *'Paymera callback REJECTED: inbound signature not verified'*
 * and returns before the lock, the claim and the writer. Reaching this code at all needs an owner
 * who has set `PAYMERA_REQUIRE_CALLBACK_SIGNATURE=false`. So this is a correctness fix on a path
 * that is latent by default, not a measured live loss.
 *
 * THE DUPLICATE SIDE, which is the half that must not regress. Returning false only ever ADDS a
 * second pass. The FIRST thing refusing that pass is the writer's own 48-hour claim above, not
 * this decision -- an earlier version of this paragraph said the no-duplicate property "now rests
 * here", which followed from the wrong premise. This is the second layer, and it still has to be
 * right, for two narrower reasons than the first version gave. (a) A future decision to release
 * the writer's claim removes the first layer outright. (b) A cache flush (**F188**) normally
 * removes BOTH -- the record and the claims live in the same default store, so a replay is then
 * refused by the MISSING RECORD rather than by anything here -- but a flush landing AFTER the
 * writer's claim is taken and BEFORE this pass's final `Cache::put` re-creates the record without
 * the claims, and `processed` is the only layer left. That interleaving is reachable: F188's
 * trigger was an unauthenticated repeatable GET and the writer's post-commit tail is ~145 lines.
 * Stated as that interleaving rather than as the general property an earlier version claimed.
 * Two tests, exact one first:
 *
 *   - `$named` is the row `orderWrittenBy()`'s session binding identified, re-read under this
 *     store and `payment_type = 'paymera'`. Exact. Non-null is the normal success path and its
 *     behaviour is unchanged.
 *   - `paymeraOrderCommittedSince()` only runs when the binding named nothing, and FAILS CLOSED:
 *     an unusable store id or a throwing query answers true, so an unanswerable question marks the
 *     payment processed. For this decision closed is the safe direction -- it refuses the retry.
 *
 * RESIDUAL, stated rather than implied: an order that committed under a DIFFERENT `store_id` than
 * the stored state's, or a `payment_type` other than `'paymera'`, is missed by both tests and a
 * retry would write a second one. That requires the writer to disagree with its own input -- it
 * derives both from `$requests_data` -- and it is the same residual already recorded for this
 * helper's use in the catch blocks. It is NOT closed by this change.
 *
 * WHAT THIS DOES NOT DO. It does not release the writer's gateway-return claim. For a gateway
 * whose state DOES carry a nonce that claim is taken above the write and outlives the record, and
 * releasing it is the general undo `releaseGatewayReturnClaim()`'s own docblock forbids -- it
 * would re-open the replay that control closes. That half of F186 is left BLOCKED for an owner
 * decision; see PHASE-02-TASK-LEDGER.md.
 *
 * @param  \App\Models\Order|null  $named  the row the session binding identified, or null
 */
/**
 * HOW LONG THIS PAYMERA RECORD HAS LEFT — an absolute deadline, not two more hours. (F10)
 *
 * Found by the mandated review of the F186 change, in the change itself. Every put of
 * `paymera_pending_<reference>` wrote `now()->addHours(2)`, which was harmless while the first
 * pass stamped `processed` and later ones short-circuited at the top. F186 made a failed pass
 * leave `processed` false, so an unprocessed record reaches a put once per 60 minutes -- the
 * `paymera_claim_` lifetime -- and one anonymous GET an hour kept it alive for as long as anyone
 * cared to ask. Both F186 docblocks reason from "the writer's claim is 48 hours, longer than the
 * record's own two", and a renewable record makes that false: at T+48h the writer's claim lapses
 * (a refused `Cache::add` does not extend it) while the record is still live, so the next pass
 * clears `claimGatewayReturn()` and enters the writer for real -- writing an order two days after
 * the capture, and for the signed-in branch against the LIVE cart rather than the basket that was
 * paid for.
 *
 * `PaymentService` now stamps `ss_expires_at` at initiation. A record written before that change
 * has none and keeps the old rolling two hours, so nothing in flight at deploy breaks -- and the
 * renewal persists for those records until they lapse, which is the honest limit of this fix.
 *
 * A deadline already past makes `Cache::put()` forget the key, which is the correct outcome: the
 * record's life is over.
 */
/**
 * WHAT THE TRIGGER ANSWERS WHEN IT WRITES NOTHING — and who is allowed to see the order number.
 * (F185)
 *
 * Three branches of `handlePaymeraTrigger` answered `['product_order_id' => $pending[...]]` with no
 * test of who was asking: the already-`processed` branch, the in-lock re-check-returned-null
 * branch, and the F96 claim refusal. The browser callback's equivalent branches DO test it —
 * P1-ORD-13 added `OrderCompleteBinding::holds()` there precisely so a replayed reference could not
 * hand a stranger the buyer's order number. The trigger never got the same test.
 *
 * THIS IS DEFENCE IN DEPTH, NOT A LIVE DISCLOSURE, and the first version of this docblock said
 * otherwise. The mandated review traced the reachability and the claim does not survive it:
 * `product_order_id` is only ever written into the record in the SAME `Cache::put` as
 * `status = 'A'` — by the browser callback, and by the trigger after its own writer — and the
 * trigger's FIRST guard is `if ($pending['status'] === 'A') { return ['status'=>'A','ok'=>true]; }`,
 * which answers without the field at all. So `product_order_id !== null` implies `status === 'A'`
 * implies the request already returned, and all three branches below answer null today:
 *
 *   - the already-`processed` branch needs `processed === true` AND `status !== 'A'`, which no
 *     writer produces, so it is unreachable in current code;
 *   - the other two read the PRE-LOCK `$pending`, which passed that `status !== 'A'` test, so its
 *     `product_order_id` is null.
 *
 * WHAT THE TEST THEREFORE BUYS: the field stays null if a future edit makes it non-null there —
 * a third writer, a reordered guard, a record left by an older deployment whose callback set
 * `processed` without `status`. That last one is the only conceivable live limb and it is
 * SPECULATIVE: it needs a deploy window and the record lives two hours. The honest claim is
 * "correct by construction today, and kept correct by a test" — not "a stranger is reading order
 * numbers". Overclaiming here is the exact failure this file has already corrected twice.
 *
 * WHO WOULD BE ASKING, if it ever became reachable. The route sits inside
 * `['auth','xss','setlocate','verified']` (measured as F97), so the caller is any logged-in `web`
 * user — any merchant, any staff member, any tenant — who names a live `uniqid('paymera_')`
 * reference. Note the buyer is NOT among them: `auth` uses the `web` guard and a shopper is a
 * `Customer`, so the buyer's browser is redirected to /login exactly like the gateway. The buyer's
 * path is the callback, which already had this check.
 *
 * WHY THE COMPATIBILITY OBJECTION IS ANSWERED RATHER THAN ASSUMED, which is what kept this
 * recorded-not-fixed. The objection was that the trigger exists for the GATEWAY, which holds no
 * session, so `holds()` would be false and a machine caller would stop receiving the number. But a
 * machine caller cannot reach this handler at all: `auth` redirects it to /login first. That is not
 * a judgement, it is the measurement F97 made and the ratchet above keeps — so every caller that
 * reaches this code has a `web` session, and `holds()` is exactly the right question for it.
 *
 * ONE CORRECTION TO THAT ARGUMENT, from the same review: it is NOT true that "nothing calls this
 * route". Paymera is TOLD to call it at every initiation (`PaymentService.php:464`, and a second
 * copy at `:594`). The accurate statement is that **the only caller is the gateway, and it is
 * already refused at the door by `auth`** — which is the premise, and it is load-bearing in a way
 * that an absence of callers would not be. No product surface drives it: `paymera` appears nowhere
 * in `resources/` or `public/`, and the Flutter admin app contains no Paymera reference at all.
 *
 * THE RESIDUAL, AND IT IS TIED TO THE RATCHET. If the route is ever moved OUT of the `auth` group
 * — the functional half of F97, and an owner decision — a real gateway POST would arrive with no
 * session and be refused the number. The two changes have to be re-derived together, which is why
 * the test asserting the `auth` gate and the test asserting this test are deliberately in the same
 * file.
 *
 * THE SHAPE IS UNCHANGED. `status` and `ok` are untouched and `product_order_id` stays present,
 * carrying null rather than being omitted, so no client parsing this response can see a new shape.
 * Both arms of this helper are one `response()->json()` literal, so there is no shape, status or
 * timing difference between them.
 *
 * THAT IS A STATEMENT ABOUT THIS HELPER AND NOT ABOUT THE ENDPOINT, which the first version of
 * this docblock blurred. The endpoint IS an existence oracle and was before this change: a missing
 * record answers `404 {'error':'Payment context not found'}`, a `status === 'A'` record answers
 * `200 {'status':'A','ok':true}`, anything else answers the poll result. Any logged-in `web` user
 * can therefore distinguish "this reference exists" from "it does not", across tenants. Untouched
 * here, and not claimed closed.
 */
private function paymeraTriggerAnswer(array $pending, string $orderId)
{
    $mine = \App\Services\OrderCompleteBinding::holds($pending['order_id'] ?? null);

    if (! $mine) {
        \Log::warning('Paymera trigger replay refused the order number: the session presenting the reference did not place the order', [
            'paymera_reference' => $orderId,
        ]);
    }

    return response()->json([
        'status' => 'A',
        'ok' => true,
        'product_order_id' => $mine ? ($pending['product_order_id'] ?? null) : null,
    ]);
}

private function paymeraRecordDeadline(array $pending): \Illuminate\Support\Carbon
{
    $stored = $pending['ss_expires_at'] ?? null;

    if (is_string($stored) && trim($stored) !== '') {
        try {
            return \Illuminate\Support\Carbon::parse($stored);
        } catch (\Throwable $ssUnparseableDeadline) {
            /* A record whose deadline cannot be read falls back to the old behaviour rather than
               being dropped: losing a live payment record is the worse failure. */
        }
    }

    return now()->addHours(2);
}

private function paymeraOrderEstablished(mixed $named, mixed $storeId, int $highWaterMark): bool
{
    return $named !== null
        || $this->paymeraOrderCommittedSince($storeId, $highWaterMark);
}

private function orderWrittenBy(callable $write, bool $sessionPlacedIt): ?int
{
    $before = \App\Services\OrderCompleteBinding::bound();
    $hadRequestData = \Illuminate\Support\Facades\Session::exists('request_data');
    $requestDataBefore = \Illuminate\Support\Facades\Session::get('request_data');

    $write();

    $created = array_values(array_diff(\App\Services\OrderCompleteBinding::bound(), $before));

    if (! $sessionPlacedIt) {
        session()->put(\App\Services\OrderCompleteBinding::SESSION_KEY, $before);

        if ($hadRequestData) {
            \Illuminate\Support\Facades\Session::put('request_data', $requestDataBefore);
        } else {
            \Illuminate\Support\Facades\Session::forget('request_data');
        }
    }

    return $created === [] ? null : (int) end($created);
}

public function handlePaymeraTrigger($orderId)
{
    $pending = Cache::get('paymera_pending_' . $orderId);
    if (!$pending) {
        return response()->json(['error' => 'Payment context not found'], 404);
    }

    /*
     * F185 RESIDUAL, 2026-10-30 — THIS TRIGGER HAD NO OWNERSHIP TEST, AND ITS REACHABILITY IS NOT
     * WHAT ITS NAME SUGGESTS.
     * =============================================================================================
     *
     * `$orderId` is a path segment and the whole of the handler's input. Everything below acted on
     * whatever `paymera_pending_<orderId>` happened to hold: poll the gateway, verify, take the
     * lock, write the order, decrement the stock, credit the merchant. The shape this codebase
     * records as its most productive defect — authenticate, then act on request input — with the
     * identifier in the URL instead of the body.
     *
     * WHO CAN ACTUALLY REACH IT, MEASURED FROM `route:list` RATHER THAN ASSUMED:
     * `POST store/paymera/trigger/{orderId}` resolves with
     * `['web', Authenticate, XSS, SetLocate, EmailIsVerified]` — it sits inside the
     * `['auth','xss','setlocate','verified']` group in `routes/web.php`. `Authenticate` with no
     * argument uses the DEFAULT guard, which is `web`. So:
     *
     *   - **The gateway cannot call this.** A server-to-server POST from Paymera carries no
     *     session and no verified email, so it is redirected before the handler runs. Whatever
     *     this endpoint is for in production, it is not receiving the gateway's trigger.
     *   - **The shopper cannot call it either.** Customers authenticate on the `customers` guard,
     *     which `Authenticate` does not consult here.
     *   - **Any authenticated merchant or staff user can** — including one from a DIFFERENT
     *     TENANT, because nothing below compared the pending record's store to the caller's.
     *
     * WHAT THAT IS AND IS NOT WORTH. It is not a theft: `pollPaymentStatus()` and
     * `verifyPaymeraPayment()` run first and fail closed, so an order is written only for a
     * payment the gateway reports as approved, for the customer and store the pending record names
     * — never for the caller. The order number is already withheld from a session that did not
     * place the order (the F185 fix, `paymeraTriggerAnswer()`). What a cross-tenant caller COULD do
     * is make another tenant's write happen on their request: the stock decrement, the merchant
     * credit and the customer's mail, at a moment of their choosing, for a reference they guessed.
     * That is an unauthorised write across a tenant boundary, and the reference is the only thing
     * standing in front of it.
     *
     * SO THE PREDICATE IS DERIVED FROM THE AUTHENTICATED PRINCIPAL, never from the path. The
     * operator is tested FIRST — `isAbleTo()` alone refuses them and this is exactly the stuck-order
     * diagnosis an operator is for; F206 withdrew the operator's CATALOGUE writes and says in its
     * own docblock that it does not touch unrelated platform administration, which this is.
     *
     * WHAT THIS DOES NOT DECIDE, and it is an owner question rather than an engineering one: if
     * Paymera is supposed to reach this endpoint, then `auth` on the route is itself the defect and
     * the fix is a signed gateway callback, not a tenancy predicate. Removing authentication from a
     * payment-completion endpoint is a payment-flow change, so it is escalated rather than taken.
     * See the F185 ledger row.
     */
    $ssCaller = \Auth::user();
    $ssPendingStore = $pending['request_data']['store_id'] ?? null;

    if (! $ssCaller) {
        return response()->json(['error' => 'Payment context not found'], 404);
    }

    if (! \App\Policies\UserPolicy::isOperator($ssCaller)) {
        // P1-SEC-66: the tenant root must be a MERCHANT. `creatorId()` alone is the operator's id for a user rooted at the platform (a demoted merchant,
        // or staff the operator created), which made the operator's store "theirs" and let them trigger completion of its pending payments. A null root
        // owns nothing. This narrows WHO may call; it changes nothing about the payment flow for a merchant, their staff or the operator.
        $ssRoot = \App\Policies\UserPolicy::merchantTenantRoot($ssCaller);

        $ssOwns = $ssPendingStore !== null
            && $ssRoot !== null
            && \App\Models\Store::where('id', $ssPendingStore)
                ->where('created_by', $ssRoot)
                ->exists();

        if (! $ssOwns) {
            /* The same 404 an unknown reference gets, deliberately: a distinguishable refusal
               would turn this endpoint into an oracle for which references are live. */
            \Log::warning('Paymera trigger refused: the caller does not own the store the pending payment belongs to', [
                'paymera_reference' => $orderId,
                'caller_id' => $ssCaller->id,
            ]);

            return response()->json(['error' => 'Payment context not found'], 404);
        }
    }

    if ($pending['status'] === 'A') {
        return response()->json(['status' => 'A', 'ok' => true]);
    }

    /*
     * Already processed — by this trigger or by the browser callback. Do not
     * create a second order. The `processed` flag the callback sets was never
     * set here, so a trigger followed by a callback created the order TWICE.
     */
    if (($pending['processed'] ?? false) === true) {
        /* F185: the order number goes only to the session that placed the order. */
        return $this->paymeraTriggerAnswer($pending, $orderId);
    }

    $statusData = $this->pollPaymentStatus(
        $pending['payment_id'],
        $pending['request_data']['store_id'] ?? null
    );

    if (($statusData['status'] ?? null) == 'A') {
        // Same verification as the browser callback, same single copy, before
        // anything is created. Fails closed.
        $verification = $this->verifyPaymeraPayment($pending, $statusData, request()->all(), $orderId);

        if (!$verification->allowsPaid()) {
            return response()->json([
                'status' => $statusData['status'] ?? 'unknown',
                'ok' => false,
                'error' => 'payment_not_verified',
            ], 422);
        }

        $lock = Cache::lock('paymera_lock_' . $orderId, 10);

        if ($lock->get()) {
            /* Defined BEFORE the try -- see the browser callback. */
            $ssPaymeraOrdersBefore = 0;

            try {
                /*
                 * RE-CHECK UNDER THE LOCK -- see freshPaymeraPendingOrNull().
                 * The pre-lock test at the top of this method and this use of
                 * the record straddled the lock, so a browser callback that
                 * finished first did not stop this trigger creating a second
                 * order for the same payment.
                 */
                $fresh = $this->freshPaymeraPendingOrNull($orderId);

                if ($fresh === null) {
                    /* F185, same rule. */
                    return $this->paymeraTriggerAnswer($pending, $orderId);
                }

                /*
                 * F96. THE SAME DURABLE CLAIM AS THE BROWSER CALLBACK, for the same reason: this
                 * entry point has the identical shape -- a ten-second lock, a re-check, then the
                 * order writer, then `processed = true` -- so it has the identical window. The
                 * writer makes external calls inside its stock loop; if it runs long the lock
                 * LAPSES while `processed` is still false, a replay acquires it, the re-check
                 * above still reads false, and a second order is written for one payment.
                 *
                 * `Cache::add()` is atomic and has no owner to expire, which is what a lock
                 * cannot give here. Forgotten on failure **when nothing committed**, so today's
                 * retry semantics are unchanged: `processed` is only set on success, and a claim
                 * that outlived a failed write would refuse a legitimate retry. See
                 * `PAYMERA_CLAIM_MINUTES` for why that lifetime is minutes rather than hours.
                 */
                $ssPaymeraClaim = 'paymera_claim_' . $orderId;

                if (! Cache::add($ssPaymeraClaim, 'writing', now()->addMinutes(self::PAYMERA_CLAIM_MINUTES))) {
                    \Illuminate\Support\Facades\Log::warning('Paymera trigger refused: this payment is already being written.', [
                        'paymera_reference' => $orderId,
                    ]);

                    /* F185. This branch is reachable only while `processed !== true`, so the
                       field it used to read is null here anyway -- but that is a reason the next
                       edit can invalidate, and the three branches now answer identically. */
                    return $this->paymeraTriggerAnswer($pending, $orderId);
                }

                try {

                $pending = $fresh;

                /* Read under the lock and the claim, before the writer. See paymeraOrderCommittedSince(). */
                $ssPaymeraOrdersBefore = $this->paymeraOrderHighWaterMark($pending['request_data']['store_id'] ?? null);

                $pending['status'] = 'A';
                Cache::put('paymera_pending_' . $orderId, $pending, $this->paymeraRecordDeadline($pending));

                $this->paymentVerifier()->recordVerification(
                    'paymera',
                    $verification,
                    $pending['expected_total'] ?? ($verification->expectedAmount ?? '')
                );

                Session::put('request_data', $pending['request_data']);
                $freshRequest = Request::create('/', 'POST', $pending['request_data']);

                /*
                 * P1-ORD-13 FOLLOW-UP -- AND F97, WHICH IS A CORRECTION TO THIS COMMENT.
                 *
                 * THIS ROUTE IS NOT ANONYMOUS, THOUGH AN EARLIER VERSION OF THIS COMMENT SAID IT
                 * WAS, AND THE SENTENCE SAT EXACTLY WHERE A REVIEWER LOOKS TO DECIDE WHETHER THE
                 * PATH IS SAFE. Measured with `route:list -v`:
                 *
                 *   GET  store/paymera/callback/{orderId}  -> web
                 *   POST store/paymera/trigger/{orderId}   -> web, Authenticate, XSS, SetLocate,
                 *                                             EmailIsVerified
                 *
                 * `routes/web.php` declares the trigger inside the `['auth','xss','setlocate',
                 * 'verified']` group that opens at :400 and closes at :1491 (re-measured
                 * 2026-10-29; it was cited as :1434). The CSRF half of the
                 * old claim is right -- `bootstrap/app.php:412` exempts `store/paymera/trigger/*`
                 * -- but exempting CSRF on a route behind `auth` only means the gateway's POST is
                 * redirected to /login instead of being rejected for a missing token. Either way
                 * it never reaches this method.
                 *
                 * SO THE REASONING BELOW DEFENDS A DOOR NOBODY CAN OPEN, and the only live Paymera
                 * entry point is the anonymous GET callback. It is kept, not deleted, for two
                 * reasons: it is correct as written, and it becomes load-bearing the moment the
                 * route is moved out of the `auth` group -- which is the functional half of F97
                 * and an owner decision, because it changes a payment route's authentication.
                 * `PaymeraCallbackIdempotencyTest::test_the_paymera_trigger_route_is_still_behind_auth`
                 * pins the measurement so this comment cannot drift back.
                 *
                 * What the reasoning says: the caller is meant to be the GATEWAY, not the buyer.
                 * The writer's session binding identifies the order it created and is then
                 * dropped, so an anonymous POST cannot acquire a stranger's order; and the order
                 * is named from the before/after difference rather than from "the latest paymera
                 * order in this store", which recorded the OTHER buyer's order whenever two
                 * Paymera payments ran at once in one store. See orderWrittenBy().
                 */
                $createdId = $this->orderWrittenBy(
                    fn () => $this->getProductStatus($freshRequest, $pending['slug']),
                    false
                );

                // Close the double-processing window the callback relies on.
                $latestOrder = $createdId === null ? null : Order::where('id', $createdId)
                    ->where('store_id', $pending['request_data']['store_id'] ?? null)
                    ->where('payment_type', 'paymera')
                    ->first();

                /* F186, the same rule as the browser callback and for the same reason. */
                $ssOrderExists = $this->paymeraOrderEstablished(
                    $latestOrder,
                    $pending['request_data']['store_id'] ?? null,
                    $ssPaymeraOrdersBefore
                );

                if ($latestOrder === null && $ssOrderExists) {
                    \Log::warning('Paymera trigger could not identify the order it created; the pending record names none', [
                        'paymera_reference' => $orderId,
                        'store_id' => $pending['request_data']['store_id'] ?? null,
                    ]);
                } elseif (! $ssOrderExists && empty($pending['ss_unreconciled_capture'])) {
                    /* Once per record; see the browser callback. */
                    \Log::critical('Paymera trigger verified the payment but wrote no order; the capture is unreconciled', [
                        'paymera_reference' => $orderId,
                        'store_id' => $pending['request_data']['store_id'] ?? null,
                    ]);
                }

                $pending['processed'] = $ssOrderExists;
                $pending['ss_unreconciled_capture'] = ! $ssOrderExists;
                $pending['order_id'] = $latestOrder?->id;
                $pending['product_order_id'] = $latestOrder?->product_order_id;
                Cache::put('paymera_pending_' . $orderId, $pending, $this->paymeraRecordDeadline($pending));
                } catch (\Throwable $ssPaymeraError) {
                    /* The same rule as the browser callback's catch, for the same reason: released
                       only if nothing committed. See paymeraOrderCommittedSince(). */
                    if ($this->paymeraOrderCommittedSince($pending['request_data']['store_id'] ?? null, $ssPaymeraOrdersBefore)) {
                        \Illuminate\Support\Facades\Log::critical('Paymera write threw and a committed order cannot be ruled out; the claim is kept so no replay can write a second order', [
                            'paymera_reference' => $orderId,
                            'store_id' => $pending['request_data']['store_id'] ?? null,
                            'error' => $ssPaymeraError->getMessage(),
                        ]);
                    } else {
                        Cache::forget($ssPaymeraClaim);
                    }

                    throw $ssPaymeraError;
                }
            } finally {
                $lock->release();
            }
        }
    }

    return response()->json(['status' => $statusData['status'] ?? 'unknown', 'ok' => true]);
}







public function handlePaymeraCallback00($orderId)
{
    $pending = Cache::get('paymera_pending_' . $orderId);

    if (!$pending) {
        return redirect()->route('checkout', $pending['slug'] ?? '')->with('error', __('The payment session has expired.'));
    }

    // Idempotency: إذا سبق وتفعّل عبر الـ trigger، ما نكرر
    if ($pending['status'] === 'A') {
        return redirect()->route('store.payment.status', [$pending['slug'], '&return_type=success&payment_processor=paymera']);
    }

    $statusData = $this->pollPaymentStatus($pending['payment_id']);

    if (($statusData['status'] ?? null) == 'A') {
        $pending['status'] = 'A';
        Cache::put('paymera_pending_' . $orderId, $pending, now()->addHours(2));

        // ⭐ هون لازم تستدعي نفس المنطق يلي بـ getProductStatus لإنشاء الـ Order فعلياً
        // مثال: $this->getProductStatus($pending['request_data'], $pending['slug'], $cartList);

        return redirect()->route('store.payment.status', [$pending['slug'], '&return_type=success&payment_processor=paymera']);
    }

    return redirect()->route('store.payment.status', [$pending['slug'] ?? '', '&return_type=cancel&payment_processor=paymera']);
}

public function handlePaymeraTrigger00($orderId)
{
    $pending = Cache::get('paymera_pending_' . $orderId);
    if (!$pending) {
        return response()->json(['error' => 'Payment context not found'], 404);
    }

    if ($pending['status'] === 'A') {
        return response()->json(['status' => 'A', 'ok' => true]); // مسبقاً متفعّل
    }

    $statusData = $this->pollPaymentStatus($pending['payment_id']);

    if (($statusData['status'] ?? null) == 'A') {
        $pending['status'] = 'A';
        Cache::put('paymera_pending_' . $orderId, $pending, now()->addHours(2));

        // نفس نقطة استدعاء إنشاء الطلب هون كمان (server-to-server، أهم من الـ callback)
        // $this->getProductStatus($pending['request_data'], $pending['slug'], $cartList);
    }

    return response()->json(['status' => $statusData['status'] ?? 'unknown', 'ok' => true]);
}











    public function processOrder(Request $request, $slug)
    {
 
        // Get store and admin info
        $store = getStore($slug);
        /*
         * THE THIRTEENTH SITE, through the same seam as the other twelve. P4-F014.
         *
         * This one already resolved the RIGHT user -- it is one of the two sites
         * `App\Support\Commerce\StorePlan` cites as correct -- so routing it through the seam is
         * behaviour-preserving. It is done anyway because a correct site sitting OUTSIDE the seam
         * will not follow if the rule ever changes, which is how a family of twelve became a family
         * of thirteen in the first place. The `$user &&` guard is new: a property read on null is a
         * PHP 8 warning rather than a crash, so a store whose owner row is gone silently resolved
         * no plan and quietly turned shipping off. Found by independent review.
         */
        $user = \App\Support\Commerce\StorePlan::ownerOf($store);
        $plan = ($user && $user->type == 'admin') ? Plan::find($user->plan_id) : null;

        // Handle customer registration if needed
        $isGuest = !auth('customers')->check();
        $customer = $isGuest ? $this->handleCustomerRegistration($request, $store) : auth('customers')->user();
        
        /*
         * P4-F096 -- `handleCustomerRegistration()` DOES NOT ALWAYS RETURN A CUSTOMER.
         * =========================================================================================
         *
         * It returns `redirect()->back()->with('error', ...)` from two validation failures, and
         * `if (! $customer)` does not catch a `RedirectResponse` -- an object is truthy. The next
         * statement then read `$customer->id` on it, which is "Attempt to read property id on
         * Illuminate\Http\RedirectResponse": a 500 on an ordinary guest checkout with an
         * incomplete billing form, where the shopper should have been handed back their own
         * validation message.
         *
         * Reachable by an anonymous visitor with no special anything: leave a required billing
         * field out and the storefront answers 500 instead of "Billing first name not found."
         *
         * RETURNED, NOT COERCED. The redirect IS the refusal `handleCustomerRegistration()`
         * decided on, carrying the message it chose; handing it back is both the smaller change
         * and the better answer than replacing it with a generic one.
         */
        if ($customer instanceof \Symfony\Component\HttpFoundation\Response) {
            return $customer;
        }

        if (!$customer) {
            return redirect()->back()->with('error', __('User not found.'));
        }

        // Process billing info
        $this->processBillingInfo($request, $customer->id, $store);

        // D6 STAGE 1, found by the independent review: the merge above is a body value and `Request::all()` lets a multipart
        // FILE part of the same name replace it. See customerIdTheIntakeCannotTrust().
        if ($this->customerIdTheIntakeCannotTrust($request, $customer->id)) {
            return redirect()->back()->with('error', __('Something went wrong.'));
        }
        
        // Validate payment type
        $validPaymentTypes = $this->getValidPaymentTypes();
        if (!in_array($request->payment_type, $validPaymentTypes)) {
            return redirect()->back()->with('error', __('Invalid payment method.'));
        }

        // Validate billing information
        $validationResult = $this->validateBillingInfo($request);
        if ($validationResult !== true) {
            return $validationResult;
        }

        // ====================================================================================
        // P01-SEC-14 H. THE CALLER'S `shipping_final_price` IS NOT ALLOWED INTO THE CART READ THIS
        // ORDER IS BUILT FROM -- the WEB half of the F5 fix, and the sharper of the two.
        //
        // MEASURED through this endpoint on a 100.00 basket, before this line existed:
        //
        //     nothing posted              product_price 100.0   final_price  100.0
        //     shipping_final_price = 500  product_price 100.0   final_price  600.0
        //     shipping_final_price = -900 product_price 100.0   final_price -800.0
        //
        // `orders.final_price` is the amount OWED -- for a `cod` order it is the cash the driver
        // collects -- and it lands there from `$final_sub_total_price`, which is
        // `$cartlist['total_sub_price']` (:1997 and :2025), which cart_list builds by adding
        // `(int)$request['shipping_final_price']` with no floor. So the shopper set what they owed,
        // to any value including a negative one.
        //
        // This is worse than the defect Work Package B closed on payment_sheet: that was the card
        // amount on an endpoint no shipped client calls, and this is the storefront web journey
        // real shoppers use. F5 closed the same hole on the three API order handlers and stopped
        // there -- the third time in this package that a guard was scoped to the API and the web
        // path was left open. Found by an adversarial review of commit F.
        //
        // ZERO rather than the real shipping, because the real figure is not known yet:
        // processShipping() runs at :1215 and prepareFinalRequestData() then puts the SERVER's
        // `$delivery_price` into exactly this request key (:1687), so the authoritative value
        // arrives on its own and the order carries it in `delivery_price`. Zeroing here only
        // removes the caller's.
        // ====================================================================================
        $request->merge(['shipping_final_price' => 0]);

        // Get cart data
        $cartData = $this->getCartData($request, $store, $customer, $isGuest);
        if (isset($cartData['error'])) {
            return redirect()->back()->with('error', $cartData['error']);
        }
        
        $cartlist = $cartData['cartlist'];
        $cartlist_final_price = $cartData['cartlist_final_price'];

        // PRE-FLIGHT STOCK CHECK. This is the only point in the whole checkout
        // where refusing an unfulfillable cart is free: no cart row has been
        // deleted, no order row exists, and processPayment() below has not yet
        // handed the shopper to a gateway. Every one of the nine
        // decrementStockOrFail() call sites is past that point, which is why all
        // nine pass $rejectOnShortfall = false. See assertCartAvailable().
        if ($unavailable = $this->assertCartAvailable($cartData['products'] ?? null, $store)) {
            return redirect()->back()->with('error', $this->stockErrorMessage($unavailable));
        }

        /*
         * AND THE BASKET MUST BELONG TO THIS STORE, P01-COMMERCE-SEC-03 FOLLOW-UP.
         *
         * This is the WEB checkout's single entry point: PaymentService::process() below
         * dispatches every payment type from here, and two of them -- `cod` and `bank_transfer`
         * (PaymentService:316,318) -- write the order and decrement stock inline in
         * PaymentService::getProductStatus(), whose product lookup is
         * `Product::where('id', $product_id)->first()` (:2320) with NO store predicate and whose
         * plain-product arm decrements `Product::find($product_id)` (:2331). Neither pre-flight
         * existed on that path: it was the only live host-app order writer the six-site wiring in
         * 611357e6 missed, found by an adversarial review of that commit.
         *
         * Placed HERE rather than in the service because this is the one place that covers all
         * of them at once, and because it sits where the two sibling pre-flights already are --
         * before a cart row is deleted, before an order row exists, and before the shopper is
         * handed to a gateway. The service carries its own copy as defence in depth, for the same
         * reason the gateway returns each carry one: the state can be re-entered there.
         */
        if ($this->basketHasForeignProduct($cartData['products'] ?? null, $store)) {
            /*
             * The shared gatewayReturnForeignProductRefusal() is deliberately NOT used here.
             * Its message tells the shopper their payment "has not been applied to an order",
             * which is true on a gateway RETURN and false here: nothing has been charged yet.
             * Same refusal, same log, honest wording -- matching the non-positive-quantity
             * refusal immediately below, which is the sibling of this one on this path.
             */
            \Illuminate\Support\Facades\Log::warning('checkout: refused, basket names a product from another store', [
                'store_id' => $store->id ?? null,
                'customer_id' => $customer->id ?? null,
                'path' => $request->path(),
            ]);

            return redirect()->back()->with('error', __('Your cart contains an item this store does not sell.'));
        }

        // P01-SEC-14 G. A NON-POSITIVE LINE QUANTITY IS NOT A PAYABLE BASKET -- the WEB checkout's
        // copy of the guard the API order writers got in F, and the fourth and last money path.
        //
        // WHY THE STOCK CHECK ABOVE IS NOT THIS. assertCartAvailable() does
        // `if (... (int) $qty <= 0) { continue; }` at :315 -- it SKIPS a non-positive line rather
        // than refusing it, which is right for a stock question (there is nothing to reserve) and
        // wrong for a pricing one. The line is skipped for stock and then priced anyway:
        // getCartData's figures flow into `$order->product_price` (:2307) and `$order->final_price`
        // (:2313-2315), so the order is reduced by the negative line exactly as the API handlers
        // were before F.
        //
        // AND THE ROWS CAN STILL BE CREATED. F validated the two writers in the host app --
        // ApiController::addtocart and CartController::product_cartlist -- but TWO MORE live in
        // vendored module code that must not be edited:
        //   packages/workdo/BoostSales/.../BoostSalesController.php:59 -> :183
        //   packages/workdo/FrequentlyProduct/.../FrequentlyProductController.php:88 -> :209
        // both `$qty = $request->qty` with no validation, on `POST {storeSlug}/boost-sales-cart`
        // and `POST {storeSlug}/frequently_product_cart` under plain `web`. Found by an adversarial
        // review of commit F, which went looking for exactly the scope mistake F had just fixed.
        // So the read side is where this has to hold, and it now holds on all four paths that turn
        // a cart into money: here, ordersave, place_order and payment_sheet. The two module writers
        // are an owner item -- see S29 in docs/security/P01-SECURITY-WORK-QUEUE.md.
        $nonPositiveLines = collect($cartData['products'] ?? [])
            ->filter(function ($line) {
                $qty = $this->cartLineValue($line, 'qty');

                return $qty !== null && is_numeric($qty) && (int) $qty <= 0;
            })
            ->count();

        if ($nonPositiveLines > 0) {
            \Illuminate\Support\Facades\Log::warning('checkout: refused, basket holds a non-positive quantity', [
                'store_id' => $store->id ?? null,
                'customer_id' => $customer->id ?? null,
                'lines' => $nonPositiveLines,
            ]);

            return redirect()->back()->with('error', __('Your cart contains an invalid quantity.'));
        }

        // Process coupon
        $couponData = $this->processCoupon($request, $cartlist_final_price, $slug);
        $cartlist_final_price = $couponData['cartlist_final_price'];
        $coupon_price = $couponData['coupon_price'];
        $request->merge((array)$couponData);
        // Process shipping. The cart's server-computed tax is handed in so the
        // posted `tax_price` never reaches the total.
        $shippingData = $this->processShipping($request, $plan, $slug, $cartData['tax_price'] ?? 0);
        if ($ssMethodRefusal = $this->shippingMethodRefusal($request, $plan, $store, $cartData, ! empty($couponData['coupon_info']))) { return redirect()->back()->with('error', $ssMethodRefusal); } $delivery_price = $shippingData['delivery_price'];
        $tax_price = $shippingData['tax_price'];

        // Prepare final request data. A refusal here means the checkout cannot be priced from the
        // server's own records -- see the `pending_payment` limb inside.
        $refusal = $this->prepareFinalRequestData($request, $cartlist, $cartlist_final_price, $delivery_price, $tax_price);
        if ($refusal !== null) {
            return $refusal;
        }

        /*
         * P4-F026 -- ONE WEB CHECKOUT, ONE ORDER. The claim F276 built for the storefront API,
         * applied to the door real shoppers use.
         * =========================================================================================
         *
         * MEASURED at d227b7c0 through this exact route: a second POST to `{slug}/process-order`
         * naming the SAME cart rows wrote a second order, took the stock a second time, cleared
         * the cart again and flashed NO error. For `cod` that is a second amount for a driver to
         * collect; for the merchant the shelf and the ledger disagree by one unit per line.
         *
         * THE CART IS NOT THE CONTROL, and this path is where that matters most. A completed
         * checkout clears the cart, so the SEQUENTIAL replay is already refused -- by the empty
         * basket, which is why the honest case name in the test is "stopped by the empty basket
         * NOT by a control". Two requests in flight together each read the basket before either
         * clears it, and neither sees the other. `Cache::add()` is a single atomic put-if-absent
         * -- an INSERT against the `cache` primary key on the production `database` store -- and
         * is the one idempotency primitive this codebase uses (F226, F269, F270, F276).
         *
         * PLACED AFTER EVERY PRE-FLIGHT REFUSAL ON PURPOSE. A basket refused for an unavailable
         * line, a foreign product or a non-positive quantity must leave NO claim behind, or the
         * shopper who fixes their cart and re-posts inside the window is refused for a checkout
         * that never happened. The three guards above all `return` before this line.
         *
         * THE FINGERPRINT IS SERVER-DERIVED: the store comes from the route slug, the customer
         * from `auth('customers')` or the registration just performed, and the lines from the
         * server's own cart read -- never from request input.
         */
        $ssIntakeLines = (array) ($cartData['products'] ?? []);

        /*
         * THE CART ROW IDS COME FROM THE DATABASE, NOT FROM THE PAYLOAD.
         *
         * The first version of this read `$line['cart_id']` out of the cart payload, and an
         * independent review of this change found that it is only a real `carts.id` on ONE of the
         * two branches this handler serves:
         *
         *   `ApiController::cart_list`      (signed in)  `['cart_id'] = $value->id;`       <- the row
         *   `Cart::cart_list_cookie`        (GUEST)      `['cart_id'] = $key;`             <- the LOOP INDEX
         *
         * `$Carts` there comes from `->get()`, so `$key` is 0, 1, 2 … for every guest basket. The
         * consequences were both live and both on the storefront door real shoppers use: a
         * one-line guest basket produced `[0]`, which `array_filter` dropped, so the claim was
         * released even after a committed order and the protection simply did not exist for
         * guests; and a two-line basket produced `[1, 2]`, which
         * `Cart::withoutGlobalScopes()->whereIn('id', ...)` then asked about WHOEVER OWNS cart rows
         * 1 and 2 — another tenant, or nobody — so on any database with history the probe answered
         * "gone", the claim was kept, and a guest who abandoned at a gateway and retried was
         * refused for two minutes over an order that was never written.
         *
         * Read here instead, with the store predicate and the principal's own scope, so the ids
         * are this basket's real rows on both branches. `Cart::forCustomer()` and
         * `::forGuestCookie()` both compile to `1 = 0` for an unusable identifier rather than
         * matching everything, which is why they are used in preference to a bare `where`.
         *
         * NOT FIXED IN `cart_list_cookie` ITSELF, deliberately: `cart_id` is rendered into
         * `data-id` by four storefront views and posted back to the cart remove and quantity
         * endpoints, so changing what it means is a storefront contract change and belongs with
         * those endpoints, not inside a checkout fix. Recorded as its own finding.
         */
        $ssBasketQuery = \App\Models\Cart::withoutGlobalScopes()->where('store_id', $store->id);

        if ($isGuest) {
            $ssBasketQuery->forGuestCookie(\Illuminate\Support\Facades\Cookie::get('cart'));
        } else {
            /*
             * `auth('customers')->id()` AND NOT `$customer->id`, although on this branch they are
             * the same object -- `$customer` IS `auth('customers')->user()` three screens up.
             *
             * `CartScopesTest::test_every_for_customer_call_names_the_authenticated_principal`
             * is a TEXTUAL control: it scans every `forCustomer(` argument in the tree and
             * requires it to be a spelling that is self-evidently the signed-in shopper.
             * `$customer->id` is not one -- a variable of that name could hold anything, and the
             * whole point of the ratchet is that a reader does not have to trace it. Widening the
             * allowlist to admit it would weaken the control for every future call site; spelling
             * the principal directly costs nothing and keeps it strong.
             */
            $ssBasketQuery->forCustomer(auth('customers')->id());
        }

        $ssIntakeCartIds = $ssBasketQuery->orderBy('id')->pluck('id')->map(
            static fn ($id) => (int) $id
        )->values()->all();

        /*
         * AND THE REAL ROW SET IS BOUND INTO THE KEY, which is what makes the trait's documented
         * property — "a rebuilt cart has NEW `carts.id` values, so it is a different claim; two
         * requests racing read the SAME rows, so they are still one claim" — true on the guest
         * branch as well. Appended rather than threaded through `storefrontIntakeFingerprint()`
         * so that the shared helper keeps answering exactly as it does for its two API callers.
         */
        $ssIntakeClaim = $this->storefrontIntakeFingerprint(
            $ssIntakeLines,
            (int) $store->id,
            (int) $customer->id,
            $request->payment_type
        ) . ':rows:' . hash('sha256', json_encode($ssIntakeCartIds));

        if (! \Illuminate\Support\Facades\Cache::add(
            $ssIntakeClaim,
            self::STOREFRONT_INTAKE_WRITING,
            now()->addSeconds(self::STOREFRONT_INTAKE_CLAIM_SECONDS)
        )) {
            \Illuminate\Support\Facades\Log::warning('Web checkout intake refused as a duplicate submission', [
                'store_id' => $store->id ?? null,
                'customer_id' => $customer->id ?? null,
                'path' => $request->path(),
            ]);

            return redirect()->back()->with('error', __('This checkout has already been submitted. Please wait a moment and check your orders before trying again.'));
        }

        /*
         * AND THE RELEASE IS ALSO REGISTERED FOR SHUTDOWN, because two payment arms NEVER RETURN.
         *
         * `PaymentService::redirect_to_merchant()` prints an auto-submitting form and ends with a
         * bare `exit;` (the AamarPay arm), and the PayTR arm answers a cURL failure with `die(...)`
         * — which is not an exception, so the `try/catch` below never sees it and the release
         * block after it never runs. Found by an independent review of this change, not by a test.
         *
         * The cost was asymmetric and worst on the innocent case: a TRANSIENT network error to
         * PayTR locked that shopper out of checkout for the next two minutes, for an order that
         * does not exist. Before this change the same error cost them one failed attempt.
         *
         * `register_shutdown_function` runs on `exit`, on `die` and on a fatal error, which is
         * exactly the set the catch cannot reach. The released-unless-consumed test is the same
         * one the normal path uses, so a request that already released its claim finds nothing to
         * do, and one that legitimately produced an order keeps it.
         */
        /*
         * THE REPOSITORY AND THE CONNECTION ARE RESOLVED **NOW**, NOT INSIDE THE CLOSURE.
         *
         * The first version of this called `Cache::get()` through the facade from inside the
         * shutdown handler, and that is a different world: `register_shutdown_function` runs after
         * PHP's normal shutdown, by which point Laravel's container can already be torn down. It
         * threw `Target class does not exist` out of `Container.php` -- a FATAL raised by the very
         * code written to make a failure recoverable. Measured in the full Feature suite, where
         * each test rebuilds the application: the handler fired after that instance was gone.
         *
         * Holding the resolved cache store and DB connection closes it, because the closure then
         * needs nothing from the container at all.
         */
        $ssClaimStore = \Illuminate\Support\Facades\Cache::store();
        $ssClaimConnection = \Illuminate\Support\Facades\DB::connection();

        $ssReleaseClaim = function () use ($ssIntakeClaim, $ssIntakeCartIds, $ssClaimStore, $ssClaimConnection): void {
            /*
             * TOTAL BY CONSTRUCTION. A shutdown handler that throws has nowhere to report and can
             * mask the failure that brought the process down, so the whole body is wrapped rather
             * than the probe alone. The cost of doing nothing is bounded: the claim expires on its
             * own after STOREFRONT_INTAKE_CLAIM_SECONDS.
             */
            try {
                if ($ssClaimStore->get($ssIntakeClaim) !== self::STOREFRONT_INTAKE_WRITING) {
                    return;
                }

                /* Unanswerable means release, which is the direction F276 argued for: a checkout
                   dead for two minutes with no order to show for it is the worse outcome. */
                $ssBasketConsumed = $ssIntakeCartIds !== []
                    && ! $ssClaimConnection->table('carts')->whereIn('id', $ssIntakeCartIds)->exists();

                if (! $ssBasketConsumed) {
                    $ssClaimStore->forget($ssIntakeClaim);
                }
            } catch (\Throwable $ssReleaseFailure) {
                // Nothing to do and nowhere to say it. The claim's TTL is the backstop.
            }
        };

        register_shutdown_function($ssReleaseClaim);

        try {
            // Process payment
            $ssPaymentResponse = $this->processPayment($request, $slug, $cartlist);
        } catch (\Throwable $ssCheckoutFailure) {
            \Illuminate\Support\Facades\Cache::forget($ssIntakeClaim);

            throw $ssCheckoutFailure;
        }

        /*
         * RELEASED UNLESS THE CHECKOUT CONSUMED ITS BASKET, and the test is the CART ROWS rather
         * than an order count.
         *
         * `PaymentService::clearCartLines()` deletes exactly these rows after the order has
         * committed, so their absence is this claim's own evidence that it produced an order. An
         * order COUNT would have been wrong under concurrency in the one direction that hurts: a
         * different shopper's order placed in the same instant would inflate it, the claim would
         * be kept, and THIS shopper would be refused for two minutes over somebody else's
         * purchase.
         *
         * A checkout that refused -- a declined gateway, a priced-from-nothing basket, a
         * validation failure further in -- leaves its rows in place and therefore releases the
         * claim, so the shopper can correct it and complete. That is the behaviour
         * `test_a_refused_checkout_can_be_corrected_and_completed` holds.
         *
         * FAILS OPEN WHEN IT CANNOT TELL, which is the direction F276 chose and argued for: a
         * checkout dead for two minutes with no order to show for it is worse than a second
         * chance at a duplicate the cart itself usually refuses.
         */
        $ssReleaseClaim();

        return $ssPaymentResponse;
    }

    /**
     * Handle customer registration or login
     */
    private function handleCustomerRegistration(Request $request, $store)
    {
        $billing = is_string($request->billing_info) ? (array)json_decode($request->billing_info) : $request->billing_info;
        
        // Handle registration with account creation
        if (isset($request->register) && $request->register == 'on') {
            $validator = \Validator::make(
                $billing,
                [
                    'firstname' => 'required',
                    'lastname' => 'required',
                    'billing_address' => 'required',
                    'billing_country' => 'required',
                    // 'billing_state' => 'required',
                    // 'billing_city' => 'required',
                    'email' => 'required'
                ]
            );

            if ($validator->fails()) {
                return redirect()->back()->with('error', $validator->getMessageBag()->first());
            }

            $customer = $this->createCustomer($billing, $store, true);
            $this->sendPasswordResetLink($billing['email'], $store);
            auth('customers')->login($customer);
            
            return $customer;
        }
        
        // Handle guest checkout
        $validator = \Validator::make(
            $billing,
            [
                'firstname' => 'required',
                'lastname' => 'required',
                'billing_address' => 'required',
                'billing_country' => 'required',
                // 'billing_state' => 'required',
                // 'billing_city' => 'required',
                'email' => 'required|email',
            ]
        );

        if ($validator->fails()) {
            return redirect()->back()->with('error', $validator->getMessageBag()->first());
        }

        /*
         * OWNER SAFEGUARD 1 (2026-11-07). `->where('store_id', $store->id)` -- WITHOUT IT THIS WAS A
         * CROSS-TENANT WRITE, not merely a wrong read.
         *
         * The lookup carried no store predicate, and the `else` branch below WRITES `last_active`
         * to whatever row it finds and then RETURNS it as the order's customer. So with two live
         * customers sharing an address across stores, a guest checkout in this store could update
         * ANOTHER store's customer row and attribute this store's order to that merchant's
         * shopper. `->first()` has no `orderBy`, so the engine's natural order decides -- in
         * practice the lower id, i.e. whichever store registered that shopper first.
         *
         * AND THE GLOBAL SCOPE IS NOT A BACKSTOP ON THIS PATH, which is the whole point. `Customer`
         * IS in `config/tenancy.php`'s `scoped_models`, so `StoreScope` normally supplies a
         * predicate -- but a guest checkout is ANONYMOUS, `StoreScope::resolveTenant()` returns
         * `MODE_UNRESOLVED`, and `null_tenant => 'open'` means the scope adds NOTHING. The one path
         * where the shopper is not signed in is the one path the scope does not cover.
         *
         * `$store` is already a parameter of this method, so this needs no new information and no
         * request input: the predicate is the store the checkout is already happening in.
         *
         * NO PAYMENT BEHAVIOUR CHANGES. Nothing about amounts, gateways, totals or transitions is
         * touched. This only narrows which `customers` row a lookup may return, and it can never
         * widen it. An address known only in another store now correctly produces a NEW row in
         * this store instead of adopting that one -- which is the state per-store e-mail
         * uniqueness makes ordinary, and is asserted.
         */
        $customer = Customer::where('email', $billing['email'])
            ->where('store_id', $store->id)
            ->first();
        
        if (!$customer) {
            $customer = $this->createCustomer($billing, $store, false);
        } else {
            $customer->last_active = date('Y-m-d');
            $customer->save();
        }
        
        return $customer;
    }

    /**
     * Create a new customer
     */
    private function createCustomer($billing, $store, $isRegistered = false)
    {
        $customerData = [
            'first_name' => $billing['firstname'],
            'last_name' => $billing['lastname'],
            'email' => $billing['email'],
            'register_type' => 'email',
            'type' => 'customer',
            'mobile' => !empty($billing['billing_user_telephone']) ? $billing['billing_user_telephone'] : '',
            'last_active' => date('Y-m-d'),
            'store_id' => $store->id,
            'created_by' => $store->created_by
        ];
        
        if ($isRegistered) {
            $customerData['regiester_date'] = date('Y-m-d');
            // A FIXED, PUBLIC PASSWORD IS NOT A PASSWORD. This wrote Hash::make('1234') -- a
            // literal committed to this repository -- as a real, live credential, so anyone who
            // knew the address of an account created this way could sign in as them. It is the
            // same defect as the 'hello@1234' the password-recovery emergency removed from
            // Api\AuthController::forgot_password_verify_otp, in a different place.
            //
            // The customer never chose a password here, so there is no password to set: a long
            // random value makes the account unusable by password until the owner sets one
            // through the recovery flow, which is the standard pattern for an
            // account-created-on-your-behalf. Nothing in app/ ever attempted a login with the
            // literal (checked), so no journey depended on knowing it.
            $customerData['password'] = Hash::make(\Illuminate\Support\Str::random(64));
        }
        
        $customer = Customer::create($customerData);
        
        if ($isRegistered) {
            ActivityLog::create([
                'customer_id' => $customer->id,
                'log_type' => 'register',
                'store_id' => $store->id,
            ]);
        }
        
        $this->addCustomerAddress($customer, $billing, $store);
        
        return $customer;
    }

    /**
     * Add customer address
     */
    private function addCustomerAddress($customer, $billing, $store)
    {
        // WRITTEN DIRECTLY, not by calling Api\ApiController::add_address().
        //
        // This used to build a synthetic Request carrying 'customer_id' and hand it to that API
        // handler, discarding the return value. It only ever worked because add_address had the
        // guard-class fallback `$customer_id = $request->customer_id` -- the very defect P01-SEC-11
        // closed. There is no customers session at this point in checkout:
        // handleCustomerRegistration() calls createCustomer() BEFORE auth('customers')->login(),
        // and the guest path never logs in at all. So once add_address required an authenticated
        // Customer, this call returned 401, the address was never created, and the discarded
        // return value meant nothing surfaced -- a shopper who registered at checkout got an empty
        // address on their profile and lost shipping-method resolution.
        //
        // Routing an internal write through a session-authenticated API handler was never the
        // right shape. The controller already holds both $customer and $store, so it writes the
        // row itself and the handler stays closed.
        $address = new DeliveryAddress();
        $address->customer_id = $customer->id;
        $address->full_name = $billing['firstname'] ?? null;
        $address->title = isset($billing['firstname']) ? strtolower($billing['firstname']) : null;
        $address->address = $billing['billing_address'] ?? null;
        // P1-ORD-15: delivery_addresses.country_id / state_id / city_id are foreign keys, and
        // these three took request input verbatim -- so a caller posting NAMES made this write a
        // foreign-key violation mid-checkout, on the registration path. Resolved, never created.
        $addressGeography = \App\Services\BillingGeography::resolveIds(
            $billing['billing_city'] ?? null,
            $billing['billing_state'] ?? null,
            $billing['billing_country'] ?? null
        );
        $address->country_id = $addressGeography['country_id'];
        $address->state_id = $addressGeography['state_id'];
        $address->city_id = $addressGeography['city_id'];
        $address->postcode = $billing['billing_postecode'] ?? null;
        $address->phone = $billing['billing_user_telephone'] ?? null;
        $address->default_address = 1;
        $address->store_id = $store->id;
        $address->save();

        // Scoped to this customer, which is what add_address's own demotion should always have
        // been: it keyed on `$request->customer_id` and so could demote another account's
        // defaults.
        DeliveryAddress::where('customer_id', $customer->id)
            ->where('id', '!=', $address->id)
            ->update(['default_address' => 0]);
    }

    /**
     * DOES THE REQUEST BAG DISAGREE WITH THE INTAKE ABOUT WHO THE CUSTOMER IS?  D6 stage 1, found by independent review.
     * =========================================================================================
     *
     * The intake resolves the customer itself -- the signed-in one, the one a guest's typed e-mail names, or the one the
     * server stored -- and MERGES that id over whatever the caller posted. A merge writes the body, and
     * `Request::all()` is `array_replace_recursive($this->input(), $this->allFiles())`: so a multipart FILE part named
     * `customer_id` replaces the merged id for every reader of `$request->customer_id` and `$requests_data['customer_id']`.
     *
     * EXECUTED (RewardRedemptionCheckoutGateTest), before this guard, on both order writers that price a reward discount
     * for a signed-in customer: the order was committed with the discount, the post-commit `OrderNote::order_note_data()`
     * calls -- whose `customer_id` is a foreign key -- then failed on the file's temporary path (HTTP 500), and that is AFTER
     * the order row and BEFORE the event whose vendored listener debits the points. Final price 50.00 on a 100.00 basket,
     * balance still 500, no ledger row, repeatable at will. On the WhatsApp writer the leak pre-dates D6 (it priced from the
     * principal already, and for any shopper, below every threshold); on COD / bank transfer the first version of this slice
     * made it newly reachable by reading the principal's balance there.
     *
     * WHY THE TRIGGER AND NOT THE SYMPTOM. The same file also breaks whatever else reads the bag after the commit, so
     * patching one consumer would leave the class open. A request that disagrees with the intake about the customer cannot be
     * trusted to describe the order either, and today it writes an order and then answers HTTP 500 -- stock decremented,
     * basket emptied, shopper told it failed. Refusing it before ANY ORDER is written is strictly better for the shopper too.
     * (Not before ANYTHING: for a guest, `handleCustomerRegistration()` has already found or created the customer, and for
     * `register=on` signed them in. Nothing a plain registration could not already do; the second review corrected the
     * sentence that said otherwise.)
     *
     * ONLY A SCALAR CAN AGREE. The first version compared `(string)` casts, and two shapes got past that. A file ARRAY
     * (`customer_id[]`) made the cast itself an `Array to string conversion` -- which this application's error handler throws,
     * so the guard answered HTTP 500 -- and an ERRORED UPLOAD (an oversize file, whose temporary name is empty) casts to `''`,
     * which is exactly the id of a guest with no customer. A file part is an object and an array is an array; neither is an
     * id, so neither is compared. Both are refused. An EMPTY file input arrives as nothing at all and is `''`, as before.
     *
     * KNOWN LIMIT, recorded in `GAP-214`: a file part can replace ANY field the intake merges (`slug`, `store_id`,
     * `payment_type`, ...). Only `customer_id` is closed here, because it is the one that decides whose balance moves.
     *
     * LARAVEL 12 moved where the file is seen, NOT whether it is refused. Under Laravel 11 a multipart file part named
     * `customer_id` surfaced through `all()` (files win over input there), so the non-scalar branch below caught it.
     * Laravel 12's `Request::merge()` -- `processBillingInfo()` merges the resolved principal id into the request
     * BEFORE this guard runs -- now overrides the same-named *input* key, so the file no longer shows in `all()`. The
     * FILE BAG is untouched by `merge()`, so the file is detected there instead (first branch below). This keeps the
     * refusal firing under both frameworks; it is a hardening of the detection, not a relaxation of the rule.
     *
     * @param  mixed  $principalId  the id the intake resolved
     */
    private function customerIdTheIntakeCannotTrust(Request $request, $principalId): bool
    {
        // A multipart FILE part named customer_id -- single, an array (`customer_id[]`), or an errored/oversize upload
        // -- is never a customer id. It is read from the FILE BAG, which `Request::merge()` does not touch, so this holds
        // under Laravel 12 where the merged principal id now hides the file from `all()`. `allFiles()` includes an
        // invalid/errored upload too (`hasFile()` would drop it), which is the errored-upload shape this must also refuse.
        // No `(string)` cast is reached for any of these, so a file array cannot turn the guard itself into an HTTP 500.
        if (array_key_exists('customer_id', $request->allFiles())) {
            \Illuminate\Support\Facades\Log::warning('Checkout refused: the request named a customer the intake did not resolve', [
                'path' => $request->path(),
                'resolved_customer_id' => (string) $principalId,
                'bag_type' => get_debug_type($request->file('customer_id')),
            ]);

            return true;
        }

        $bag = $request->all()['customer_id'] ?? '';

        if (is_scalar($bag) && (string) $bag === (string) $principalId) {
            return false;
        }

        // The VALUE is not logged: it is an object (a file) or whatever a caller chose to send. Its type says what happened.
        \Illuminate\Support\Facades\Log::warning('Checkout refused: the request named a customer the intake did not resolve', [
            'path' => $request->path(),
            'resolved_customer_id' => (string) $principalId,
            'bag_type' => get_debug_type($bag),
        ]);

        return true;
    }

    /**
     * Process billing information
     */
    private function processBillingInfo(Request &$request, $customerId, $store)
    {
        $param = [
            'customer_id' => $customerId,
            'slug' => $store->slug,
            'store_id' => $store->id
        ];
        
        // Convert billing info from string to array if needed
        if (isset($request->billing_info) && is_string($request->billing_info)) {
            $param['billing_info'] = (array)json_decode($request->billing_info);
            unset($request->billing_info);
        }
        if (!isset($request->delivery_not_same)) {
            /*
             * `P4-F020`. EIGHT OF THESE NINE READS HAD NO `??`, so an incomplete checkout form was
             * `Undefined array key` -- raised as an `ErrorException`, i.e. **HTTP 500** -- two
             * statements before `validateBillingInfo()`, which exists to answer exactly this case
             * with the shopper's own message ("Billing telephone not found."). The crash did not
             * prevent a bad order; it PREEMPTED the refusal. `billing_postecode` on the last line
             * was already guarded, which is what made the other eight an omission rather than a
             * design.
             *
             * WHICH PRINCIPAL REACHED WHICH KEY, measured, because the two arms differ:
             *   - a SIGNED-IN shopper reached all eight with no prior validation at all, since
             *     `handleCustomerRegistration()` -- and its own required-field validator -- runs
             *     only on the guest arm;
             *   - a GUEST was pre-validated on five, so the three that method does not name still
             *     crashed: `billing_user_telephone`, `billing_state`, `billing_city`.
             *
             * NO `billing_info` KEY AT ALL IS COVERED BY THE SAME NINE GUARDS and needs nothing
             * extra -- measured, because the first version of this fix also cast `$billing` to
             * `(array)` for that case and REVERTING THE CAST ALONE LEFT THE SUITE GREEN. PHP's
             * `??` suppresses the array-access-on-null notice, so `null['firstname'] ?? ''` is
             * simply `''`. The cast was removed rather than kept: an unasserted line in a payment
             * path is worse than none, and a signed-in shopper posting nothing but a payment type
             * is driven by
             * `BillingInfoKeyGuardTest::test_a_signed_in_checkout_with_no_billing_info_at_all_does_not_crash`.
             *
             * THE DEFAULT IS `''` AND NOT A SUBSTITUTE VALUE. Empty is what
             * `validateBillingInfo()`'s `empty($billing[$field])` test refuses, so control now
             * reaches the refusal that was always there. Nothing is invented and no field is
             * filled in on the shopper's behalf.
             */
            $billing = is_string($request->billing_info) ? (array)json_decode($request->billing_info) : $request->billing_info;

            $param['billing_info'] = [
                'firstname' => $billing['firstname'] ?? '',
                'lastname' => $billing['lastname'] ?? '',
                'email' => $billing['email'] ?? '',
                'billing_user_telephone' => $billing['billing_user_telephone'] ?? '',
                'billing_address' => $billing['billing_address'] ?? '',
                'billing_country' => $billing['billing_country'] ?? '',
                'billing_state' => $billing['billing_state'] ?? '',
                'billing_city' => $billing['billing_city'] ?? '',
                'billing_postecode' => $billing['billing_postecode'] ?? '',
                /* `P4-F020`. The same four keys again, read a second time for the delivery block. */
                'delivery_address' => $billing['billing_address'] ?? '',
                'delivery_country' => $billing['billing_country'] ?? '',
                'delivery_state' => $billing['billing_state'] ?? '',
                'delivery_city' => $billing['billing_city'] ?? '',
                'delivery_postcode' => $billing['billing_postecode'] ?? '',
            ];
        }
        // Handle delivery and billing being the same
        // if ($request->delivery_and_billing == 'on' || $request->delivery_and_billing == 'true' || $request->delivery_and_billing == true) {
        //     $billing = is_string($request->billing_info) ? (array)json_decode($request->billing_info) : $request->billing_info;
            
        //     $param['billing_info'] = [
        //         'firstname' => $billing['firstname'],
        //         'lastname' => $billing['lastname'],
        //         'email' => $billing['email'],
        //         'billing_user_telephone' => $billing['billing_user_telephone'],
        //         'billing_address' => $billing['billing_address'],
        //         'billing_country' => $billing['billing_country'],
        //         'billing_state' => $billing['billing_state'],
        //         'billing_city' => $billing['billing_city'],
        //         'billing_postecode' => $billing['billing_postecode'] ?? '',
        //         'delivery_address' => $billing['billing_address'],
        //         'delivery_country' => $billing['billing_country'],
        //         'delivery_state' => $billing['billing_state'],
        //         'delivery_city' => $billing['billing_city'],
        //         'delivery_postcode' => $billing['billing_postecode'] ?? '',
        //     ];
        // }

        $request->merge($param);
    }

    /**
     * Get valid payment types
     */
    private function getValidPaymentTypes()
    {
        return [
            'stripe', 'paystack', 'mercado', 'skrill', 'paymentwall', 'Razorpay', 'paypal',  'paymera', 
            'flutterwave', 'paytm', 'mollie', 'coingate', 'toyyibpay', 'Sspay', 'Paytabs', 
            'iyzipay', 'payfast', 'benefit', 'cashfree', 'aamarpay', 'telegram', 'whatsapp', 
            'paytr', 'yookassa', 'Xendit', 'midtrans', 'cod', 'bank_transfer', 'Nepalste', 
            'PayHere', 'khalti', 'AuthorizeNet', 'Tap', 'PhonePe', 'Paddle', 'Paiementpro', 
            'FedPay', 'CinetPay', 'SenagePay', 'CyberSource', 'Ozow', 'MyFatoorah', 'easebuzz', 
            'NMI', 'payu', 'Paynow', 'esewa', 'sofort', 'DPO', 'Braintree', 'PowerTranz', 'SSLCommerz'
        ];
    }

    /**
     * Validate billing information
     */
    private function validateBillingInfo(Request $request)
    {
        $billing = is_string($request->billing_info) ? (array)json_decode($request->billing_info) : $request->billing_info;
        
        $requiredFields = [
            'firstname' => 'Billing first name',
            'lastname' => 'Billing last name',
            'email' => 'Billing email',
            'billing_user_telephone' => 'Billing telephone',
            'billing_address' => 'Billing address',
            'billing_country' => 'Billing country',
            // 'billing_state' => 'Billing state',
            // 'billing_city' => 'Billing city',
            'delivery_address' => 'Delivery address',
            'delivery_country' => 'Delivery country',
            // 'delivery_state' => 'Delivery state',
            // 'delivery_city' => 'Delivery city',
        ];
        
        foreach ($requiredFields as $field => $message) {
            if (empty($billing[$field])) {
                return redirect()->back()->with('error', __($message . ' not found.'));
            }
        }
        
        return true;
    }

    /**
     * Get cart data
     */
    private function getCartData(Request $request, $store, $customer, $isGuest)
    {
        if ($isGuest) {
            /*
             * D6 STAGE 1. A GUEST HAS NO BALANCE OF THEIR OWN TO REDEEM, and the redemption flag must not survive
             * this arm into the stored checkout state.
             *
             * The quote (`processRewardPoints()`) is only reached on the authenticated arm below, so a guest's
             * posted `club_point_is_active=on` was never examined -- and it was carried, untouched, into the
             * state every gateway arm saves. A guest checkout adopts whichever store customer owns the e-mail
             * typed into the billing form (`handleCustomerRegistration()`, no proof of ownership), so that state
             * names a customer the guest does not control, and a gateway return reads the flag and that customer's
             * balance from it. The same shopper can sign in as someone else before the return arrives; the return
             * handlers then price the discount from the stored customer and debit the signed-in one. Overwriting
             * the flag here closes that at the source, without touching the return handlers.
             *
             * MERGED, NOT REMOVED, for the reason given at `processRewardPoints()`. Only when the caller sent the
             * key at all, so an ordinary guest checkout's stored state keeps exactly the shape it has today -- and only
             * when the module is active for this store, because every reader of the flag is behind the same test, so a
             * store without it has nothing to protect and no line of this slice should run for it (this was
             * unconditional until the independent review noticed the claim was false).
             */
            if ($request->has('club_point_is_active') && module_is_active('RewardClubPoint')) {
                $request->merge(['club_point_is_active' => 'off']);
            }

            // For guest users
            $response = Cart::cart_list_cookie($request->all(), $store->id);
            $response = json_decode(json_encode($response));
            $cartlist = (array)$response->data;
            
            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART -- see
                 * GuardsGatewayReturn::emptyBasketForeignRefusal().
                 */
                if ($ssWhyEmpty = $this->emptyBasketForeignRefusal($store, 'web checkout')) {
                    return ['error' => $ssWhyEmpty['message']];
                }

                return ['error' => 'Cart is empty.'];
            }
            
            // Check quantity control if module is active
            if (module_is_active('CartQuantityControl')) {
                $qtyControlResult = $this->checkCartQuantityControl($cartlist);
                if ($qtyControlResult !== true) {
                    return ['error' => $qtyControlResult];
                }
            }
            
            return [
                'cartlist' => $cartlist,
                'cartlist_final_price' => !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0,
                'final_price' => $response->data->total_final_price,
                'tax_price' => !empty($cartlist['total_tax_price']) ? $cartlist['total_tax_price'] : 0,
                'products' => $cartlist['product_list']
            ];
        } else {
            // For authenticated customers
            $request->merge(['customer_id' => $customer->id]);
            
            $cartApi = new ApiController();
            $cartResponse = $cartApi->cart_list($request, $store->slug);
            $cartlist = (array)$cartResponse->getData()->data;
            
            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART -- see
                 * GuardsGatewayReturn::emptyBasketForeignRefusal().
                 */
                if ($ssWhyEmpty = $this->emptyBasketForeignRefusal($store, 'web checkout')) {
                    return ['error' => $ssWhyEmpty['message']];
                }

                return ['error' => 'Cart is empty.'];
            }
            
            // Check quantity control if module is active
            if (module_is_active('CartQuantityControl')) {
                $qtyControlResult = $this->checkCartQuantityControl($cartlist);
                if ($qtyControlResult !== true) {
                    return ['error' => $qtyControlResult];
                }
            }
            
            // Process reward points if module is active
            $cartlist_final_price = $this->processRewardPoints($request, $store, $cartlist, $customer->id);
            
            return [
                'cartlist' => $cartlist,
                'cartlist_final_price' => $cartlist_final_price,
                'final_price' => $cartlist['total_final_price'],
                'tax_price' => $cartlist['total_tax_price'] ?? 0,
                'products' => $cartlist['product_list']
            ];
        }
    }

    /**
     * Check cart quantity control
     */
    private function checkCartQuantityControl($cartlist)
    {
        if (!module_is_active('CartQuantityControl')) {
            return true;
        }
        
        $responseQuantityControl = \Workdo\CartQuantityControl\app\Models\CartQuantityControl::minQtyCheckoutValidation($cartlist);
        if (!isset($responseQuantityControl) || empty($responseQuantityControl)) {
            return true;
        }
        
        $out_of_stock_Message = isset($responseQuantityControl['out_of_stock']) ? implode('<br>', $responseQuantityControl['out_of_stock']) : '';
        $min_quantity_Message = isset($responseQuantityControl['min_quantity']) ? implode(' , ', $responseQuantityControl['min_quantity']) : '';
        $max_quantity_Message = isset($responseQuantityControl['max_quantity']) ? implode(' , ', $responseQuantityControl['max_quantity']) : '';
        
        if (!empty($out_of_stock_Message) && !empty($min_quantity_Message)) {
            return 'The minimum allowed order quantity for <b>' . $min_quantity_Message . '</b> Please add more quantity. <br>' . $out_of_stock_Message;
        } elseif (!empty($out_of_stock_Message)) {
            return $out_of_stock_Message;
        } elseif (!empty($min_quantity_Message)) {
            return 'The minimum allowed order quantity for <b>' . $min_quantity_Message . '</b> Please add more quantity.';
        } elseif (!empty($max_quantity_Message)) {
            return 'The maximum allowed order quantity for <b>' . $max_quantity_Message . '</b> Please remove some quantity.';
        }
        
        return true;
    }

    /**
     * Process reward points
     *
     * D6 STAGE 1: THIS IS WHERE A REDEMPTION IS DECIDED, ONCE PER CHECKOUT.
     * =========================================================================================
     *
     * The thresholds (`checkout_points`, `checkout_price`) and the programme switch used to be tested in two
     * Blade partials and nowhere on the server, so a hand-built `club_point_is_active=on` redeemed below both,
     * with the programme off. `RewardPointDiscount::forOrder()` is the server-side form of the Blade gate and
     * this is the first place it runs: the quote below is what a gateway CHARGES, and it is decided once, at
     * initiation, from the signed-in customer's own balance (`$customerId` is `$customer->id` of the
     * `customers` session guard -- the only arm that reaches here is the authenticated one).
     *
     * THE DECISION IS WRITTEN BACK ONTO THE REQUEST, as `'on'` or `'off'`, and it OVERRIDES the caller's value.
     * That is the whole mechanism by which a refusal reaches the places that act on it later:
     *
     *   - the stored checkout state (`$request->except(...)` is what every gateway arm saves),
     *   - the COD / bank-transfer writer (`$request->all()` in the same request), and
     *   - the event, whose vendored listener spends the customer's WHOLE balance whenever the flag is truthy.
     *
     * A refusal that only skipped the discount here would leave the flag `'on'` for all three: the shopper
     * would be quoted full price, the stored state would still say redeem, and the listener would debit the
     * balance for a discount nobody received. Hence a MERGE of `'off'`, not an unset: `Request::input()` is
     * `getInputSource()->all() + query->all()`, so a removal from the body leaves a `?club_point_is_active=on`
     * query-string copy to be read back (measured, PHP 8.3). `'off'` is the value the shipped checkout form
     * already posts when the box is unticked, and `NormaliseRewardRedemptionFlag` strips it at dispatch.
     *
     * AN ACCEPTED REDEMPTION IS CANONICALISED TO `'on'` so nothing downstream repeats the loose comparison
     * (`true == 'on'` is true in PHP 8, and an API client can post JSON `true`).
     *
     * THE BASE IS THE CART SUBTOTAL, `$cartlist['final_price']` -- exactly what the Blade gate compares
     * (`$response->data->final_price`, measured equal), before coupon, tax and shipping. It is not the figure
     * `applyTo()` is given at the order writers, which differs by coupon, tax and shipping.
     *
     * WHAT THIS DOES NOT DECIDE: how the order writers behave on a gateway RETURN. They re-read the stored
     * state in a later request and are not changed here -- see docs/development/phase-5/PHASE-05-D6-WIRING-MEASUREMENT.md.
     */
    private function processRewardPoints(Request $request, $store, $cartlist, $customerId)
    {
        $subtotal = !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0;

        if (module_is_active('RewardClubPoint') && isset($request->club_point_is_active) && $request->club_point_is_active == 'on') {
            $customerDetail = Customer::find($customerId);
            $settings = (array) (getAdminAllSetting($store->created_by, $store->id) ?? []);
            $saveRewardPrice = RewardPointDiscount::forOrder((float) ($customerDetail->total_club_point ?? 0), (float) $subtotal, $settings);

            if ($saveRewardPrice <= 0.0) {
                // Refused -- or eligible but worth nothing (no rate configured). Either way points must not
                // be spent for it, so the flag the rest of the checkout reads is overwritten, not just ignored.
                $request->merge(['club_point_is_active' => 'off']);

                return $subtotal;
            }

            $request->merge(['club_point_is_active' => 'on']);

            return RewardPointDiscount::applyTo((float) $subtotal, $saveRewardPrice);
        }

        return $subtotal;
    }

    /**
     * Process coupon
     */
    private function processCoupon(Request $request, $cartlist_final_price, $slug)
    {
        $coupon_price = 0;
        if (empty($request['coupon_code'])) {
            /*
             * `P01-C2` -- `coupon_info` IS RETURNED EMPTY HERE FOR THE SAME REASON THE DECLINED
             * BRANCH BELOW RETURNS IT EMPTY, AND IT WAS MISSING.
             *
             * This return omitted the key entirely, so `$request->merge((array) $couponData)` in
             * `processOrder()` left the CALLER'S posted `coupon_info` in the request,
             * `$request->except('attachment','payment_receipt')` carried it into the stored
             * checkout state, and every gateway return writes
             * `$coupon_data['coupon_discount_amount'] ?? 0` straight out of that state into
             * `order_coupon_details` and `user_coupons`.
             *
             * It is the `P1-ORD-02` defect reached through the branch that fix did not touch: the
             * short-circuit it removed was INSIDE the coupon arm, and this return happens above it,
             * on the no-coupon case -- i.e. on the overwhelming majority of checkouts. The
             * refusal branch's own comment already states the rule this line now keeps: *"the
             * caller's own `coupon_info` is still sitting in the request, and returning nothing
             * here would let the merge in processOrder leave it in place."*
             *
             * MEASURED through `POST {slug}/process-order` -> `POST {slug}/order-khalti` with a
             * posted `coupon_info` naming a real coupon id and `coupon_discount_amount` of 99999,
             * and NO `coupon_code`: `orders.coupon_price` 0 beside
             * `order_coupon_details.coupon_discount_amount` 99999, and `user_coupons.amount` the
             * same. The CHARGE was never affected -- `prepareFinalRequestData()` prices the payable
             * server-side -- so what this closes is a falsified financial record and a falsified
             * redemption, not a theft.
             *
             * AN EMPTY ARRAY, NOT A REMOVAL, and the difference is load-bearing: a coupon the CART
             * resolved lives at `cartlist.coupon_info`, and both this handler
             * (`getProductStatus()`) and every gateway return read that as an `elseif` when the
             * top-level key is empty. So a cart-sourced coupon is still printed; only the
             * caller's own array is dropped. `Tests\Feature\Commerce\PrintedCouponIsTheChargedCouponTest`
             * asserts both directions.
             */
            return [
                'cartlist_final_price' => $cartlist_final_price,
                'coupon_price' => 0,
                'coupon_info' => [],
            ];
        }
        
        /*
         * THE POSTED `coupon_info` IS DISCARDED, NOT TRUSTED.  P1-ORD-02 criterion 2.
         *
         * THIS BRANCH USED TO BE A SHORT-CIRCUIT:
         *
         *     if (isset($request['coupon_info']) && $request['coupon_info']) {
         *         $coupon_price = $request['coupon_info']['coupon_discount_amount'] ?? 0;
         *         return [...];                      // apply_coupon() never ran
         *     }
         *
         * `coupon_info` is an ordinary request field. When a caller posted one, the server's own
         * coupon validation was skipped entirely -- and because that branch returned no `coupon_info`
         * key, the caller's array was never overwritten either. It travelled verbatim into the stored
         * checkout state (`$request->except('attachment','payment_receipt')`) and from there into the
         * order's records.
         *
         * MEASURED on the real route, signed in, with a genuine 10% coupon on a 100.00 basket (so the
         * truth is 10.00) and a posted `coupon_discount_amount` of 99999:
         *
         *     order_coupon_details.coupon_discount_amount = 99999
         *     order_coupon_details.coupon_final_amount    = 0.01
         *
         * THE CHARGE WAS NOT AFFECTED -- `prepareFinalRequestData()` computes the payable server-side,
         * and the shopper was still billed 100.00. What this was is a FALSIFIED FINANCIAL RECORD: the
         * order stated a discount of the shopper's choosing, which never happened, and every report,
         * reconciliation and `user_coupons` row built on it inherited that number.
         *
         * REMOVING THE BRANCH IS SAFE AND THAT WAS CHECKED, NOT ASSUMED: `apply_coupon()` is 870 lines
         * and performs ZERO writes -- no insert, update, save, increment, decrement or delete -- so
         * always calling it cannot double-consume a coupon. Consumption is written by the gateway
         * handlers through `UserCoupon`, not here. The branch was avoiding nothing.
         *
         * The server path below validates the code against the store's own `coupons` row (expiry,
         * limit, minimum spend, applicability) and returns the figures it computes, which are then
         * merged back into the request by the caller -- so the stored state carries the server's
         * coupon_info and the records follow.
         */
        
        /*
         * `final_sub_total` IS PINNED TO THE SERVER'S SUBTOTAL, and that is a second caller-supplied
         * override closed on this path.
         *
         * `apply_coupon()` prefers `$request->final_sub_total` over `sub_total` in FOUR places --
         * the maximum-spend gate, the minimum-spend gate, and twice as `$price`, the base the
         * discount is computed FROM (Api\ApiController.php:4015-4028, :4080, :4355-4359). Nothing in
         * this application ever sets that key: a repo-wide search of app/ and resources/views/ finds
         * it ONLY in those reads. It has no server-side producer and no view posts it, so on this
         * path it can only ever be the caller's.
         *
         * Posting `final_sub_total=1000000` therefore walks past a minimum-spend gate the basket does
         * not meet AND inflates the base a percentage coupon is taken from.
         *
         * Pinned rather than removed: `apply_coupon()` is 870 lines with other callers, and rewriting
         * its subtotal handling is a wider change than this path needs. Overwriting the key here
         * means the checkout cannot be the one that supplies it. THE SAME KEY ON THE DIRECT
         * `apply_coupon` API ENDPOINT IS NOT CLOSED BY THIS and is recorded in
         * docs/security/P01-ORD-02-PARTIAL-PAYMENT-TOTAL-SOURCE.md.
         */
        $apply_coupon = [
            'coupon_code' => $request['coupon_code'] ?? null,
            'sub_total' => $cartlist_final_price ?? 0,
            'final_sub_total' => $cartlist_final_price ?? 0,
        ];

        $request->request->add($apply_coupon);
        $coupon_apply = new ApiController();
        $apply_coupon_response = $coupon_apply->apply_coupon($request, $slug);
        $apply_coupon = (array)$apply_coupon_response->getData()->data;
        
        if (!empty($apply_coupon['final_price'])) {
            $cartlist_final_price = $apply_coupon['final_price'];
            $coupon_price = $apply_coupon['amount'];

            /*
             * `GAP-1401` / `P01-C2` -- THERE IS NO `$ssAppliedCouponDiscount` HERE, AND THE ABSENCE
             * IS THE DESIGN. An independent review found one, as a DEAD local, and named this as
             * the site a reader is most likely to believe covers the canonical web checkout.
             *
             * This method writes no `order_coupon_details` row. It returns `cartlist_final_price`,
             * `coupon_price` and `coupon_info`, which `processOrder()` merges into the request --
             * and a figure carried out that way becomes part of `$request->all()`, which on
             * `whatsapp()`'s no-stored-state branch is the CALLER's own array with nothing merged
             * over it. `AppliedCouponDiscount`'s invariant is that no request can reach that
             * column, and that invariant is the entire reason it may cap a refund ceiling. So each
             * handler derives the figure from its own `apply_coupon()` call instead.
             */
        }
        
        /*
         * A REFUSAL IS AN ANSWER, NOT A CRASH -- the second defect in this method, and almost
         * certainly the reason the short-circuit above existed.
         *
         * `$apply_coupon['coupon_info']` was dereferenced unconditionally, but `apply_coupon()`
         * returns an ERROR SHAPE when it declines the code -- `data` is then just
         * `['message' => '...']` with no `coupon_info` key at all. MEASURED: a coupon whose
         * `minimum_spend` is not satisfied returns
         *
         *     {"status":0,"message":"fail","data":{"message":" The minimum spend for this coupon is ..."}}
         *
         * and the next line raised `Undefined array key "coupon_info"` -- an ErrorException, i.e. a
         * 500 on the checkout, for the ordinary case of a shopper typing a code they do not qualify
         * for. Removing the short-circuit above made that reachable on every such attempt, which is
         * why it is fixed here rather than left for later.
         *
         * A DECLINED COUPON NOW MEANS NO COUPON: the subtotal is untouched, `coupon_price` stays 0,
         * and `coupon_info` is an EMPTY ARRAY -- never the caller's. The empty array matters as much
         * as the refusal: the caller's own `coupon_info` is still sitting in the request, and
         * returning nothing here would let the merge in processOrder leave it in place, which is the
         * very defect the short-circuit removal closes.
         */
        if (! isset($apply_coupon['coupon_info'])) {
            return [
                'cartlist_final_price' => $cartlist_final_price,
                'coupon_price' => 0,
                'coupon_info' => [],
            ];
        }

        return [
            'cartlist_final_price' => $cartlist_final_price,
            'coupon_price' => $coupon_price,
            'coupon_info' => (array) $apply_coupon['coupon_info'],
        ];
    }

    /**
     * Process shipping
     */
    private function processShipping(Request $request, $plan, $slug, $serverTaxPrice = 0)
    {
        $delivery_price = 0;

        // The tax component of the charged total is SERVER-DERIVED. $serverTaxPrice
        // is the cart's own `total_tax_price`, computed by Cart::cart_list_cookie()
        // or ApiController::cart_list() in getCartData(); the posted `tax_price` is
        // discarded (it used to be read straight into the total here).
        $this->taxResolver()->recordClientSuppliedTax(
            $request->input('tax_price'),
            (float) $serverTaxPrice,
            'PaymentController::processShipping'
        );
        $tax_price = $this->taxResolver()->resolve(['total_tax_price' => $serverTaxPrice]);

        if (!$plan || $plan->shipping_method != 'on' || empty($request->method_id)) {
            return [
                'delivery_price' => $delivery_price,
                'tax_price' => $tax_price
            ];
        }

        $del_charge = new CartController();
        $delivery_charge = $del_charge->get_shipping_method($request, $slug);
        $content = $delivery_charge->getContent();
        $data = json_decode($content, true);

        return [
            'delivery_price' => $data['total_final_price'] ?? 0,
            // get_shipping_method's `final_tax_price` already includes the tax on
            // the shipping charge, so it supersedes the cart-only figure.
            'tax_price' => $this->taxResolver()->resolve(
                ['total_tax_price' => $serverTaxPrice],
                is_array($data) ? $data : null
            )
        ];
    }

    /**
     * THE AMOUNT AN ONLINE GATEWAY IS ASKED TO CHARGE — the order writer's own expression, so one
     * basket cannot produce two financial results.
     *
     * `GAP-1397`. Owner ruling 2026-12-03 §2 `J18`: *"The same basket must produce the same
     * financial result across every supported checkout and payment path"*, and *"NO PARALLEL
     * PRICING ENGINE"*. Nothing here prices anything: every term is either a key of the cart
     * payload this handler was already handed or a figure it has already computed.
     *
     * WHAT THE ORDER WRITER DOES, quoted from `PaymentService::getProductStatus()`:
     *
     *     $total_sub_price = $response['total_sub_price'];          // the cart's merchandise charge
     *     $order->final_price = $total_sub_price + $delivery_price; // plan shipping on
     *     ... then RewardPointDiscount::applyTo(), then the partial-payment deposit
     *
     * `total_sub_price` is `cart_list()`'s `$merchandise_charge + $shipping_price`, i.e. the band
     * applied ONCE and the basket coupon already allocated line by line. So the merchandise base
     * and the carriage are taken from exactly there.
     *
     * THE ONE TERM THAT IS NOT IN THE CART PAYLOAD IS THE REWARD REDUCTION, and recovering it is
     * why this is five lines rather than one. `getCartData()` hands `$cartlist_final_price` through
     * `processRewardPoints()` and `processOrder()` then hands it through `processCoupon()`, so by
     * the time it reaches here it is `gross - reward - coupon`. `processCoupon()` merged its own
     * `coupon_price` into the request (`$request->merge((array) $couponData)`), so the reward is
     * the remainder:
     *
     *     reward = gross - coupon_price - cartlist_final_price
     *
     * and the payable is `merchandise + carriage - reward`. Measured on the payfast form by
     * `GatewayPayableSingleTaxApplicationTest`, each case also asserted equal to what the COD leg
     * records for the same basket:
     *
     *     plain 2 x 100.00 @10% + 25.00 carriage      245.00   (was 265.00; 267.00 pre-`GAP-143`)
     *     inclusive pricing, same basket              225.00   (was 243.18)
     *     a 0% band, same basket                      225.00   (unchanged by this fix)
     *     a 50.00 flat coupon on that basket          195.00   = the order writer's 170.00 + 25.00
     *
     * THE REWARD TERM IS NOT SEPARATELY MEASURED ON THIS PATH, AND THAT IS STATED RATHER THAN
     * IMPLIED: `processRewardPoints()` is behind `module_is_active('RewardClubPoint')`, which needs
     * an `add_on_managers` row and an owner activation the fixture above does not seed, so no case
     * here drives it. With the module off the term is identically 0 — `$cartlist_final_price` is
     * then `gross - coupon_price` and the subtraction cancels, which the four rows above do
     * exercise. `RewardRedemptionCheckoutGateTest` covers the writer's own reward arm.
     *
     * WHY NOT SIMPLY DROP `+ $tax_price`. For a line another engine priced -- `WholesaleProduct`,
     * `ProductPricing` -- `SingleTaxApplication::lineComponents()` reports no embedded band and the
     * tax stays ADDITIVE, so the cart's `total_sub_price` exceeds the gross by that tax while
     * `$cartlist_final_price` does not. Dropping the term alone would then ask the gateway for less
     * than the order records. Taking the base from `total_sub_price` is right in both cases, which
     * is the whole reason to reuse the writer's figure instead of patching the arithmetic.
     *
     * NOT FLOORED ANYWHERE ELSE: `J18` requires that *"the payable amount cannot become negative"*,
     * and a reward larger than the basket would otherwise do it.
     */
    private function payableForGateway(Request $request, $cartlist, $cartlist_final_price, $delivery_price): float
    {
        $merchandise = (float) ($cartlist['total_sub_price'] ?? 0);
        $gross = (float) ($cartlist['final_price'] ?? 0);
        $couponPrice = (float) ($request->coupon_price ?? 0);

        $reward = max(0.0, round($gross - $couponPrice - (float) $cartlist_final_price, 2));

        return max(0.0, round($merchandise + (float) $delivery_price - $reward, 2));
    }

    /**
     * Prepare final request data.
     *
     * RETURNS A REFUSAL, OR NULL. The `pending_payment` limb below can discover that the balance the
     * caller named is not theirs, not this store's, already settled, or not a balance at all -- and
     * there is no safe payable to continue with in any of those cases. Returning the redirect rather
     * than throwing keeps the existing shape of processOrder()'s other early exits.
     *
     * @return \Illuminate\Http\RedirectResponse|null
     */
    private function prepareFinalRequestData(Request &$request, $cartlist, $cartlist_final_price, $delivery_price, $tax_price)
    {
        $new_array = [
            'shipping_final_price' => $delivery_price,
            'tax_price' => $tax_price,
            /*
             * `GAP-1397` / owner ruling 2026-12-03 §1 Q1 and §2 `J18` -- `+ $tax_price` IS GONE,
             * AND THIS KEY IS THE AMOUNT EVERY ONLINE GATEWAY CHARGES THE CARD.
             *
             * `App\Services\PaymentService` reads `$request['cartlist_final_price']` in twenty-odd
             * gateway arms as the payable. It read `gross goods + carriage + tax` while the gross
             * ALREADY CONTAINED the band `Product::ProductPrice()` embedded -- the same second
             * application `GAP-143` (a) removed from the cart and the fourteen order writers, left
             * standing here because that commit's census keyed on `$order->final_price = ` and this
             * is a REQUEST KEY, not a writer. Measured on `POST {slug}/process-order`,
             * `payment_type=payfast`, 2 x 100.00 at 10% with 25.00 of carriage: the gateway form's
             * hidden `amount` was 267.00 before `GAP-143` (a) and 265.00 after it, against a stored
             * `orders.final_price` of 245.00 for the same basket on the COD path. The card and the
             * ledger disagreed, which is worse than both being wrong together.
             *
             * `payableForGateway()` IS THE ORDER WRITER'S OWN EXPRESSION, not a second derivation
             * -- see its docblock.
             */
            'cartlist_final_price' => $this->payableForGateway(
                $request, $cartlist, $cartlist_final_price, $delivery_price
            ),
            'cartlist' => $cartlist,
            'billing_info' => is_string($request->billing_info) ? (array)json_decode($request->billing_info) : $request->billing_info
        ];
        
        // Handle partial payments if module is active
        if (module_is_active('PartialPayments') && \Auth::guard('customers')->user()) {
            $store = Store::where('slug', $request->slug ?? '')->first();
            if ($store) {
                $settings = Setting::where('store_id', $store->id)
                    ->pluck('value', 'name')
                    ->toArray();
                
                if (isset($settings['enable_partial_payment']) && $settings['enable_partial_payment'] == 'on') {
                    /*
                     * D6 STAGE 1, found by the independent reviews. THIS CHECKOUT IS PRICED BY THE MODULE -- a deposit, or the
                     * outstanding balance of an earlier order -- and never by the reward discount `processRewardPoints()` may
                     * have quoted a moment ago. Every writer that takes the PartialPayments arm (COD / bank transfer here,
                     * and the held generic gateway return) leaves the discount OUT of the total while the flag stays 'on', so
                     * the vendored listener replaced an eligible shopper's balance for a discount nobody received (executed:
                     * 500 -> 10 points on a 10.00 deposit). The decision is therefore withdrawn HERE, where it is stored,
                     * rather than patched in each writer: the stored state, the COD writer and the event all read this one
                     * value, and the held return handler is not touched. Only when the caller sent the flag, so an ordinary
                     * checkout's stored state keeps its shape. Same signed-in-customer and module-active conditions as the
                     * writers' PartialPayments arm.
                     */
                    if ($request->has('club_point_is_active')) {
                        $new_array['club_point_is_active'] = 'off';
                    }

                    $param = [
                        'tax_price' => $new_array['tax_price'] ?? 0,
                        'shipping_price' => $new_array['shipping_final_price'] ?? 0,
                        'coupon_price' => $cartlist['total_coupon_price'] ?? 0,
                    ];
                    
                    $request->merge($param);
                    $updated_cart = \Workdo\PartialPayments\app\Http\Controllers\PartialPaymentsController::ManageDeposit($request, $store->slug);
                    
                    if ((!isset($request->partial_payment_type) || $request->partial_payment_type != 'pending_payment')) {
                        $new_array['cartlist_final_price'] = $updated_cart['deposite_amount'] ?? 0;
                        $new_array['shipping_final_price'] = $updated_cart['shipping_price_value'] ?? $new_array['shipping_final_price'];
                        $new_array['tax_price'] = $updated_cart['tax_price_value'] ?? $new_array['tax_price'];
                        $new_array['shipping_price'] = $updated_cart['shipping_price_value'] ?? $new_array['shipping_final_price'];
                        $new_array['coupon_price'] = $updated_cart['coupon_price_value'] ?? $cartlist['total_coupon_price'] ?? 0;
                        $new_array['order_pending_amount'] = $updated_cart['pending_amount'] ?? 0;
                    } else {
                        /*
                         * THE SHOPPER DECIDED WHAT THEY OWED.  P1-ORD-02 criterion 2.
                         *
                         * This limb is the one a shopper reaches when they settle the OUTSTANDING
                         * BALANCE of an earlier order, and it used to read
                         *
                         *     $new_array['cartlist_final_price'] = $request->payment_amount ?? 0;
                         *
                         * `cartlist_final_price` is the figure every gateway arm in PaymentService
                         * hands the provider, so the hidden field the module's view prints was the
                         * money. MEASURED on POST {slug}/process-order, signed in, against a recorded
                         * balance of 40.00: posting payment_amount = 1.00 stored and charged 1.00.
                         *
                         * The balance is now read from the `order_partial_payments` row itself, and
                         * only if that row is THIS store's, THIS signed-in customer's and still
                         * awaiting payment -- which also closes the identity half, because the same
                         * unchecked `partial_payment_id` is what the gateway return hands to
                         * ManagePartialPayment() to flip a row to paid.
                         *
                         * See App\Http\Controllers\Concerns\ResolvesPendingPartialPayment.
                         */
                        /*
                         * AND THE CHOSEN GATEWAY MUST BE ABLE TO SETTLE A BALANCE AT ALL.
                         *
                         * Raised by the read-only review of this change: `KhaltiPaymnetController`
                         * reads the stored checkout state and writes an order but carries NO
                         * `partial_payment` branch, so a khalti pending-balance checkout was priced
                         * at the balance, charged it, and then written as a FULL-PRICE order with
                         * the balance left unsettled. Refused HERE rather than on the return,
                         * because by then the card has been charged. See
                         * ResolvesPendingPartialPayment::PENDING_PAYMENT_UNSUPPORTED_TYPES.
                         */
                        if (! $this->pendingPaymentTypeCanSettle($request->input('payment_type'))) {
                            \Illuminate\Support\Facades\Log::warning('Checkout refused: this payment method cannot settle an outstanding balance.', [
                                'store_id' => $store->id,
                                'customer_id' => \Auth::guard('customers')->id(),
                                'payment_type' => $request->input('payment_type'),
                            ]);

                            return redirect()->back()->with('error',
                                __('This payment method cannot be used to settle an outstanding balance. Please choose another.'));
                        }

                        $payable = $this->pendingPartialPaymentPayable(
                            $request->input('partial_payment_id'),
                            $store->id,
                            \Auth::guard('customers')->id()
                        );

                        if ($payable === null) {
                            \Illuminate\Support\Facades\Log::warning('Checkout refused: no recorded balance matches this pending payment.', [
                                'store_id' => $store->id,
                                'customer_id' => \Auth::guard('customers')->id(),
                                'partial_payment_id' => $request->input('partial_payment_id'),
                            ]);

                            return redirect()->back()->with('error',
                                __('This payment could not be verified. Please reopen the order and try again.'));
                        }

                        if ($this->pendingPaymentAmountDisagrees($request->input('payment_amount'), $payable)) {
                            /*
                             * REFUSED, NOT SILENTLY CORRECTED -- the owner's instruction, and the
                             * kinder answer. The module's view posts the row's own figure, so an
                             * honest body always agrees; charging a different amount from the one on
                             * screen would be a surprise whether the cause was tampering or a page
                             * left open while the balance moved.
                             */
                            \Illuminate\Support\Facades\Log::warning('Checkout refused: the posted pending-payment amount disagrees with the record.', [
                                'store_id' => $store->id,
                                'customer_id' => \Auth::guard('customers')->id(),
                                'partial_payment_id' => $request->input('partial_payment_id'),
                            ]);

                            return redirect()->back()->with('error',
                                __('The amount shown for this payment is out of date. Please reopen the order and try again.'));
                        }

                        $new_array['cartlist_final_price'] = $payable;
                        // So nothing downstream -- in this app or in a module -- reads the caller's
                        // figure out of the request after this point.
                        $new_array['payment_amount'] = $payable;
                    }
                }
            }
        }
        
        $request->merge($new_array);

        return null;
    }

    /**
     * Server-side deposit amounts for a PartialPayments checkout.
     *
     * The module's own `ManageDeposit()` is the one source of truth for what a
     * deposit is: it reads the Product rows and the store's deposit settings
     * and derives the figure. It is called here with the SERVER-derived tax,
     * shipping, coupon and subtotal merged in, so neither the deposit nor the
     * components it is computed from can come from the request.
     *
     * Nothing inside packages/workdo is modified; the existing module method is
     * called, exactly as prepareFinalRequestData() already calls it.
     *
     * @param  array $serverComponents The server-derived component amounts.
     * @param  mixed $fallbackTotal    The server total to use if the module
     *                                 cannot produce a figure. Never client input.
     * @return array{final_price: mixed, delivery_price: mixed}
     */
    private function resolvePartialPaymentAmounts(
        Request $request,
        $slug,
        array $serverComponents,
        $fallbackTotal
    ): array {
        $request->merge($serverComponents);

        try {
            $updated = \Workdo\PartialPayments\app\Http\Controllers\PartialPaymentsController::ManageDeposit(
                $request,
                $slug
            );
        } catch (\Throwable $e) {
            \Log::error('PartialPayments deposit recomputation failed; using the server total', [
                'site' => __METHOD__,
                'error' => $e->getMessage(),
            ]);
            $updated = null;
        }

        $depositAmount = is_array($updated) && isset($updated['deposite_amount'])
            && is_numeric($updated['deposite_amount'])
                ? $updated['deposite_amount']
                : $fallbackTotal;

        $shippingAmount = is_array($updated) && isset($updated['shipping_price_value'])
            && is_numeric($updated['shipping_price_value'])
                ? $updated['shipping_price_value']
                : ($serverComponents['shipping_price'] ?? 0);

        return [
            'final_price' => $depositAmount,
            'delivery_price' => $shippingAmount,
        ];
    }

    /**
     * Process payment
     */
    private function processPayment(Request $request, $slug, $cartlist)
    {
        $paymentMethod = $request->payment_type;
        $response = $this->paymentService->process($request, $paymentMethod, $slug, $cartlist);
        
        // Handle different response types based on payment method
        if (in_array($paymentMethod, ['paystack', 'Razorpay', 'paymentwall', 'flutterwave', 'paytm', 'telegram', 'paytr', 'midtrans', 'whatsapp', 'PayHere', 'khalti', 'AuthorizeNet'])) {
            if ($response instanceof \Illuminate\Http\RedirectResponse) {
                return new RedirectResponse($response->getTargetUrl());
            }
            return $response->render();
        } elseif (in_array($paymentMethod, ['skrill', 'Sspay', 'toyyibpay', 'Paytabs', 'cod', 'bank_transfer', 'Nepalste', 'Tap', 'PhonePe', 'Paddle', 'Paiementpro', 'FedPay', 'CinetPay', 'SenagePay', 'Ozow', 'easebuzz', 'esewa', 'Paynow', 'DPO', 'MyFatoorah', 'paymera'])) {
    if ($paymentMethod == 'paymera') {
    // تحقق هل $response هو كائن RedirectResponse (يعني هناك خطأ ويحاول العودة للتشيك أوت)
    if ($response instanceof \Illuminate\Http\RedirectResponse) {
        return $response; // أعد الكائن كما هو، سيتولى لارافيل التحويل بشكل صحيح
    }
    
    // إذا لم يكن كائناً، فمن المفترض أنه رابط نصي (string)
    return redirect(trim($response));
}

   if ($paymentMethod == 'Paytabs' ) {
                return redirect($response->getTargetUrl());
            }
            return new RedirectResponse($response->getTargetUrl());
        } elseif ($paymentMethod == 'coingate') {
            return new RedirectResponse($response->payment_url);
        } elseif (in_array($paymentMethod, ['payfast', 'CyberSource', 'NMI', 'payu', 'Braintree', 'PowerTranz', 'SSLCommerz'])) {
            return $response;
        } else {
            /*
             * P4-F046 -- A FAILURE REDIRECT MUST BE RETURNED, NOT STRINGIFIED.
             *
             * Found by independent review of the F046 catch-narrowing, and it undercut that
             * commit's own claim. A payment service method hands back EITHER a URL string on
             * success OR a RedirectResponse carrying a refusal message. This branch passed
             * whatever it got to `new RedirectResponse(...)`, whose constructor is typed `string`
             * -- and with no `declare(strict_types=1)` in this file, a RedirectResponse is
             * COERCED by `Response::__toString()` into its ENTIRE HTTP message
             * ("HTTP/1.0 302 Found\r\n...") and installed as the `Location` header. A header
             * carrying CRLF is refused at send time, so the shopper gets a broken response and
             * NEVER the reason their payment failed.
             *
             * THIS CODEBASE ALREADY KNEW. `paymera` carries the identical guard a few lines
             * above, added after this exact shape was measured as "a 500 on an ordinary guest
             * checkout". `benefit` -- which is in none of the lists above and so lands here --
             * had none, so all five of its refusal paths were unreachable.
             *
             * THE GUARD IS ON THE TYPE, NOT THE PAYMENT METHOD, deliberately. Every gateway that
             * falls through to this branch and returns a redirect has the same defect, so testing
             * the type fixes them all at once; `$paymentMethod == 'benefit'` would fix one.
             *
             * THE SECOND REASON THIS PARAGRAPH USED TO GIVE IS NOW SPENT, and is corrected rather
             * than left to mislead: it said such a string would also turn
             * `GatewayCallbackDestinationTest` red, because that test asserted this file contains
             * no `== 'benefit'` -- a tripwire holding the ABSENCE of capture verification. GAP-138
             * / `P5-FIN-6` added the verification, so that case now REQUIRES the branch and the
             * string is no longer a signal of anything. The type guard stands on its first reason.
             */
            if ($response instanceof \Illuminate\Http\RedirectResponse) {
                return $response;
            }

            return new RedirectResponse($response);
        }
    }

    /**
     * Send password reset link
     */
    private function sendPasswordResetLink($email, $store)
    {
        try {
            $settings = Setting::where('store_id', $store->id)
                ->pluck('value', 'name')
                ->toArray();

            config([
                'mail.driver' => $settings['MAIL_DRIVER'] ?? env('MAIL_DRIVER'),
                'mail.host' => $settings['MAIL_HOST'] ?? env('MAIL_HOST'),
                'mail.port' => $settings['MAIL_PORT'] ?? env('MAIL_PORT'),
                'mail.encryption' => $settings['MAIL_ENCRYPTION'] ?? env('MAIL_ENCRYPTION'),
                'mail.username' => $settings['MAIL_USERNAME'] ?? env('MAIL_USERNAME'),
                'mail.password' => $settings['MAIL_PASSWORD'] ?? env('MAIL_PASSWORD'),
                'mail.from.address' => $settings['MAIL_FROM_ADDRESS'] ?? env('MAIL_FROM_ADDRESS'),
                'mail.from.name' => $settings['MAIL_FROM_NAME'] ?? env('MAIL_FROM_NAME'),
            ]);

            Password::sendResetLink(['email' => $email]);
        } catch (\Throwable $th) {
            // Silently handle mail errors
        }
    }

    /**
     * ASK TAP WHETHER A BENEFIT CHARGE WAS CAPTURED. GAP-138 / `P5-FIN-6`.
     *
     * THE ONLY REASON THIS IS A METHOD: `App\Package\Payment::getCharge()` is a raw `curl_init()`
     * (`app/Package/Payment.php:154`), so `Http::fake()` cannot see the call and there is nothing
     * to intercept -- the same seam gap `GatewayCallbackDestinationTest` records for the vendored
     * `new Client()`. Pulling the lookup into one overridable method gives the branch above the
     * seam the gateway client lacks, so `BenefitCaptureVerificationTest` can drive the REAL route
     * and assert on what production would have asked, with no request to api.tap.company -- for
     * which no credential exists here and which must not be probed.
     *
     * IT IS NOT A SWAPPABLE TRANSPORT, and that is the rule GAP-138's own
     * `SendsBenefitCharge::sendBenefitCharge()` set for the POST half: no property, no setter and
     * NO production container binding, so the only way to replace it is to subclass -- which is
     * what a test double does and what nothing in production does. A mutable transport on a
     * payment path would be a worse thing than the defect being fixed.
     *
     * THE BENEFIT KEY IN THE `tap_secret_key` SLOT IS CORRECT AND DELIBERATE, odd as it reads.
     * Benefit IS Tap: `processBenefit()` sends the charge to `api.tap.company/v2/charges` bearing
     * `benefit_secret_key`, and `BenefitPaymentController::call_back()` -- this repository's
     * existing Benefit verification, on the plan rail -- reads the same charge back from
     * `api.tap.company/v2/charges/{tap_id}` with the same key. `getCharge()` names its one
     * credential `tap_secret_key`; the store's Benefit key is what belongs in it.
     *
     * NOT UNIFIED WITH THE PLAN RAIL, and the difference is recorded rather than resolved:
     * `call_back()` gates on `$data->gateway->response->code == '00'` (the acquirer's code) while
     * this gates on `status === 'CAPTURED'` (Tap's own charge status), which is what the `Tap` arm
     * beside it on THIS handler uses. Keeping one handler internally consistent is the narrow
     * choice; deciding which of the two predicates every Benefit rail should share is a money-path
     * question for the owner, not a side effect of adding a missing check.
     *
     * @param  string  $chargeId  the `tap_id` the return carried, already proved a non-empty string
     * @param  mixed  $storeId  the order's own store, from the SERVER-STORED checkout state
     * @return object|false  the decoded charge, or false as `getCharge()` answers for a null id
     */
    /**
     * ONE CAPTURED BENEFIT CHARGE PAYS FOR AT MOST ONE ORDER. GAP-138 / `P5-FIN-6`, round 2.
     *
     * WHAT THE FIRST FORM OF THIS BRANCH MISSED, found by an independent review and real:
     * `status === 'CAPTURED'` asked whether a charge was captured and NOTHING asked which checkout
     * it paid for. The charge is bound to nothing -- `PaymentService::processBenefit()` sends a
     * CONSTANT reference (`"reference" => ["transaction" => "txn_01", "order" => "ord_01"]`), so
     * the charge carries no tie to a basket -- and `claimGatewayReturn()` does not close it either:
     * `gatewayTransactionReference()` yields a reference for `khalti` and `cinetpay` only, so on
     * this rail the claim keys on the CHECKOUT NONCE alone, and a new checkout mints a fresh nonce.
     * So one genuinely captured `tap_id`, kept from the shopper's own URL bar, authorised unlimited
     * further Benefit orders of any size: pay 1.00, start a second checkout with an expensive
     * basket, abandon the Tap page, and replay the return. Mitigated only by the order landing
     * `Pending`, so the damage is stock, a phantom order and an emptied basket.
     *
     * THE SAME CONTRACT `claimGatewayReturn()` ALREADY USES, deliberately, rather than a second
     * mechanism: `Cache::add()` is atomic, so the first caller to claim a key wins and every later
     * one is refused, and the key shape and TTL are copied from
     * `GuardsGatewayReturn::gatewayReturnClaimKeys()`'s own `payment` key.
     *
     * NOT FIXED BY TEACHING `gatewayTransactionReference()` ABOUT `tap_id`, which looks tidier and
     * is wider than the finding: that method is keyed on the GATEWAY (`storefront-return`), not the
     * payment type, so a `tap_id` reference there would start claiming `Tap`'s own returns too --
     * a behaviour change to a second payment type this task did not examine.
     *
     * TAKEN AFTER THE STATUS CHECK AND BEFORE ANYTHING ELSE. A charge that is not CAPTURED must not
     * burn its own id, or a shopper who completes the payment on a second attempt would be refused
     * for a charge that never paid for anything.
     *
     * THE RESIDUAL, RECORDED: the claim is taken before the order is written, so a failure LATER in
     * this handler leaves the id claimed until the TTL expires and a legitimate retry is refused.
     * `releaseGatewayReturnClaim()` is the existing mechanism for exactly that ("Give the claim
     * back, because this return did not take money after all") and wiring it in here is a second
     * change on a money path; it is reported rather than taken.
     *
     * THE AMOUNT HALF IS DELIBERATELY NOT HERE, AND THIS IS THE REASON RATHER THAN AN OMISSION.
     * The review's fix had two parts: claim the charge, and compare `$benefitCharge->amount`
     * against `GuardsGatewayReturn::serverPayableAmount($requests_data)`. The claim is unambiguous
     * and is taken. The comparison is not, and the blocker is a currency scale I cannot settle from
     * the code:
     *
     *   - `serverPayableAmount()` returns `round((float) $state['cartlist_final_price'], 2)` -- TWO
     *     decimal places.
     *   - `OrderTotalReconciler::amountsMatch()`, this repository's own comparator and the right one
     *     to use, compares at `SCALE = 4` and returns FALSE rather than rounding when a value is not
     *     exactly representable at that scale. That is deliberate in it and correct.
     *   - Benefit IS the Bahraini network, and BHD has THREE decimal places. `processBenefit()`
     *     sends the UNROUNDED `cartlist_final_price` as the charge amount, so for a 3-decimal
     *     currency the figure Tap captured and the figure `serverPayableAmount()` returns can
     *     differ in the third decimal -- and the comparator would then refuse a genuine payment.
     *
     * Whether `cartlist_final_price` ever carries three decimals, and whether Tap echoes the amount
     * at the currency's own scale, are facts about data and a provider's behaviour that are not in
     * this repository. Guessing either way moves money: too loose and the binding is theatre, too
     * tight and real Bahraini payments are refused. So it is reported, not implemented. Settling it
     * needs one fact -- the stored `cartlist_final_price` for a BHD store -- and then it is a
     * three-line addition here.
     *
     * The currency itself is likewise not compared, for the same reason: `processBenefit()` sends
     * the store's `CURRENCY_NAME` setting, so a store that edited that setting between initiation
     * and return would have a legitimate payment refused by a naive equality.
     *
     * @return bool true when this request now owns the charge, false when something already did
     */
    protected function claimBenefitCharge(string $chargeId, $storeId): bool
    {
        $key = 'gateway-return-claim:payment:benefit:'
            . (empty($storeId) ? 'no-store' : $storeId)
            . ':' . sha1($chargeId);

        return \Illuminate\Support\Facades\Cache::add($key, 'storefront-return', 172800);
    }

    protected function benefitChargeStatus($chargeId, $storeId)
    {
        $benefit_secret_key = \App\Models\Utility::GetValueByName('benefit_secret_key', $storeId);
        $BenefitPay = new \App\Package\Payment(['tap_secret_key' => $benefit_secret_key]);

        return $BenefitPay->getCharge($chargeId);
    }

    /**
     * ASK TAP WHETHER A STOREFRONT CHARGE SETTLED. One overridable method, and NOT a swappable
     * transport — `GAP-1182`.
     *
     * THE ONLY REASON THIS IS A METHOD is the one `benefitChargeStatus()` above was extracted for
     * and the one `TapPaymnetController::createTapCharge()` states at length:
     * `App\Package\Payment::getCharge()` wraps a raw `curl_init()` on an object constructed with
     * `new` inside the handler, so `Http::fake()` cannot see it and there is nothing to intercept.
     * Without a seam the Tap arm's predicate is unreachable from any test, and a case that tried
     * would be measuring the absent network instead — which is exactly how twelve cases in
     * `PlanActivationReplayGuardTest` once passed against unguarded code.
     *
     * IT IS NOT A SWAPPABLE TRANSPORT, which is `GAP-138`'s rule for its sibling: **no property, no
     * setter and NO production container binding**, so the only way to replace it is to subclass —
     * what a test double does and what nothing in production does. A mutable transport on a money
     * path would be a worse thing than the defect being fixed.
     *
     * THE KEY IS THE STORE'S, not the platform's. `PaymentService::processTap()` reads
     * `Utility::GetValueByName('tap_secret_key', $store->id)` to CREATE the charge, so the lookup
     * has to use the same store's key or it would ask the wrong Tap account about an id it has
     * never seen — which answers "not found", i.e. a refusal of a real payment.
     */
    protected function tapChargeStatus($chargeId, $storeId)
    {
        $tap_secret_key = \App\Models\Utility::GetValueByName('tap_secret_key', $storeId);
        $TapPay = new \App\Package\Payment(['tap_secret_key' => $tap_secret_key]);

        return $TapPay->getCharge($chargeId);
    }

    /**
     * TAKE PAYPAL'S CAPTURE FOR A STOREFRONT ORDER — `GAP-483`. SANDBOX ONLY, BY CONSTRUCTION.
     * =============================================================================================
     *
     * The only outbound call on the storefront PayPal leg, and the only method in this class that
     * can open a socket to PayPal. The DECISION about whether it may be called, and the READING of
     * whatever it returns, are both in `App\Support\Payments\PayPalOrderCapture` — see that class
     * for the defect, the owner's ruling and the mode gate.
     *
     * ## IT CANNOT REACH THE LIVE HOST, AND THAT IS STRUCTURAL RATHER THAN A SECOND GUARD
     *
     * `GuardsGatewayReturn::recordProviderCaptureReference()` records this project's rule that
     * *"two guards that make each other untestable are not twice as safe"* — a duplicate of the
     * arm's mode gate written here would be invisible to every test, because a test double replaces
     * this whole method. So there is no duplicate gate. Instead this method has **no live branch at
     * all**: it sets only `paypal.sandbox.*` and pins `paypal.mode` to
     * {@see PayPalOrderCapture::SANDBOX} as a literal.
     *
     * **MEASURED IN THE INSTALLED SDK, because this is the fact the design rests on.**
     * `Srmklive\PayPal\Services\PayPal::setOptions()` is
     * `$this->config['api_url'] = $this->mode === 'sandbox' ? 'https://api-m.sandbox.paypal.com' :
     * 'https://api-m.paypal.com'`, and `PayPalRequest::setValidApiEnvironment()` is
     * `$this->mode = ! in_array($mode, ['sandbox', 'live']) ? 'live' : $mode` with
     * `setApiEnvironment()` defaulting to `'live'` for an EMPTY mode. **So passing the store's raw
     * `paypal_mode` setting through would send an unset or misspelt mode to the LIVE host** — the
     * opposite of the owner's ruling, reached by doing nothing wrong. Pinning the literal is what
     * removes that path, and a source-level assertion in
     * `PaypalStorefrontCaptureTest::test_the_capture_seam_can_only_ever_address_the_sandbox_host()`
     * is what keeps it removed, since a double hides it from every behavioural case.
     *
     * ## IT IS NOT A SWAPPABLE TRANSPORT
     *
     * `GAP-1182`'s rule for its Tap sibling, for the same reason: **no property, no setter and NO
     * production container binding**, so the only way to replace it is to subclass — what a test
     * double does and what nothing in production does. A mutable transport on a money path would be
     * a worse thing than the defect being fixed. It exists as a method at all because
     * `srmklive/paypal` talks through **Guzzle**, which calls `\curl_exec($easy->handle)` **fully
     * qualified**, so `tests/Support/Security/outbound-curl-shims.php` cannot shadow it and a test
     * that constructed the real client would really reach PayPal from this container
     * (`CLAUDE.md` §3; `NoTestReachesALivePaymentHostTest` names that as the biggest gap it has).
     *
     * ## THE CREDENTIALS ARE THE ROUTE'S STORE'S
     *
     * `GAP-443`, the correction already made to the two Tap-backed arms above: `processPayPal()`
     * CREATES the order with `getStore($request->slug)`'s keys, so a capture asking a DIFFERENT
     * PayPal account about that order id would be told it does not exist — i.e. a genuine payment
     * refused. The caller passes `$store->id` from this handler's own `getStore($slug)`.
     *
     * @param  string  $paypalOrderId  PayPal's own order id, as its return URL supplies it
     * @param  mixed  $storeId  the store whose credentials created the order
     * @return mixed the decoded answer, as `srmklive` returns it
     */
    protected function capturePaypalOrder(string $paypalOrderId, $storeId)
    {
        config([
            'paypal.sandbox.client_id' => (string) \App\Models\Utility::GetValueByName('paypal_client_id', $storeId),
            'paypal.sandbox.client_secret' => (string) \App\Models\Utility::GetValueByName('paypal_secret_key', $storeId),
            'paypal.mode' => \App\Support\Payments\PayPalOrderCapture::SANDBOX,
        ]);

        $provider = new \Srmklive\PayPal\Services\PayPal;
        $provider->setApiCredentials(config('paypal'));
        $provider->getAccessToken();

        return $provider->capturePaymentOrder($paypalOrderId);
    }

    /**
     * TAKE THE CAPTURE, READ IT, AND RECORD THE VERDICT — `GAP-483`.
     * =============================================================================================
     *
     * The three steps that follow a permitted capture: ask PayPal (through the seam above, the only
     * method here that can open a socket), read the answer with
     * `PayPalOrderCapture::interpret()`, and hand the RESULT to the verifier rather than branching
     * on it here, which is what all five pre-existing `recordVerification()` call sites do. A
     * refused or unverifiable capture leaves an operator-visible row through
     * `PlatformIntegrationFailureLog` (`OPS-001`) and writes nothing to the session; a verified one
     * authorises exactly one order write.
     *
     * ## WHY THIS IS A MEMBER OF ITS OWN AND NOT SIX LINES INSIDE THE ARM
     *
     * Not style. `PHASE-04-P5-01-GATEWAY-CLASSIFICATION.md`'s *own check on the order return*
     * column says of three rows — `phonepe`, `tap` and `toyyibpay` — that
     * `PaymentController::getProductStatus()` asks their provider something **and records
     * nothing**, and `GatewayClassificationInventoryTest::test_every_cited_own_check_is_in_that
     * _member_and_records_nothing()` measures that by asserting the cited member contains no
     * `recordVerification(` **anywhere in it**. Writing this call inside `getProductStatus()` made
     * those three statements false about a method whose paypal arm is nothing to do with them —
     * three red tests, measured, and the document would otherwise have had to weaken a whole-member
     * assertion into a narrower one to accommodate an unrelated arm. Keeping the recording in its
     * own member leaves that control exactly as strong as it was and gives this row a precise
     * *what decides it* citation.
     *
     * ## THE THROW IS CAUGHT HERE AND THE CLASS, NOT THE MESSAGE, IS REPORTED
     *
     * `J63` / `GAP-1191`: `srmklive`'s `PayPalApiException` carries PayPal's whole error body, which
     * on this rail can hold the payer's name and e-mail. The two Tap-backed arms record the
     * identical correction for the identical reason.
     *
     * @param  string  $paypalOrderId  PayPal's own order id, as its return URL supplies it
     * @param  mixed  $storeId  the store whose credentials created the order
     * @param  array  $requests_data  the SERVER's stored checkout state, never request input
     * @return array{captured: bool, reason: string|null, capture_id: string|null}
     */
    protected function paypalCaptureOutcome(string $paypalOrderId, $storeId, array $requests_data): array
    {
        try {
            $answer = $this->capturePaypalOrder($paypalOrderId, $storeId);

            $verdict = \App\Support\Payments\PayPalOrderCapture::interpret(
                $answer,
                $this->serverPayableAmount($requests_data)
            );

            $this->paymentVerifier()->recordVerification(
                'paypal',
                $verdict,
                $this->serverPayableAmount($requests_data),
                $this->checkoutNonceOf($requests_data)
            );

            if (! $verdict->isVerified()) {
                return ['captured' => false, 'reason' => $verdict->reason, 'capture_id' => null];
            }

            return [
                'captured' => true,
                'reason' => null,
                'capture_id' => \App\Support\Payments\PayPalOrderCapture::captureIdOf($answer),
            ];
        } catch (\Throwable $th) {
            return [
                'captured' => false,
                'reason' => 'paypal_capture_call_failed: ' . get_class($th),
                'capture_id' => null,
            ];
        }
    }

    public function getProductStatus(Request $request, $slug)
    {
        /*
         * P01-COMMERCE-SEC-01. THE CHECKOUT STATE IS THE SERVER'S, OR THERE IS NO ORDER.
         *
         * This is the GENERIC storefront payment return -- route('store.payment.status'), the
         * handler the PayU return redirects into, and the writer for every provider whose
         * initiation ends at this URL. It had the same `$request->all()` fallback the six gateway
         * controllers had (`if ($requests_data == null) { $requests_data = $request->all(); }`,
         * removed below), so a caller who sent no session cookie supplied the cart, the prices,
         * the shipping, the coupon, the STORE the order is written to and the CUSTOMER it is
         * written for. See App\Http\Controllers\Concerns\GuardsGatewayReturn.
         */
        $requests_data = $this->storedCheckoutState($request, 'storefront-return');

        if ($requests_data === null) {
            return $this->gatewayReturnRefusal();
        }

        /*
         * P4-F044 -- THE SHOPPER PRESSED CANCEL. THE MARKER IS FINALLY READ.
         * =========================================================================================
         *
         * Stripe, Sofort and Paymera all send the shopper back to THIS url whether they paid or
         * cancelled, and the cancel leg carries `&return_type=cancel&payment_processor=<x>`. That
         * marker was written in ELEVEN places in this codebase and read in ZERO -- the only reader
         * anywhere was in the vendored Campaigns module, on a different surface. So a shopper who
         * pressed Back on the hosted gateway page arrived here with their stored checkout state
         * intact and this handler wrote the order.
         *
         * THE MONEY HALF WAS ALREADY SAFE and is not what this closes: none of these providers is
         * in `OFFLINE_PAYMENT_TYPES` and no verification record exists on a cancel, so
         * `resolveOrderPaymentStatus()` returns Pending and no wallet is credited. What the
         * shopper and the merchant actually lost was everything else -- a phantom Pending order, a
         * stock decrement with nothing to claim it and no compensation on this path, an emptied
         * cart, and a consumed 48-hour gateway-return claim that then refuses the genuine retry.
         *
         * REFUSED ON THE MARKER, NEVER ON ITS ABSENCE. A return carrying no marker at all is
         * PayPal's success leg and several other providers'; refusing that would contradict the
         * recorded decision that an unverified return still writes a Pending order so a shopper
         * who may have been charged has a reconciliation path. That is why PayPal's and Sofort's
         * `cancel_url` had to be given the marker in `PaymentService` rather than this reader
         * being made stricter -- PayPal's two URLs were byte-identical, so there was nothing here
         * to read.
         *
         * PLACED ABOVE EVERYTHING: above the claim, above the cart read, above the stock loop and
         * above the order write. A cancellation must consume nothing, which is the whole of the
         * finding -- the shopper has to be able to go straight back and pay.
         *
         * THE STATE IS LEFT IN THE SESSION on purpose, for the same reason: the shopper's next
         * attempt reuses it rather than starting from nothing.
         */
        if (strtolower(trim((string) $request->query('return_type'))) === 'cancel') {
            \Illuminate\Support\Facades\Log::info('Storefront gateway return: the shopper cancelled at the gateway; no order was written', [
                'slug' => $slug,
                'payment_type' => $requests_data['payment_type'] ?? null,
                'payment_processor' => $request->query('payment_processor'),
            ]);

            /*
             * `P4-F144` — THE SLUG COMES FROM THE STORED STATE, NOT FROM THE ROUTE.
             *
             * `processAamarPay()` passes `Crypt::encrypt([...])` as this route's `{slug}` segment
             * on both of its not-paid legs, so `$slug` here is a 256-character blob that resolves
             * to no store. Redirecting to `route('checkout', $slug)` therefore told the shopper
             * their basket had been kept and then sent them to a checkout URL for a store that
             * does not exist -- the sentence right, the door it pointed at dead. Measured and
             * recorded as `P4-F144`, and driven by
             * `GatewayCancelReturnWritesNoOrderTest::test_a_cancelled_shopper_lands_on_their_own_
             * stores_checkout_even_on_the_blob_leg()`.
             *
             * THE CORRECT VALUE WAS ALREADY IN HAND AND IS THE ONE THIS CODEBASE'S RULE ASKS FOR.
             * `$requests_data` is the SERVER-STORED checkout state, written before the shopper
             * left for the gateway; `$slug` is a URL segment, i.e. request input. CLAUDE.md's
             * standing rule is to derive the target from the stored side and never from request
             * input, so this is not a patch for one provider -- it is the rule this leg was
             * breaking. For every other provider the two are the SAME STRING, which the same case
             * asserts as its negative control, so no other gateway's cancel lands anywhere new.
             *
             * THE ROUTE SEGMENT IS KEPT AS THE FALLBACK rather than an empty string: a state with
             * no `slug` would otherwise send the shopper to the platform-level checkout, and the
             * old behaviour is the better answer for a shape nothing here has measured.
             */
            $storedSlug = (string) ($requests_data['slug'] ?? '');

            return redirect()->route('checkout', $storedSlug !== '' ? $storedSlug : $slug)
                ->with('error', __('Your payment was cancelled. Your basket has been kept, so you can try again.'));
        }

        $store = getStore($slug);
        $admin_payment_setting = getAdminAllSetting($store->created_by, $store->id);
        
        if ($requests_data['payment_type'] == 'PhonePe') {
            $phonepe = new \App\Libraries\PhonePe\PhonePe(
                $admin_payment_setting['phonepe_client_id'] ?? '',
                $admin_payment_setting['phonepe_client_secret'] ?? '',
                $admin_payment_setting['phonepe_mode'] ?? 'sandbox'
            );
            
            // Check payment status using order_id from session
            if (isset($requests_data['order_id'])) {
                $paymentStatus = $phonepe->checkStatus($requests_data['order_id']);
                if (isset($paymentStatus['success']) && $paymentStatus['success'] === false) {
                    return redirect()->route('checkout', $slug)->with('error', __('Payment failed. Please try again.'));
                }
                
                if (isset($paymentStatus['data']['state']) && $paymentStatus['data']['state'] !== 'COMPLETED') {
                    return redirect()->route('checkout', $slug)->with('error', __('Payment was not completed. Please try again.'));
                }

                if (isset($paymentStatus['state']) && $paymentStatus['state'] !== 'COMPLETED') {
                    return redirect()->route('checkout', $slug)->with('error', __('Payment was not completed. Please try again.'));
                }
            } else {
                return redirect()->route('checkout', $slug)->with('error', __('Order ID not found. Please try again.'));
            }
        }
        if($requests_data['payment_type'] == 'toyyibpay')
        {
            if ($request->status_id == 3)
            {
                return redirect()->route('checkout', $slug)->with('error', __('Your Transaction is fail please try again.'));
            }else if ($request->status_id == 2)
            {  
                return redirect()->route('checkout', $slug)->with('success', __('Your transaction on pending'));
            }
        }

        /*
         * THE FOURTH TAP-BACKED RAIL, AND IT HAD THE `GAP-440` SHAPE — `GAP-1182`, `J4`.
         * =========================================================================================
         *
         * `App\Support\Payments\TapChargeCapture` calls itself *"THE ONE CAPTURE PREDICATE FOR EVERY
         * TAP-BACKED RAIL"* and its docblock said *"Three rails in this application ask Tap whether
         * a charge settled"*. **This arm is the fourth**, reading the same
         * `GET api.tap.company/v2/charges/{id}` endpoint as the three in that table, and it was not
         * in it. Found by independent review; no census could see it, because every instrument
         * pointed at this file was pointed at the `benefit` arm below. The table now has four rows.
         *
         * WHAT STOOD HERE, and the `benefit` block below already described it in writing:
         *
         *   > *"`Tap`'s reads `if (isset($request->tap_id))`: no id, no lookup, order written.
         *   > Copying that would leave a verification any shopper defeats by deleting one query
         *   > parameter from their own return URL -- which is not a weaker control, it is none."*
         *
         * It then recorded that Tap's arm was *"deliberately NOT changed here"*, because that task
         * was a storefront one. Nobody applied it. **MEASURED on the shipped arm: a Tap return with
         * no `tap_id` wrote 1 order**, spent the single-use checkout claim and decremented stock,
         * with the payment left `Pending` only because nothing in `app/` calls
         * `recordVerification('Tap', ...)` — a latent half, not a safety.
         *
         * NOTHING LEGITIMATE IS REFUSED BY THE NEW LEG. `PaymentService::processTap()` sets the
         * charge's redirect to `route('store.payment.status', $slug)`, which carries no `tap_id` of
         * its own, so Tap is the only thing that can add one: **a return without one did not come
         * from Tap.** This arm could only ever refuse before and can only ever refuse now — it
         * enables no payment method, writes no amount and touches no total.
         *
         * `is_string()` AND NOT `isset()`, because `?tap_id[]=x` satisfies `isset` and an array
         * reaching a string parameter is a TypeError, i.e. a 500 on a money path instead of a
         * refusal. The same correction the `benefit` arm states, from the same reading.
         *
         * DEFAULT-DENY off a local that starts false, and `TapChargeCapture::isCaptured()` instead
         * of `$tapPayStatus->status != "CAPTURED"`: that spelling read a property with no
         * `is_object` (so `false` — `getCharge()`'s answer for a null id — raised instead of
         * refusing) and compared loosely, which is a hazard the moment a provider answers a
         * non-string. `\Throwable` and not `\Exception`, because an `ErrorException` promoted from a
         * warning is an `Exception` but a `TypeError` is not.
         *
         * PLACED ABOVE `claimGatewayReturn()`, which is where the `benefit` arm sits and for the
         * reason its own comment gives: the finality checks must run before the single-use claim, so
         * a payment that is not finished leaves the stored state intact and the shopper can come
         * back. `TapStorefrontCaptureVerificationTest` drives that as its own case.
         *
         * THE REFUSAL SENTENCE IS UNCHANGED — already translated in both language files — and it is
         * a 302 to checkout, never a 401, which the shipped Flutter app force-logs-out on. The log
         * line carries the provider's own state name and the charge id and nothing else: `J63`'s
         * sibling rule, no credential, no provider payload, no payment instrument.
         */
        if ($requests_data['payment_type'] == 'Tap') {
            $tapCaptured = false;
            $tapRefusal = 'the charge was not established';
            $tapChargeId = null;
            $tapStatus = null;

            try {
                $tapChargeId = $request->tap_id;

                if (! is_string($tapChargeId) || $tapChargeId === '') {
                    $tapRefusal = 'the return carried no usable charge id';
                } else {
                    /*
                     * THE STORE WHOSE TAP KEY VERIFIES THE CHARGE IS THE ROUTE'S, NOT THE POSTED
                     * BODY'S -- `GAP-443`, and it is an alignment rather than a tightening.
                     *
                     * `PaymentService::processTap()` CREATES the charge with
                     * `GetValueByName('tap_secret_key', getStore($request->slug)->id)` -- the SLUG's
                     * store. This arm verified it with `$requests_data['store_id']`, which is the
                     * posted body out of the stored checkout state. They agree in the normal flow,
                     * and when they do not the verification reads a DIFFERENT store's key, the
                     * lookup fails, and a GENUINE capture is refused: fail-closed, so a lost sale
                     * rather than an admission, which is why this is a correctness item and not a
                     * security one.
                     *
                     * `$store` is `getStore($slug)` from this method's own head, already resolved
                     * above and previously unused here -- and it is what the rest of the method
                     * already uses: the order's `store_id`, the coupon predicate and the settings
                     * read are all `$store->id`. So this removes the one divergence rather than
                     * introducing one. The `benefit` arm below had the identical source and moves
                     * with it; it was a copied precedent, not a regression.
                     */
                    $tapCharge = $this->tapChargeStatus($tapChargeId, $store->id ?? null);
                    $tapStatus = \App\Support\Payments\TapChargeCapture::statusOf($tapCharge);

                    if ($tapStatus === null) {
                        $tapRefusal = 'the provider returned no charge status';
                    } elseif (! \App\Support\Payments\TapChargeCapture::isCapturedStatus($tapStatus)) {
                        $tapRefusal = 'the charge is not CAPTURED';
                    } else {
                        $tapCaptured = true;
                    }
                }
            } catch (\Throwable $th) {
                $tapCaptured = false;
                /*
                 * THE EXCEPTION'S CLASS, NOT ITS MESSAGE — `J63`, and `GAP-1191`.
                 *
                 * `App\Package\Payment::getCharge()`'s last throw is
                 * `new \Exception("Error : ".$response." ")` — **the whole raw Tap response body**,
                 * which carries the shopper's name, e-mail, phone and the charge's card metadata.
                 * `J63`: *"Never expose credentials, sensitive provider payloads or customer
                 * payment data."* `PlatformIntegrationFailureLog` already settles the shape for
                 * this repository — it records the gateway and the exception CLASS and carries no
                 * message, *"because a provider's message is provider payload"*.
                 *
                 * The class still separates the three causes an operator needs apart (a cURL
                 * failure, an `errors[]` body, an unexpected shape all raise, and the charge id is
                 * logged beside this), which is what the `reason` field is for. Found by reviewing
                 * this lane's own change; the identical line on the `benefit` arm below was
                 * pre-existing and is corrected with it rather than left as the model for the next
                 * copy.
                 */
                $tapRefusal = 'the charge lookup failed: ' . get_class($th);
            }

            if (! $tapCaptured) {
                \Log::warning('Tap storefront return refused: the capture was not established', [
                    'reason' => $tapRefusal,
                    'charge_id' => is_string($tapChargeId) ? $tapChargeId : null,
                    'charge_status' => $tapStatus,
                    'store_id' => $requests_data['store_id'] ?? null,
                ]);

                return redirect()->route('checkout', $slug)->with('error', __('Your Transaction is fail please try again.'));
            }
        }

        /*
         * GAP-138 / `P5-FIN-6` -- BENEFIT CAPTURE VERIFICATION ON THE RETURN URL.
         * =========================================================================================
         *
         * WHAT THIS IS AND IS NOT, narrowed twice by independent review because both earlier
         * headings claimed more than the code does:
         *
         *   NOT "the settlement half, now taken". Only REFUSAL is established. A PASSING check does
         *   not make an order Paid -- see the disposition note below -- so this changes when an
         *   order is REFUSED, not when a payment is ACCEPTED.
         *
         *   NOT "a Benefit checkout is verified". This guards ONE route: the Benefit return URL.
         *   The same `request_data` state is read by two other anonymous routes that write the order
         *   with no `payment_type` gate at all -- `PaiementProPaymentController::getProductStatus`,
         *   whose own docblock says "The order is still always written", and `CinetPayController`,
         *   whose only gate is `if ($request->responsecode == 0)` where `null == 0` is TRUE in
         *   PHP 8. So a Benefit checkout can still be completed through a sibling return. That is
         *   PRE-EXISTING in those controllers, is registered as its own row, and is deliberately
         *   NOT widened into here.
         *
         * THE DISPOSITION QUESTION, ANSWERED FROM THE CODE because four documents still call this
         * work "NOT started" and `docs/finance/P4-F046-...md:119` records "whether the storefront
         * return should gain a benefit capture check at all" as an open owner decision.
         *
         * A passing check CANNOT produce a Paid order today -- but NOT for the reason one would
         * reach for. `PaymentVerificationService::resolveOrderPaymentStatus()` branches in this
         * order: COD -> Pending; in `OFFLINE_PAYMENT_TYPES` -> Paid (`benefit` is absent); the
         * verification record is null -> Pending; nonce mismatch -> Pending; the record's type does
         * not match -> Pending; **NOT in `ENFORCED_PAYMENT_TYPES` -> PAID, with no amount
         * comparison**. `benefit` is absent from that list too, so that last branch would return
         * **Paid**. "Absent from both constants" therefore argues the WRONG way.
         *
         * What actually forces Pending is that `benefit` can never reach that branch: it needs a
         * verification record whose `payment_type` is exactly `'benefit'`, every
         * `recordVerification()` call site in `app/` passes a hardcoded lowercase literal, none
         * takes a variable, and NO SITE PASSES `'benefit'`. So `consumeVerification()` answers null
         * here and the order is Pending.
         *
         * THE COUNT THAT USED TO BE RESTATED HERE IS GONE RATHER THAN UPDATED. It read FIVE and
         * listed the literals; `GAP-483`'s `paypal` arm added a sixth on 2026-12-14 and this copy
         * was one of three that went stale while the asserted census moved correctly.
         * `GatewayClassificationInventoryTest` pins the set and the total over comment-stripped
         * source in both directions. What THIS argument needs is the ABSENCE of `'benefit'` and of
         * a variable, which is a property rather than a figure -- and the property is the half that
         * survived the sixth site unchanged.
         *
         * AND THAT IS FRAGILE IN A NAMED WAY. Adding `recordVerification('benefit', ...)` -- the
         * natural next step for this very feature -- would land `benefit` on the "not enforced ->
         * Paid" branch and make the order PAID WITHOUT COMPARING THE AMOUNT. Anyone taking that
         * step must add `'benefit'` to `ENFORCED_PAYMENT_TYPES` in the same change.
         *
         * THAT IS NO LONGER HYPOTHETICAL AND THE WORKED EXAMPLE IS IN THIS FILE. `GAP-483`'s
         * `paypal` arm is exactly this step for another type: `paypalCaptureOutcome()` records a
         * verification, and the SAME change added `'paypal'` to `ENFORCED_PAYMENT_TYPES` -- which
         * is why a captured sandbox PayPal order has its AMOUNT compared rather than being trusted
         * into Paid. Copy that pairing, not just the record call.
         *
         * MEASURED BEFORE THIS BLOCK EXISTED: the arm above was the ONLY charge lookup in this
         * method, and it is gated on `'Tap'`. A storefront Benefit payment reaches this same handler
         * -- `PaymentService::processBenefit()` sets `"redirect" => ["url" => route(
         * 'store.payment.status', $slug)]` -- with `payment_type` `'benefit'`, matched nothing here,
         * and fell straight through to `claimGatewayReturn()` and the order write. Settlement rested
         * entirely on the shopper's browser reaching a URL the shopper controls, and the only
         * evidence of payment it carries, `tap_id`, was read by nothing on this rail.
         * `GatewayCallbackDestinationTest` held that absence as a deliberate tripwire; it now
         * requires this branch instead.
         *
         * THIS CAN ONLY REFUSE. It adds no arm to `PaymentService`, enables no payment method and
         * touches no amount, total or charge -- which matters because the three VENDORED Benefit
         * rails post `'Benefit'`, match no `case` and fall to a 422, and GAP-138 refused to
         * intercept them precisely because doing so would have CREATED a live charge where the
         * product errors today. The storefront rail is different and was measured: `$paymentMethod`
         * is `$request->payment_type` validated against `getValidPaymentTypes()`, whose entry is the
         * lower-case `'benefit'` -- the spelling `PaymentService:418`'s `case 'benefit':` matches --
         * so this rail is live, and a shopper who really paid still gets their order below.
         *
         * PLACED HERE, BESIDE THE `Tap` ARM AND ABOVE `claimGatewayReturn()`, for the reason that
         * block's own comment gives: the finality checks must run before the single-use claim, so a
         * payment that is not finished leaves the stored state intact and the shopper can come back.
         *
         * NO CHARGE ID IS A REFUSAL, AND THAT IS THE ONE PLACE THIS DIFFERS FROM THE ARM ABOVE.
         * `Tap`'s reads `if (isset($request->tap_id))`: no id, no lookup, order written. Copying
         * that would leave a verification any shopper defeats by deleting one query parameter from
         * their own return URL -- which is not a weaker control, it is none. A Benefit return with
         * no charge id did not come from Tap. `Tap`'s arm is deliberately NOT changed here: it is a
         * second gateway on a different row, and altering settlement for payments this task did not
         * examine is exactly the widening a money-path change must not do.
         *
         * `is_string()` AND NOT `isset()`, because `?tap_id[]=x` satisfies `isset` and is the shape
         * `GuardsPlanActivation:309` records on the sibling Benefit rail -- an array reaching a
         * string parameter is a TypeError, i.e. a 500 on a money path instead of a refusal.
         *
         * DEFAULT-DENY, read off a local that starts false: a throw from the lookup (a curl error,
         * or Tap answering 200 with an `errors[]` body -- both raise from
         * `App\Package\Payment::getCharge()`), a `false` return (its answer for a null id), and a
         * body with no `status` all leave `$benefitCaptured` false. The shopper is told the same
         * sentence the `Tap` arm tells them, which is already translated in both language files, and
         * it is a 302 to checkout -- never a 401, which the shipped Flutter app force-logs-out on.
         *
         * THE `is_object`/`isset` PAIR IS DEFENCE AND NOT A DECISION, AND A SURVIVING MUTANT SAYS SO.
         * Deleting both -- leaving a bare `$benefitCharge->status === 'CAPTURED'` -- was mutated and
         * SURVIVED every case in `BenefitCaptureVerificationTest`. That is reported rather than
         * papered over with a weaker mutation, because the reason is that the two forms cannot
         * disagree: on a `false` or a status-less body the bare form reads a property on a non-object,
         * which is a PHP 8 warning that `HandleExceptions` turns into an `ErrorException` and the
         * `catch` below converts to the same refusal -- and where warnings are not converted it
         * yields null, which is also not `'CAPTURED'`. Every input refuses either way, so no test can
         * tell them apart. The pair is kept because depending on a warning-to-exception conversion
         * for a money-path decision is a worse thing to rely on than two cheap predicates, not
         * because it changes an answer.
         */
        if ($requests_data['payment_type'] == 'benefit') {
            $benefitCaptured = false;
            $benefitRefusal = 'the charge was not established';
            $benefitChargeId = null;
            $benefitStatus = null;

            try {
                $benefitChargeId = $request->tap_id;

                if (! is_string($benefitChargeId) || $benefitChargeId === '') {
                    $benefitRefusal = 'the return carried no usable charge id';
                } else {
                    /* The route's store, not the posted body's -- see the Tap arm above
                       (`GAP-443`). `claimBenefitCharge()` below takes the same id, so the claim and
                       the verification cannot come to rest on two different stores. */
                    $benefitCharge = $this->benefitChargeStatus(
                        $benefitChargeId,
                        $store->id ?? null
                    );

                    if (! is_object($benefitCharge) || ! isset($benefitCharge->status)) {
                        $benefitRefusal = 'the provider returned no charge status';
                    } else {
                        $benefitStatus = (string) $benefitCharge->status;

                        if (! \App\Support\Payments\TapChargeCapture::isCapturedStatus($benefitStatus)) {
                            $benefitRefusal = 'the charge is not CAPTURED';
                        } elseif (! $this->claimBenefitCharge($benefitChargeId, $store->id ?? null)) {
                            $benefitRefusal = 'this charge has already paid for an order';
                        } else {
                            $benefitCaptured = true;
                        }
                    }
                }
            } catch (\Throwable $th) {
                $benefitCaptured = false;
                /* The CLASS and not the message — `J63`, `GAP-1191`. `getCharge()`'s last throw
                   carries the whole raw Tap response body (shopper name, e-mail, phone, card
                   metadata); see the identical note on the `Tap` arm above. Pre-existing, and
                   corrected here rather than left as the model the next rail copies. */
                $benefitRefusal = 'the charge lookup failed: ' . get_class($th);
            }

            if (! $benefitCaptured) {
                /*
                 * THE REFUSAL IS RECORDED, which the first form of this branch did not do. An
                 * independent review named it: a curl error and a declined charge were
                 * indistinguishable, so a shopper whose charge really WAS captured could be
                 * refused and nothing anywhere would say so. Every sibling refusal in this method
                 * logs; this one now does too, with the one piece of evidence that lets a human
                 * reconcile it against the provider.
                 */
                \Log::warning('Benefit return refused: the capture was not established', [
                    'reason' => $benefitRefusal,
                    'charge_id' => is_string($benefitChargeId) ? $benefitChargeId : null,
                    'charge_status' => $benefitStatus,
                    'store_id' => $requests_data['store_id'] ?? null,
                ]);

                return redirect()->route('checkout', $slug)->with('error', __('Your Transaction is fail please try again.'));
            }
        }

        /*
         * `GAP-483` — THE STOREFRONT PAYPAL LEG TAKES ITS CAPTURE. SANDBOX ONLY.
         * =========================================================================================
         *
         * **THE DEFECT: THE SHOPPER WAS NEVER CHARGED.** `PaymentService::processPayPal()` creates a
         * PayPal order with `intent: CAPTURE` and hands the shopper the `approve` link; Orders v2
         * `intent: CAPTURE` says what an order is FOR, and `POST /v2/checkout/orders/{id}/capture`
         * is the only call that moves the money. Until this arm the capture occurred **once in the
         * whole of `app/`** — `PaypalPaymentController::planGetPaymentStatus()`, the SaaS *plan*
         * path — and this handler, which is where every storefront PayPal return lands, held no
         * `paypal` arm at all. Revenue loss, not over-charge.
         *
         * **WHY NOTHING EVER REPORTED IT, which is the part worth carrying:** every control on the
         * path was working as designed. `PaymentVerificationService` held no `paypal` arm, so the
         * order fell to `STATUS_PENDING` — the owner's no-unverified-`Paid` default — and nothing
         * false was recorded anywhere. No wallet credited, no `Paid` row, no failing test. A
         * merchant saw a Pending order, a shopper saw a finished checkout, and PayPal held an
         * approved order that expired.
         *
         * ## THE OWNER'S RULING IS THE GATE
         *
         *   > *"Complete PayPal capture safely in sandbox; keep unverified production payment
         *   > functionality disabled."*
         *
         * So the capture runs when, and only when, the store's own `paypal_mode` setting is
         * `sandbox`. **THE MODE IS READ SERVER-SIDE AND A CALLER CANNOT INFLUENCE IT**: it comes
         * from `Utility::GetValueByName('paypal_mode', $store->id)` — the merchant's `settings` row
         * for the store THE ROUTE resolved (`$store` is this method's own `getStore($slug)`) — and
         * nothing in the body or the query string is consulted. `CLAUDE.md` §1 records four
         * separate defects produced by a predicate built from caller-supplied input; a mode flag a
         * shopper could flip would be the most expensive of them. The store id is required to be
         * non-empty before the read, so the `getCurrentStore()` fallback inside `GetValueByName()`
         * — which answers for whichever merchant happens to hold a `web` session — can never
         * decide this.
         *
         * **EVERY OTHER MODE REFUSES, AND NAMES ITS CAUSE.** The safe set is enumerated rather than
         * the dangerous one (`CLAUDE.md` §3), so `live`, `production`, a misspelling and an ABSENT
         * setting all refuse. That is not timidity about the edge of the feature: a capture outside
         * sandbox charges a real shopper real money, which `CLAUDE.md` §2 reserves to the owner.
         *
         * ## PLACED HERE, ABOVE `claimGatewayReturn()`, AND PAYPAL IS ITS OWN REPLAY GUARD
         *
         * Beside the `Tap` and `benefit` arms and for their stated reason: the finality checks must
         * run before the single-use claim, so a return that takes no money leaves the stored state
         * intact and the shopper can come back. That does mean the capture itself is attempted
         * above the claim, and two OVERLAPPING returns could therefore both reach it — **which
         * PayPal settles rather than this handler**: a second capture of one order is answered
         * `ORDER_ALREADY_CAPTURED`, which `PayPalOrderCapture::interpret()` REJECTS with its own
         * cause, so the second return writes nothing and the operator reading that cause is told the
         * shopper HAS paid and to find the first order. One capture can never pay for two orders.
         *
         * ## WHAT A SUCCESS DOES, AND WHY `paypal` IS NOW AMOUNT-ENFORCED
         *
         * A verified capture is recorded through `recordVerification('paypal', …)`, bound to this
         * checkout's nonce, so the order below is written `Paid` instead of `Pending`. The
         * `benefit` arm's own docblock states the rule that makes that safe and demands it in the
         * same change: a type absent from `ENFORCED_PAYMENT_TYPES` reaches
         * `resolveOrderPaymentStatus()`'s *"not enforced -> Paid"* branch **with no amount
         * comparison**. `'paypal'` is therefore enrolled in that constant in this same change, so
         * the captured amount must equal the order total or the order stays Pending. Enrolling
         * costs nothing that exists today: every storefront PayPal order is Pending now, so the
         * amount comparison can only hold that or improve on it.
         *
         * ## THE TWO SENTENCES THE SHOPPER MAY SEE ARE DIFFERENT ON PURPOSE
         *
         * A refusal taken BEFORE any capture was attempted can truthfully say the shopper has not
         * been charged. One taken from PayPal's own answer cannot — `ORDER_ALREADY_CAPTURED` means
         * they HAVE paid, and `paypal_refused_the_capture` means this platform does not know
         * (`srmklive` discards the HTTP status). Telling a shopper who has paid that they have not
         * is a false statement on a money path, so the second sentence claims neither and points
         * them at the store. Both are 302s to checkout, never a 401: the shipped Flutter app
         * force-logs-out on any 401.
         */
        if (($requests_data['payment_type'] ?? null) === 'paypal') {
            $paypalCaptured = false;
            $paypalAttempted = false;
            $paypalRefusal = \App\Support\Payments\PayPalOrderCapture::NO_ORDER_TO_CAPTURE;
            $paypalOrderId = null;
            $paypalCaptureId = null;
            $paypalStoreId = $store->id ?? null;

            if (empty($paypalStoreId)) {
                /* No store resolved, so there is no merchant configuration to read and
                   `GetValueByName()` would fall back to whichever store a `web` session names. */
                $paypalRefusal = \App\Support\Payments\PayPalOrderCapture::CAPTURE_DISABLED_OUTSIDE_SANDBOX;
            } elseif (($paypalModeRefusal = \App\Support\Payments\PayPalOrderCapture::refusalForMode(
                \App\Models\Utility::GetValueByName('paypal_mode', $paypalStoreId)
            )) !== null) {
                $paypalRefusal = $paypalModeRefusal;
            } else {
                /* `is_string()` AND NOT `isset()`: `?token[]=x` satisfies `isset` and an array
                   reaching a string parameter is a TypeError, i.e. a 500 on a money path instead of
                   a refusal — the same correction the two arms above record. */
                $paypalOrderId = $request->query('token');

                if (! is_string($paypalOrderId) || trim($paypalOrderId) === '') {
                    $paypalRefusal = \App\Support\Payments\PayPalOrderCapture::NO_ORDER_TO_CAPTURE;
                } else {
                    $paypalOrderId = trim($paypalOrderId);
                    $paypalAttempted = true;

                    /* The capture, its reading and its recording are one named member —
                       `paypalCaptureOutcome()` — and the reason is a measured one rather than
                       tidiness: three rows of the gateway classification table state that THIS
                       method records nothing. Its docblock carries the measurement. */
                    $paypalOutcome = $this->paypalCaptureOutcome(
                        $paypalOrderId,
                        $paypalStoreId,
                        $requests_data
                    );

                    $paypalCaptured = $paypalOutcome['captured'] === true;
                    $paypalCaptureId = $paypalOutcome['capture_id'];

                    if (! $paypalCaptured) {
                        $paypalRefusal = (string) $paypalOutcome['reason'];
                    }
                }
            }

            if (! $paypalCaptured) {
                \Log::warning('PayPal storefront return refused: the capture was not taken', [
                    'reason' => $paypalRefusal,
                    'paypal_order_id' => is_string($paypalOrderId) ? $paypalOrderId : null,
                    'store_id' => $paypalStoreId,
                    'slug' => $slug,
                ]);

                return redirect()->route('checkout', $slug)->with('error', $paypalAttempted
                    ? __('We could not confirm your PayPal payment, so no order was placed. Please contact the store before paying again, so you are not charged twice.')
                    : __('PayPal payments are not available on this store right now, so you have not been charged. Please choose another payment method.'));
            }

            /*
             * THE CAPTURE ID IS LOGGED AND NOT YET PERSISTED, AND THAT RESIDUAL IS NAMED RATHER
             * THAN LEFT. `PaymentCaptures::refundCapturedPayment(string $capture_id, …)` is what a
             * refund rail would need, and `GuardsGatewayReturn::recordProviderCaptureReference()`
             * is the existing non-refusing recorder for a reference parsed on a return — but it is
             * written to run AFTER `claimGatewayReturn()`, and this arm is deliberately ABOVE it.
             * Wiring the two together is a second change on a money path and belongs with the
             * refund rail it unblocks, so `RefundDriverRegistry`'s cause for `paypal` is unchanged
             * by this slice. Until then the id is in the operator's log and nowhere else.
             */
            \Log::info('PayPal storefront capture completed', [
                'paypal_order_id' => $paypalOrderId,
                'paypal_capture_id' => $paypalCaptureId,
                'store_id' => $paypalStoreId,
                'note' => 'GAP-483. Sandbox-only by configuration; the capture id is not yet '
                    . 'persisted, so no refund rail exists for this gateway.',
            ]);
        }

        /*
         * GAP-389, THE THIRD DOOR: THE STORE MUST OFFER THE RELAY CHANNEL ITS OWN CHECKOUT NAMED.
         * =========================================================================================
         * Owner-authorised 2026-11-30, as the narrow extension of the same flag check already on
         * `whatsapp()` and on `Api\ApiController::ordersave()`. The reasoning, the refusal reason
         * and why the stored state rather than the body supplies the `payment_type` are all in
         * App\Support\Commerce\RelayChannel::flagRefusalFor().
         *
         * MEASURED HERE, on the tree that had already closed the other two doors: a store with ZERO
         * channel-flag rows, no principal on any guard. The shopper initiates a real `whatsapp`
         * checkout -- `PaymentService::processWhatsapp()` writes `request_data` itself -- and then
         * fetches this url instead of posting the relay view's AJAX to `{slug}/whatsapp`. Result:
         * 302 to order-complete, orders 0 -> 1 (`payment_type` whatsapp, `payment_status` Paid,
         * `final_price` 100.0), stock 50 -> 49, one `store_order_financials` row,
         * `store_wallets.available_balance` 100, one `order_paid` credit. The same end state door 1
         * produced, through a handler that names no channel anywhere.
         *
         * NO CHANNEL LIMB, BECAUSE THERE IS NO MATCHED CHANNEL. This is the return for roughly forty
         * rails on one route name, so there is nothing to resolve a channel FROM -- the flag limb is
         * the whole of the owner's authorisation, and widening it into a general `payment_type`
         * allowlist here was offered and NOT taken.
         *
         * PLACED ABOVE `claimGatewayReturn()` AND ABOVE `Session::forget('request_data')`, for the
         * reason the block below it gives: the claim lasts 48 hours and nothing on this path
         * releases it, so a refusal taken below it would refuse the order AND strand the checkout
         * for two days. Above it, a shopper refused at 10:00 completes the same checkout the moment
         * the merchant switches the channel on -- driven, not asserted in prose, by
         * `RelayChannelOrderGateTest::test_a_refused_storefront_return_consumes_neither_the_state
         * _nor_the_claim`.
         *
         * THE REFUSAL IS A 302 TO THE STORE'S CHECKOUT, which is this region's own envelope rather
         * than the `$this->error()` the handler uses further down: the five refusals beside it (the
         * cancel marker, PhonePe, toyyibpay, Tap, benefit) are all redirects, the caller is a
         * browser mid-redirect from a hosted gateway page, and success here is itself a 302. Never
         * a 401 -- the shipped admin Flutter app force-logs-out on any 401.
         *
         * THE STORE IS THE ONE THE ORDER LANDS ON: `$requests_data['slug']`, resolved exactly as
         * the handler re-resolves it below the claim -- NOT the `$store` above, which is the ROUTE's
         * slug and can name a different tenant on this very request.
         */
        $ssRelaySlug = $requests_data['slug'] ?? null;
        $ssRelayStore = is_scalar($ssRelaySlug) && ! empty($ssRelaySlug) ? getStore((string) $ssRelaySlug) : null;

        if ($ssRelayFlagRefusal = \App\Support\Commerce\RelayChannel::flagRefusalFor($ssRelayStore->id ?? null, $requests_data['payment_type'] ?? null)) {
            \Illuminate\Support\Facades\Log::warning('Storefront gateway return refused: the store does not offer the relay payment channel its stored checkout names', [
                'route_slug' => $slug,
                'stored_slug' => is_scalar($ssRelaySlug) ? (string) $ssRelaySlug : null,
                'store_id' => $ssRelayStore->id ?? null,
                'payment_type' => $requests_data['payment_type'] ?? null,
                'ip' => $request->ip(),
                'authenticated_customer' => optional(auth('customers')->user())->id,
            ]);

            return redirect()->route('checkout', $slug)->with('error', __($ssRelayFlagRefusal));
        }

        /*
         * P01-COMMERCE-SEC-01. This was a bare `$request->merge($requests_data)`, and a bare merge
         * is not enough: Request::merge() can only overwrite a key the stored state CARRIES. A
         * checkout where the shopper chose no shipping method carries no `method_id`, so the
         * POSTED one survived and `ShippingMethod::find()` -- no store predicate, and the model is
         * not in config/tenancy.php's scoped_models -- resolved it against every tenant's methods.
         *
         * MEASURED on this handler, which is the generic storefront return and PayU's real order
         * writer: a store-B 'Local pickup' method at cost '-500', posted here on a store-A guest
         * return, wrote delivery_price -500.0. The five gateway controllers were fixed first;
         * this one was left on its pre-existing merge and the defect stayed live here.
         *
         * adoptStoredCheckoutState() merges AND pins customer_id and method_id. The is_array()
         * test it replaces is redundant -- storedCheckoutState() above returns ?array and this
         * method returns early on null.
         */
        /*
         * P1-PAY-02. ONE CHECKOUT, AND ONE PAYMENT, PRODUCE AT MOST ONE ORDER -- and the control
         * is NOT the session. `Session::forget()` below makes the stored state single-use, which
         * stops a SEQUENTIAL replay; it cannot stop two returns that OVERLAP, because Laravel
         * holds no session lock for the life of these requests and both read the state before
         * either writes the forget. That is the read-check-use straddle already fixed on the
         * Paymera path, where it produced a second order, a second stock decrement and a second
         * wallet credit.
         *
         * TAKEN HERE, BELOW THE GATEWAY-FINALITY CHECKS, and that placement is the whole point.
         * This is the generic return for some twenty payment methods, and the PhonePe, toyyibpay
         * and Tap blocks above return EARLY WITH THE STATE INTACT -- deliberately, because a
         * payment reported PENDING (toyyibpay status_id 2, which is even flashed as a success)
         * is not finished and the shopper must be able to come back. The first version of this
         * change claimed above those exits, so a pending payment that later completed met "This
         * payment has already been recorded against an order" for an order that was never
         * written. An independent review caught it. Everything between the stored-state read and
         * this line is reads and one outbound status poll, so the claim still sits above every
         * write and above the forget, and two overlapping returns still race here rather than on
         * the session.
         */
        if (! $this->claimGatewayReturn($request, 'storefront-return', $requests_data)) {
            return $this->gatewayReturnReplayRefusal();
        }

        $this->adoptStoredCheckoutState($request, $requests_data);
        /*
         * `GAP-214` / `GAP-203` RESIDUAL. THE DISCOUNT IS PRICED FROM THE STORED CUSTOMER AND THE POINTS
         * ARE TAKEN FROM THE ORDER'S. The reward block below reads
         * `Customer::find($requests_data['customer_id'])`, the customer who INITIATED; this handler writes
         * the order for `auth('customers')->id()` when somebody is signed in at the return, and the
         * vendored `AddRewardClubPointLis` debits the ORDER's customer. Measured: A (500 points) starts
         * the checkout, B completes the return, and B's whole balance pays for a 50.00 discount priced
         * from A -- whose points were never spent and could be redeemed again.
         *
         * Owner option (a), D6 stage 2: the redemption is withdrawn, the order is still written, and no
         * amount moves when the two customers are the same. The array must be taken BACK -- it is what
         * the reward block reads and what `event(new AddRewardClubPoint(...))` is built from.
         * See GuardsGatewayReturn::withdrawRedemptionFromASwitchedPrincipal().
         */
        $requests_data = $this->withdrawRedemptionFromASwitchedPrincipal($request, 'storefront-return', $requests_data);

        // Re-pointed from $request->cartlist to the stored state. The merge above makes the two
        // the same whenever the stored state carries a cartlist, but NOT when it does not -- there
        // a posted cartlist would have survived and chosen the discount. The fallback that used to
        // follow this block was the defect named at the top of this method.
        if (!isset($requests_data['coupon_info']) && isset($requests_data['cartlist']['coupon_info'])) {
            $requests_data['coupon_info'] = is_object($requests_data['cartlist']['coupon_info']) ? (array) $requests_data['cartlist']['coupon_info'] : $requests_data['cartlist']['coupon_info'];
        }
        $slug = !empty($requests_data['slug']) ? $requests_data['slug'] : '';
        $store = getStore($slug);
        Session::forget('request_data');
        $customer_id = $requests_data['customer_id'] ?? '';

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
         * The predicate's TEXT is unchanged but its MEANING is not. The query this replaced filtered
         * `type = 'admin'`, so the `if` below could not fail and `$plan` was always assigned; `ownerOf()` applies
         * no type filter, so for a store owned by the platform operator, a self-demoted merchant or a deleted
         * user `$plan` is UNDEFINED further down and the shipping read throws. See App\Support\Commerce\StorePlan.
         *
         * THE `$plan` GUARD IS DELIBERATELY NOT LANDED IN THIS HANDLER. Owner ruling D-13 / D-18
         * (docs/development/phase-2/PHASE-02-DECISION-REGISTER.md): the `$plan` fix stays suspended wherever
         * stock is decremented before the payment is proven, because landing it would turn a pre-decrement crash
         * into a working unverified decrement. That reasoning was written when the crash was true only of "a
         * broken install"; P4-F014 made it true of every store whose owner is not a plan-holding admin, which is
         * new information for the owner, recorded as GAP-210 with the condition for lifting the suspension.
         * Pinned by Tests\Feature\Commerce\ReturnHandlerPlanInitialiserTest (HELD_BACK).
         */
        $user = \App\Support\Commerce\StorePlan::ownerOf($store);
        if ($user && $user->type == 'admin') {
            $plan = Plan::find($user->plan_id);
        }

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
        if (!auth('customers')->user()) {
            if ($request->coupon_code != null) {
                /* `GAP-410` R2: `['coupon_id']` on a `coupon_info` the caller need not post was
                   `Undefined array key`; the predicate was added by GAP-413/410 and the NULL was not. */
                $coupon = Coupon::where('id', $request->coupon_info['coupon_id'] ?? 0)->where('store_id', $store->id)->first();
                /* `GAP-410` R2: a foreign or absent id resolves to NULL here now that the predicate
                   exists, so the bare call was a fatal -- the same mistake class the writer half of
                   this fix exists to avoid. No coupon means no prior uses. */
                $coupon_email = $coupon?->PerUsesCouponCount() ?? [];
                $i = 0;
                foreach ($coupon_email as $email) {
                    if ($email == $request->billing_info['email']) {
                        $i++;
                    }
                }

                if (!empty($coupon->coupon_limit_user)) {
                    if ($i >= $coupon->coupon_limit_user) {
                        return $this->error(['message' => 'This coupon has expired.']);
                    }
                }
            }
        }
        /*
         * `P04-P2-02`, SECOND SLICE. THE COMPARISON ABOVE IS GUEST-ONLY AND PER-USER-ONLY, AND BY
         * THE TIME IT RUNS THE SHOPPER HAS ALREADY PAID -- so the correct addition here is a
         * reading, not a refusal. {@see \App\Services\CouponRedemptionGuard::observe()} carries
         * the whole reason, the three things this reports that the comparison above does not,
         * and why refusing post-capture is the worst available outcome rather than the safe one.
         *
         * IT IS OUTSIDE THE `auth('customers')` WRAPPER ON PURPOSE: a signed-in shopper's cap is
         * compared nowhere on this path today.
         */
        if (!empty($store) && $request->coupon_code != null) {
            app(\App\Services\CouponRedemptionGuard::class)->observe(
                $store,
                is_scalar($request->coupon_code) ? trim((string) $request->coupon_code) : null,
                auth('customers')->id(),
                is_array($request->billing_info) ? ($request->billing_info['email'] ?? null) : null,
                null,
                'PaymentController::getProductStatus'
            );
        }
        if (!auth('customers')->user()) {
            $rules = [
                'billing_info' => 'required',
                'payment_type' => 'required',
                //'delivery_id' => 'required',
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

        /*
         * F121 / D-22 — THE BASKET MUST NOT NAME A PRODUCT ROW THAT NO LONGER EXISTS, AND THIS WAS
         * THE ONE HANDLER THAT DID NOT ASK.
         * =========================================================================================
         *
         * `basketHasMissingProductRow()` shipped with D-22 and was applied to four gateway return
         * handlers — Khalti, Easebuzz, PaiementPro, CinetPay. **It was never applied here**, and
         * this is the handler that matters most: `store.payment.status` is named **48 times** in
         * `app/Services/PaymentService.php` as a `return_url`, `cancel_url` or `callback_url`,
         * across the whole gateway catalogue. The F121 ledger row opened by naming "the four gateway
         * return handlers", which fixed the frame at four from its first sentence, so a reader took
         * "the pre-collection half is FIXED" to mean the crash was fixed. Found by a verification
         * pass over that row rather than by any suite.
         *
         * WHAT HAPPENED WITHOUT IT. Both cart readers below dereference the product row:
         * `Cart::cart_list_cookie()` for a guest and `ApiController::cart_list()` for a signed-in
         * customer. With the row gone — a merchant deleting a product while a checkout is in flight
         * — the read is a null-property access, which is a 500 on a return the shopper reaches
         * AFTER the gateway has taken their money. No order, no notification, and a stack trace.
         *
         * AND THE CLAIM MAKES IT WORSE, which is why this is not merely an unhandled exception.
         * `claimGatewayReturn($request, 'storefront-return', ...)` is taken above, at the top of
         * this method, with a **48-hour** TTL (`GuardsGatewayReturn::GATEWAY_RETURN_CLAIM_TTL`), and
         * `releaseGatewayReturnClaim()` has exactly **one** call site in all of `app/` —
         * `NMIPayController:1526`. Nothing on this path releases it. So after the crash the
         * shopper's retry, and the merchant's after restoring the product, are **refused by the
         * claim for two days on a payment that was already captured**. The crash is recoverable;
         * the claim is what makes it not.
         *
         * THE REFUSAL IS THIS HANDLER'S OWN SHAPE, deliberately. Every other refusal in this method
         * answers `$this->error([...])` — `ApiResponser`, HTTP 200 with `status: 0` — so a redirect
         * here would make one refusal in one handler different from all its siblings on the single
         * most-referenced return path in the application. The merchant notification that the four
         * siblings raise is kept by calling `noteCaptureWithoutOrder()`, which was extracted from
         * `gatewayReturnMissingProductRefusal()` for exactly this reason.
         *
         * `$verification` IS NULL HERE AND THAT IS NOT AN OVERSIGHT: this handler performs no
         * signature or verification call of its own, so the capture state resolves to `unknown` —
         * "the money may already have been taken" — which is the honest answer rather than a
         * flattering one.
         */
        if ($this->basketHasMissingProductRow($store)) {
            $this->noteCaptureWithoutOrder('storefront-return', null, $requests_data['final_price'] ?? null, $store);

            return $this->error([
                'message' => __('An item in your cart is no longer available. Please contact the store before paying again.'),
            ]);
        }

        $cartlist_final_price = 0;
        $final_price = 0;
        $tax_price = 0;
        // cart list api
        if (!auth('customers')->user()) {
            $response = Cart::cart_list_cookie($requests_data, $store->id ?? '');

            $response = json_decode(json_encode($response));
            $cartlist = (array) $response->data;
            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART, AND "Cart is empty." IS THEN A
                 * FALSE SENTENCE ABOUT A BASKET THE SHOPPER CAN SEE A LINE IN. The readers now EXCLUDE a line
                 * whose product provably belongs to another store, so a basket every line of which is foreign
                 * arrives here empty. GuardsGatewayReturn::emptyBasketForeignRefusal() carries the argument;
                 * the rows are asked directly because the priced basket no longer holds the evidence.
                 *
                 * BOUNDED BY THE `empty()` ABOVE, which is the ruling itself: a MIXED basket keeps its own
                 * lines, is priced for them and must COMPLETE, so it never reaches this branch.
                 */
                if ($this->foreignCartRowsOf($store) !== []) {
                    return $this->gatewayReturnForeignProductRefusal($request, 'storefront-return');
                }

                return $this->error(['message' => 'Cart is empty.']);
            }
            $cartlist_final_price = !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0;
            $final_sub_total_price = !empty($cartlist['total_sub_price']) ? $cartlist['total_sub_price'] : 0;
            $final_price = $response->data->total_final_price;
            // SERVER-DERIVED tax. Previously `$requests_data['tax_price']`, i.e.
            // whatever the customer posted at checkout, which went straight into
            // $order->tax_price and into the charged final_price below.
            $tax_price = $this->taxResolver()->resolve($cartlist);
            $this->taxResolver()->recordClientSuppliedTax(
                $requests_data['tax_price'] ?? null,
                $tax_price,
                __METHOD__ . '(guest)'
            );
            $billing = $requests_data['billing_info'];

            $products = $cartlist['product_list'];
        } elseif (!empty($customer_id)) {
            $cart_list['customer_id'] = $customer_id;
            if (is_array($requests_data)) {
                // Merge $requests_data into the request
                $request->merge($requests_data);
            }
            $cartt = new ApiController();
            $cartlist_response = $cartt->cart_list($request, $slug);
            $cartlist = (array) $cartlist_response->getData()->data;
            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART, AND "Cart is empty." IS THEN A
                 * FALSE SENTENCE ABOUT A BASKET THE SHOPPER CAN SEE A LINE IN. The readers now EXCLUDE a line
                 * whose product provably belongs to another store, so a basket every line of which is foreign
                 * arrives here empty. GuardsGatewayReturn::emptyBasketForeignRefusal() carries the argument;
                 * the rows are asked directly because the priced basket no longer holds the evidence.
                 *
                 * BOUNDED BY THE `empty()` ABOVE, which is the ruling itself: a MIXED basket keeps its own
                 * lines, is priced for them and must COMPLETE, so it never reaches this branch.
                 */
                if ($this->foreignCartRowsOf($store) !== []) {
                    return $this->gatewayReturnForeignProductRefusal($request, 'storefront-return');
                }

                return $this->error(['message' => 'Cart is empty.']);
            }

            $cartlist_final_price = !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0;
            $final_sub_total_price = !empty($cartlist['total_sub_price']) ? $cartlist['total_sub_price'] : 0;
            $final_price = $cartlist['total_final_price'];
            // SERVER-DERIVED tax — see the guest branch above.
            $tax_price = $this->taxResolver()->resolve($cartlist);
            $this->taxResolver()->recordClientSuppliedTax(
                $requests_data['tax_price'] ?? null,
                $tax_price,
                __METHOD__ . '(customer)'
            );
            $billing = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
            $products = $cartlist['product_list'];
        } else {
            return Utility::error(['message' => 'User not found.']);
        }

        $coupon_price = 0;
        // coupon api call
        if (!empty($requests_data['coupon_info'])) {
            $coupon_data = $requests_data['coupon_info'];
            $apply_coupon = [
                'coupon_code' => $coupon_data['coupon_code'] ?? null, // GAP-410: a partial `coupon_info` is a caller's, not a crash.
                'sub_total' => $cartlist_final_price,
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
        } elseif (!empty($requests_data['cartlist']['coupon_info'])) {
            /* `GAP-410` R1: the enclosing `elseif` tests `coupon_code`, the SIBLING key, so this read
               was `Undefined array key "coupon_info"` -- on the relay a 500 AFTER `$order->save()`
               and after the billing row, i.e. order and stock written with no response. The origin
               site in `PaymentService` got this guard from `P4-F064`; it was never carried here. */
            $coupon_data = $requests_data['cartlist']['coupon_info'] ?? null;
            $coupon_data = is_object($coupon_data) ? (array) $coupon_data : $coupon_data;

            $apply_coupon = [
                'coupon_code' => $coupon_data['coupon_code'] ?? null, // GAP-410: a partial `coupon_info` is a caller's, not a crash.
                'sub_total' => $cartlist_final_price,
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

        $delivery_price = 0;
        if ($plan->shipping_method == 'on') {
            if (!empty($request->method_id)) {
                $del_charge = new CartController();
                $delivery_charge = $del_charge->get_shipping_method($request, $slug);
                $content = $delivery_charge->getContent();
                $data = json_decode($content, true);
                $delivery_price = $data['total_final_price'];
                // SERVER-DERIVED tax, from get_shipping_method's own
                // `final_tax_price` (shipping is taxable), falling back to the
                // cart tax. Previously `$requests_data['tax_price']`.
                $tax_price = $this->taxResolver()->resolve(
                    $cartlist,
                    is_array($data) ? $data : null
                );
            }
            // else {
            //     return $this->error(['message' => 'Shipping Method not found']);
            // }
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
         * The stock loop below answered two questions out of this raw pluck by hand. Both are now
         * the accessor's:
         *
         *   - THE NOTIFICATION SET. The hand-rolled decode already carried `GAP-380`'s default, so
         *     this file was never the ABSENT-row defect -- it is the SHAPE one. A merchant who
         *     stored a bare scalar through the Stock settings panel has a row that IS present, the
         *     decode hands back a string rather than an array, and `in_array()` raises a
         *     **TypeError** no `catch` on this path catches: HTTP 500, no order, the unit gone,
         *     the basket intact (`GAP-387`, measured on the sibling COD rail, same construct).
         *     `wants()` reads an unusable shape as the platform's own declared empty set.
         *
         *   - THE OUT-OF-STOCK THRESHOLD. This writer substitutes the platform's own declared
         *     default for an absent row, and `PaymentService::getProductStatus()` instead skips the
         *     branch entirely -- `GAP-388`. `outOfStockThresholdOrPlatformDefault()` IS this
         *     writer's reading, preserved exactly. **DO NOT move these call sites to
         *     `outOfStockThreshold()`**: it would stop sending a shopper the "Stock Status" e-mail
         *     this rail sends today, which `GAP-388` and `CLAUDE.md` §2 reserve to the owner.
         *     `Gap388ThresholdReadDivergenceTest` asserts the disagreement in both directions, so
         *     aligning the rails cannot land here as a refactor.
         */
        $stockSettings = \App\Support\Settings\StockNotificationSettings::fromStoreSettings($settings);

        // P01-COMMERCE-SEC-01. A non-positive or fractional line quantity is refused BEFORE any
        // stock row moves. A negative qty makes the atomic decrement an INCREMENT -- free stock
        // minted on a return -- and processOrder's own quantity check does not cover this entry
        // point, which is reached directly by the gateway redirect. Unlike whatsapp() below, this
        // method has no assertCartAvailable() call to lean on.
        if ($this->basketHasUnusableQuantity($products ?? null)) {
            return $this->gatewayReturnQuantityRefusal($request, 'storefront-return');
        }

        /*
         * AND THE BASKET MUST BE THIS STORE'S -- product AND variant. P01-COMMERCE-SEC-03.
         * See GuardsGatewayReturn::basketHasForeignProduct(). This handler's stock loop resolves
         * both halves from the caller's values -- `Product::where('id', $product_id)` with no
         * store predicate at all, and the variant from `id` + `product_id` -- so this is the only
         * place on the path where ownership is decided, and it is decided before any row moves.
         */
        if ($this->basketHasForeignProduct($products ?? null, $store)) {
            return $this->gatewayReturnForeignProductRefusal($request, 'storefront-return');
        }

        // Order stock decrease start
        $prodduct_id_array = [];
        // Stock decrements applied in this loop, so they can be given back if
        // a later product in the same cart cannot be fulfilled and the order is
        // therefore never written. Without this, a rejected checkout would
        // silently consume the inventory of the products it got through first.
        /*
         * F192: THE STOCK IS GIVEN BACK FOR A THROW BEFORE THE TRANSACTION OPENS, TOO.
         *
         * D-13 added compensation inside the transaction's own catch, below. That covers a throw
         * once `beginTransaction()` has run -- and the decrements happen roughly 350 lines ABOVE
         * it. Everything between the first `decrementStockOrFail()` and that line was an
         * uncompensated window: stock down, no order, nothing given back.
         *
         * IT IS NOT A THEORETICAL WINDOW. `$plan->shipping_method` throws deterministically when
         * `$plan` comes from a `Plan::find()` that returned null for a missing `plan_id` -- a value
         * the code itself guards with `if ($plan && ...)` a few hundred lines earlier. Measured.
         *
         * A SECOND THROW USED TO LIVE HERE AND IS NOW CLOSED; THE WINDOW IS STILL NEEDED FOR THE
         * ONE ABOVE. F192 originally named two, the other being the reward-points division:
         * `$rewardSetting['reward_points'] ?? 0` was used AS A DIVISOR, raising DivisionByZeroError
         * when that setting was absent or zero, on a line that also dereferenced a
         * `$customerDetail` that can be null. F192 said "null for a guest" and that part was
         * already wrong: this branch is the `else` of `if (! auth('customers')->user())`, so no
         * guest reaches it. It is null when a stored-state `customer_id` no longer resolves --
         * the Customer soft-deleted mid-checkout, or belonging to another tenant.
         * Both limbs are gone as of the P5-9 loyalty
         * slice (2026-11-17): the division moved to `App\Support\Money\RewardPointDiscount`,
         * which returns no discount rather than dividing by zero, and the balance is now read as
         * `($customerDetail->total_club_point ?? 0)`. Do not re-derive the window's justification
         * from the reward path -- it no longer throws.
         *
         * ON A GATEWAY RETURN THAT MEANS THE BUYER HAS PAID, THE STOCK IS GONE AND NO ORDER
         * EXISTS. That is F186's root, and closing this window is what makes F186's own remedy
         * safe: releasing the writer's replay claim so a buyer can retry is only sound once a
         * failed attempt leaves nothing behind.
         *
         * NO DOUBLE RESTORE: this catch ends where the transaction begins, and the transaction's
         * catch handles everything after. The two regions do not overlap.
         */
        try {
        $appliedStockChanges = [];

        // Cart lines to empty once the order has COMMITTED -- see the
        // accumulation site inside the loop below.
        $cartLinesToClear = [];
        if (!empty($products)) {
            foreach ($products as $key => $product) {
                $prodduct_id_array[] = $product->product_id;

                $product_id = $product->product_id;
                $variant_id = $product->variant_id;
                $qtyy = !empty($product->qty) ? $product->qty : 0;

                $Product = Product::where('id', $product_id)->first();
                $datas = Product::find($product_id);
                if (($settings['stock_management'] ?? null) === 'on') {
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
                                if ($stockFailure = $this->decrementStockOrFail($appliedStockChanges, 'variant', $ProductStock, $qtyy, false)) {
                                    return $this->error($stockFailure);
                                }

                                if ($ProductStock->stock <= $ProductStock->low_stock_threshold) {
                                    if ($stockSettings->wants('enable_low_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_low_stock_threshold($product, $ProductStock, $settings);
                                        }

                                    }
                                }
                                if ($ProductStock->stock <= $stockSettings->outOfStockThresholdOrPlatformDefault()) {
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
                                if ($stockFailure = $this->decrementStockOrFail($appliedStockChanges, 'product', $datas, $qtyy, false)) {
                                    return $this->error($stockFailure);
                                }
                                if ($datas->product_stock <= $datas->low_stock_threshold) {
                                    if ($stockSettings->wants('enable_low_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_low_stock_threshold($product, $datas, $settings);
                                        }

                                    }
                                }
                                if ($datas->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault()) {
                                    if ($stockSettings->wants('enable_out_of_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_out_of_stock($product, $datas, $settings);
                                        }
                                    }
                                }
                                if ($datas->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault() && $datas->stock_order_status == 'notify_customer') {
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
                            return $this->error(['message' => 'Product not found .']);
                        }
                    } elseif (!empty($product_id) && $product_id != 0) {

                        if (!empty($Product)) {
                            // ATOMIC. This was a read-modify-write (`$remain_stock = $Product->product_stock - $qtyy; ... ->save()`),
                            // i.e. a lost update: two concurrent checkouts both wrote
                            // `stock - qty` and the second overwrote the first, so the shop
                            // oversold by the quantity it processed concurrently, and the
                            // subtraction could also drive a SIGNED stock column negative.
                            if ($stockFailure = $this->decrementStockOrFail($appliedStockChanges, 'product', $Product, $qtyy, false)) {
                                return $this->error($stockFailure);
                            }
                            if ($Product->product_stock <= $Product->low_stock_threshold) {
                                if ($stockSettings->wants('enable_low_stock')) {
                                    if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                        Utility::low_stock_threshold($Product, $settings);
                                    }
                                }
                            }

                            if ($Product->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault()) {
                                if ($stockSettings->wants('enable_out_of_stock')) {
                                    if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                        Utility::out_of_stock($Product, $settings);
                                    }
                                }
                            }

                            if ($Product->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault() && $Product->stock_order_status == 'notify_customer') {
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
                            return $this->error(['message' => 'Product not found .']);
                        }
                    } else {
                        return $this->error(['message' => 'Please fill proper product json field .']);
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
                // P1-SEC-23. The owner of the lines to clear is the AUTHENTICATED customer, or -- for a guest --
                // the basket named by their own cart cookie. NOT `$request->customer_id`: for a guest that is
                // the id of the Customer processOrder() found or created from the billing e-mail they TYPED,
                // so keying the clear on it let a stranger delete a registered customer's basket lines.
                $cartLinesToClear[] = [
                    'customer_id' => auth('customers')->id(),
                    'cookie_session_id' => Cookie::get('cart'),
                    'product_id' => $product_id,
                    'variant_id' => $variant_id,
                    'store_id' => $store->id,
                ];
            }
        }
        if (isset($request->customer_id) && !empty($request->customer_id)) {
            // Cart::where('customer_id', $request->customer_id)->delete();
        }
        // Order stock decrease end
        if (!empty($prodduct_id_array)) {
            $prodduct_id_array = $prodduct_id_array = array_unique($prodduct_id_array);
            $prodduct_id_array = implode(',', $prodduct_id_array);
        } else {
            $prodduct_id_array = '';
        }

        $product_reward_point = 1;

        $product_order_id = '0' . date('YmdHis');
        $is_guest = 1;
        // F46. The AUTHENTICATED customer's id, never $request->customer_id. This is one of NINE byte-for-
        // byte copies of the same checkout block; see app/Services/PaymentService.php for the full
        // reasoning. The guest branch is untouched, and PosController is deliberately NOT changed -- it
        // uses the MERCHANT guard and the merchant legitimately picks the customer.
        $orderCustomerId = ! empty($request->customer_id) ? $request->customer_id : 0;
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
        $order->customer_id = $orderCustomerId;   // F46
        $order->is_guest = $is_guest;
        $order->product_id = $prodduct_id_array;
        $order->product_json = json_encode($products);
        /* GAP-143 (a): was `$final_price` (`$cartlist['total_final_price']`, tax-inclusive).
           Derived below the `final_price` branches now -- see the note there. */
        $order->coupon_price = $coupon_price;
        $order->delivery_price = $delivery_price;
        $order->tax_price = $tax_price;
        /* GAP-1394 / GAP-1395: the total owed for the BASKET, which is `final_price` on every arm
           where that IS the amount owed, and the arm's own pre-reduction figure on the reward and
           partial-payment arms, where it is not. Null means "final_price is the basket total".
           Declared before the branches so a new arm has to choose. */
        $basketTotalOwed = null;
        if (!auth('customers')->user()) {
            if ($plan->shipping_method == "on") {
                $order->final_price = $final_sub_total_price;
            } else {
                $order->final_price = $final_price - $coupon_price;
            }
        } elseif (module_is_active('PartialPayments') && \Auth::guard('customers')->user() && (isset($settings['enable_partial_payment']) && $settings['enable_partial_payment'] == 'on')) {
            // With this module active the TOTAL ITSELF used to come from the
            // client: final_price was `$requests_data['cartlist_final_price']`
            // and delivery_price was `$requests_data['shipping_price']`, both
            // request-derived. The deposit is now recomputed through the
            // module's OWN server-side computation — ManageDeposit() derives it
            // from Product rows and the store's deposit settings, which is the
            // same call prepareFinalRequestData() already makes — with the
            // server-derived components merged in first.
            $partialAmounts = $this->resolvePartialPaymentAmounts(
                $request,
                $slug,
                [
                    'tax_price' => $tax_price,
                    'shipping_price' => $delivery_price,
                    'coupon_price' => $coupon_price,
                    'total_sub_price' => $final_sub_total_price,
                ],
                $final_price + $tax_price - $coupon_price
            );

            /* GAP-1395: `final_price` on this arm is the module's DEPOSIT, not the amount owed for
               the basket -- the remainder lives in the PartialPayments module's own tables. The
               basket total is what the plain arm of this writer would have charged. */
            $basketTotalOwed = $plan->shipping_method == "on" ? $final_sub_total_price : $final_price - $coupon_price;
            $order->final_price = $partialAmounts['final_price'];
            $order->delivery_price = $partialAmounts['delivery_price'];
            \Workdo\PartialPayments\app\Models\OrderPartialPayments::OrderPartialPayments($order, $slug, $request);
        } else {
            if (module_is_active('RewardClubPoint') && isset($requests_data['club_point_is_active']) && $requests_data['club_point_is_active'] == 'on') {
                $customerDetail = Customer::find($customer_id);
                $rewardSetting = getAdminAllSetting($store->created_by, $store->id) ?? null;
                $saveRewardPrice = RewardPointDiscount::for((float) ($customerDetail->total_club_point ?? 0), $rewardSetting);
                if ($plan->shipping_method == "on") {
                    /* GAP-1394: the reward discount is taken off `final_price` and recorded in NO order
                       component -- `orders.reward_discount` is written by nothing in `app/`. So the total
                       owed for the BASKET is this arm's pre-discount figure, and `product_price` must come
                       from that or the stored merchandise (and the vendored reward accrual that reads it)
                       shrinks by the discount. See OrderPriceComponents' docblock. */
                    $basketTotalOwed = $final_sub_total_price;
                    $order->final_price = RewardPointDiscount::applyTo($final_sub_total_price, $saveRewardPrice);
                } else {
                    /* GAP-1394: the reward discount is taken off `final_price` and recorded in NO order
                       component -- `orders.reward_discount` is written by nothing in `app/`. So the total
                       owed for the BASKET is this arm's pre-discount figure, and `product_price` must come
                       from that or the stored merchandise (and the vendored reward accrual that reads it)
                       shrinks by the discount. See OrderPriceComponents' docblock. */
                    $basketTotalOwed = $final_price;
                    $order->final_price = RewardPointDiscount::applyTo($final_price, $saveRewardPrice);
                }
            } else {
                if ($plan->shipping_method == "on") {
                    $order->final_price = $final_sub_total_price;
                } else {
                    $order->final_price = $final_price - $coupon_price;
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
        // DERIVED, not asserted. This was the literal `'Paid'`, with nothing
        // between the customer's browser and this line having asked a gateway
        // whether any money moved. See App\Services\PaymentVerificationService
        // for what is enforced today and what is still preserved behaviour.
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
        $order->delivery_id = \App\Support\Shipping\OrderShippingMethod::idForStore($requests_data['method_id'] ?? 0, $store->id ?? 0, 'PaymentController'); // P04-RET-01: the posted method_id, judged against the store this order is written for. Twelve writers stored it unvalidated, so an order could record another tenant's shipping method -- CarrierPerformance's header measured it and F263 closed only the quote paths. OrderShippingMethodOwnershipTest.
        $order->delivery_comment = !empty($requests_data['delivery_comment']) ? $requests_data['delivery_comment'] : '';
        if (module_is_active('PreOrder') && \Auth::guard('customers')->user() && isset($requests_data['order_type']) && $requests_data['order_type'] == 'pre_order') {
            $order->delivered_status = 8;
        }else{
            $order->delivered_status = 0;
        }
        $order->reward_points = SetNumber($product_reward_point);
        $order->additional_note = $request->additional_note;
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
        // TRANSACTION BOUNDARY -- OPENS HERE.
        //
        // THE DEFECT. There was NO DB::transaction anywhere in this method: the
        // order row, its billing detail, its coupon detail, the UserCoupon
        // consumption row and its tax detail rows were each saved on their own.
        // A failure part-way left an order with no billing address, or a coupon
        // marked consumed with no OrderCouponDetail recording what it was
        // consumed for, or the reverse -- a coupon recorded as applied to the
        // order but never marked used, so it could be redeemed again.
        //
        // WHAT THIS COVERS. Every LOCAL write from the order row through the
        // last OrderTaxDetail row: Order, City (billing and delivery
        // auto-create), OrderBillingDetail, OrderCouponDetail, UserCoupon and
        // OrderTaxDetail. They now commit together or not at all.
        //
        // WHAT THIS DOES NOT COVER, stated precisely rather than implied:
        //
        //  1. The stock loop and the per-line cart deletion above are OUTSIDE
        //     it, and deliberately so. That loop calls Utility::sendEmailTemplate
        //     and Utility::SendMsgs -- SMTP and SMS -- on the low-stock and
        //     back-in-stock branches. Holding row locks across an external
        //     call is the mistake this boundary exists to avoid, so inventory
        //     is compensated instead of rolled back: the catch below gives back
        //     every decrement this request applied, via the accumulator the
        //     loop already maintains.
        //
        //  2. The cart rows deleted inside that loop are NOT restored. They are
        //     deleted per line before this boundary opens, and recreating them
        //     would mean reconstructing cart state this method no longer holds.
        //     A failed order therefore still empties the cart. That is
        //     unchanged, pre-existing behaviour and it is reported, not hidden.
        //
        //  3. The Firebase push in StoreNotificationService::orderCreated() is
        //     moved to AFTER the commit, below. It calls
        //     $this->firebase->sendToToken() (StoreNotificationService:169) --
        //     an outbound HTTP call. It must not sit inside a transaction, and
        //     notifying about an order that may still roll back is wrong
        //     regardless.
        //
        // The exception is RE-THROWN, so the caller sees exactly what it saw
        // before: the transaction adds atomicity and stock compensation without
        // changing the happy path or the failure response.
        } catch (\Throwable $ssPreTransactionFailure) {
            $this->restoreStockDecrements($appliedStockChanges ?? []);

            \Log::critical('Order write failed before the transaction opened; stock decrements were given back', [
                'store_id' => $store->id ?? null,
                'payment_type' => $requests_data['payment_type'] ?? null,
                'restored_lines' => count($appliedStockChanges ?? []),
                'error' => $ssPreTransactionFailure->getMessage(),
            ]);

            throw $ssPreTransactionFailure;
        }
        $attachments = module_is_active('CheckoutAttachment'); \Illuminate\Support\Facades\DB::beginTransaction(); // asked first: the answer is kept in the shared cache table, and written in here it would stay locked for every shop until the commit

        try {
            $order->save();
            /* F237: phase two of the two-phase attribution -- point this request's
               movements at the order that now exists. Inside the transaction on purpose: a
               rollback must undo the attribution, not the movement. */
            $this->attributeStockEvidenceTo($order);

            /*
             * `P04-P6-05` -- BIND STRIPE'S OWN CAPTURE IDENTIFIER TO THE ORDER THAT HAS JUST BEEN
             * WRITTEN, so a refund of this order has something to name.
             *
             * `PaymentService::processStripe()` kept the `cs_...` Stripe minted at initiation; this
             * is the other end of that handoff, and it is here rather than anywhere earlier because
             * `order_gateway_references.order_id` needs an order that EXISTS. Inside the
             * transaction on purpose, for the same reason the attribution above is: a rollback must
             * take the reference with it, or the platform would hold a capture reference for an
             * order nobody has.
             *
             * THE CALL IS TOTAL AND ITS ANSWER IS DELIBERATELY IGNORED HERE. The order on this line
             * has been PAID for; a refund reference that cannot be written is a refund that refuses
             * later for want of evidence, which the rail states honestly, and that is a far smaller
             * harm than losing the order.
             * `App\Services\Payments\Refunds\StripeCaptureHandoff` logs every refusal with its
             * cause, and checks the nonce, the payment type and the store before it binds anything.
             */
            /*
             * EVERY RAIL IS BOUND AT THIS ONE DOOR, and it is the same door for a measured reason
             * rather than by convenience. Stripe's reference was remembered at initiation;
             * `BraintreeController::storeGetBraintreeStatus()` answers JSON naming
             * `store.payment.status` as its `return_url`, and that route IS this handler; Mollie's
             * was remembered at initiation too. In every case the capture happened in an earlier
             * request of the same session and this is where the order it paid for finally exists.
             *
             * THEY ARE SAFE TOGETHER because each handoff reads its OWN session key and forgets it
             * whatever the verdict, and each refuses an order whose `payment_type` is not its
             * gateway. A Stripe checkout followed by a Mollie one in the same browser leaves two
             * records, and exactly one of them can bind to this order.
             *
             * ONE LOOP AND NOT ONE BLOCK PER RAIL. Three near-identical blocks here is how a fourth
             * rail arrives with no bind site at all -- a capture reference recorded and never bound,
             * surfacing months later as a refund that refuses for want of evidence.
             * `App\Services\Payments\Refunds\CaptureHandoffRegistry` is the list, and
             * `CaptureHandoffCoverageTest` keeps it in step with the driver map in both directions.
             */
            app(\App\Services\Payments\Refunds\CaptureHandoffRegistry::class)->bindToOrder(
                $order,
                $this->checkoutNonceOf($requests_data)
            );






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
            if (!empty($requests_data['coupon_info'])) {
                $coupon_data = $requests_data['coupon_info'];
                $Coupon = !empty($coupon_data['coupon_id'])
                    ? Coupon::where('id', $coupon_data['coupon_id'])->where('store_id', $store->id)->first()
                    : null; // GAP-410: store-scoped; see PaymentService::getProductStatus()'s GAP-413 note.
                // coupon stock decrease end

                // Order Coupon history
                $OrderCouponDetail = new OrderCouponDetail();
                $OrderCouponDetail->order_id = $order->id;
                $OrderCouponDetail->product_order_id = $order->product_order_id;
                $OrderCouponDetail->coupon_id = $Coupon?->id;
                $OrderCouponDetail->coupon_name = $Coupon->coupon_name ?? '-';
                $OrderCouponDetail->coupon_code = $Coupon->coupon_code ?? '-';
                $OrderCouponDetail->coupon_discount_type = $Coupon->coupon_type ?? 'percentage';
                $OrderCouponDetail->coupon_discount_number = SetNumber($Coupon->discount_amount ?? 0);
                $OrderCouponDetail->coupon_discount_amount = \App\Support\Commerce\RecordedRedemptionAmount::forLegacyDiscountColumn($coupon_data['coupon_discount_amount'] ?? 0); // GAP-410: reachable with a partial `coupon_info` now that a foreign id resolves to null.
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
            
                /* GAP-410: no resolved coupon, no record. The row used to be written with the
                   REQUEST's `coupon_id` even when nothing resolved in this store. */
                if ($Coupon) {
                    $OrderCouponDetail->save();
                }

                // Coupon history
                if (isset($Coupon)) {
                    $UserCoupon = new UserCoupon();
                    $UserCoupon->user_id = !empty($requests_data['customer_id']) ? $requests_data['customer_id'] : null;
                    $UserCoupon->coupon_id = $Coupon?->id;
                    /* `P01-C2`: the money the server really gave away, when this handler derived it
                       itself -- the same figure as the `order_coupon_details` writer beside this one, for
                       the reasons in {@see \App\Support\Commerce\AppliedCouponDiscount}.
                       `PRICE-007` residual, owner ruling 2026-12-13: THE FALLBACK HERE WAS
                       `coupon_final_amount`, THE TOTAL LEFT TO PAY -- a subtotal standing in for a discount,
                       at one of only two sites that read it into this column. It is now 0.00 when this
                       handler established nothing, which is what that key already carries on every honest
                       path (`apply_coupon()` publishes a hard-wired 0.00 for it; measured). It is NOT
                       swapped for the sibling `coupon_discount_amount` the other fifteen read: that one
                       carries a real server figure, so aligning them would MOVE an honest record, which the
                       ruling reserves. {@see \App\Support\Commerce\RecordedCouponTotal} */
                    $UserCoupon->amount = \App\Support\Commerce\RecordedCouponTotal::fromServerFigure(
                        isset($ssAppliedCouponDiscount) ? (float) $ssAppliedCouponDiscount : null
                    );
                    $UserCoupon->order_id = $order->id;
                    $UserCoupon->date_used = now();
                
                    /* GAP-410: no resolved coupon, no redemption. Gated EXPLICITLY rather than relying on
                       an enclosing test -- at the relay sites there was none, and the store predicate turned a
                       latent `$Coupon->id`-on-null into a live 500 by making null reachable for the first time. */
                    if ($Coupon) {
                        $UserCoupon->save();
                    }
                }

                $CURRENCY = Utility::GetValueByName('CURRENCY', $store->id);
                $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME', $store->id);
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
                $order_array['coupon']['code'] = $coupon_data['coupon_code'] ?? null;
                $order_array['coupon']['discount_string'] = $discount_string;
                $order_array['coupon']['price'] = SetNumber($coupon_data['coupon_final_amount'] ?? 0);
            } elseif (!empty($requests_data['cartlist']['coupon_code'])) {
                /* `GAP-410` R1: the enclosing `elseif` tests `coupon_code`, the SIBLING key, so this read
                   was `Undefined array key "coupon_info"` -- on the relay a 500 AFTER `$order->save()`
                   and after the billing row, i.e. order and stock written with no response. The origin
                   site in `PaymentService` got this guard from `P4-F064`; it was never carried here. */
                $coupon_data = $requests_data['cartlist']['coupon_info'] ?? null;
                $coupon_data = is_object($coupon_data) ? (array) $coupon_data : $coupon_data;
                $Coupon = !empty($coupon_data['coupon_id'])
                    ? Coupon::where('id', $coupon_data['coupon_id'])->where('store_id', $store->id)->first()
                    : null; // GAP-410: store-scoped; see PaymentService::getProductStatus()'s GAP-413 note.
                if ($Coupon) {
                    // coupon stock decrease end

                    // Order Coupon history
                    $OrderCouponDetail = new OrderCouponDetail();
                    $OrderCouponDetail->order_id = $order->id;
                    $OrderCouponDetail->product_order_id = $order->product_order_id;
                    $OrderCouponDetail->coupon_id = $Coupon?->id;
                    $OrderCouponDetail->coupon_name = $Coupon->coupon_name ?? '-';
                    $OrderCouponDetail->coupon_code = $Coupon->coupon_code ?? '-';
                    $OrderCouponDetail->coupon_discount_type = $Coupon->coupon_type ?? 'percentage';
                    $OrderCouponDetail->coupon_discount_number = SetNumber($Coupon->discount_amount ?? 0);
                    $OrderCouponDetail->coupon_discount_amount = \App\Support\Commerce\RecordedRedemptionAmount::forLegacyDiscountColumn($coupon_data['coupon_discount_amount'] ?? 0); // GAP-410: reachable with a partial `coupon_info` now that a foreign id resolves to null.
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
                
                    /* GAP-410: no resolved coupon, no record. The row used to be written with the
                       REQUEST's `coupon_id` even when nothing resolved in this store. */
                    if ($Coupon) {
                        $OrderCouponDetail->save();
                    }

                    // Coupon history
                    $UserCoupon = new UserCoupon();
                    $UserCoupon->user_id = !empty($request->customer_id) ? $request->customer_id : null;
                    $UserCoupon->coupon_id = $Coupon?->id;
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
                
                    /* GAP-410: no resolved coupon, no redemption. Gated EXPLICITLY rather than relying on
                       an enclosing test -- at the relay sites there was none, and the store predicate turned a
                       latent `$Coupon->id`-on-null into a live 500 by making null reachable for the first time. */
                    if ($Coupon) {
                        $UserCoupon->save();
                    }
                }


                $CURRENCY = Utility::GetValueByName('CURRENCY');
                $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME');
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
                $order_array['coupon']['code'] = $coupon_data['coupon_code'] ?? null;
                $order_array['coupon']['discount_string'] = $discount_string ?? null;
                $order_array['coupon']['price'] = SetNumber($coupon_data['coupon_final_amount'] ?? 0.00);
            }
            // add in Order Coupon Detail table end
            if (isset($requests_data['tax_id_value'])) {
                $taxes = TaxMethod::where('tax_id', $request['tax_id_value'])->where('store_id', $store->id)->orderBy('priority', 'asc')->get();
                $other_info = !is_array($requests_data['billing_info']) ? json_decode($requests_data['billing_info']) : $requests_data['billing_info'];
                $country = !empty($other_info->delivery_country) ? $other_info->delivery_country : '';
                $state_id = !empty($other_info->delivery_state) ? $other_info->delivery_state : '';
                $city_id = !empty($other_info->delivery_city) ? $other_info->delivery_city : '';
                foreach ($taxes as $tax) {
                    $countryMatch = (!$tax->country_id || $country == $tax->country_id);
                    $stateMatch = (!$tax->state_id || $state_id == $tax->state_id);
                    $cityMatch = (!$tax->city_id || $city_id == $tax->city_id);

                    if ($countryMatch && $stateMatch && $cityMatch) {
                        $OrderTaxDetail = new OrderTaxDetail();
                        $OrderTaxDetail->order_id = $order->id;
                        $OrderTaxDetail->product_order_id = $order->product_order_id;
                        $OrderTaxDetail->tax_id = $tax->id;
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

            // Compensate the inventory this request consumed before the
            // boundary opened. Without this, a failed order write left stock
            // decremented with no order to account for it.
            $this->restoreStockDecrements($appliedStockChanges);

            \Log::critical('Order write failed and was rolled back; stock decrements were given back', [
                'store_id' => $store->id ?? null,
                'payment_type' => $requests_data['payment_type'] ?? null,
                'restored_lines' => count($appliedStockChanges),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

/*
|--------------------------------------------------------------------------
| Store notification
|--------------------------------------------------------------------------
*/
\Log::info('Before StoreNotificationService', [
    'order_id' => $order->id,
    'store_id' => $order->store_id,
]);

$result = app(\App\Services\StoreNotificationService::class)
    ->orderCreated($order);

\Log::info('After StoreNotificationService', [
    'notification_id' => $result?->id,
]);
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
        $other_info = $request->billing_info;

        //Order Mail
        $order_email = $OrderBillingDetail->email ?? (!empty($other_info->email) ? $other_info->email : '');
        $owner = User::find($store->created_by);
        $owner_email = $owner->email;
        $order_id = Crypt::encrypt($order->id);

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
        // add in Order Tax Detail table end
        event(new GetProductStatus($OrderBillingDetail, $order, $owner));
        if (auth('customers')->user() && module_is_active('ProductAffiliate')) {
            Utility::affiliateTransaction($order);
        }
        if (!empty($order) && !empty($OrderBillingDetail)) {

            // $order_array['order_id'] = $order->id;
            // $cart_array = [];
            // $cart_json = json_encode($cart_array);
            // Cookie::queue('cart', $cart_json, 1440);
            $cart = Cookie::get('cart');
            $cart = Cart::forGuestCookie($cart)->delete();
            if (auth('customers')->user()) {
                event(new AddRewardClubPoint($requests_data, $order, $slug));
            }

            // P1-ORD-13: the thank-you page resolves the PRIMARY KEY this session placed, because
            // `product_order_id` is a bare timestamp two same-second orders in one store share --
            // the number alone showed one buyer the other's order, and after P1-ORD-08 refused both.
            \App\Services\OrderCompleteBinding::remember($order->id);
            return redirect()->route('order.complete', $slug)->with('data', $order->product_order_id);
        } else {
            return $this->error(['message' => 'Somthing went wrong.']);
        }
    }

    public function getWhatsappUrl(Request $request, $slug)
    {
        $store = getStore($slug);

        // P1-SEC-22 a. This route is anonymous and, for `data[type]=telegram`, makes the server post to the merchant's Telegram bot. Both
        // refusals are 404/403 and not the JSON envelope below: the only page that calls it (the payment page for the method) is reached
        // only when the method is switched on, so a refusal here is never a shopper's mistake. An unknown slug used to be a 500.
        if (! $store) {
            abort(404);
        }

        $relay = ($request->input('data.type') === 'telegram') ? 'is_telegram_enabled' : 'is_whatsapp_enabled';

        if (\App\Models\Utility::GetValueByName($relay, $store->id) !== 'on') {
            abort(403);
        }

        $requests_data = Session::get('request_data');
        $telegram_access_token = \App\Models\Utility::GetValueByName('telegram_access_token', $store->id);
        $telegram_chat_id = \App\Models\Utility::GetValueByName('telegram_chat_id', $store->id);
        $whatsapp_number = \App\Models\Utility::GetValueByName('whatsapp_number', $store->id);
        $cartlist_final_price = 0;
        $final_price = 0;
        $customer_id = $requests_data['customer_id'] ?? 0;
        $cartOwnerId = (int) (auth('customers')->id() ?? 0);

        // cart list api call
        if (!auth('customers')->user()) {
            $response = Cart::cart_list_cookie($request->all(), $store->id);
            $response = json_decode(json_encode($response));
            $cartlist = (array) $response->data;

            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART, AND "Cart is empty." IS THEN A
                 * FALSE SENTENCE ABOUT A BASKET THE SHOPPER CAN SEE A LINE IN. The readers now EXCLUDE a line
                 * whose product provably belongs to another store, so a basket every line of which is foreign
                 * arrives here empty. GuardsGatewayReturn::emptyBasketForeignRefusal() carries the argument;
                 * the rows are asked directly because the priced basket no longer holds the evidence.
                 *
                 * BOUNDED BY THE `empty()` ABOVE, which is the ruling itself: a MIXED basket keeps its own
                 * lines, is priced for them and must COMPLETE, so it never reaches this branch.
                 */
                if ($this->foreignCartRowsOf($store) !== []) {
                    return $this->error(['message' => __('Your cart contains an item this store does not sell. Please review your cart and try again.')]);
                }

                return $this->error(['message' => 'Cart is empty.']);
            }

            $cartlist_final_price = !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0;
            $final_price = $cartlist['final_price'] - $cartlist['tax_price'];
            $billing = (isset($requests_data['billing_info']) && is_string($requests_data['billing_info'])) ? json_decode($requests_data['billing_info'], true) : ($requests_data['billing_info'] ?? []);

            $taxes = !empty($cartlist['tax_info']) ? $cartlist['tax_info'] : '';
            $products = $cartlist['product_list'];
        } elseif (!empty($customer_id)) {
            $cart_list['customer_id'] = $customer_id;
            if (is_array($requests_data)) {
                // Merge $requests_data into the request
                $request->merge($requests_data);
            }
            $cartt = new ApiController();
            $cartlist_response = $cartt->cart_list($request, $slug);
            $cartlist = (array) $cartlist_response->getData()->data;

            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART, AND "Cart is empty." IS THEN A
                 * FALSE SENTENCE ABOUT A BASKET THE SHOPPER CAN SEE A LINE IN. The readers now EXCLUDE a line
                 * whose product provably belongs to another store, so a basket every line of which is foreign
                 * arrives here empty. GuardsGatewayReturn::emptyBasketForeignRefusal() carries the argument;
                 * the rows are asked directly because the priced basket no longer holds the evidence.
                 *
                 * BOUNDED BY THE `empty()` ABOVE, which is the ruling itself: a MIXED basket keeps its own
                 * lines, is priced for them and must COMPLETE, so it never reaches this branch.
                 */
                if ($this->foreignCartRowsOf($store) !== []) {
                    return $this->error(['message' => __('Your cart contains an item this store does not sell. Please review your cart and try again.')]);
                }

                return Utility::error(['message' => 'Cart is empty.']);
            }

            $cartlist_final_price = !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0;
            $final_price = $cartlist['final_price'] - $cartlist['tax_price'];
            $billing = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
            // $billing = $request->billing_info;
            $taxes = !empty($cartlist['tax_info']) ? $cartlist['tax_info'] : '';
            $products = $cartlist['product_list'];
        } else {
            return Utility::error(['message' => 'User not found.']);
        }

        $prodduct_id_array = [];
        if (!empty($products)) {
            foreach ($products as $key => $product) {
                $prodduct_id_array[] = $product->product_id;

                $product_id = $product->product_id;
                $variant_id = $product->variant_id;
                $qtyy = !empty($product->qty) ? $product->qty : 0;

                $Product = Product::where('id', $product_id)->first();
                if (!empty($product_id) && !empty($variant_id) && $product_id != 0 && $variant_id != 0) {
                    $ProductStock = ProductVariant::where('id', $variant_id)->where('product_id', $product_id)->first();
                    if (!empty($ProductStock)) {
                        // CHECKED, NOT DECREMENTED. This route is anonymous and
                        // creates no order, so decrementing here let any caller
                        // destroy a store's inventory, and double-counted every
                        // real WhatsApp order. See assertStockAvailable().
                        // DO NOT RETURN AN ERROR HERE. This method's contract is to
                        // return a bare URL string (see `return $url;` at the end), and its
                        // only caller -- resources/views/payment/whatsapp.blade.php -- opens
                        // a browser window on whatever comes back. $this->error() answers
                        // HTTP 200 with a JSON envelope (app/Traits/ApiResponser.php:54-60),
                        // so the caller's success branch ran and the shopper got a window
                        // full of serialised JSON instead of a WhatsApp link.
                        //
                        // There is nothing here to refuse: this route writes no Order, and
                        // the lines processed before this one have already had their cart
                        // rows deleted. The shortfall is recorded and the URL is still
                        // built. A shopper-visible refusal belongs on the order-writing
                        // whatsapp() path, before anything is destroyed -- not on a URL
                        // builder.
                        if ($stockFailure = $this->assertStockAvailable('variant', $ProductStock, $qtyy)) {
                            \Illuminate\Support\Facades\Log::warning(
                                'WhatsApp URL built for a cart line that is short on stock',
                                ['kind' => 'variant', 'model_id' => $ProductStock->id ?? null, 'requested_quantity' => $qtyy]
                            );
                        }
                        $pro_qty[] = $product->qty . ' x ' . $product->name . '-' . $product->variant_name;

                        $lists[] = array(
                            'quantity' => $product->qty,
                            'product_name' => $product->name,
                            'variant_name' => $product->variant_name,
                            'item_total' => $product->final_price * $product->qty,
                        );
                    } else {
                        return Utility::error(['message' => 'Product not found .']);
                    }
                } elseif (!empty($product_id) && $product_id != 0) {
                    if (!empty($Product)) {
                        // CHECKED, NOT DECREMENTED. See the note above and
                        // assertStockAvailable().
                        // DO NOT RETURN AN ERROR HERE. This method's contract is to
                        // return a bare URL string (see `return $url;` at the end), and its
                        // only caller -- resources/views/payment/whatsapp.blade.php -- opens
                        // a browser window on whatever comes back. $this->error() answers
                        // HTTP 200 with a JSON envelope (app/Traits/ApiResponser.php:54-60),
                        // so the caller's success branch ran and the shopper got a window
                        // full of serialised JSON instead of a WhatsApp link.
                        //
                        // There is nothing here to refuse: this route writes no Order, and
                        // the lines processed before this one have already had their cart
                        // rows deleted. The shortfall is recorded and the URL is still
                        // built. A shopper-visible refusal belongs on the order-writing
                        // whatsapp() path, before anything is destroyed -- not on a URL
                        // builder.
                        if ($stockFailure = $this->assertStockAvailable('product', $Product, $qtyy)) {
                            \Illuminate\Support\Facades\Log::warning(
                                'WhatsApp URL built for a cart line that is short on stock',
                                ['kind' => 'product', 'model_id' => $Product->id ?? null, 'requested_quantity' => $qtyy]
                            );
                        }
                        $pro_qty[] = $product->qty . ' x ' . $product->name;

                        $lists[] = array(
                            'quantity' => $product->qty,
                            'product_name' => $product->name,
                            'item_total' => $product->final_price * $product->qty,
                        );

                    } else {
                        return Utility::error(['message' => 'Product not found .']);
                    }
                } else {
                    return Utility::error(['message' => 'Please fill proper product json field .']);
                }
                // P1-SEC-21 (a). The owner of the lines being cleared is the AUTHENTICATED customer, never
                // the body's: on the guest arm nothing overwrites `customer_id`, so a guest holding product
                // P in their own basket could post `customer_id=<victim>` and delete the victim's line for
                // P in this store. A guest has nothing of their own to clear here (guest rows carry
                // customer_id 0, which the old `IS NULL` lookup never matched), so with no customer this is
                // skipped -- NOT run with 0, which would delete every guest's rows for the product.
                if ($cartOwnerId > 0) {
                    Cart::forCustomer($cartOwnerId)->where('product_id', $product_id)->where('variant_id', $variant_id)->where('store_id', $store->id)->delete();
                }
            }
        }
        $item_variable = '';
        $qty_total = 0;
        $sub_total = 0;
        $total_tax = 0;
        $tax_price = 0;
        if (!empty($taxes)) {
            foreach ($taxes as $key => $tax) {
                $tax_price += $tax->tax_price;
            }
        }
        $delivery_price = 0;
        // dilivery api call
        $whatsapp_item_variable = \App\Models\Utility::GetValueByName('whatsapp_item_variable', $store->id);
        foreach ($lists as $l) {
            $arrList = [
                'quantity' => $l['quantity'],
                'product_name' => $l['product_name'],
                'item_total' => ($l['item_total']),
            ];

            if (isset($l['variant_name']) && !empty($l['variant_name'])) {
                $arrList['variant_name'] = $l['variant_name'];
            }

            $resp = Utility::replaceVariable($whatsapp_item_variable, $arrList);
            $resp = str_replace('-  ', '', $resp);
            $item_variable .= $resp . PHP_EOL;

            $qty_total = $qty_total + $l['quantity'];
            $sub_total += $l['item_total'] * $l['quantity'];
        }
        $total_price = (floatval($requests_data['cartlist_final_price']));
        $other_info = !is_array($requests_data['billing_info']) ? json_decode($requests_data['billing_info']) : $requests_data['billing_info'];
        $arr = [
            'store_name' => $store->name,
            'order_no' => !empty($request['data']['order_id']) ? $request['data']['order_id'] : '1',
            'customer_name' => !empty($other_info->firstname) ? $other_info->firstname : '-',
            'billing_address' => !empty($other_info->billing_address) ? $other_info->billing_address : '-',
            'billing_country' => !empty($other_info->billing_country) ? $other_info->billing_country : '-',
            'billing_city' => !empty($other_info->billing_city) ? $other_info->billing_city : '-',
            'billing_postalcode' => !empty($other_info->billing_postecode) ? $other_info->billing_postecode : '-',
            'shipping_address' => !empty($other_info->delivery_address) ? $other_info->delivery_address : '-',
            'shipping_country' => !empty($other_info->delivery_country) ? $other_info->delivery_country : '-',
            'shipping_city' => !empty($other_info->delivery_city) ? $other_info->delivery_city : '-',
            'shipping_postalcode' => !empty($other_info->delivery_postcode) ? $other_info->delivery_postcode : '-',
            'item_variable' => $item_variable,
            'qty_total' => $qty_total,
            'sub_total' => ($sub_total),
            'shipping_amount' => (!empty($delivery_price) ? $delivery_price : '0'),
            'total_tax' => ($tax_price),
            'final_total' => $total_price,
        ];
        // P1-SEC-21 (b). With no arguments getAdminAllSetting() resolves the user from `auth()->user()` (the
        // `web` guard -- null for every storefront shopper) and falls through to the LOWEST-ID MERCHANT ON
        // THE PLATFORM, so every store's order message used the first merchant's `whatsapp_content`.
        // Read by name AND store, like the other settings this handler reads (`whatsapp_number`,
        // `telegram_*`, `whatsapp_item_variable`): NOT through getAdminAllSetting($owner, $store), which also
        // filters on `created_by`, and SettingController::customMassage upserts on [name, store_id] and
        // stamps `created_by` with whoever saved last -- a template saved by a staff member would be missed.
        $resp = Utility::replaceVariable(Utility::GetValueByName('whatsapp_content', $store->id), $arr) ?? null;

        if ($request['data']['type'] == 'telegram') {
            $this->sendTelegramOrderMessage($telegram_access_token, $telegram_chat_id, $resp, $store->id);

            // P1-SEC-17 F1. This used to return the request URL it had just posted to --
            // `https://api.telegram.org/bot<TOKEN>/sendMessage` -- to an ANONYMOUS caller. The only
            // page that calls this for Telegram (resources/views/payment/telegram.blade.php) stores
            // the body in a hidden input that nothing reads; the message is sent here, by the server.
            // So the body had no use except to hand out the merchant's bot token. The WhatsApp branch
            // below still returns its link, which the WhatsApp page does open.
            $url = '';
        } else {
            $url = 'https://api.whatsapp.com/send?phone=' . $whatsapp_number . '&text=' . urlencode(string: $resp);
        }
        $new_order_id = str_replace('#', '', $request->order_id);
        return $url;
    }

    /**
     * Post the order text to the merchant's Telegram bot. P1-SEC-17 F1.
     *
     * Through the Http client, not `file_get_contents()`, for two reasons that are both about the
     * token. A refused call (a revoked or mistyped token answers 401) made `file_get_contents()`
     * raise a PHP warning whose MESSAGE is the full request URL, i.e. the bot token, and that text
     * became the exception message -- which is written to the log and reported to the error
     * tracker. And a connection error from the Http client carries the URL too, so a failure is
     * recorded here by CLASS and status only, never by message and never as the exception object.
     *
     * A failure no longer fails the request: the shopper's page ignores the answer (it has no error
     * handler) and the order itself is written by whatsapp(), not here.
     */
    private function sendTelegramOrderMessage($token, $chatId, $text, $storeId): void
    {
        if (empty($token) || empty($chatId)) {
            \Illuminate\Support\Facades\Log::warning('Telegram order message not sent: the store has no bot token or chat id', [
                'store_id' => $storeId,
            ]);

            return;
        }

        try {
            $answer = \Illuminate\Support\Facades\Http::asForm()
                ->timeout(10)
                ->post('https://api.telegram.org/bot' . $token . '/sendMessage', [
                    'chat_id' => $chatId,
                    'text' => $text,
                ]);

            if (! $answer->successful()) {
                \Illuminate\Support\Facades\Log::warning('Telegram refused an order message', [
                    'store_id' => $storeId,
                    'status' => $answer->status(),
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Telegram order message could not be sent', [
                'store_id' => $storeId,
                'class' => get_class($e),
            ]);
        }
    }



    /**
     * THE WHATSAPP / TELEGRAM ORDER WRITER. P01-COMMERCE-SEC-02.
     * =========================================================================================
     *
     * WHY THIS ONE KEEPS ITS `$request->all()` FALLBACK when the seven gateway returns lost
     * theirs. It is not only a return. Three views post to this route
     * (`POST {storeSlug?}/whatsapp` and `{storeSlug?}/telegram`, routes/customer.php:179-180):
     * resources/views/payment/whatsapp.blade.php:42 is a genuine return with stored state, while
     * front_end/sections/payment_list.blade.php:21 and front_end/pages/checkout.blade.php:191
     * post from the checkout page WITHOUT passing through processOrder(), so no server state
     * exists for them to read. Requiring stored state would refuse a live payment method, which
     * is the one thing the preserve-first rule does not allow a security fix to do quietly.
     *
     * SO THE BOUNDARY IS DRAWN PER FIELD INSTEAD, and the three fields that decide WHOSE order
     * this is, and in WHICH store, stop being the caller's:
     *
     *   1. THE STORE IS THE URL'S, NOT THE BODY'S. The method received `$slug` from the route and
     *      then overwrote it with `$requests_data['slug']` -- so a POST to storeA's URL carrying
     *      `slug=storeB` wrote storeB's order, read storeB's settings and emptied carts in
     *      storeB. Every legitimate caller builds this URL with its own slug
     *      (`route('user.whatsapp', $slug)` in all three views), so the route parameter is both
     *      the authoritative value and the one already being sent. The body is consulted ONLY
     *      when the route carries no slug -- `{storeSlug?}` is optional -- and a mismatch is
     *      logged rather than silently preferred.
     *
     *   2. THE CUSTOMER IS THE PRINCIPAL'S OR THE STORED STATE'S, NEVER THE BODY'S. This is the
     *      same defect 0eee8524 closed on the gateway returns, still live here: the
     *      `$request->merge($requests_data)` below sits on the AUTHENTICATED arm only, so for a
     *      guest every later `$request->customer_id` was the POSTED one -- it became
     *      `orders.customer_id`, the `product_order_id`, and the `customer_id` of every row in
     *      `$cartLinesToClear`. A guest could post a victim's id and write an order owned by the
     *      victim while emptying that victim's basket in this store.
     *
     *   3. The shipping method was already closed one leg deeper, at the
     *      CartController::get_shipping_method chokepoint (0ad3f7e0), so a posted `method_id`
     *      can no longer price this checkout from another tenant's table or below zero.
     *
     * WHAT WAS ALREADY SAFE HERE, and is left alone: every money figure is read from the
     * SERVER's cart (Cart::cart_list_cookie / ApiController::cart_list), the tax comes from
     * OrderTaxResolver, the stock loop is atomic with give-back, the order row and its four
     * children commit in one transaction, and payment_status is derived through
     * PaymentVerificationService. Those are P01-SEC-14's, not this package's.
     */
    public function whatsapp(Request $request, $slug)
    {
        $storedState = Session::get('request_data');
        $hasStoredState = is_array($storedState) && $storedState !== [];

        $requests_data = $hasStoredState ? $storedState : $request->all();

        /*
         * THE ROUTE'S SLUG WINS. See point 1 in the method docblock. `$slug` is the route
         * parameter as declared by `{storeSlug?}`; the body is the fallback for the case where
         * the optional parameter is genuinely absent.
         */
        $routeSlug = is_string($slug) ? trim($slug) : '';
        $bodySlug = !empty($requests_data['slug']) ? (string) $requests_data['slug'] : '';

        /*
         * A PRESENT-BUT-BLANK SEGMENT IS AN UNKNOWN STORE, NOT AN ABSENT PARAMETER — and until
         * 2026-12-04 it fell through to `$bodySlug` and sold. Found by an independent review of the
         * change that put `LapsedSubscriptionSellingGuard` on this route.
         *
         * `POST /%20/whatsapp` with `slug=<lapsed store>` in the body: the guard ahead of this
         * handler has a blank route segment, resolves nothing and fails open (it must, so that an
         * unreadable store can never refuse a paid-up one), and this method then took the store
         * from REQUEST INPUT and wrote the order on a store past its grace period. The fix belongs
         * here rather than in the guard, because the guard's contract is that the store comes from
         * the route — teaching it to read the body would be the defect CLAUDE.md §1 records four
         * times over.
         *
         * THE DOCUMENTED FALLBACK IS PRESERVED. Point 1 of the docblock above says the body is
         * consulted only when the optional parameter is genuinely absent, and that is still true:
         * `$slug` is then not a string at all, `$routeSlug` is `''` through the `is_string` arm,
         * and the fallback runs. What is refused is a segment that WAS sent and holds nothing but
         * whitespace, which no legitimate caller produces — the shipped forms build their action
         * with `route('user.whatsapp', $slug)`.
         */
        if (is_string($slug) && $routeSlug === '' && trim($slug) !== $slug) {
            return $this->error(['message' => __('Store not found.')]);
        }

        if ($routeSlug !== '' && $bodySlug !== '' && $routeSlug !== $bodySlug) {
            \Illuminate\Support\Facades\Log::warning('Whatsapp order writer: posted slug does not match the route slug; the route wins.', [
                'route_slug' => $routeSlug,
                'posted_slug' => $bodySlug,
                'path' => $request->path(),
                'ip' => $request->ip(),
                'authenticated_customer' => optional(auth('customers')->user())->id,
                'had_stored_state' => $hasStoredState,
            ]);
        }

        $slug = $routeSlug !== '' ? $routeSlug : $bodySlug;
        $store = getStore($slug);

        if (empty($store)) {
            return $this->error(['message' => __('Store not found.')]);
        }

        /*
         * GAP-389. THE CHANNEL IS THE MATCHED ROUTE'S, AND THE STORE MUST OFFER IT.
         *
         * Both additions, before anything is priced, destroyed or locked -- and before
         * `Session::forget('request_data')` below, so a shopper refused here can retry the moment
         * the merchant switches the channel on. The reasoning, the two refusal reasons and why the
         * route rather than the body decides the channel are all in the gate's own class,
         * App\Support\Commerce\RelayChannel; the gate that already existed on the adjacent
         * `get-massage` route is getWhatsappUrl(). Answered with the JSON envelope this method uses
         * ($this->error() is HTTP 200 {status: 0}), because the only browser caller is the AJAX in
         * payment/{whatsapp,telegram}.blade.php and it reads `status`.
         */
        if ($ssRelayRefusal = \App\Support\Commerce\RelayChannel::refusalFor($request, $store->id, $requests_data['payment_type'] ?? null)) {
            return $this->error(['message' => __($ssRelayRefusal)]);
        }

        /*
         * And the state agrees with it from here on. `$requests_data['slug']` is read again lower
         * down -- it is merged into the request for the two apply_coupon() calls -- so leaving
         * the body's value in place would have the handler resolving one store for the order and
         * passing another store's slug around inside it. apply_coupon() happens to scope on its
         * own `$slug` ARGUMENT (ApiController.php:3714), which is this one, so nothing was
         * exploitable through it; the divergence is removed rather than left for the next reader
         * to re-derive.
         */
        $requests_data['slug'] = $slug;

        /*
         * AND ON THE FALLBACK PATH THE CALLER DOES NOT SET THE SHIPPING FIGURE THE CART IS
         * PRICED WITH. Traced end to end by an adversarial review of this package:
         *
         *   $requests_data = $request->all()                          (no stored state)
         *     -> Cart::cart_list_cookie($requests_data, $store->id)
         *     -> app/Models/Cart.php:199  $shipping_price = (int) ($data['shipping_final_price'] ?? 0)
         *     -> Cart.php:621             $final_total = ... + $shipping_price + ...
         *     -> Cart.php:635             $cart_array['total_sub_price'] = SetNumber($final_total)
         *     -> $final_sub_total_price   -> $order->product_price
         *
         * So one extra field on the direct checkout post moved `orders.product_price` to any
         * value the caller liked. `orders.final_price` is NOT affected -- it is built from
         * `total_final_price`, which excludes the shipping term -- so this is a recorded-total
         * defect rather than a payable one, and it is reported as that.
         *
         * ZEROED ONLY WHEN THERE IS NO STORED STATE. On the stored-state arm the value is the
         * server's own, written by prepareFinalRequestData() (:1716-1758) from processShipping();
         * zeroing it unconditionally would change `orders.product_price` for every legitimate
         * WhatsApp return. This is the same one-line pattern processOrder() already uses at
         * :1082, for the same reason, with the same comment: it removes only the caller's.
         */
        if (! $hasStoredState) {
            $requests_data['shipping_final_price'] = 0;
            $request->merge(['shipping_final_price' => 0]);
        }

        Session::forget('request_data');

        // The page that calls this posts neither the address nor the delivery method, so a guest's
        // order was written without the delivery charge the checkout had shown.
        if ($hasStoredState) {
            $this->adoptStoredCheckoutState($request, $storedState);
        }

        /*
         * THE ORDER'S OWNER. See point 2 in the method docblock. An authenticated shopper is
         * themselves; otherwise it is whatever the SERVER stored at initiation -- '' for a real
         * guest -- and never what arrived in the body. Pinned onto the request too, because the
         * guest arm below reads `$request->customer_id` directly in four places and no merge
         * runs on it.
         */
        $authenticatedCustomerId = optional(auth('customers')->user())->id;
        $customer_id = $authenticatedCustomerId
            ?? ($hasStoredState ? ($storedState['customer_id'] ?? '') : '');
        $requests_data['customer_id'] = $customer_id;
        $request->merge(['customer_id' => $customer_id]);

        // D6 STAGE 1, found by the independent review: a multipart FILE part named `customer_id` replaces the id merged just
        // above in `Request::all()`, and every `$request->customer_id` below -- the three order notes, whose `customer_id` is a
        // foreign key -- then reads the file. See customerIdTheIntakeCannotTrust(). Answered with the JSON envelope every other
        // refusal in this method uses: its only browser caller is the AJAX in `payment/whatsapp.blade.php`, which reads `status`.
        if ($this->customerIdTheIntakeCannotTrust($request, $customer_id)) {
            return $this->error(['message' => __('Something went wrong.')]);
        }

        /*
         * F95. ONE BASKET, ONE ORDER -- a mutex over the read-then-write, which this intake had
         * nothing of.
         *
         * `POST {storeSlug?}/whatsapp` and `/telegram` both reach this method, which writes an
         * order and decrements stock, and reading all 903 lines of it established NO replay guard
         * of any kind: no `claimGatewayReturn`, no `Cache::lock`, no `Cache::add`, no lookup of an
         * existing order. The route declared immediately above these two in `routes/customer.php`
         * writes nothing and IS throttled.
         *
         * THE RACE, WHICH IS WHAT THIS CLOSES. Two concurrent posts both read a non-empty cart
         * before either delete runs, so one basket becomes two orders and two stock decrements.
         * The SEQUENTIAL case was already handled incidentally -- the cart rows are gone, so the
         * second attempt answers "Cart is empty." -- which is why the lock is a mutex and not a
         * refusal rule: it stops a lost update and refuses nothing anybody does deliberately.
         *
         * THE RATE IS NOT SET HERE, deliberately. F95's other half is that these two routes carry
         * no throttle. Choosing one needs real traffic data this environment does not have, and a
         * limit set too low answers 429 on a legitimate checkout. That stays the owner's decision;
         * the one-line change is written down in the ledger so it needs no re-derivation.
         *
         * WHY A LOCK AND NOT A NONCE. A nonce-based replay guard cannot exist on this path:
         * WhatsApp and Telegram intake must accept a post with no prior session, which is why
         * `$requests_data` falls back to `$request->all()`. A lock needs nothing the caller has to
         * have brought with them.
         *
         * THE KEY IS THE PRINCIPAL'S OWN BASKET, derived from the authenticated customer or the
         * cart cookie -- never from the body. A key taken from request input would let one caller
         * block another's checkout, which is the opposite of what this is for. A caller with
         * neither identity has no basket for the cart read to find, so the lock is skipped rather
         * than taken on an empty string that every such caller would share.
         *
         * THE PRECEDENT IS THIS FILE'S OWN: `getPaymeraStatus()` takes
         * `Cache::lock('paymera_lock_' . $orderId)` around its writer, and every gateway return
         * takes a `claimGatewayReturn()` claim. This path was the one with neither.
         */
        $ssIntakePrincipal = $authenticatedCustomerId
            ? 'customer:' . $authenticatedCustomerId
            : (is_string(\Cookie::get('cart')) && \Cookie::get('cart') !== '' ? 'guest:' . \Cookie::get('cart') : '');

        $ssIntakeLock = null;

        if ($ssIntakePrincipal !== '') {
            $ssIntakeLock = Cache::lock('ss_order_intake:' . (int) $store->id . ':' . $ssIntakePrincipal, 30);

            if (! $ssIntakeLock->get()) {
                \Illuminate\Support\Facades\Log::warning('Order intake refused: this basket is already being written.', [
                    'path' => $request->path(),
                    'store_id' => $store->id,
                    'authenticated_customer' => $authenticatedCustomerId,
                ]);

                return $this->error(['message' => __('This order is already being processed. Please wait a moment before trying again.')]);
            }
        }

        try {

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
         * The predicate's TEXT is unchanged but its MEANING is not: the query this replaced filtered
         * `type = 'admin'`, so the `if` below could not fail. `ownerOf()` applies no type filter, which is why
         * this site initialises `$plan` itself. See App\Support\Commerce\StorePlan.
         */
        $user = \App\Support\Commerce\StorePlan::ownerOf($store);
        $plan = null;
        if ($user && $user->type == 'admin') {
            $plan = Plan::find($user->plan_id);
        }

        /*
         * `$plan->shipping_method` is read three times below and `$plan` was only ever assigned
         * inside the `type == 'admin'` test above -- so on a platform whose admin row is missing
         * or is not of that type, this method died on a null property read instead of saying
         * anything. Shipping is simply off when there is no plan to read it from.
         */
        $planShippingMethod = $plan->shipping_method ?? 'off';
        if (!auth('customers')->user()) {
            if ($request->coupon_code != null) {
                /* `GAP-410` R2: `['coupon_id']` on a `coupon_info` the caller need not post was
                   `Undefined array key`; the predicate was added by GAP-413/410 and the NULL was not. */
                $coupon = Coupon::where('id', $request->coupon_info['coupon_id'] ?? 0)->where('store_id', $store->id)->first();
                /* `GAP-410` R2: a foreign or absent id resolves to NULL here now that the predicate
                   exists, so the bare call was a fatal -- the same mistake class the writer half of
                   this fix exists to avoid. No coupon means no prior uses. */
                $coupon_email = $coupon?->PerUsesCouponCount() ?? [];
                $i = 0;
                foreach ($coupon_email as $email) {
                    if ($email == $request->billing_info['email']) {
                        $i++;
                    }
                }

                if (!empty($coupon->coupon_limit_user)) {
                    if ($i >= $coupon->coupon_limit_user) {
                        return $this->error(['message' => 'This coupon has expired.']);
                    }
                }
            }
        }
        /*
         * `P04-P2-02`, SECOND SLICE -- **OBSERVE, AND FOR THE SAME REASON AS THE WEB CHECKOUT.**
         *
         * This site was classified PRE-capture and given a refusal, which was right about safety and wrong
         * about the action. The rule in this application's order writers is **refuse the DISCOUNT, not the
         * ORDER** -- `WebCheckoutCouponRedemptionTest::
         * test_a_one_per_shopper_coupon_cannot_be_used_twice_through_the_web_checkout` states it in its own
         * premise and went red against a refusal on the sibling path. No existing test pins it HERE, which
         * is exactly why it is written down: diverging would mean a shopper ordering over WhatsApp or
         * Telegram loses their order where a web shopper keeps theirs, decided by nothing but which
         * handler a lane happened to have a red test for.
         *
         * So the verdict is RECORDED and not acted on, which still buys the TOTAL cap (compared nowhere on
         * this path), a signed-in shopper's cap (the wrapper above is guest-only), and a normalised e-mail.
         */
        if (!empty($store) && $request->coupon_code != null) {
            app(\App\Services\CouponRedemptionGuard::class)->observe(
                $store,
                is_scalar($request->coupon_code) ? trim((string) $request->coupon_code) : null,
                auth('customers')->id(),
                is_array($request->billing_info) ? ($request->billing_info['email'] ?? null) : null,
                null,
                'PaymentController::whatsapp'
            );
        }
        if (!auth('customers')->user()) {
            $rules = [
                'billing_info' => 'required',
                'payment_type' => 'required',
                //'delivery_id' => 'required',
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
        // cart list api
        if (!auth('customers')->user()) {

            $response = Cart::cart_list_cookie($requests_data, $store->id);

            $response = json_decode(json_encode($response));
            $cartlist = (array) $response->data;
            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART, AND "Cart is empty." IS THEN A
                 * FALSE SENTENCE ABOUT A BASKET THE SHOPPER CAN SEE A LINE IN. The readers now EXCLUDE a line
                 * whose product provably belongs to another store, so a basket every line of which is foreign
                 * arrives here empty. GuardsGatewayReturn::emptyBasketForeignRefusal() carries the argument;
                 * the rows are asked directly because the priced basket no longer holds the evidence.
                 *
                 * BOUNDED BY THE `empty()` ABOVE, which is the ruling itself: a MIXED basket keeps its own
                 * lines, is priced for them and must COMPLETE, so it never reaches this branch.
                 */
                if ($this->foreignCartRowsOf($store) !== []) {
                    return $this->error(['message' => __('Your cart contains an item this store does not sell. Please review your cart and try again.')]);
                }

                return $this->error(['message' => 'Cart is empty.']);
            }
            $cartlist_final_price = !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0;
            $final_sub_total_price = !empty($cartlist['total_sub_price']) ? $cartlist['total_sub_price'] : 0;
            $final_price = $response->data->total_final_price;
            // SERVER-DERIVED tax. Previously `$requests_data['tax_price']`, i.e.
            // whatever the customer posted at checkout, which went straight into
            // $order->tax_price and into the charged final_price below.
            $tax_price = $this->taxResolver()->resolve($cartlist);
            $this->taxResolver()->recordClientSuppliedTax(
                $requests_data['tax_price'] ?? null,
                $tax_price,
                __METHOD__ . '(guest)'
            );
            $billing = $requests_data['billing_info'];

            $products = $cartlist['product_list'];
        } elseif (!empty($customer_id)) {
            $cart_list['customer_id'] = $customer_id;
            if (is_array($requests_data)) {
                // Merge $requests_data into the request
                $request->merge($requests_data);
            }
            $cartt = new ApiController();
            $cartlist_response = $cartt->cart_list($request, $slug);
            $cartlist = (array) $cartlist_response->getData()->data;
            if (empty($cartlist['product_list'])) {
                /*
                 * GAP-280 (A). AN EMPTY BASKET IS NOT ALWAYS AN EMPTY CART, AND "Cart is empty." IS THEN A
                 * FALSE SENTENCE ABOUT A BASKET THE SHOPPER CAN SEE A LINE IN. The readers now EXCLUDE a line
                 * whose product provably belongs to another store, so a basket every line of which is foreign
                 * arrives here empty. GuardsGatewayReturn::emptyBasketForeignRefusal() carries the argument;
                 * the rows are asked directly because the priced basket no longer holds the evidence.
                 *
                 * BOUNDED BY THE `empty()` ABOVE, which is the ruling itself: a MIXED basket keeps its own
                 * lines, is priced for them and must COMPLETE, so it never reaches this branch.
                 */
                if ($this->foreignCartRowsOf($store) !== []) {
                    return $this->error(['message' => __('Your cart contains an item this store does not sell. Please review your cart and try again.')]);
                }

                return $this->error(['message' => 'Cart is empty.']);
            }

            $cartlist_final_price = !empty($cartlist['final_price']) ? $cartlist['final_price'] : 0;
            $final_sub_total_price = !empty($cartlist['total_sub_price']) ? $cartlist['total_sub_price'] : 0;
            $final_price = $cartlist['total_final_price'];
            // SERVER-DERIVED tax — see the guest branch above.
            $tax_price = $this->taxResolver()->resolve($cartlist);
            $this->taxResolver()->recordClientSuppliedTax(
                $requests_data['tax_price'] ?? null,
                $tax_price,
                __METHOD__ . '(customer)'
            );
            $billing = is_string($request->billing_info) ? (array) json_decode($request->billing_info) : $request->billing_info;
            $products = $cartlist['product_list'];
        } else {
            return Utility::error(['message' => 'User not found.']);
        }

        $coupon_price = 0;
        // coupon api call
        if (!empty($requests_data['coupon_info'])) {
            $coupon_data = $requests_data['coupon_info'];
            $apply_coupon = [
                'coupon_code' => $coupon_data['coupon_code'] ?? null, // GAP-410: a partial `coupon_info` is a caller's, not a crash.
                'sub_total' => $cartlist_final_price,
                'slug' => $requests_data['slug']

            ];
            $request->merge($apply_coupon);
            $couponss = new ApiController();
            $apply_coupon_response = $couponss->apply_coupon($request, $slug);
            $apply_coupon = (array) $apply_coupon_response->getData()->data;
            /* `P01-C2`: THE SERVER'S OWN ANSWER FOR THIS COUPON, kept for the `order_coupon_details`
               writer below, which until 2026-12-13 recorded `coupon_discount_amount` and
               `coupon_final_amount` straight out of the CALLER's `coupon_info` on this handler's
               `$request->all()` fallback. {@see \App\Support\Commerce\RecordedCouponFigure} holds
               the rule and the measurement; it accepts this answer only when the coupon it priced is
               the coupon the writer resolved, which is the code/id pairing the independent review of
               `$ssAppliedCouponDiscount` named. */
            $ssPricedCouponAnswer = $apply_coupon;

            $order_array['coupon']['message'] = $apply_coupon['message'];
            $order_array['coupon']['status'] = false;
            if (!empty($apply_coupon['final_price'])) {
                $cartlist_final_price = $apply_coupon['final_price'];
                $coupon_price = $apply_coupon['amount'];
                /* `GAP-1401` / `P01-C2`: the SERVER's own figure for what the coupon took off, from
                   this handler's own `apply_coupon()` call, carried to the `order_coupon_details`
                   writer below -- and ONLY when the state it priced is the server's own.
                   `$requests_data` here is `Session::get('request_data')` when there is one and
                   `$request->all()` otherwise, and on that fallback the CALLER supplies
                   `coupon_info`: its `coupon_code` is what gets priced while its `coupon_id` is
                   what the writer records, so a caller holding two of their own store's coupons
                   could pair a small coupon's code with a large one's id and have a SMALL figure
                   recorded. A figure that is too small lowers the cap, and a lower cap RAISES a
                   refund entitlement ceiling -- the one direction `AppliedCouponDiscount` must
                   never be moved in. Found by an independent review, which also measured that the
                   residue is conservative on this handler; the column stays NULL there regardless,
                   which is what every pre-`GAP-1401` row already is. **THE REVIEW'S REASON FOR
                   CALLING IT CONSERVATIVE WAS *"it never subtracts the coupon from `final_price` at
                   all"*, AND THAT STOPPED BEING TRUE ON 2026-12-14 (`GAP-485`)**: the total now
                   carries the server's own `$coupon_price` -- see the note above
                   `$ssCouponedBasket`. The residue is still conservative, for a different reason:
                   the figure this NULL withholds is a refund-entitlement CAP, and the pairing the
                   sentences above describe is refused whether or not the total moved. */
                $ssAppliedCouponDiscount = $hasStoredState ? (float) $apply_coupon['amount'] : null;
                /* `P01-C2`: and the total the coupon LEFT TO PAY, from the same answer, for the writer
                   below -- `coupon_final_amount` was written from a cart key this path does not set, so
                   it was 0.00 on every web order and the order screen's "price" row read zero. Guarded
                   identically to the figure above, for the same reason. */
                $ssCouponFinalAmount = $hasStoredState ? (float) $apply_coupon['final_price'] : null;
                $order_array['coupon']['status'] = true;
            }
        } elseif (!empty($requests_data['cartlist']['coupon_info'])) {
            /* `GAP-410` R1: the enclosing `elseif` tests `coupon_code`, the SIBLING key, so this read
               was `Undefined array key "coupon_info"` -- on the relay a 500 AFTER `$order->save()`
               and after the billing row, i.e. order and stock written with no response. The origin
               site in `PaymentService` got this guard from `P4-F064`; it was never carried here. */
            $coupon_data = $requests_data['cartlist']['coupon_info'] ?? null;
            $coupon_data = is_object($coupon_data) ? (array) $coupon_data : $coupon_data;

            $apply_coupon = [
                'coupon_code' => $coupon_data['coupon_code'] ?? null, // GAP-410: a partial `coupon_info` is a caller's, not a crash.
                'sub_total' => $cartlist_final_price,
                'slug' => $requests_data['slug']

            ];
            $request->merge($apply_coupon);
            $couponss = new ApiController();
            $apply_coupon_response = $couponss->apply_coupon($request, $slug);
            $apply_coupon = (array) $apply_coupon_response->getData()->data;
            /* `P01-C2`: THE SERVER'S OWN ANSWER FOR THIS COUPON, kept for the `order_coupon_details`
               writer below, which until 2026-12-13 recorded `coupon_discount_amount` and
               `coupon_final_amount` straight out of the CALLER's `coupon_info` on this handler's
               `$request->all()` fallback. {@see \App\Support\Commerce\RecordedCouponFigure} holds
               the rule and the measurement; it accepts this answer only when the coupon it priced is
               the coupon the writer resolved, which is the code/id pairing the independent review of
               `$ssAppliedCouponDiscount` named. */
            $ssPricedCouponAnswer = $apply_coupon;
            $order_array['coupon']['message'] = $apply_coupon['message'];
            $order_array['coupon']['status'] = false;
            if (!empty($apply_coupon['final_price'])) {
                $cartlist_final_price = $apply_coupon['final_price'];
                $coupon_price = $apply_coupon['amount'];
                /* `GAP-1401` / `P01-C2`: the SERVER's own figure for what the coupon took off, from
                   this handler's own `apply_coupon()` call, carried to the `order_coupon_details`
                   writer below -- and ONLY when the state it priced is the server's own.
                   `$requests_data` here is `Session::get('request_data')` when there is one and
                   `$request->all()` otherwise, and on that fallback the CALLER supplies
                   `coupon_info`: its `coupon_code` is what gets priced while its `coupon_id` is
                   what the writer records, so a caller holding two of their own store's coupons
                   could pair a small coupon's code with a large one's id and have a SMALL figure
                   recorded. A figure that is too small lowers the cap, and a lower cap RAISES a
                   refund entitlement ceiling -- the one direction `AppliedCouponDiscount` must
                   never be moved in. Found by an independent review, which also measured that the
                   residue is conservative on this handler; the column stays NULL there regardless,
                   which is what every pre-`GAP-1401` row already is. **THE REVIEW'S REASON FOR
                   CALLING IT CONSERVATIVE WAS *"it never subtracts the coupon from `final_price` at
                   all"*, AND THAT STOPPED BEING TRUE ON 2026-12-14 (`GAP-485`)**: the total now
                   carries the server's own `$coupon_price` -- see the note above
                   `$ssCouponedBasket`. The residue is still conservative, for a different reason:
                   the figure this NULL withholds is a refund-entitlement CAP, and the pairing the
                   sentences above describe is refused whether or not the total moved. */
                $ssAppliedCouponDiscount = $hasStoredState ? (float) $apply_coupon['amount'] : null;
                /* `P01-C2`: and the total the coupon LEFT TO PAY, from the same answer, for the writer
                   below -- `coupon_final_amount` was written from a cart key this path does not set, so
                   it was 0.00 on every web order and the order screen's "price" row read zero. Guarded
                   identically to the figure above, for the same reason. */
                $ssCouponFinalAmount = $hasStoredState ? (float) $apply_coupon['final_price'] : null;
                $order_array['coupon']['status'] = true;
            }
        }

        if ($planShippingMethod == 'on') {
            $ssRefusedMethod = \App\Services\Commerce\OfferedShippingMethods::refusal(
                $store, (array) $billing, $cartlist, ! empty($order_array['coupon']['status']), $request->method_id
            );
            if ($ssRefusedMethod) {
                return $this->error(['message' => $ssRefusedMethod['message']]);
            }
        }

        $delivery_price = 0;
        if ($planShippingMethod == 'on') {
            if (!empty($request->method_id)) {
                $del_charge = new CartController();
                $delivery_charge = $del_charge->get_shipping_method($request, $slug);
                $content = $delivery_charge->getContent();
                $data = json_decode($content, true);
                $delivery_price = $data['total_final_price'];
                // SERVER-DERIVED tax, from get_shipping_method's own
                // `final_tax_price` (shipping is taxable), falling back to the
                // cart tax. Previously `$requests_data['tax_price']`.
                $tax_price = $this->taxResolver()->resolve(
                    $cartlist,
                    is_array($data) ? $data : null
                );
            }
            // else {
            //     return $this->error(['message' => 'Shipping Method not found']);
            // }
        } else {
            if (!empty($tax_price)) {
                $tax_price = $tax_price;
            } else {
                $tax_price = 0;
            }
        }

        /*
         * AN UNUSABLE LINE QUANTITY REFUSES THE WHOLE BASKET, before any stock moves and before
         * any order is priced from it. See
         * GuardsGatewayReturn::basketHasUnusableQuantity() for the measurement behind both
         * bounds; this handler had neither. The cart is read server-side here, but `carts.qty`
         * itself is written straight from the request with no validation by two vendored module
         * routes under plain `web` (BoostSales, FrequentlyProduct -- S30), and processOrder()'s
         * own check at initiation cannot cover a row added between the checkout page and this
         * POST.
         *
         * A negative line ADDS stock on every decrement it reaches and REDUCES every total it is
         * summed into; an absurd one (2147483647) drives stock as far negative as the column
         * goes. Refusing the basket rather than skipping the line is deliberate: skipping prices
         * an order the shopper did not ask for.
         */
        if ($this->basketHasUnusableQuantity($products)) {
            return $this->error(['message' => __('Your cart contains an invalid quantity. Please review your cart and try again.')]);
        }

        /*
         * AND THE BASKET MUST BE THIS STORE'S -- product AND variant. P01-COMMERCE-SEC-03.
         * Same reasoning as the sibling in getProductStatus() above; this writer's loop resolves
         * `Product::where('id', $product_id)` with no store predicate either. The refusal is an
         * `error()` envelope rather than a redirect because this handler answers an AJAX caller.
         */
        if ($this->basketHasForeignProduct($products, $store)) {
            return $this->error(['message' => __('Your cart contains an item this store does not sell. Please review your cart and try again.')]);
        }

        $settings = Setting::where('store_id', $store->id)->pluck('value', 'name')->toArray();

        /*
         * `GAP-387` / `GAP-388` -- THE ONE READING OF THIS STORE'S STOCK-NOTIFICATION SETTINGS.
         *
         * The stock loop below answered two questions out of this raw pluck by hand. Both are now
         * the accessor's:
         *
         *   - THE NOTIFICATION SET. The hand-rolled decode already carried `GAP-380`'s default, so
         *     this file was never the ABSENT-row defect -- it is the SHAPE one. A merchant who
         *     stored a bare scalar through the Stock settings panel has a row that IS present, the
         *     decode hands back a string rather than an array, and `in_array()` raises a
         *     **TypeError** no `catch` on this path catches: HTTP 500, no order, the unit gone,
         *     the basket intact (`GAP-387`, measured on the sibling COD rail, same construct).
         *     `wants()` reads an unusable shape as the platform's own declared empty set.
         *
         *   - THE OUT-OF-STOCK THRESHOLD. This writer substitutes the platform's own declared
         *     default for an absent row, and `PaymentService::getProductStatus()` instead skips the
         *     branch entirely -- `GAP-388`. `outOfStockThresholdOrPlatformDefault()` IS this
         *     writer's reading, preserved exactly. **DO NOT move these call sites to
         *     `outOfStockThreshold()`**: it would stop sending a shopper the "Stock Status" e-mail
         *     this rail sends today, which `GAP-388` and `CLAUDE.md` §2 reserve to the owner.
         *     `Gap388ThresholdReadDivergenceTest` asserts the disagreement in both directions, so
         *     aligning the rails cannot land here as a refactor.
         */
        $stockSettings = \App\Support\Settings\StockNotificationSettings::fromStoreSettings($settings);

        // PRE-FLIGHT STOCK CHECK, and safe on THIS order-writing path because
        // no gateway has captured anything: WhatsApp is settled off-platform by
        // arrangement (PaymentVerificationService::OFFLINE_PAYMENT_TYPES lists
        // it). So a refusal here costs the shopper no money and destroys
        // nothing, unlike the decrementStockOrFail() sites in the loop below,
        // which run after cart rows have already been deleted.
        //
        // processOrder() already pre-flighted this cart before rendering the
        // WhatsApp view, but the shopper posts back to this route afterwards, so
        // stock can have moved in between. Re-checking is the point.
        if ($unavailable = $this->assertCartAvailable($products, $store, $settings)) {
            return $this->error(['message' => $this->stockErrorMessage($unavailable)]);
        }

        // Order stock decrease start
        $prodduct_id_array = [];
        // Stock decrements applied in this loop, so they can be given back if
        // a later product in the same cart cannot be fulfilled and the order is
        // therefore never written. Without this, a rejected checkout would
        // silently consume the inventory of the products it got through first.
        /*
         * F192: THE STOCK IS GIVEN BACK FOR A THROW BEFORE THE TRANSACTION OPENS, TOO.
         *
         * D-13 added compensation inside the transaction's own catch, below. That covers a throw
         * once `beginTransaction()` has run -- and the decrements happen roughly 350 lines ABOVE
         * it. Everything between the first `decrementStockOrFail()` and that line was an
         * uncompensated window: stock down, no order, nothing given back.
         *
         * IT IS NOT A THEORETICAL WINDOW. `$plan->shipping_method` throws deterministically when
         * `$plan` comes from a `Plan::find()` that returned null for a missing `plan_id` -- a value
         * the code itself guards with `if ($plan && ...)` a few hundred lines earlier. Measured.
         *
         * A SECOND THROW USED TO LIVE HERE AND IS NOW CLOSED; THE WINDOW IS STILL NEEDED FOR THE
         * ONE ABOVE. F192 originally named two, the other being the reward-points division:
         * `$rewardSetting['reward_points'] ?? 0` was used AS A DIVISOR, raising DivisionByZeroError
         * when that setting was absent or zero, on a line that also dereferenced a
         * `$customerDetail` that can be null. F192 said "null for a guest" and that part was
         * already wrong: this branch is the `else` of `if (! auth('customers')->user())`, so no
         * guest reaches it. It is null when a stored-state `customer_id` no longer resolves --
         * the Customer soft-deleted mid-checkout, or belonging to another tenant.
         * Both limbs are gone as of the P5-9 loyalty
         * slice (2026-11-17): the division moved to `App\Support\Money\RewardPointDiscount`,
         * which returns no discount rather than dividing by zero, and the balance is now read as
         * `($customerDetail->total_club_point ?? 0)`. Do not re-derive the window's justification
         * from the reward path -- it no longer throws.
         *
         * ON A GATEWAY RETURN THAT MEANS THE BUYER HAS PAID, THE STOCK IS GONE AND NO ORDER
         * EXISTS. That is F186's root, and closing this window is what makes F186's own remedy
         * safe: releasing the writer's replay claim so a buyer can retry is only sound once a
         * failed attempt leaves nothing behind.
         *
         * NO DOUBLE RESTORE: this catch ends where the transaction begins, and the transaction's
         * catch handles everything after. The two regions do not overlap.
         */
        try {
        $appliedStockChanges = [];

        // Cart lines to empty once the order has COMMITTED -- see the
        // accumulation site inside the loop below.
        $cartLinesToClear = [];
        if (!empty($products)) {
            foreach ($products as $key => $product) {
                $prodduct_id_array[] = $product->product_id;

                $product_id = $product->product_id;
                $variant_id = $product->variant_id;
                $qtyy = !empty($product->qty) ? $product->qty : 0;

                $Product = Product::where('id', $product_id)->first();
                $datas = Product::find($product_id);
                if (($settings['stock_management'] ?? null) === 'on') {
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
                                if ($stockFailure = $this->decrementStockOrFail($appliedStockChanges, 'variant', $ProductStock, $qtyy, false)) {
                                    return $this->error($stockFailure);
                                }

                                if ($ProductStock->stock <= $ProductStock->low_stock_threshold) {
                                    if ($stockSettings->wants('enable_low_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_low_stock_threshold($product, $ProductStock, $settings);
                                        }

                                    }
                                }
                                if ($ProductStock->stock <= $stockSettings->outOfStockThresholdOrPlatformDefault()) {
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
                                if ($stockFailure = $this->decrementStockOrFail($appliedStockChanges, 'product', $datas, $qtyy, false)) {
                                    return $this->error($stockFailure);
                                }
                                if ($datas->product_stock <= $datas->low_stock_threshold) {
                                    if ($stockSettings->wants('enable_low_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_low_stock_threshold($product, $datas, $settings);
                                        }

                                    }
                                }
                                if ($datas->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault()) {
                                    if ($stockSettings->wants('enable_out_of_stock')) {
                                        if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                            Utility::variant_out_of_stock($product, $datas, $settings);
                                        }
                                    }
                                }
                                if ($datas->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault() && $datas->stock_order_status == 'notify_customer') {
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
                            return $this->error(['message' => 'Product not found .']);
                        }
                    } elseif (!empty($product_id) && $product_id != 0) {

                        if (!empty($Product)) {
                            // ATOMIC. This was a read-modify-write (`$remain_stock = $Product->product_stock - $qtyy; ... ->save()`),
                            // i.e. a lost update: two concurrent checkouts both wrote
                            // `stock - qty` and the second overwrote the first, so the shop
                            // oversold by the quantity it processed concurrently, and the
                            // subtraction could also drive a SIGNED stock column negative.
                            if ($stockFailure = $this->decrementStockOrFail($appliedStockChanges, 'product', $Product, $qtyy, false)) {
                                return $this->error($stockFailure);
                            }
                            if ($Product->product_stock <= $Product->low_stock_threshold) {
                                if ($stockSettings->wants('enable_low_stock')) {
                                    if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                        Utility::low_stock_threshold($Product, $settings);
                                    }
                                }
                            }

                            if ($Product->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault()) {
                                if ($stockSettings->wants('enable_out_of_stock')) {
                                    if (isset($settings['twilio_setting_enabled']) && $settings['twilio_setting_enabled'] == "on") {
                                        Utility::out_of_stock($Product, $settings);
                                    }
                                }
                            }

                            if ($Product->product_stock <= $stockSettings->outOfStockThresholdOrPlatformDefault() && $Product->stock_order_status == 'notify_customer') {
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
                            return $this->error(['message' => 'Product not found .']);
                        }
                    } else {
                        return $this->error(['message' => 'Please fill proper product json field .']);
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
                // P1-SEC-23. The owner of the lines to clear is the AUTHENTICATED customer, or -- for a guest --
                // the basket named by their own cart cookie. NOT `$request->customer_id`: for a guest that is
                // the id of the Customer processOrder() found or created from the billing e-mail they TYPED,
                // so keying the clear on it let a stranger delete a registered customer's basket lines.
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

        $product_order_id = '0' . date('YmdHis');
        $is_guest = 1;
        // F46. The AUTHENTICATED customer's id, never $request->customer_id. This is one of NINE byte-for-
        // byte copies of the same checkout block; see app/Services/PaymentService.php for the full
        // reasoning. The guest branch is untouched, and PosController is deliberately NOT changed -- it
        // uses the MERCHANT guard and the merchant legitimately picks the customer.
        $orderCustomerId = ! empty($request->customer_id) ? $request->customer_id : 0;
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
        $order->customer_id = $orderCustomerId;   // F46
        $order->is_guest = $is_guest;
        $order->product_id = $prodduct_id_array;
        $order->product_json = json_encode($products);
        /* GAP-143 (a): was `$final_sub_total_price` (`$cartlist['total_sub_price']`). The relay
           writer's row has never reconciled -- 242.00 + 22.00 + 25.00 against a charged 245.00 --
           and deriving it below the `final_price` branches is what makes it add up. */
        $order->coupon_price = $coupon_price;
        $order->delivery_price = $delivery_price;
        $order->tax_price = $tax_price;
        /*
         * `GAP-485`, OWNER DECISION: *"Correct WhatsApp and Telegram order discount arithmetic for
         * future orders"*, *"preserve legacy API compatibility and historical records"*, *"actual
         * server-calculated monetary discounts are authoritative"*.
         *
         * THE MERCHANDISE THIS BASKET IS OWED FOR, WITH THE SERVER'S OWN COUPON TAKEN OFF. Until
         * 2026-12-14 the four `final_price` branches below took `$final_price` -- the cart's
         * PRE-COUPON subtotal (`total_final_price`, which both cart builders publish as
         * `$cart_final_price` before any coupon pass) -- and subtracted nothing, while
         * `$order->coupon_price` above recorded the discount. Measured on `POST {slug}/whatsapp`
         * and `POST {slug}/telegram`: 120.00 of goods, a flat 10.00 coupon of the store's own,
         * `coupon_price` 10.00 and `final_price` 120.00. **The row recorded a discount it never
         * gave**, so every total derived from it was the discount too high, and
         * `OrderPriceComponents::productPriceFor()`'s identity
         * (`product_price = owed - tax - delivery + coupon`) then recovered 130.00 of merchandise
         * from a 120.00 basket. Nothing on these two legs charges a card -- WhatsApp and Telegram
         * are settled off-platform (`PaymentVerificationService::OFFLINE_PAYMENT_TYPES`) -- so this
         * was a falsified record that favoured the merchant, not a shopper overcharge, and it is
         * reported as that.
         *
         * THE FIGURE IS THE SERVER'S, NOT THE CALLER'S, and on this handler that distinction is the
         * whole point: `$requests_data` falls back to `$request->all()` when no checkout state was
         * stored, so `coupon_info` can be caller bytes. `$coupon_price` is assigned ONLY from
         * `$apply_coupon['amount']` -- this method's own `ApiController::apply_coupon()` call,
         * priced over the server's own cart through `couponSpendBaseline()` and capped by
         * `CouponBasketAllocator::basketDiscountFor()` so it can never exceed the basket. It is the
         * same figure `$order->coupon_price` records, which is what makes the row reconcile by
         * identity rather than by two sources agreeing. The caller's own
         * `coupon_info.coupon_discount_amount` is not read here (`P01-C2` took it out of the printed
         * columns for the same reason).
         *
         * SO THE RECORDED COUPON AND THE RECORDED TOTAL NOW MOVE TOGETHER, and neither the printed
         * figure (`order_coupon_details`, `user_coupons` -- `P01-C2`) nor the reply's shape changes:
         * this payload publishes no money figure at all. **FUTURE ORDERS ONLY** -- nothing here
         * reads or rewrites a stored row, per the second clause of the decision.
         *
         * A SEPARATE LOCAL RATHER THAN A REASSIGNMENT OF `$final_price`, deliberately: that variable
         * is also the reward gate's VALUE TESTED a few lines below, where it must stay the
         * pre-coupon subtotal the Blade control compared (see D6 STAGE 1's note) -- reassigning it
         * would move a gate the shopper was shown while fixing a total.
         *
         * FLOORED AT ZERO for `J18` (*"the payable amount cannot become negative"*), the same floor
         * the sibling writers carry (`Api\ApiController`'s `max(0, $final_price - $coupon_price)`).
         */
        $ssCouponedBasket = max(0.0, (float) $final_price - (float) $coupon_price);
        /* GAP-1394 / GAP-1395: the total owed for the BASKET, which is `final_price` on every arm
           where that IS the amount owed, and the arm's own pre-reduction figure on the reward and
           partial-payment arms, where it is not. Null means "final_price is the basket total".
           Declared before the branches so a new arm has to choose. */
        $basketTotalOwed = null;
        if (!auth('customers')->user()) {
            if ($planShippingMethod == "on") {
                $order->final_price = $ssCouponedBasket + $delivery_price;   // GAP-485
            } else {
                $order->final_price = $ssCouponedBasket;                     // GAP-485
            }

        } else {
            /*
             * D6 STAGE 1. THIS WRITER RE-CHECKS, because unlike the COD / bank-transfer writer it is reachable
             * WITHOUT the quote: `POST {slug}/whatsapp` falls back to `$request->all()` when the session holds no
             * checkout state, and a posted `club_point_is_active=on` is then the caller's own word. (Telegram shares
             * this method.) With stored state the flag is whatever `PaymentController::processRewardPoints()` wrote
             * at initiation, and the gate below only has to agree with it.
             *
             *   BALANCE: `$customer_id`, which this method derives from the signed-in customer (`auth('customers')`)
             *   and only falls back to the stored state when nobody is signed in -- and then this arm and the
             *   dispatch are both unreachable. It is the id written on the order and debited by the listener.
             *
             *   VALUE TESTED: `$final_price`, the cart subtotal (`cart_list()['total_final_price']`, the same
             *   number as the `final_price` the Blade gate compares), BEFORE coupon, tax and shipping. NOT the
             *   `applyTo()` base below, which adds shipping when the plan has it: testing that would let the server
             *   disagree with the control the shopper was shown. `applyTo()` keeps its own base (D5 untouched).
             *
             *   A REFUSAL REACHES THE EVENT. The flag is removed from `$requests_data`, the array
             *   `AddRewardClubPoint` is built from at the dispatch below (written before this point, only read
             *   after it), so the vendored listener takes its accrual branch rather than replacing the balance for
             *   a discount that was never given.
             */
            $saveRewardPrice = 0.0;
            if (module_is_active('RewardClubPoint') && isset($requests_data['club_point_is_active']) && $requests_data['club_point_is_active'] == 'on') {
                $customerDetail = Customer::find($customer_id);
                $rewardSetting = (array) (getAdminAllSetting($store->created_by, $store->id) ?? []);
                $saveRewardPrice = RewardPointDiscount::forOrder(
                    (float) ($customerDetail->total_club_point ?? 0),
                    (float) $final_price,
                    $rewardSetting
                );

                if ($saveRewardPrice <= 0.0) {
                    unset($requests_data['club_point_is_active']);
                }
            }

            if ($saveRewardPrice > 0.0) {
                if ($planShippingMethod == "on") {
                    /* GAP-1394: the reward discount is taken off `final_price` and recorded in NO order
                       component -- `orders.reward_discount` is written by nothing in `app/`. So the total
                       owed for the BASKET is this arm's pre-discount figure, and `product_price` must come
                       from that or the stored merchandise (and the vendored reward accrual that reads it)
                       shrinks by the discount. See OrderPriceComponents' docblock. */
                    /* `GAP-485`: the coupon comes off the basket BEFORE the reward discount does --
                       see the note above `$ssCouponedBasket`. `$basketTotalOwed` is still this arm's
                       pre-REWARD figure, which is what `OrderPriceComponents` needs; the reward is
                       the reduction recorded in no component, and the coupon is recorded in one. */
                    $basketTotalOwed = $ssCouponedBasket + $delivery_price;
                    $order->final_price = RewardPointDiscount::applyTo($ssCouponedBasket + $delivery_price, $saveRewardPrice);
                } else {
                    /* GAP-1394: the reward discount is taken off `final_price` and recorded in NO order
                       component -- `orders.reward_discount` is written by nothing in `app/`. So the total
                       owed for the BASKET is this arm's pre-discount figure, and `product_price` must come
                       from that or the stored merchandise (and the vendored reward accrual that reads it)
                       shrinks by the discount. See OrderPriceComponents' docblock. */
                    /* `GAP-485`: the coupon comes off the basket BEFORE the reward discount does --
                       see the note above `$ssCouponedBasket`. `$basketTotalOwed` is still this arm's
                       pre-REWARD figure, which is what `OrderPriceComponents` needs; the reward is
                       the reduction recorded in no component, and the coupon is recorded in one. */
                    $basketTotalOwed = $ssCouponedBasket;
                    $order->final_price = RewardPointDiscount::applyTo($ssCouponedBasket, $saveRewardPrice);
                }
            } else {
                if ($planShippingMethod == "on") {
                    $order->final_price = $ssCouponedBasket + $delivery_price;   // GAP-485
                } else {
                    $order->final_price = $ssCouponedBasket;                     // GAP-485
                }
            }
        }
        $order->payment_comment = !empty($requests_data['payment_comment']) ? $requests_data['payment_comment'] : '';
        $order->payment_type = $requests_data['payment_type'];
        // DERIVED, not asserted. This was the literal `'Paid'`, with nothing
        // between the customer's browser and this line having asked a gateway
        // whether any money moved. See App\Services\PaymentVerificationService
        // for what is enforced today and what is still preserved behaviour.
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
        $order->delivery_id = \App\Support\Shipping\OrderShippingMethod::idForStore($requests_data['method_id'] ?? 0, $store->id ?? 0, 'PaymentController'); // P04-RET-01: the posted method_id, judged against the store this order is written for. Twelve writers stored it unvalidated, so an order could record another tenant's shipping method -- CarrierPerformance's header measured it and F263 closed only the quote paths. OrderShippingMethodOwnershipTest.
        $order->delivery_comment = !empty($requests_data['delivery_comment']) ? $requests_data['delivery_comment'] : '';
        if (module_is_active('PreOrder') && \Auth::guard('customers')->user() && isset($requests_data['order_type']) && $requests_data['order_type'] == 'pre_order') {
            $order->delivered_status = 8;
        }else{
            $order->delivered_status = 0;
        }
        $order->reward_points = SetNumber($product_reward_point);
        $order->additional_note = $request->additional_note;
        $order->store_id = $store->id;
        /*
         * GAP-143 (a) / owner ruling 2026-12-03 §1 Q2 -- `orders.product_price` IS THE NET
         * MERCHANDISE, DERIVED SO THE ROW RECONCILES BY IDENTITY.
         * See `App\Support\Commerce\OrderPriceComponents::productPriceFor()` for why it is
         * derived rather than threaded through the cart payload, and for exactly what it equals when
         * a discount is recorded. It cannot move a charge: `final_price` is already decided.
         *
         * PLACED HERE AND NOT AT THE `AddAdditionalFields` EVENT, WHICH IS WHERE THE OTHER TWELVE
         * WRITERS CARRY IT. THIS WRITER IS THE ONE EXCEPTION AND IT IS SILENT: this method
         * dispatches that event AFTER `$order->save()`, where every other writer dispatches it
         * before. A sweep anchored on the event therefore assigned a `product_price` that was never
         * persisted -- measured, the stored relay row kept the pre-correction figure and failed the
         * reconciliation while the charge was already correct. Anchoring on
         * `OrderTotalReconciler::warnIfInconsistent()` instead fixes both halves at once: the row
         * that is saved is the row that is checked, so the warn-only reconciler stops reporting a
         * mismatch it was handed rather than one the writer built.
         */
        $order->product_price = \App\Support\Commerce\OrderPriceComponents::productPriceFor(
            $basketTotalOwed ?? $order->final_price,
                $order->tax_price, $order->delivery_price, $order->coupon_price
        );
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
        /*
         * TRANSACTION BOUNDARY -- OPENS HERE.
         *
         * THE DEFECT. This is the THIRD order writer, and the only one that
         * still had no transaction: the twins in
         * PaymentController::getProductStatus() (:2207) and
         * PaymentService::getProductStatus() (:2614) each got a boundary, this
         * one did not, although it writes the Order row plus the same FOUR
         * child tables in the same way -- OrderBillingDetail,
         * OrderCouponDetail, UserCoupon and OrderTaxDetail, each saved on its
         * own. A failure part-way left an order with no billing address, or a
         * coupon marked consumed with no OrderCouponDetail recording what it
         * was consumed for, or the reverse -- a coupon recorded as applied to
         * the order but never marked used, so redeemable again. It also
         * auto-creates City rows (billing and delivery), which were likewise
         * uncommitted siblings.
         *
         * WHAT THIS COVERS. Every LOCAL write from the order row through the
         * last OrderTaxDetail row. They now commit together or not at all.
         *
         * WHAT THIS DOES NOT COVER, stated precisely rather than implied:
         *
         *  1. The stock loop and the per-line cart deletion above are OUTSIDE
         *     it, deliberately. That loop calls Utility::sendEmailTemplate and
         *     Utility::SendMsgs -- SMTP and SMS -- on its low-stock and
         *     back-in-stock branches. Holding row locks across a third party's
         *     response time is a worse defect than the one being fixed, so
         *     inventory is COMPENSATED in the catch instead of rolled back,
         *     via the $appliedStockChanges accumulator the loop already keeps.
         *
         *  2. The cart rows deleted inside that loop are NOT restored. They go
         *     before this boundary opens and recreating them would mean
         *     reconstructing cart state this method no longer holds. A failed
         *     order therefore still empties the cart. Unchanged, pre-existing
         *     behaviour, reported rather than hidden.
         *
         *  3. NOTHING EXTERNAL IS INSIDE. In particular there is no gateway
         *     call here at all -- whatsapp() builds a wa.me URL, it does not
         *     POST to anyone -- so the boundary wraps local writes only, which
         *     is the rule the other two boundaries follow.
         *
         * The exception is RE-THROWN, so the caller sees exactly what it saw
         * before: this adds atomicity and stock compensation without changing
         * the happy path or the failure response.
         *
         * The body below is NOT re-indented. A 170-line reindent of a 3,500-line
         * file that five agents are editing concurrently is a merge hazard that
         * buys nothing: PHP does not read indentation, and the begin/commit
         * markers delimit the block unambiguously.
         */
        } catch (\Throwable $ssPreTransactionFailure) {
            $this->restoreStockDecrements($appliedStockChanges ?? []);

            \Log::critical('Order write failed before the transaction opened; stock decrements were given back', [
                'store_id' => $store->id ?? null,
                'payment_type' => $requests_data['payment_type'] ?? null,
                'restored_lines' => count($appliedStockChanges ?? []),
                'error' => $ssPreTransactionFailure->getMessage(),
            ]);

            throw $ssPreTransactionFailure;
        }
        $attachments = module_is_active('CheckoutAttachment'); \Illuminate\Support\Facades\DB::beginTransaction(); // asked first: the answer is kept in the shared cache table, and written in here it would stay locked for every shop until the commit

        try {
        // The last use of a coupon goes to one shopper. Nothing has been paid yet, so the others can be told.
        if ($ssCouponGone = app(\App\Services\CouponRedemptionGuard::class)->refusalForDiscountedOrder($store, $order->coupon_price, ['coupon_code' => $request->coupon_code] + $requests_data, auth('customers')->id())) {
            \Illuminate\Support\Facades\DB::rollBack();
            $this->restoreStockDecrements($appliedStockChanges);

            return $this->error(['message' => $ssCouponGone]);
        }

        $order->save();
        /* F237: phase two of the two-phase attribution -- point this request's
           movements at the order that now exists. Inside the transaction on purpose: a
           rollback must undo the attribution, not the movement. */
        $this->attributeStockEvidenceTo($order);
        // add in  Order table end
        if ($attachments) {
            \Workdo\CheckoutAttachment\app\Models\CheckoutAttachment::CheckoutAttachmentOrderStore($order, $slug);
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
        event(new AddAdditionalFields($order, $request->all(), $store));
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

        // add in Order Coupon Detail table start, for a coupon that took something off: one that was refused is no use of it
        if (!empty($requests_data['coupon_info']) && $order_array['coupon']['status']) {
            $coupon_data = $requests_data['coupon_info'];
            $Coupon = !empty($coupon_data['coupon_id'])
                ? Coupon::where('id', $coupon_data['coupon_id'])->where('store_id', $store->id)->first()
                : null; // GAP-410: store-scoped; see PaymentService::getProductStatus()'s GAP-413 note.
            // coupon stock decrease end

            // Order Coupon history
            $OrderCouponDetail = new OrderCouponDetail();
            $OrderCouponDetail->order_id = $order->id;
            $OrderCouponDetail->product_order_id = $order->product_order_id;
            $OrderCouponDetail->coupon_id = $Coupon?->id;
            $OrderCouponDetail->coupon_name = $Coupon->coupon_name ?? '-';
            $OrderCouponDetail->coupon_code = $Coupon->coupon_code ?? '-';
            $OrderCouponDetail->coupon_discount_type = $Coupon->coupon_type ?? 'percentage';
            $OrderCouponDetail->coupon_discount_number = SetNumber($Coupon->discount_amount ?? 0);
            /* `P01-C2`: NOT THE CALLER'S. This read `$coupon_data['coupon_discount_amount']`, and on
               this handler's `$request->all()` fallback that array IS the caller's -- measured
               2026-12-13 through `POST {slug}/whatsapp`: 99999 recorded for a coupon the store
               configured at 10.00, on an OWN-store coupon so `GAP-410`'s store predicate is satisfied
               and the row is written. The figure now comes from the priced answer when it provably
               belongs to the resolved coupon, and otherwise off that row -- where the sibling
               `coupon_discount_number` already takes it from. The `GAP-410` note this replaces said
               the read was *reachable with a partial `coupon_info` now that a foreign id resolves to
               null*; the caller's key is no longer read here at all.
               {@see \App\Support\Commerce\RecordedCouponFigure} */
            $OrderCouponDetail->coupon_discount_amount = \App\Support\Commerce\RecordedCouponFigure::discountAmount(
                $Coupon, $ssPricedCouponAnswer ?? null
            );
            /* `PRICE-007`, owner ruling 2026-12-13, COMPOSED FROM TWO LANES AT THE 2026-12-13
               INTEGRATION -- both closed this column independently and NEITHER ALONE WAS THE RULING.
               The established arm stays inside {@see \App\Support\Commerce\RecordedCouponTotal}, which
               floors AND `is_finite`-guards (a floor alone admits INF off request bytes) and is the seam
               `RecordedCouponTotalCensusTest` recognises. The FALLBACK is the other lane's and is the
               half that implements the ruling: it read `coupon_info.coupon_final_amount`, which on this
               handler's `$request->all()` branch is the CALLER's own key -- measured 2026-12-13 through
               `POST {slug}/whatsapp`. It is now the total `apply_coupon()` itself published over the
               server's own cart, accepted only when that answer provably belongs to the resolved coupon,
               and 0.00 when it does not. Measured on a 10% coupon over 120.00 of goods: 108.00, where
               this writer previously recorded 0.00 and `Order::order_detail()` printed that 0.00 to the
               merchant and to the shipped Flutter app. {@see \App\Support\Commerce\RecordedCouponFigure} */
            $OrderCouponDetail->coupon_final_amount = \App\Support\Commerce\RecordedCouponTotal::fromServerFigure(
                $ssCouponFinalAmount
                    ?? \App\Support\Commerce\RecordedCouponFigure::finalAmount($Coupon, $ssPricedCouponAnswer ?? null)
            );
            /* `GAP-1401` / `P01-C2`: the money this handler really took off, when it derived it
               itself. `isset` and not `?? 0`: NULL means "not established" and leaves every
               existing figure alone, and the two writers whose `$coupon_price` can come from
               request input never set this variable at all -- see
               {@see \App\Support\Commerce\AppliedCouponDiscount}. */
            $OrderCouponDetail->applied_discount_amount = isset($ssAppliedCouponDiscount)
                ? max(0.0, (float) $ssAppliedCouponDiscount)
                : null;
            
            /* GAP-410: no resolved coupon, no record. The row used to be written with the
               REQUEST's `coupon_id` even when nothing resolved in this store. */
            if ($Coupon) {
                $OrderCouponDetail->save();
            }

            // Coupon history
            $UserCoupon = new UserCoupon();
            $UserCoupon->user_id = !empty($requests_data['customer_id']) ? $requests_data['customer_id'] : null;
            $UserCoupon->coupon_id = $Coupon?->id;
            /* `P01-C2`: the money the server really gave away, when this handler derived it
               itself -- the same figure as the `order_coupon_details` writer beside this one, for
               the reasons in {@see \App\Support\Commerce\AppliedCouponDiscount}. The fallback is
               what this line said before, so a path that establishes nothing keeps its own figure.
               `max(0.0, ...)` for the reason `capFor()` floors its own answer: a negative is not a
               discount. */
            $UserCoupon->amount = \App\Support\Commerce\RecordedRedemptionAmount::forHistoryRow(
                $ssAppliedCouponDiscount ?? null,
                /* `P01-C2`, COMPOSED AT THE 2026-12-13 INTEGRATION: the fallback was the SAME
                   caller-supplied `coupon_data['coupon_discount_amount']` the sibling above took -- and
                   this is the column a spend cap counts, so a forged 99999 was a forged cap. Derived off
                   the priced answer, or the resolved row, instead. The floor stays in `forHistoryRow()`,
                   which is also the seam the census recognises, and its missing `is_finite` limb is
                   added in the same change. */
                \App\Support\Commerce\RecordedCouponFigure::discountAmount($Coupon, $ssPricedCouponAnswer ?? null)
            );
            $UserCoupon->order_id = $order->id;
            $UserCoupon->date_used = now();
            
            /* GAP-410: no resolved coupon, no redemption. Gated EXPLICITLY rather than relying on
               an enclosing test -- at the relay sites there was none, and the store predicate turned a
               latent `$Coupon->id`-on-null into a live 500 by making null reachable for the first time. */
            if ($Coupon) {
                $UserCoupon->save();
            }

            $CURRENCY = Utility::GetValueByName('CURRENCY', $store->id);
            $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME', $store->id);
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
            $order_array['coupon']['code'] = $coupon_data['coupon_code'] ?? null;
            $order_array['coupon']['discount_string'] = $discount_string;
            $order_array['coupon']['price'] = SetNumber($coupon_data['coupon_final_amount'] ?? 0);
        } elseif (!empty($requests_data['cartlist']['coupon_code']) && ($order_array['coupon']['status'] ?? false)) {
            /* `GAP-410` R1: the enclosing `elseif` tests `coupon_code`, the SIBLING key, so this read
               was `Undefined array key "coupon_info"` -- on the relay a 500 AFTER `$order->save()`
               and after the billing row, i.e. order and stock written with no response. The origin
               site in `PaymentService` got this guard from `P4-F064`; it was never carried here. */
            $coupon_data = $requests_data['cartlist']['coupon_info'] ?? null;
            $coupon_data = is_object($coupon_data) ? (array) $coupon_data : $coupon_data;
            $Coupon = !empty($coupon_data['coupon_id'])
                ? Coupon::where('id', $coupon_data['coupon_id'])->where('store_id', $store->id)->first()
                : null; // GAP-410: store-scoped; see PaymentService::getProductStatus()'s GAP-413 note.
            // coupon stock decrease end
            if ($Coupon) {
                // Order Coupon history
                $OrderCouponDetail = new OrderCouponDetail();
                $OrderCouponDetail->order_id = $order->id;
                $OrderCouponDetail->product_order_id = $order->product_order_id;
                $OrderCouponDetail->coupon_id = $Coupon?->id;
                $OrderCouponDetail->coupon_name = $Coupon->coupon_name ?? '-';
                $OrderCouponDetail->coupon_code = $Coupon->coupon_code ?? '-';
                $OrderCouponDetail->coupon_discount_type = $Coupon->coupon_type ?? 'percentage';
                $OrderCouponDetail->coupon_discount_number = SetNumber($Coupon->discount_amount ?? 0);
                /* `P01-C2`: NOT THE CALLER'S. This read `$coupon_data['coupon_discount_amount']`, and on
                   this handler's `$request->all()` fallback that array IS the caller's -- measured
                   2026-12-13 through `POST {slug}/whatsapp`: 99999 recorded for a coupon the store
                   configured at 10.00, on an OWN-store coupon so `GAP-410`'s store predicate is satisfied
                   and the row is written. The figure now comes from the priced answer when it provably
                   belongs to the resolved coupon, and otherwise off that row -- where the sibling
                   `coupon_discount_number` already takes it from. The `GAP-410` note this replaces said
                   the read was *reachable with a partial `coupon_info` now that a foreign id resolves to
                   null*; the caller's key is no longer read here at all.
                   {@see \App\Support\Commerce\RecordedCouponFigure} */
                $OrderCouponDetail->coupon_discount_amount = \App\Support\Commerce\RecordedCouponFigure::discountAmount(
                    $Coupon, $ssPricedCouponAnswer ?? null
                );
                /* `PRICE-007`, owner ruling 2026-12-13, COMPOSED FROM TWO LANES AT THE 2026-12-13
                   INTEGRATION -- both closed this column independently and NEITHER ALONE WAS THE RULING.
                   The established arm stays inside {@see \App\Support\Commerce\RecordedCouponTotal}, which
                   floors AND `is_finite`-guards (a floor alone admits INF off request bytes) and is the seam
                   `RecordedCouponTotalCensusTest` recognises. The FALLBACK is the other lane's and is the
                   half that implements the ruling: it read `coupon_info.coupon_final_amount`, which on this
                   handler's `$request->all()` branch is the CALLER's own key -- measured 2026-12-13 through
                   `POST {slug}/whatsapp`. It is now the total `apply_coupon()` itself published over the
                   server's own cart, accepted only when that answer provably belongs to the resolved coupon,
                   and 0.00 when it does not. Measured on a 10% coupon over 120.00 of goods: 108.00, where
                   this writer previously recorded 0.00 and `Order::order_detail()` printed that 0.00 to the
                   merchant and to the shipped Flutter app. {@see \App\Support\Commerce\RecordedCouponFigure} */
                $OrderCouponDetail->coupon_final_amount = \App\Support\Commerce\RecordedCouponTotal::fromServerFigure(
                    $ssCouponFinalAmount
                        ?? \App\Support\Commerce\RecordedCouponFigure::finalAmount($Coupon, $ssPricedCouponAnswer ?? null)
                );
                /* `GAP-1401` / `P01-C2`: the money this handler really took off, when it derived it
                   itself. `isset` and not `?? 0`: NULL means "not established" and leaves every
                   existing figure alone, and the two writers whose `$coupon_price` can come from
                   request input never set this variable at all -- see
                   {@see \App\Support\Commerce\AppliedCouponDiscount}. */
                $OrderCouponDetail->applied_discount_amount = isset($ssAppliedCouponDiscount)
                    ? max(0.0, (float) $ssAppliedCouponDiscount)
                    : null;
                
                /* GAP-410: no resolved coupon, no record. The row used to be written with the
                   REQUEST's `coupon_id` even when nothing resolved in this store. */
                if ($Coupon) {
                    $OrderCouponDetail->save();
                }

                // Coupon history
                $UserCoupon = new UserCoupon();
                $UserCoupon->user_id = !empty($request->customer_id) ? $request->customer_id : null;
                $UserCoupon->coupon_id = $Coupon?->id;
                /* `P01-C2`: the money the server really gave away, when this handler derived it
                   itself -- the same figure as the `order_coupon_details` writer beside this one, for
                   the reasons in {@see \App\Support\Commerce\AppliedCouponDiscount}. The fallback is
                   what this line said before, so a path that establishes nothing keeps its own figure.
                   `max(0.0, ...)` for the reason `capFor()` floors its own answer: a negative is not a
                   discount. */
                $UserCoupon->amount = \App\Support\Commerce\RecordedRedemptionAmount::forHistoryRow(
                    $ssAppliedCouponDiscount ?? null,
                    /* `P01-C2`, COMPOSED AT THE 2026-12-13 INTEGRATION: the fallback was the SAME
                       caller-supplied `coupon_data['coupon_discount_amount']` the sibling above took -- and
                       this is the column a spend cap counts, so a forged 99999 was a forged cap. Derived off
                       the priced answer, or the resolved row, instead. The floor stays in `forHistoryRow()`,
                       which is also the seam the census recognises, and its missing `is_finite` limb is
                       added in the same change. */
                    \App\Support\Commerce\RecordedCouponFigure::discountAmount($Coupon, $ssPricedCouponAnswer ?? null)
                );
                $UserCoupon->order_id = $order->id;
                $UserCoupon->date_used = now();
                
                /* GAP-410: no resolved coupon, no redemption. Gated EXPLICITLY rather than relying on
                   an enclosing test -- at the relay sites there was none, and the store predicate turned a
                   latent `$Coupon->id`-on-null into a live 500 by making null reachable for the first time. */
                if ($Coupon) {
                    $UserCoupon->save();
                }
            }


            $CURRENCY = Utility::GetValueByName('CURRENCY');
            $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME');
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
            $order_array['coupon']['code'] = $coupon_data['coupon_code'] ?? null;
            $order_array['coupon']['discount_string'] = $discount_string ?? null;
            $order_array['coupon']['price'] = SetNumber($coupon_data['coupon_final_amount'] ?? 0.00);
        }
        // add in Order Coupon Detail table end
        if (isset($requests_data['tax_id_value'])) {
            $taxes = TaxMethod::where('tax_id', $request['tax_id_value'])->where('store_id', $store->id)->orderBy('priority', 'asc')->get();
            $other_info = !is_array($requests_data['billing_info']) ? json_decode($requests_data['billing_info']) : $requests_data['billing_info'];
            $country = !empty($other_info->delivery_country) ? $other_info->delivery_country : '';
            $state_id = !empty($other_info->delivery_state) ? $other_info->delivery_state : '';
            $city_id = !empty($other_info->delivery_city) ? $other_info->delivery_city : '';
            foreach ($taxes as $tax) {
                $countryMatch = (!$tax->country_id || $country == $tax->country_id);
                $stateMatch = (!$tax->state_id || $state_id == $tax->state_id);
                $cityMatch = (!$tax->city_id || $city_id == $tax->city_id);

                if ($countryMatch && $stateMatch && $cityMatch) {
                    $OrderTaxDetail = new OrderTaxDetail();
                    $OrderTaxDetail->order_id = $order->id;
                    $OrderTaxDetail->product_order_id = $order->product_order_id;
                    $OrderTaxDetail->tax_id = $tax->id;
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

            // Compensate the inventory this request consumed before the
            // boundary opened. Without this a failed order write left stock
            // decremented with no order to account for it.
            $this->restoreStockDecrements($appliedStockChanges);

            \Log::critical('Order write failed and was rolled back; stock decrements were given back', [
                'site' => __METHOD__,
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
        $other_info = $request->billing_info;

        //Order Mail
        $order_email = $OrderBillingDetail->email ?? (!empty($other_info->email) ? $other_info->email : '');
        $owner = User::find($store->created_by);
        $owner_email = $owner->email;
        $order_id = Crypt::encrypt($order->id);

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
        // add in Order Tax Detail table end
        event(new GetProductStatus($OrderBillingDetail, $order, $owner));
        if (auth('customers')->user() && module_is_active('ProductAffiliate')) {
            Utility::affiliateTransaction($order);
        }
        if (!empty($order) && !empty($OrderBillingDetail)) {

            $order_array['order_id'] = $order->id;
            $cart_array = [];
            $cart_json = json_encode($cart_array);
            Cookie::queue('cart', $cart_json, 1440);

            if (auth('customers')->user()) {
                event(new AddRewardClubPoint($requests_data, $order, $slug));
            }

            // P1-ORD-08. BIND THE THANK-YOU PAGE TO THE SESSION THAT PLACED THE ORDER.
            //
            // The success payload below is forwarded by resources/views/payment/{whatsapp,telegram}
            // .blade.php to `order-complete?data[order_id]=<primary key>`. OrderController::
            // orderComplete() used to resolve that request input with Order::find(), which let any
            // visitor read any order by typing a sequential integer. It now honours the id only if
            // this session is the one that placed the order -- recorded here, server-side, so the
            // buyer's own redirect keeps working and nobody else's does. Capped, so a long-lived
            // session does not grow without bound.
            // P1-ORD-13 lifted this into App\Services\OrderCompleteBinding so the ten gateway
            // returns share one definition instead of copying this block.
            \App\Services\OrderCompleteBinding::remember($order->id);

            $msg = [
                'status' => 'success',
                'success' => __('Your Order Successfully Added'),
                'order_id' => $order->product_order_id,
                'data' => [
                    'order_id' => $order->id,
                ],
            ];
            return $msg;
        } else {
            return response()->json(
                [
                    'status' => 'error',
                    'success' => __('Failed'),
                ]
            );
        }
        } finally {
            /*
             * RELEASED ON EVERY EXIT, including the dozen `return $this->error(...)` paths above
             * and any throw. A lock that outlives its request would block the same shopper for its
             * whole TTL after a refusal they could fix and retry immediately.
             */
            if ($ssIntakeLock !== null) {
                $ssIntakeLock->release();
            }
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

                // P1-SEC-23. A customer's rows are theirs by `customer_id`. A GUEST's rows carry customer_id 0
                // and are told apart ONLY by `cookie_session_id`. The callers queue the AUTHENTICATED
                // customer's id (null for a guest), so a guest never reaches the numeric branch; matching
                // `customer_id = ''` used to make MySQL (non-strict, production) read it as 0 and delete EVERY
                // guest's row for the product in the store. No customer and no cookie means there is nothing
                // of this shopper's to clear -- skipped, never matched against 0.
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

    /** Why the web checkout may not go on with this choice of delivery method, or null. */
    private function shippingMethodRefusal(Request $request, $plan, $store, array $cartData, bool $hasCoupon): ?string
    {
        // Paying the rest of an order already placed delivers nothing new.
        // Only a signed-in shopper can have such an order.
        $settling = $request->input('partial_payment_type') === 'pending_payment' && auth('customers')->check() && module_is_active('PartialPayments');
        if (! $plan || $plan->shipping_method != 'on' || $settling) {
            return null;
        }
        $cart = json_decode(json_encode($cartData['cartlist'] ?? []), true) ?: [];
        $cart['product_list'] = json_decode(json_encode($cartData['products'] ?? []), true) ?: [];

        return \App\Services\Commerce\OfferedShippingMethods::refusal(
            $store, (array) $request->input('billing_info'), $cart, $hasCoupon, $request->input('method_id')
        )['message'] ?? null;
    }
}
