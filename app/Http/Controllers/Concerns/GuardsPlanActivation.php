<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Plan;
use App\Models\PlanCoupon;
use App\Models\PlanOrder;
use App\Support\Saas\PaidPeriod;
use App\Support\Saas\SubscriptionLifecycle;
use Illuminate\Support\Facades\Log;

/**
 * THE PLAN-PURCHASE MONEY RULES, IN ONE PLACE.
 * =============================================================================================
 *
 * Twenty plan-purchase return handlers recorded the PlanOrder price from REQUEST-SUPPLIED data,
 * and fifteen of those activated the subscription on the strength of something the caller
 * supplies (`status=success`, `responsecode=0`, `Status=Complete`, a session flag, or nothing
 * at all). Each gateway's own checkout initiator publishes the replayable return URL, so a
 * merchant who starts ONE legitimate checkout holds every parameter needed to replay it: one
 * authenticated GET then activated any paid plan for zero.
 *
 * Fixing that twenty times over by hand is how a money rule drifts, so the three rules live
 * here and each handler calls them:
 *
 *   assertPlanActivationEnabled()      fail closed for a provider that cannot be verified
 *   serverOwnedPlanPrice()             the recorded price comes from the PLAN, never the request
 *   existingPlanOrderForProviderTxn()  a replayed provider transaction is a no-op
 *
 * WHY THIS IS A TRAIT AND NOT A SERVICE. These are controllers in a commercial upstream product
 * (Workdo eCommerceGo SaaS); the smaller the structural change, the smaller the merge surface
 * when upstream ships its next version. A trait adds three method names to a controller and
 * nothing else.
 *
 * WHAT IS DELIBERATELY NOT HERE. No amount-mismatch refusal. The already-repaired eSewa and
 * Sofort handlers DO refuse a return whose claimed `amount` disagrees with the recomputed
 * price, and that is safe for them because THIS server builds their success_url, so the units
 * and field names are server-generated and known. It is NOT safe in general: a verified
 * provider may legitimately post an amount back in minor units, and a blind comparison would
 * refuse real payments on a live integration. For the fifteen forgeable providers the refusal is
 * unconditional anyway (assertPlanActivationEnabled), which is strictly stronger than
 * refusing only on a mismatch; for the eight verified ones the price is simply recorded
 * correctly and nothing is refused.
 *
 * WHAT NONE OF THIS CLAIMS. It does not verify that money moved. No payment provider is
 * reachable from this environment. These rules close the free activation and the forged amount;
 * they do not make any integration trustworthy.
 */
trait GuardsPlanActivation
{
    /**
     * REFUSE PLAN ACTIVATION FOR A PROVIDER THAT CANNOT BE VERIFIED. Call this FIRST.
     *
     * It must run before the PlanOrder is built and before assignPlan(), so that a refusal
     * leaves no partial row and no partial entitlement behind.
     *
     * 403, NEVER 401. Repo B's lib/network/network.dart maps ANY 401 into a forced logout that
     * clears stored preferences; it handles 403 as "not allowed" without logging the user out.
     * A 401 here would sign merchants out of the mobile admin app on a refused payment return.
     *
     * A MISSING CONFIG KEY FAILS CLOSED. config('payments.plan_activation.<provider>') returning
     * null -- because the line was deleted, or the provider name was misspelt at the call site --
     * is treated as disabled, not as enabled, and logged as a misconfiguration. The safe
     * direction for an accident is "refuse", not "activate".
     *
     * The refusal message names no secret, no internal path and no setting value.
     */
    protected function assertPlanActivationEnabled(string $provider, $plan = null): void
    {
        $configured = config('payments.plan_activation.' . $provider);

        if ($configured === null) {
            Log::error('Plan activation refused: provider is not present in config/payments.php.', [
                'provider'   => $provider,
                'controller' => static::class,
                'plan_id'    => is_object($plan) ? ($plan->id ?? null) : $plan,
                'user_id'    => optional(\Auth::user())->id,
            ]);

            abort(403, __('This payment method is not available for subscription purchases.'));
        }

        // filter_var rather than a bare cast: env() hands back the string '0' or 'false' for
        // PLAN_ACTIVATION_X=false, and (bool) '0' is false but (bool) 'false' is TRUE -- which
        // would quietly enable a provider the owner had just turned off.
        if (! filter_var($configured, FILTER_VALIDATE_BOOLEAN)) {
            Log::warning('Plan activation refused: provider is disabled pending verification.', [
                'provider'   => $provider,
                'controller' => static::class,
                'plan_id'    => is_object($plan) ? ($plan->id ?? null) : $plan,
                'user_id'    => optional(\Auth::user())->id,
            ]);

            abort(403, __('This payment method is not available for subscription purchases.'));
        }
    }

    /**
     * REFUSE BEFORE PERSISTING WHEN THE PROVIDER'S CREDENTIALS ARE NOT THERE — F234.
     *
     * **THE DEFECT THIS EXISTS FOR.** `CoingateController::coingatePaymentPrepare()` persisted a
     * `PlanUserCoupon` row and could deactivate the coupon outright **fifty lines before** it
     * read `$admin_payment_setting['coingate_mode']` — a bare array subscript on the result of
     * `getSuperAdminAllSetting()`, which plucks only the setting rows that EXIST and supplies no
     * defaults. On an installation that never saved its CoinGate settings that read raises, the
     * method's own `catch` turns it into a flash redirect, and the coupon use is already committed
     * to a request that could not possibly have produced a payment.
     *
     * Worse than one wasted use: `PlanCoupon::used_coupon()` counts EVERY user's rows, so the
     * limit is platform-wide. One merchant retrying an unconfigured gateway drives the count to
     * `limit` and deactivates the coupon **for everybody**. No transaction wraps any of it.
     *
     * **NO NEW DECISION WAS NEEDED.** D-28b settled it: F196 **Option A** — *the refusal must
     * precede persistence and every side effect* — with Option B (persist, then paper over it)
     * explicitly REJECTED by the owner because it leaves the data inconsistent.
     *
     * **403, NEVER 401, and never a returned redirect.** The 401 rule is the same one
     * `assertPlanActivationEnabled()` documents above: Repo B's `lib/network/network.dart` maps any
     * 401 into a forced logout. The reason this ABORTS rather than returning a redirect for the
     * caller to pass on is narrower and specific to this repository's history: a guard whose
     * refusal has to be `return`ed is a guard somebody can forget to return, and *"a guard that
     * refuses after persisting is not a guard"* is the exact sentence the F196 row uses. `abort()`
     * cannot be forgotten.
     *
     * **IT MUST BE CALLED OUTSIDE ANY `try`.** `HttpException` extends `\Exception`, so an
     * `abort(403)` placed inside a handler that wraps its body in `try { } catch (\Exception $e)`
     * — which CoinGate does — is **swallowed and silently downgraded into a flash redirect**. The
     * refusal then stops being a refusal. `PlanCouponRefusalPersistsNothingTest` drives the status
     * code specifically, because that is the only observable difference between the two placements.
     *
     * **AND IT MUST SIT ABOVE EVERY BRANCH THAT PERSISTS.** Moving a single config read is not
     * sufficient and D-28b says so in terms: CoinGate's free-plan branch also writes before it can
     * fail (`$authuser->plan = $plan->id` throws on a column no migration creates), so a refusal
     * placed between the two branches would still leave the free path burning the coupon.
     *
     * The message names no setting, no key and no value — only that the method is unavailable.
     *
     * @param  string               $provider      canonical provider name, for the log only
     * @param  array<string,mixed>  $settings      the `getSuperAdminAllSetting()` bag
     * @param  array<int,string>    $requiredKeys  setting names that must be present and non-empty
     */
    protected function assertProviderCredentialsPresent(string $provider, array $settings, array $requiredKeys): void
    {
        $missing = [];

        foreach ($requiredKeys as $key) {
            /* is_scalar before the cast: `getSuperAdminAllSetting()` plucks strings so a non-scalar
               is unreachable today, but casting an array to string warns rather than refusing, and
               a guard that emits a warning instead of refusing is the wrong failure direction. */
            if (! isset($settings[$key]) || ! is_scalar($settings[$key]) || trim((string) $settings[$key]) === '') {
                $missing[] = $key;
            }
        }

        if ($missing === []) {
            return;
        }

        /* The NAMES of the missing settings are safe to log and are the only useful diagnostic;
           their values are not logged, and none exists anyway. */
        Log::warning('Plan purchase refused before any write: the provider has no usable credentials.', [
            'provider' => $provider,
            'missing_settings' => $missing,
            'controller' => static::class,
            /* No plan_id key: review pointed out that logging it as a literal null reads to an
               operator as "no plan was involved", when a plan always is. The missing settings and
               the controller are the diagnostic; the plan adds nothing to it. */
            'user_id' => optional(\Auth::user())->id,
        ]);

        abort(403, __('This payment method is not available for subscription purchases.'));
    }

    /**
     * THE PRICE OF A PLAN PURCHASE, COMPUTED FROM THE PLAN. Never from the request.
     *
     * This is the whole of the pricing defect: every one of these handlers read the amount off
     * the return URL or the posted body, so `&amount=0` recorded a zero-rand purchase of a paid
     * plan -- and on the fifteen ungated providers, activated it.
     *
     * THE COUPON IS LOOKED UP WITHOUT THE `is_active` FILTER, ON PURPOSE. Each gateway's
     * checkout initiator deactivates a coupon once its usage limit is reached. A coupon that was
     * valid when checkout started can therefore be inactive by the time the provider returns,
     * and filtering on is_active here would recompute a HIGHER price than the server itself
     * advertised and charged. The coupon still has to EXIST, so this cannot be used to invent a
     * discount. (The same reasoning, and the same choice, as the repaired eSewa and Sofort
     * handlers.)
     *
     * THE NEGATIVE-PRICE RULE MIRRORS THE CONTROLLERS' OWN addpayment(). Those compute
     * `$price = $plan->price - $discount; if ($price < 0) { $price = $plan->price; }` -- so a
     * coupon whose percentage exceeds 100 charges the FULL price rather than nothing. That rule
     * is reproduced here rather than clamping to zero, because the recorded amount must match
     * what the server actually charged; clamping to zero would UNDER-record revenue. The two
     * rules agree for every discount from 0 to 100 inclusive, so this only bites on a coupon
     * that no admin UI can create.
     */
    protected function serverOwnedPlanPrice(Plan $plan, $couponCode = null): float
    {
        $planPrice = (float) $plan->price;
        $price     = $planPrice;

        $coupon = $this->planCouponForPricing($couponCode);

        if ($coupon !== null) {
            $price = $planPrice - (($planPrice / 100) * (float) $coupon->discount);

            if ($price < 0) {
                $price = $planPrice;
            }
        }

        return $this->quantisePlanPayable($price);
    }

    /**
     * THE ONE EXPRESSION THAT SAYS WHAT A PLAN PAYABLE LOOKS LIKE — `GAP-1181`.
     *
     * **THE DEFECT THIS EXISTS FOR.** `serverOwnedPlanPrice()` has rounded to two decimals since it
     * was written, and `TapPaymnetController::planPayWithTap()` computed its own discount inline
     * with **no rounding at all** — so the figure the server ASKED tap for and the figure the server
     * RECORDED were two different expressions. A `29.99` plan with a 10% coupon asked for `26.991`
     * and recorded `26.9910` on the purchase intent; tap settles in the currency's smallest unit, so
     * the capture it reports is `26.99`, which is neither equal nor a minor-unit multiple. The exact
     * comparator therefore answered `AMOUNT_UNDERPAID` — **a captured payment refused TERMINALLY by
     * a rounding artefact of the platform's own arithmetic**, with the retry dead on
     * `where('status', PENDING)` and the reconciler answering `NOT_ELIGIBLE`.
     *
     * **ONE EXPRESSION, NOT A TOLERANCE.** `J23`: *"Do not invent an arbitrary tolerance."* There is
     * none, and this is not one — the amount asked for is simply made expressible in the currency it
     * will be settled in, so the two sides of an EXACT comparison agree. The alternative, loosening
     * the comparison, would weaken the control the owner asked for in order to paper over a figure
     * the server itself chose.
     *
     * **AND NO CURRENCY -> EXPONENT TABLE.** `J5` reserves the provider's minor-unit exponent as a
     * fact this repository must not guess, and `PlanPurchaseIntent::amountVerdict()` already refuses
     * rather than guessing it (`AMOUNT_SCALE_UNRESOLVED`, recoverable, naming `J5`). The quantum
     * here is **the platform's own**, not a provider's: two decimals, which is the rule
     * `serverOwnedPlanPrice()` has applied to every RECORDED plan price since it was written.
     *
     * **AND THE FIRST FORM OF THIS SENTENCE OVERCLAIMED, so it is corrected rather than softened.**
     * It said two decimals is *"what every plan payable in this codebase has been rounded to"*.
     * Measured: the vendored initiators do NOT round at all — `PlanController` and the
     * `addpayment()` methods compute `$plan->price - (($plan->price / 100) * $discount)` and send
     * it — which is precisely why the charge and the record could disagree. So this is not a
     * consolidation of one shipped rule; it extends the RECORD's rule to the CHARGE, and the
     * binding `J23` asks for is what forces that: an exact comparison against a figure rounded to
     * two can only ever be satisfied by a charge rounded to two.
     *
     * **WHICH MEANS IT MOVES WHAT A MERCHANT IS CHARGED, BY A BOUNDED AMOUNT AND IN BOTH
     * DIRECTIONS.** `round()` is half-up, so a payable of `26.991` is charged as `26.99` (0.001
     * less) and one of `26.995` as `27.00` (0.005 more). The bound is half a minor unit on a
     * two-decimal currency, and `0.005` on a three-decimal one. It is stated rather than buried
     * because the alternative is not "no change": today such a purchase is CAPTURED and then
     * refused terminally, so the merchant pays the unrounded figure and receives nothing.
     *
     * `floor()` WAS CONSIDERED AND NOT TAKEN. It would never charge more — but the recorded figure
     * would still be `round()`ed, so the two would disagree again and the terminal refusal would
     * come back. Making both `floor()` means changing `serverOwnedPlanPrice()` for the twenty-plus
     * rails that record through it, which is wider than this defect needs and would move
     * `plan_orders.price` figures that nothing here is asking about.
     *
     * THE RESIDUAL, STATED: on a three-decimal currency (BHD) this asks for a figure rounded to
     * two, so the third decimal of a discounted price is not charged. That is the same residual
     * `TapPaymnetController` already states about the recorded figure, it is at most half a fils,
     * and resolving it properly means knowing each currency's exponent — which is `J5`.
     *
     * `max(…, 0.0)` is kept from `serverOwnedPlanPrice()`: a negative payable is never charged, and
     * the callers' own `if ($price < 0) { $price = $plan->price; }` rule (the upstream `addpayment()`
     * behaviour, reproduced deliberately) runs before this.
     */
    protected function quantisePlanPayable(float $price): float
    {
        return round(max($price, 0.0), 2);
    }

    /**
     * The coupon used for PRICING: must exist, is_active NOT required. See the note above.
     */
    protected function planCouponForPricing($code): ?PlanCoupon
    {
        return $this->findPlanCouponExact($code, false);
    }

    /**
     * The coupon used for RECORDING a usage: is_active IS required, matching the behaviour of
     * the upstream code this replaces.
     */
    protected function planCouponForRecording($code): ?PlanCoupon
    {
        return $this->findPlanCouponExact($code, true);
    }

    /**
     * A CASE-EXACT COUPON LOOKUP THAT RUNS ON MORE THAN MySQL.
     *
     * The upstream lookup is `PlanCoupon::whereRaw('BINARY `code` = ?', [$code])`, which is
     * MySQL-only: on sqlite it is a hard syntax error --
     *   SQLSTATE[HY000]: General error: 1 near "`code`": syntax error
     * -- and in five of these handlers (Nepalste, PayHere, PhonePe, Paddle, FedPay) that query
     * runs UNCONDITIONALLY after the PlanOrder is saved and before assignPlan(). So on any
     * non-MySQL connection those handlers write an order row and then throw, leaving the order
     * recorded and the plan NOT assigned. It also made the legitimate-activation path
     * impossible to test at all, which is why it is replaced here rather than merely noted.
     *
     * BINARY's purpose is case-sensitivity, and that is preserved: the query is a portable
     * equality (which MySQL's default collation answers case-INsensitively), and the strict
     * string comparison afterwards restores the case-exact semantics on every driver.
     *
     * An empty code returns null without querying -- the upstream code issued the query anyway,
     * with a null bound parameter.
     */
    private function findPlanCouponExact($code, bool $requireActive): ?PlanCoupon
    {
        if ($code === null || $code === '' || $code === 0 || $code === '0') {
            return null;
        }

        $code = (string) $code;

        $query = PlanCoupon::query()->where('code', $code);

        if ($requireActive) {
            $query->where('is_active', '1');
        }

        foreach ($query->get() as $candidate) {
            if ((string) $candidate->code === $code) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * HAS THIS PROVIDER TRANSACTION ALREADY BEEN RECORDED?
     *
     * A gateway WILL retry a notification, and a merchant can replay a return URL out of their
     * own browser history. Today that produces a SECOND PlanOrder and a second assignPlan():
     * plan_orders.order_id is UNIQUE, but every handler mints a fresh
     * `strtoupper(str_replace('.', '', uniqid('', true)))` per call, so the constraint catches
     * nothing on a replay.
     *
     * Real idempotency has to key on the PROVIDER's transaction identifier, and this returns the
     * already-recorded row for one so the caller can return success without writing again.
     *
     * THE READ MUST NOT BE SERVED FROM A CACHE, AND IT MUST NOT BE A RAW QUERY.
     *
     * PlanOrder composes GeneaLabs\LaravelModelCaching\Traits\Cachable, and an idempotency
     * check is exactly the read that must not come out of a cache -- so this first used
     * DB::table('plan_orders'). That was wrong for a different reason:
     * tests/Feature/Tenancy/RawQueryTenancyInventoryTest counts every raw query-builder entry
     * point in app/ precisely because a raw query is invisible to every Eloquent global scope,
     * and it went red on the new one (app 111 -> 112, plus a new plan_orders row). Settling a
     * caching question by adding a raw entry point trades a caching problem for a
     * tenancy-visibility problem.
     *
     * disableCache() is the scope Cachable itself provides
     * (vendor/genealabs/laravel-model-caching/src/Traits/ModelCaching.php:157), so the read is
     * Eloquent -- visible to any scope PlanOrder ever acquires -- and still uncached.
     *
     * WHERE NO PROVIDER TRANSACTION IDENTIFIER IS AVAILABLE, this is not called and no claim of
     * idempotency is made. Only two of the fifteen forgeable handlers read one that is
     * identifiable without guessing a field name off the wire -- Ozow's `TransactionId` and
     * SenangPay's `transaction_id` -- and those two are the ones with a replay test. For the
     * other ten the replay is a no-op only because activation is refused outright, which the
     * tests assert instead.
     */
    protected function existingPlanOrderForProviderTxn(string $paymentType, $txnId)
    {
        /*
         * A NON-SCALAR REFERENCE IS "NOT FOUND", NOT A 500. `?tap_id[]=x` makes `(string) $txnId`
         * raise "Array to string conversion", which Laravel's handler turns into an
         * `ErrorException` -- and the Benefit and Cashfree guard calls sit OUTSIDE their `try`, so
         * a malformed request that used to end in an error redirect would now 500. Found by
         * independent review. An empty or unusable reference cannot be the key of a prior row, so
         * returning null is both safe and the same direction as before.
         */
        if ($txnId === null || ! is_scalar($txnId) || (string) $txnId === '') {
            return null;
        }

        return PlanOrder::disableCache()
            ->where('payment_type', $paymentType)
            ->where('txn_id', (string) $txnId)
            ->first();
    }

    /**
     * SPELLINGS THIS APPLICATION HAS EVER WRITTEN, which the language files no longer supply.
     *
     * A row in `plan_orders` is a historical fact. It holds whatever `__('Paystack')` returned on
     * the day it was written, and nothing can go back and change it — so the set of spellings this
     * guard must search is the set the application has EVER produced, not the set it produces now.
     *
     * Deriving that set from `resources/lang/*.json` quietly assumed the two were the same. They
     * stopped being the same the moment P2.5-SET-03 removed 32 mistranslated brand names from
     * `ar.json`: `Stripe` had been stored as `الشريط` ("the ribbon") and `Paystack` as
     * `كومة الدفع` ("payment pile"), those keys are gone, and `trans('Paystack', [], 'ar')` now
     * returns `Paystack`. The lookup set silently shrank to the canonical spelling, and a buyer
     * who paid in an Arabic session had a row this guard could no longer see — so re-opening the
     * gateway return URL would have written a second PlanOrder and activated the plan twice.
     *
     * That is the whole argument for pinning them here. A money control must not depend on a file
     * whose job is presentation and which anybody may edit for presentation reasons. The language
     * sweep below is KEPT, because it still covers the fifteen other locales and any future one;
     * this constant covers the spellings those files used to hold.
     *
     * Values recovered verbatim from `git show 598cccdd:resources/lang/ar.json`. Only providers
     * that reach a plan-activation guard are listed. Entries are append-only: removing one
     * re-opens exactly the hole described above.
     */
    private const HISTORICAL_SPELLINGS = [
        'Paystack' => ['كومة الدفع'],
        'Cashfree' => ['نقدية'],
        'Mollie' => ['(مولي)'],
        'Benefit' => ['الميزة'],
        'Tap' => ['اضغط'],
        'Stripe' => ['الشريط'],
        'STRIPE' => ['الشريط'],
        'PayU' => ['الدفع'],
        'PhonePe' => ['هاتف'],
        'Midtrans' => ['منتصف النقل'],
        'Paytabs' => ['أدوات الدفع'],
        'PayHere' => ['ادفع هنا'],
        'Paddle' => ['المجاذفة'],
        'Nepalste' => ['نيبال'],
        'Coingate' => ['كينجيت'],
        'Telegram' => ['تلغراف'],
        'Sspay' => ['- لا'],
        'DPO' => ['مدير حماية البيانات'],
        'DPO Pay' => ['راتب موظف حماية البيانات'],
        'MyFatoorah' => ['(فاطورة)'],
        'Razorpay' => ['(رايزورباي)'],
        'Sofort' => ['(سوفرت)'],
        'Xendit' => ['(زيندت)'],
        'Yookassa' => ['(يوكاسا)'],
        // The EXACT strings these three controllers pass to __() and then store, which are not
        // the canonical brand spellings: StripePaymentController uses 'STRIPE',
        // CyberSourceController 'Cybersource', YookassaController lowercase 'yookassa'.
        'Cybersource' => ['المصدر الإلكتروني'],
        'yookassa' => ['(يوكاسا)'],
        'Aamarpay' => ['(أمارباي)'],
        'PowerTranz' => ['(بوافر ترانز)'],
        'Braintree' => ['" برينتري "'],
        'IyziPay' => ['"ايزي باي"'],
        'Mercado Pago' => ['"مركادو باجو"'],
        'Paiement Pro' => ['"بايمنت برو"'],
        'PayFast' => ['"باي فاست"'],
        'PaymentWall' => ['"جدار الدفع"'],
        'Flutterwave' => ['"موجة التفجير"'],
    ];

    /**
     * EVERY SHIPPED SPELLING OF A PROVIDER'S `payment_type`.
     *
     * The handlers record `__('Benefit')`, `__('Mollie')`, `__('Paystack')` and so on, so the
     * stored value is whatever the BUYER'S locale translated it to. A replay lookup on the English
     * spelling alone misses a row written by an Arabic-locale buyer, and the replay goes through —
     * which is why Paystack built this list for itself under D-12/F87. It is generalised here
     * rather than copied: three private copies of a locale sweep is how one of them goes stale.
     *
     * Three sources, in this order: the canonical spelling (so the ordinary case costs one
     * lookup), the spellings the language files hold NOW, and the spellings they used to hold.
     *
     * @return list<string>
     */
    protected function planProviderTypeSpellings(string $canonicalType): array
    {
        $spellings = [$canonicalType];

        // Spellings the language files no longer carry but rows in the table still do.
        foreach (self::HISTORICAL_SPELLINGS[$canonicalType] ?? [] as $historical) {
            $spellings[] = $historical;
        }

        foreach ((array) glob(resource_path('lang/*.json')) as $file) {
            $locale = basename((string) $file, '.json');

            if ($locale === 'language') {
                continue;
            }

            $spellings[] = (string) trans($canonicalType, [], $locale);
        }

        return array_values(array_filter(
            array_unique($spellings),
            static fn ($spelling) => trim((string) $spelling) !== ''
        ));
    }

    /**
     * The plan order already recorded against this provider reference, under ANY spelling.
     *
     * DELIBERATELY NOT SCOPED TO THE CALLER. Scoping the LOOKUP would let a second account present
     * the same reference, find nothing, and have its own plan activated on a stranger's payment.
     * One reference, one activation, whoever presents it — the caller's identity decides only the
     * RESPONSE, below.
     */
    protected function existingPlanOrderForProviderReference(string $canonicalType, $reference)
    {
        foreach ($this->planProviderTypeSpellings($canonicalType) as $spelling) {
            $found = $this->existingPlanOrderForProviderTxn($spelling, $reference);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * ONE PROVIDER REFERENCE, ONE PLAN ACTIVATION. Returns a redirect to answer with, or null to
     * carry on.
     *
     * CALL IT BEFORE THE OUTBOUND VERIFICATION, not after. Three reasons, in order of weight:
     *
     *   1. A known-spent reference should not cost an outbound call.
     *   2. A refusal that runs before any network traffic is REACHABLE FROM A TEST. No payment
     *      provider is reachable from this container — Benefit and Cashfree use a raw
     *      `GuzzleHttp\Client` and Mollie its own SDK, none of which `Http::fake()` intercepts —
     *      so a guard placed after the call could not be driven, and a test that tried would be
     *      measuring the network failure instead. MEASURED: the first version of
     *      `PlanActivationReplayGuardTest` passed 12 of 12 against the unguarded code for exactly
     *      that reason.
     *   3. Nothing in the reference's meaning depends on the verification. It is the value the
     *      handler is about to ASK the provider about, read off the request or the session.
     *
     * WHAT IT DOES NOT DO: it does not re-run `assignPlan()`, write a row, or touch a coupon. A
     * replay performs no work at all. The same buyer returning to the same plan is answered with
     * the success they already earned; everyone else — a different plan named against the same
     * payment, or another account presenting it — is refused.
     *
     * THE LOG LINE IS PART OF THE CONTRACT. It is the one signal a failed outbound call cannot
     * produce, so it is what the tests assert the refusal by. Do not reword it without updating
     * `PlanActivationReplayGuardTest::REFUSAL_LOG`.
     */
    protected function refusePlanActivationReplay(string $canonicalType, $reference, $plan = null, $user = null)
    {
        $existing = $this->existingPlanOrderForProviderReference($canonicalType, $reference);

        if ($existing === null) {
            return null;
        }

        $planId = is_object($plan) ? ($plan->id ?? null) : $plan;
        $userId = is_object($user) ? ($user->id ?? null) : $user;

        $samePlan = $planId !== null && (int) $existing->plan_id === (int) $planId;
        $sameBuyer = $userId !== null && (int) $existing->user_id === (int) $userId;

        $context = [
            'provider' => $canonicalType,
            'recorded_plan_id' => $existing->plan_id,
            'requested_plan_id' => $planId,
            'recorded_user_id' => $existing->user_id,
            'requesting_user_id' => $userId,
            'same_plan' => $samePlan,
            'same_buyer' => $sameBuyer,
            // The reference itself is NOT logged: it is a payment identifier, and the pair of ids
            // above already says which row was matched.
        ];

        if ($samePlan && $sameBuyer) {
            /*
             * RE-RUN THE ACTIVATION RATHER THAN JUST CLAIMING IT HAPPENED.
             *
             * The first version of this method returned the success message and did nothing, and
             * INDEPENDENT REVIEW CAUGHT THAT IT CONTRADICTED THIS TRAIT'S OWN PRECEDENT.
             * `PaystackPaymentController:341-367` already decided the opposite, with the reason
             * written out: *"The PlanOrder row is written BEFORE assignPlan(), so anything that
             * kills the request between them leaves a row and no entitlement -- and a bare
             * 'already recorded, report success' guard would then strand that buyer permanently:
             * every retry, including a perfectly clean one, would be told the plan was activated
             * while it never was."*
             *
             * All three handlers guarded here have the same ordering -- Benefit saves then
             * assigns, Cashfree saves then assigns, Mollie saves then assigns -- so all three have
             * the same window, and `User::assignPlan()` has at least one reachable throw inside it
             * (it dereferences `$oldplan->custom_plan` for a user whose stored `plan_id` resolves
             * to no row, which is precisely a merchant buying a new plan).
             *
             * `assignPlan()` is idempotent in the way that matters: it sets the plan and
             * recomputes the expiry from NOW rather than accumulating, so re-running it for the
             * same buyer and the same plan repairs that state and is a no-op otherwise. **No
             * second PlanOrder row is written**, which is the property this guard exists for.
             *
             * AND IT IS LOGGED AT INFO, NOT WARNING. This is the ordinary case -- the buyer who
             * paid and refreshed the confirmation page. Logging it at warning would put the
             * success path into whatever anybody alerts on.
             */
            Log::info('Plan activation re-run for an already-recorded reference from the same buyer.', $context);

            /*
             * ═══════════════════════════════════════════════════════════════════════════════════
             * AND IT ONLY RE-RUNS WHEN THE BUYER DOES NOT ALREADY HOLD THE PLAN. Found by
             * independent review of 7341b4d0, on the Paytm path but true of every caller.
             * ═══════════════════════════════════════════════════════════════════════════════════
             *
             * The comment above is right that `assignPlan()` writes no second `PlanOrder` and
             * right that re-running it repairs a half-finished activation. What it does not say is
             * that `User::assignPlan()` recomputes `plan_expire_date` from `Carbon::now()`
             * (`User.php:250-257`) rather than from the paid-for period -- so re-running it for a
             * buyer who ALREADY holds the plan does not repair anything, it **extends the expiry**.
             *
             * The provider body that reaches these handlers is signed by the provider and
             * delivered through the buyer's own browser, so the buyer holds a replayable copy of
             * it. Re-presenting it once a month kept a paid plan alive indefinitely on a single
             * payment. Not a substitution -- the guard already pins the plan -- but a free
             * renewal, which is the same loss by a slower route.
             *
             * `$user->plan_id !== $planId` separates the two cases exactly: a buyer whose
             * entitlement did not land does not hold the plan, so the repair still happens, and a
             * buyer who does hold it gets the success answer with no write. Nothing else in the
             * guard changes.
             *
             * The Paytm handler also short-circuits above this on its own intent record, which is
             * the stronger check where that table exists. This is the floor for every caller, and
             * for installations where it does not.
             */
            /*
             * ═══════════════════════════════════════════════════════════════════════════════════
             * AND IT ONLY REPAIRS WHAT THIS PAYMENT ACTUALLY BOUGHT. `GAP-1180`, found by
             * independent review; the gate on `$alreadyHoldsIt` alone was HALF the answer.
             * ═══════════════════════════════════════════════════════════════════════════════════
             *
             * The block above is right that `assignPlan()` writes no second `PlanOrder`, right that
             * re-running it repairs a half-finished activation, and right that
             * `User::assignPlan()` recomputes `plan_expire_date` from `Carbon::now()` rather than
             * from the paid-for period. What it got wrong is the discriminator: it read
             * `$user->plan_id !== $planId` as *"the entitlement did not land"*, and that is not what
             * the column says. It cannot tell **did it never land** from **did it land and then
             * expire** — and the second is the state production manufactures by itself.
             *
             * THE PATH, MEASURED ON THREE RAILS. A merchant buys plan X legitimately; a month later
             * the period lapses; on their next login `AuthenticatedSessionController::store()` runs
             * `SubscriptionLifecycle::recurringSubscriptionNeedsDowngrade($user)` and calls
             * `$user->assignPlan(1)`, so `users.plan_id` is now the free plan. Re-opening their own
             * old return URL then made `$alreadyHoldsIt` FALSE, re-ran `assignPlan($planId)`, and
             * set `plan_expire_date` to one month from **the replay**. Repeatable monthly, for ever,
             * on one payment. Entitlement moved and no money did: no second `plan_orders` row (so
             * the "no second order" assertions held), no outbound call (the guard sits above it, so
             * the capture predicate never ran) and no intent write (so `unreconciled()` showed
             * nothing). `plan_expire_date` NULL → a date one month out, on Cashfree, Mollie and Tap.
             *
             * THE RIGHT DISCRIMINATOR IS THE RECORDED ORDER'S OWN TIMESTAMP, and it is not an
             * invented tolerance — the owner refused one of those under `J23`.
             * `plan_orders.created_at` is when the platform recorded this payment, so the period it
             * bought runs from there (`App\Support\Saas\PaidPeriod`). Two consequences, and the
             * guard applies both:
             *
             *   1. **The period has ended.** There is nothing left to repair; a grant would be a
             *      free renewal. No entitlement write at all, and the answer says the plan has
             *      expired rather than claiming it was activated.
             *
             *      **THE ONE THING THIS TAKES AWAY, STATED RATHER THAN GLOSSED.** A buyer whose
             *      entitlement genuinely never landed and who only comes back AFTER the period they
             *      paid for has elapsed used to be handed a fresh period by this arm. They are not
             *      any more, and that is the correct answer — the period they bought has gone, so
             *      granting a new one grants time nobody paid for — but it is a remedy the old code
             *      accidentally supplied and it is now a person's job. The case is visible:
             *      `plan_orders` holds the row and `PlanPurchaseIntent::unreconciled()` surfaces an
             *      intent consumed with no order behind it, which is the queue `J23` asks for.
             *      Deciding what such a buyer receives — a refund, or the period applied late — is
             *      a billing question and is nobody's to settle in a guard.
             *   2. **The period is still running.** A repair may genuinely be needed, so it still
             *      happens — but the expiry is capped at the end of the period that was PAID FOR,
             *      so a replay cannot reach past it. Without the cap a merchant who switches plans
             *      and replays still collects up to one extra period.
             *
             * `J28` IS NOT IMPLICATED, AND THE DISTINCTION IS THE ONE THE OWNER DREW. `J28`
             * authorises a renewal policy that **preserves** remaining paid time; a valid renewal is
             * a NEW payment carrying a NEW provider reference, which never reaches this arm —
             * `PlanActivationReplayGuardTest::test_a_first_arrival_is_not_refused_by_the_guard` is
             * the control for that. Nothing here changes what a renewal grants. And the cap below
             * is written so that it can never REDUCE an expiry the row already held, which is the
             * same instruction read the other way: *"do not erase unused paid time."*
             *
             * WHAT IS DELIBERATELY NOT DECIDED HERE. Whether `assignPlan()` should accumulate the
             * remainder on a genuine renewal is `J28`'s own subject and
             * `tests/Feature/Saas/SubscriptionRenewalTest` pins today's answer as a measurement. The
             * cap is not a step towards either side of it: it bounds a REPLAY, on an arm that is
             * reached only when a reference has already been spent.
             *
             * AN UNREADABLE DURATION IS NOT TREATED AS AN ENDED PERIOD, AND AN UNREADABLE TIMESTAMP
             * IS — the two look alike and they are opposite cases, which the first form of this
             * block collapsed into one null.
             *
             *   * **The plan grants no dated period** — an `Unlimited` plan, or a `duration` none of
             *     the three `assignPlan()` recognises (`'Monthly'` is a real value in this schema,
             *     and `LegacyPlanDurationLosesTheEntitlementTest` exists for it). `assignPlan()`
             *     grants no dated expiry in either case, so a repair cannot leak time and the
             *     repair happens. Refusing here would take a remedy from a buyer whose entitlement
             *     really did fail, for no gain at all.
             *   * **The recorded order carries no usable `created_at`** on a plan that DOES grant a
             *     dated period. Then the period cannot be measured, and the alternative to refusing
             *     is an unbounded free renewal keyed on a row whose age is unknown. So this one
             *     fails CLOSED. `plan_orders.created_at` is nullable and an imported or
             *     hand-inserted row may carry nothing, `'0000-00-00 00:00:00'` (MySQL's zero-date
             *     sentinel, which parses to 2 BC) or text that is not a date — see
             *     `PaidPeriod::anchorFrom()`.
             *
             * AND THE PERIOD QUESTION IS ASKED ONLY OF A BUYER WHO DOES NOT HOLD THE PLAN, which is
             * why `$alreadyHoldsIt` is resolved FIRST. The first form of this block asked it above
             * that test, and a merchant who had renewed legitimately and then opened an old
             * bookmark would have been told *"Your Plan is expired."* while holding a live plan:
             * the OLD order's period really has ended, and that says nothing about the entitlement
             * the NEW payment bought. Found by reviewing this change before committing it. A buyer
             * who holds the plan is answered exactly as before — success, no write, no period
             * arithmetic — so every sentence below is reached only when the plan is genuinely not
             * held, which is what makes the refusal's wording true.
             */
            $ssCanRepair = is_object($user) && method_exists($user, 'assignPlan') && $planId !== null;
            $ssAlreadyHoldsIt = $ssCanRepair
                && isset($user->plan_id)
                && (int) $user->plan_id === (int) $planId;

            if ($ssCanRepair && ! $ssAlreadyHoldsIt) {
                $ssReplayPlan = $plan instanceof Plan ? $plan : Plan::find($planId);
                $ssPeriodKind = PaidPeriod::kindOf($ssReplayPlan);
                $ssPaidFrom = PaidPeriod::anchorFrom($existing->created_at ?? null);
                $ssPaidThrough = $ssPaidFrom === null
                    ? null
                    : PaidPeriod::endsAt($ssReplayPlan, $ssPaidFrom);

                $ssUnmeasurable = $ssPeriodKind === PaidPeriod::DATED && $ssPaidFrom === null;
                $ssPeriodEnded = $ssPaidThrough !== null
                    && SubscriptionLifecycle::expiryDateHasPassed($ssPaidThrough);

                if ($ssUnmeasurable || $ssPeriodEnded) {
                    /* The one signal that is not also what a failed outbound call produces: both
                       answers out of this arm are a 302 to `plan.index`, so the tests key on this.
                       The two causes are kept apart in the CONTEXT rather than in two messages —
                       an operator needs to know which, and a reader keying on the refusal does
                       not. */
                    Log::warning('Plan activation not re-run: the period this payment bought has already ended.', $context + [
                        'paid_through' => $ssPaidThrough,
                        'reason' => $ssUnmeasurable
                            ? 'the recorded order carries no usable timestamp, so the period cannot be measured'
                            : 'the period the payment bought has elapsed',
                    ]);

                    /*
                     * `Your Plan is expired.` rather than a success or a new sentence. It is the
                     * operative fact for the merchant — this arm is now reached only when the plan
                     * is NOT held — it is the message the login downgrade already gives them for
                     * the same condition, and it is present in both language files. A new English
                     * literal would render raw to an Arabic merchant, which is the defect
                     * `RefusalReasonsAreTranslatedTest` exists for, and `PaymentFailure`'s own note
                     * argues the same way about a seventeenth untranslated payer-facing string.
                     * Telling them "Plan activated Successfully." would be a plain lie about an
                     * entitlement they do not hold.
                     */
                    return redirect()->route('plan.index')->with('error', __('Your Plan is expired.'));
                }

                $assignPlan = $user->assignPlan($planId);

                if (empty($assignPlan['is_success'])) {
                    return redirect()->route('plan.index')
                        ->with('error', $assignPlan['error'] ?? __('Transaction Unsuccesfull'));
                }
            }

            return redirect()->route('plan.index')->with('success', __('Plan activated Successfully.'));
        }

        Log::warning('Plan activation refused: this provider reference has already activated a plan.', $context);

        return redirect()->route('plan.index')->with('error', __('Transaction Unsuccesfull'));
    }

    /*
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * THE CAP THAT IS NOT HERE, AND THE CONTROL THAT REFUSED IT — `SAAS-005`.
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * `GAP-1180`'s fix originally had a second half: `capReplayedExpiryToThePaidPeriod()`, which
     * re-ran `assignPlan()` and then wrote `plan_expire_date` back down to the end of the period the
     * recorded payment bought, never below what the row already held. It was mutation-proved in both
     * directions and it was wrong anyway.
     *
     * `tests/Feature/Saas/ReactivationFunnelTest::test_the_subscription_expiry_column_is_written_only_inside_assign_plan()`
     * failed on it, by name, in the required Feature slice:
     *
     *   > *"A SECOND PLACE NOW WRITES THE SUBSCRIPTION EXPIRY. `SAAS-005` holds because every path
     *   > that can restore or extend a subscription goes through `User::assignPlan()`, which
     *   > `SubscriptionLifecycleDestroysNothingTest` guards against removing a row. **A writer
     *   > outside that method is a restoration path NOTHING guards.**"*
     *
     * It asserts the writer census is exactly `['app/Models/User.php' => 4]`. **Declaring this file
     * in that set would have been a false statement in a subscription control** — the skill's rule
     * for a census you do not own is *"reword your comment; do not add your file to its declared
     * exception list"*, and this was not even a comment, it was a real second writer. So the cap is
     * gone rather than excused.
     *
     * WHAT THE GATE ABOVE STILL CLOSES, which is the whole of the reported defect: a replay cannot
     * re-run `assignPlan()` once the period the payment bought has ended, so the unbounded monthly
     * renewal is closed. **WHAT IS LEFT, STATED AS A RESIDUAL RATHER THAN FIXED (`GAP-1193`):** a
     * merchant who moves OFF the purchased plan while its period is still running — by buying
     * another plan, or by an operator changing it — makes `$ssAlreadyHoldsIt` false, and replaying
     * the old reference then grants a period measured from the replay instead of from the purchase.
     * It is bounded by the gate at ONE period, it costs the merchant the plan they moved to, and it
     * needs a deliberate plan change per use; it is not the repeatable free renewal. Fixing it
     * properly means giving `assignPlan()` an anchor, which is a change to every one of its
     * twenty-plus callers and belongs in its own slice beside `J28`.
     */
}
