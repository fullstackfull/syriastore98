<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `SAAS-005` — «إعادة التفعيل دون فقد البيانات»: THE RESTORATION FUNNEL, ENUMERATED FROM THE ROUTE
 * TABLE.
 * =================================================================================================
 *
 * WHAT WAS MISSING. `SubscriptionDataPreservationTest` drives reactivation by re-assigning a plan
 * through `User::assignPlan()` and asserts the rows come back.
 * `SubscriptionLifecycleDestroysNothingTest` is the standing guard — but it guards `assignPlan()`
 * against **removing** a row. `SAAS-005`'s own row states the gap in one sentence:
 *
 *   > the tests reactivate by re-assigning a plan through `assignPlan()`, which is the only path
 *   > measured; **whether every reactivation route a merchant or operator can actually reach goes
 *   > through it was not enumerated here.** `SAAS-003`'s guard asserts the funnel for *deletion*,
 *   > not for *restoration*.
 *
 * So this file asks of restoration the question `SAAS-004` asked of its three selling doors — which
 * routes can reach this behaviour? — and answers it from the **booted route table**, not from a
 * reading of the controllers.
 *
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE. CLAUDE.md §3 records a dangerous-spelling
 * census reporting **one** dynamic raw-SQL site where there were **fifteen**, after a live
 * cross-tenant injection had already been found among them. So nothing here hunts for suspicious
 * spellings of "reactivate": it takes **every** route in the table, asks of each handler's own
 * body whether it can reach the funnel, and requires every one that can to be declared below with
 * what kind of door it is. A door nobody thought of fails the ratchet by default.
 *
 * =================================================================================================
 *  WHAT THE ENUMERATION FOUND
 * =================================================================================================
 *
 * **71 routed handlers can reach `User::assignPlan()`** — measured in this pass, not estimated.
 * 63 are plan-payment gateway callbacks, 2 are the auth paths, 4 are operator-initiated and 2 are
 * merchant self-service. That the number is large is the product's shape (the platform carries
 * about 37 plan-payment gateways), and it is exactly why a per-door reading was never going to be
 * the evidence: the funnel is.
 *
 * **The plan-entitlement half IS a single funnel, measured.** `users.plan_expire_date` is assigned
 * in exactly four statements and **all four are inside `assignPlan()`** — a census over
 * comment-stripped `app/`. So no route can restore or extend a subscription's validity except
 * through the method `SAAS-003`'s guard already covers. That is the fact that makes `SAAS-005`
 * hold for the entitlement, and it is what the ratchet protects.
 *
 * **The `is_active` half is NOT a single funnel, and that is this file's finding.** Two routed
 * handlers switch a store back on without consulting the plan's `max_stores` allowance at all:
 *
 *   - `StoreController::changeStatus` — the merchant's own storefront on/off control. It resolves
 *     an OWNED store (NEW-STORE-OWNERSHIP-01 closed the cross-tenant half) and then writes
 *     `$store->is_active = $request->status`.
 *   - `UserController::UserUnable` — the store enable/disable control. It derives the store from
 *     the row rather than the request and then writes
 *     `Store::where('id', …)->update(['is_active' => $isActive])`.
 *
 * Both are **suspension** controls that happen to share the column `assignPlan()` uses to express
 * a plan allowance, so a merchant downgraded to one store can switch a deactivated store back on
 * through either and exceed the allowance until the next `assignPlan()` call recomputes it.
 * **That direction is the SAFE one for `SAAS-005`** — the merchant gets their store back, nothing
 * is lost — which is why both are pinned as `test_MEASURED_*` rather than closed: making either
 * door consult the plan would change what a merchant may do with their own storefront, which is a
 * business rule and a standing escalation, not a defect of this requirement.
 *
 * ONE COLUMN, TWO MEANINGS, AND THAT IS WHY A DECLARATION IS THE RIGHT SHAPE. `is_active` is both
 * "the operator has suspended you" and "your plan does not reach this store". Nothing in the schema
 * separates them, so no census could tell a suspension writer from a plan writer by reading the
 * column; the declaration states which each one is.
 */
final class ReactivationFunnelTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const KIND_GATEWAY = 'a plan-payment gateway continuing or settling a purchase';
    private const KIND_AUTH = 'the login or registration path';
    private const KIND_OPERATOR = 'operator-initiated assignment';
    private const KIND_MERCHANT = 'merchant self-service';

    /**
     * EVERY ROUTED HANDLER THAT CAN REACH `User::assignPlan()`, measured from the route table.
     *
     * Declared literally rather than derived from a pattern: a pattern over controller NAMES is a
     * spelling census, and CLAUDE.md §7 records four separate completeness claims that missed what
     * they covered for exactly that reason. The equality is asserted in BOTH directions, so a new
     * door and a removed door each fail.
     *
     * @var array<string, string>
     */
    private const ASSIGN_PLAN_DOORS = [
        'App\\Http\\Controllers\\AamarpayController@aamarpaysuccess' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\AamarpayController@paywithaamarpay' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\Auth\\AuthenticatedSessionController@store' => self::KIND_AUTH,
        'App\\Http\\Controllers\\Auth\\RegisteredUserController@store' => self::KIND_AUTH,
        'App\\Http\\Controllers\\AuthorizeNetPaymnetController@planPayWithAuthorizeNetData' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\BankTransferController@orderapprove' => self::KIND_OPERATOR,
        'App\\Http\\Controllers\\BenefitPaymentController@call_back' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\BenefitPaymentController@initiatePayment' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\BraintreeController@planGetBraintreeStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\CashfreeController@cashfreePayment' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\CashfreeController@cashfreePaymentSuccess' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\CinetPayController@return_url' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\CoingateController@coingatePaymentPrepare' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\CoingateController@coingatePlanGetPayment' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\CyberSourceController@planPayWithCyberSourceData' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\DPOPayController@planGetDPOPayStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\ESewaPaymentController@success' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\EasebuzzController@notify_url' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\FedPayPaymentController@planGetFedPayStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\FlutterwaveController@addpayment' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\FlutterwaveController@getPaymentStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\IyziPayController@iyzipayCallback' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\KhaltiPaymnetController@planGetKhaltiStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\KhaltiPaymnetController@planPayWithKhalti' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\MercadoPaymentController@getPaymentStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\MercadoPaymentController@planPayWithMercado' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\MidtransController@paywithMidtrans' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\MidtransController@planGetMidtransStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\MolliePaymentController@getPaymentStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\MolliePaymentController@planPayWithMollie' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\MyFatoorahController@paymentCallback' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\NMIPayController@planPayWithNMI' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\NepalstePaymnetController@planGetNepalsteStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\OzowController@planGetOzowStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaddlePaymentController@planGetPaddleStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaiementProPaymentController@planGetPaiementproStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PayFastController@success' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PayHerePaymnetController@planGetPayHereStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PayUPaymentController@planGetPayUStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaymentWallPaymentController@planPayWithPaymentWall' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaynowController@planGetPaynowStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaypalPaymentController@planGetPaymentStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaystackPaymentController@getPaymentStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaystackPaymentController@planPayWithPaystack' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaytabsController@PaytabsPaymentPrepare' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaytabsController@planGetPaymentStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaytmPaymentController@getPaymentStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaytmPaymentController@planPayWithPaytm' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaytrController@PlanpayWithPaytr' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PaytrController@paytrsuccessCallback' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PhonePePaymentController@planGetPhonePeStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\PlanController@planTrial' => self::KIND_MERCHANT,
        'App\\Http\\Controllers\\PlanController@refund' => self::KIND_OPERATOR,
        'App\\Http\\Controllers\\PlanRequestController@acceptRequest' => self::KIND_OPERATOR,
        'App\\Http\\Controllers\\PowertranzPaymentController@planGetPowertranzStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\RazorpayPaymentController@getPaymentStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\RazorpayPaymentController@planPayWithRazorpay' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\SSLCommerzPaymentController@planGetSSLCommerzStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\SenangPayController@paymentCallback' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\SkrillPaymentController@getPaymentStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\SkrillPaymentController@planPayWithSkrill' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\SofortController@success' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\SspayController@SspayPlanGetPayment' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\StoreController@activePlan' => self::KIND_OPERATOR,
        'App\\Http\\Controllers\\StoreController@store' => self::KIND_MERCHANT,
        'App\\Http\\Controllers\\StripePaymentController@addpayment' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\TapPaymnetController@planGetTapStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\ToyyibpayController@toyyibpayPlanGetPayment' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\XenditPaymentController@planGetXenditStatus' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\YookassaController@paywithyookassa' => self::KIND_GATEWAY,
        'App\\Http\\Controllers\\YookassaController@planGetYooKassaStatus' => self::KIND_GATEWAY,
    ];

    /**
     * Every statement in `app/` that WRITES `is_active` on a `User` or a `Store`, by file and
     * occurrence count, with what each one is for.
     *
     * KEYED ON THE RECEIVER, NOT ON THE COLUMN NAME. `is_active` exists on a dozen tables here —
     * coupons, currency rates, flash sales, email templates, warehouses, store devices — and a
     * census over the name alone reported all of them, including reads. The census below demands
     * that the write's **immediate** receiver be a `User`/`Store` model or one of the variables
     * this application uses for them, which is the only way to ask about accounts rather than
     * about a column spelling.
     *
     * @var array<string, array{count: int, reason: string}>
     */
    private const ACCOUNT_IS_ACTIVE_WRITERS = [
        'app/Models/User.php' => [
            'count' => 6,
            'reason' => 'assignPlan() itself: the staff seats (3) and the stores (3) within the '
                . 'new allowance. THE FUNNEL.',
        ],
        'app/Http/Controllers/Auth/RegisteredUserController.php' => [
            'count' => 2,
            'reason' => 'registration creates a NEW row with is_active = 1, so it restores nothing',
        ],
        'app/Http/Controllers/UserController.php' => [
            'count' => 3,
            'reason' => 'store() creates a NEW staff row (1); UserUnable() restores or suspends a '
                . 'store from a flag (2) WITHOUT consulting max_stores -- the finding, pinned by '
                . 'test_MEASURED_the_store_enable_control_also_restores_outside_the_funnel',
        ],
        'app/Http/Controllers/StoreController.php' => [
            'count' => 1,
            'reason' => 'changeStatus() restores or suspends the merchant\'s own storefront '
                . 'WITHOUT consulting max_stores -- the finding, pinned by '
                . 'test_MEASURED_the_storefront_status_control_restores_a_store_the_plan_does_not_cover',
        ],
    ];

    /**
     * Files that mention `'plan_expire_date' =>` without writing the column.
     *
     * Declared with its reason rather than excluded by a cleverer regex, because the distinction
     * is semantic: these are **response payload keys** on the admin API, read by the shipped
     * Flutter app, and no regex can tell a payload key from a column key.
     *
     * @var array<string, int>
     */
    private const EXPIRY_PAYLOAD_KEYS = [
        'app/Http/Controllers/Api/DashboardController.php' => 2,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget('admin_details');
    }

    /** @return array<int, string> every `app/` PHP file, relative to the repository root */
    private function appSources(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $found[] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }

        sort($found);

        return $found;
    }

    private function assignPlanSource(): string
    {
        $source = $this->sourceWithoutComments('app/Models/User.php');

        $start = strpos($source, 'public function assignPlan(');
        $this->assertNotFalse($start, 'premise: User::assignPlan() exists and is spelled this way');

        $end = strpos($source, "\n    public function ", $start + 10);
        $this->assertNotFalse($end, 'premise: another method follows assignPlan()');

        return substr($source, $start, $end - $start);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 1. The entitlement funnel is single, measured over the whole of `app/`
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_subscription_expiry_column_is_written_only_inside_assign_plan(): void
    {
        $assignments = [];
        $payloadKeys = [];

        foreach ($this->appSources() as $relative) {
            $code = $this->sourceWithoutComments($relative);

            /*
             * `=(?!=)` -- NOT `=`. The first draft matched the first character of `==` and put
             * three READ sites (`$user->is_active == 0`) into a census of writers, which would
             * have made the funnel look broken and sent the next reader hunting a defect that is
             * not there.
             */
            $assigned = preg_match_all('/->plan_expire_date\s*=(?!=)/', $code);

            if ($assigned > 0) {
                $assignments[$relative] = $assigned;
            }

            $keyed = preg_match_all('/[\'"]plan_expire_date[\'"]\s*=>/', $code);

            if ($keyed > 0) {
                $payloadKeys[$relative] = $keyed;
            }
        }

        $this->assertSame(
            ['app/Models/User.php' => 4],
            $assignments,
            'A SECOND PLACE NOW WRITES THE SUBSCRIPTION EXPIRY. `SAAS-005` holds because every '
            . 'path that can restore or extend a subscription goes through `User::assignPlan()`, '
            . 'which `SubscriptionLifecycleDestroysNothingTest` guards against removing a row. A '
            . 'writer outside that method is a restoration path NOTHING guards. The four inside it '
            . 'are the Month, Year, trial and Unlimited arms. Found: ' . json_encode($assignments)
        );

        $this->assertSame(
            4,
            preg_match_all('/->plan_expire_date\s*=(?!=)/', $this->assignPlanSource()),
            'THE FOUR WRITES ARE NO LONGER ALL INSIDE assignPlan(). The census above counts them '
            . 'per FILE, so moving one into a sibling method of `User` would leave it passing '
            . 'while the funnel had moved -- which is the census trap this second assertion exists '
            . 'for.'
        );

        $this->assertSame(
            self::EXPIRY_PAYLOAD_KEYS,
            $payloadKeys,
            'A NEW `\'plan_expire_date\' =>` KEY HAS APPEARED. The declared ones are admin-API '
            . 'response payload keys the shipped Flutter app reads, not column writes. A new one '
            . 'is either a third payload (declare it) or an array-form column write, which would '
            . 'be a restoration path outside the funnel. Found: ' . json_encode($payloadKeys)
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 2. THE RATCHET — every route that can reach the funnel is declared
     * ---------------------------------------------------------------------------------------------
     */

    /** A handler's own body with comments removed. */
    private function handlerBody(string $class, string $method): ?string
    {
        try {
            $reflected = new \ReflectionMethod($class, $method);
        } catch (\ReflectionException) {
            return null;
        }

        $file = $reflected->getFileName();

        if ($file === false) {
            return null;
        }

        $lines = file($file) ?: [];
        $slice = implode('', array_slice(
            $lines,
            $reflected->getStartLine() - 1,
            $reflected->getEndLine() - $reflected->getStartLine() + 1
        ));

        $out = '';

        foreach (@token_get_all('<?php ' . $slice) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    /**
     * @return array<int, string> every routed `Class@method` whose own body reaches the funnel
     */
    private function routedHandlersReachingTheFunnel(): array
    {
        $routes = Route::getRoutes()->getRoutes();

        $this->assertGreaterThan(
            500,
            count($routes),
            'PREMISE: THE ROUTE TABLE IS BOOTED. A census over an empty table declares every door '
            . 'safe and reports it as a pass, which is the way this kind of test lies.'
        );

        $found = [];

        foreach ($routes as $route) {
            $action = $route->getAction('controller');

            if (! is_string($action) || ! str_contains($action, '@')) {
                continue;
            }

            [$class, $method] = explode('@', $action, 2);

            if (! str_starts_with($class, 'App\\') || ! class_exists($class)) {
                continue;
            }

            $body = $this->handlerBody($class, $method);

            if ($body !== null && str_contains($body, 'assignPlan(')) {
                /*
                 * The canonical spelling, because the route table holds BOTH casings of the same
                 * method on `UserController` (`UserUnable` and `userUnable` are declared on
                 * different routes) and PHP resolves either. Keyed on the reflected name so one
                 * handler is one entry.
                 */
                $found[$class . '@' . (new \ReflectionMethod($class, $method))->getName()] = true;
            }
        }

        $measured = array_keys($found);
        sort($measured);

        return $measured;
    }

    public function test_every_route_that_can_reach_the_plan_funnel_is_declared(): void
    {
        $measured = $this->routedHandlersReachingTheFunnel();

        $declared = array_keys(self::ASSIGN_PLAN_DOORS);
        sort($declared);

        $undeclared = array_values(array_diff($measured, $declared));
        $stale = array_values(array_diff($declared, $measured));

        $this->assertSame(
            [],
            $undeclared,
            'A NEW ROUTE CAN REACH `User::assignPlan()` AND IS NOT DECLARED. `SAAS-005` rests on '
            . 'every reachable reactivation path going through that one method, so a new door has '
            . 'to be read and classified rather than discovered later from a wrong entitlement. '
            . 'Undeclared: ' . json_encode($undeclared)
        );

        $this->assertSame(
            [],
            $stale,
            'A DECLARED DOOR IS NO LONGER REACHABLE, or no longer reaches the funnel. A '
            . 'declaration that names nothing makes this ratchet weaker without saying so: remove '
            . 'the entry in the change that removed the door. Stale: ' . json_encode($stale)
        );

        $this->assertSame(
            71,
            count($measured),
            'the measured door count moved. It is stated here as a figure as well as a set so '
            . 'that the number in this file\'s docblock cannot go stale silently -- CLAUDE.md: a '
            . 'duplicated figure is only safe if something checks it.'
        );
    }

    public function test_every_account_is_active_write_is_declared(): void
    {
        $writers = [];

        foreach ($this->appSources() as $relative) {
            $code = $this->sourceWithoutComments($relative);
            $count = 0;

            /*
             * SHAPE 1: `$store->is_active = …` / `$user->is_active = …` / `$this->is_active = …`.
             * The receiver list is the set of variable names this application actually uses for a
             * `User` or `Store`, measured by reading the hits rather than guessed.
             */
            $count += preg_match_all(
                '/\$(?:store|user|objUser|targetStore|authuser|this)\s*->\s*is_active\s*=(?!=)/i',
                $code
            );

            /*
             * SHAPE 2: an array-form write whose statement's nearest preceding model is `User::`
             * or `Store::` -- `User::create([... 'is_active' => 1 ...])`,
             * `Store::where(...)->update(['is_active' => $flag])`. "Nearest preceding" is what
             * separates these from `StoreDevice::updateOrCreate([... 'user_id' => $user->id ...,
             * 'is_active' => true])`, which a statement-wide search put in this census and which
             * is not an account at all.
             */
            foreach ($this->arrayFormWrites($code) as $receiver) {
                if ($receiver === 'User' || $receiver === 'Store') {
                    $count++;
                }
            }

            if ($count > 0) {
                $writers[$relative] = $count;
            }
        }

        $expected = [];

        foreach (self::ACCOUNT_IS_ACTIVE_WRITERS as $file => $entry) {
            $expected[$file] = $entry['count'];
        }

        ksort($expected);
        ksort($writers);

        $this->assertSame(
            $expected,
            $writers,
            'THE SET OF PLACES THAT CAN SWITCH AN ACCOUNT OR A STORE BACK ON HAS CHANGED. Each '
            . 'one is either part of the plan funnel, a row CREATION (which restores nothing), or '
            . 'a suspension control that happens to share the column -- and which it is cannot be '
            . 'read off the column, because `is_active` carries both meanings with nothing in the '
            . 'schema separating them. Declare the new site with its reason and drive it. Found: '
            . json_encode($writers)
        );
    }

    /**
     * The model class immediately preceding each array-form `is_active` write, per occurrence.
     *
     * @return array<int, string>
     */
    private function arrayFormWrites(string $code): array
    {
        $receivers = [];

        foreach (['is_active'] as $column) {
            $offset = 0;

            while (($at = strpos($code, "'" . $column . "' =>", $offset)) !== false
                || ($at = strpos($code, '"' . $column . '" =>', $offset)) !== false) {
                $offset = $at + 1;

                $before = substr($code, 0, $at);

                // The statement this write sits in: back to the previous `;` or `{`.
                $boundary = max(
                    (int) strrpos($before, ';'),
                    (int) strrpos($before, '{'),
                    (int) strrpos($before, '}')
                );

                $statement = substr($before, $boundary);

                /*
                 * THE FIRST `X::` IN THE STATEMENT, NOT THE NEAREST ONE BEFORE THE KEY. "Nearest"
                 * was the first draft and it MISSED BOTH REGISTRATION SITES: inside
                 * `User::create([... 'password' => Hash::make(...), ... 'is_active' => 1])` the
                 * nearest preceding `::` is `Hash`, so the census classified a `User::create` as
                 * something else and the declared set read complete while two writers were
                 * invisible to it. The statement's FIRST `::` is its receiver.
                 */
                if (preg_match_all('/\b([A-Za-z_][A-Za-z0-9_]*)::/', $statement, $matches)) {
                    $receivers[] = (string) $matches[1][0];
                } else {
                    $receivers[] = '';
                }
            }
        }

        return $receivers;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 3. Restoration through the funnel, driven in both directions
     * ---------------------------------------------------------------------------------------------
     */

    private function plan(int $maxStores, int $maxUsers): Plan
    {
        return Plan::create([
            'name' => 'SAAS-005 plan ' . $this->uniqueFixtureRef(),
            'price' => 10,
            'duration' => 'Month',
            'max_stores' => $maxStores,
            'max_products' => 100,
            'max_users' => $maxUsers,
            'storage_limit' => 100,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ]);
    }

    /**
     * A merchant whose own id is NOT its `created_by`.
     *
     * MEASURED, AND IT COST A RED RUN: `makeMerchant()` writes `created_by => 1`, and on a fresh
     * `RefreshDatabase` the first `users` row IS id 1 -- so the merchant was its own creator, the
     * seat cascade `User::where('created_by', $this->id)` SELECTED THE SUBJECT, and the staff
     * census read four rows where three were created. That is owner decision `I17`'s own defect
     * shape (`whereKeyNot()` now excludes it), and a fixture that walks into it measures the
     * exemption rather than the cascade. An operator is created first so the merchant is id 2.
     */
    private function merchantWhoIsNotTheirOwnCreator(Plan $plan): \App\Models\User
    {
        $operator = $this->makePlatformAdmin();

        $merchant = $this->makeMerchant(['plan_id' => $plan->id, 'created_by' => $operator->id]);

        $this->assertNotSame($merchant->id, (int) $merchant->created_by,
            'premise: the merchant is not its own creator, or the seat cascade exempts it');

        return $merchant;
    }

    /** `is_active` as the TABLE holds it. `Store` is not in `scoped_models`; `User` is `Cachable`. */
    private function storeFlags(int $ownerId): array
    {
        return DB::table('stores')->where('created_by', $ownerId)->orderBy('id')
            ->pluck('is_active')->map(fn ($v) => (int) $v)->all();
    }

    private function staffFlags(int $ownerId): array
    {
        return DB::table('users')->where('created_by', $ownerId)->where('id', '!=', $ownerId)
            ->orderBy('id')->pluck('is_active')->map(fn ($v) => (int) $v)->all();
    }

    public function test_a_downgrade_then_an_upgrade_restores_every_store_and_seat_through_the_funnel(): void
    {
        $big = $this->plan(3, 3);
        $small = $this->plan(1, 1);

        $merchant = $this->merchantWhoIsNotTheirOwnCreator($big);

        for ($i = 0; $i < 3; $i++) {
            $this->makeStore($merchant);
            $this->makeStaff($merchant);
        }

        $this->assertSame([1, 1, 1], $this->storeFlags($merchant->id), 'premise: three live stores');
        $this->assertSame([1, 1, 1], $this->staffFlags($merchant->id), 'premise: three live seats');

        $merchant->fresh()->assignPlan($small->id);

        $this->assertSame([1, 0, 0], $this->storeFlags($merchant->id),
            'the downgrade did not deactivate the over-limit stores, so the restoration below '
            . 'would have nothing to restore and would pass vacuously');
        $this->assertSame([1, 0, 0], $this->staffFlags($merchant->id),
            'the downgrade did not deactivate the over-limit seats');

        $this->assertSame(
            3,
            DB::table('stores')->where('created_by', $merchant->id)->count(),
            'EX-011 / SAAS-003: the downgrade REMOVED a store row. Nothing a merchant owns may be '
            . 'deleted by a plan change.'
        );

        $merchant->fresh()->assignPlan($big->id);

        $this->assertSame([1, 1, 1], $this->storeFlags($merchant->id),
            'REACTIVATION DID NOT RESTORE THE STORES. `SAAS-005` is "reactivation without data '
            . 'loss", and it holds only because assignPlan() deactivates rather than deletes and '
            . 'then switches back on within the new allowance.');
        $this->assertSame([1, 1, 1], $this->staffFlags($merchant->id),
            'reactivation did not restore the staff seats');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 4. THE FINDING — the two suspension doors restore outside the funnel
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * `test_MEASURED_*`: TODAY'S BEHAVIOUR, pinned rather than changed.
     *
     * Making this door consult `max_stores` would change what a merchant may do with their own
     * storefront, which is a business rule and a standing escalation. The direction is the safe one
     * for `SAAS-005` — the merchant gets their store back — so it is recorded, not repaired.
     * Whoever closes it inverts this case in the same change.
     */
    public function test_MEASURED_the_storefront_status_control_restores_a_store_the_plan_does_not_cover(): void
    {
        $small = $this->plan(1, 1);
        $merchant = $this->merchantWhoIsNotTheirOwnCreator($small);

        $first = $this->makeStore($merchant);
        $second = $this->makeStore($merchant);

        $merchant->current_store = $first->id;
        $merchant->save();

        $merchant->fresh()->assignPlan($small->id);

        $this->assertSame([1, 0], $this->storeFlags($merchant->id),
            'premise: the one-store plan left the second store deactivated');

        $response = $this->actingAs($merchant->fresh())
            ->post(route('store.active.status'), ['id' => $second->id, 'status' => 1]);

        $this->assertNotSame(404, $response->getStatusCode(), 'premise: the route exists');

        $this->assertSame(
            [1, 1],
            $this->storeFlags($merchant->id),
            'MEASURED BEHAVIOUR HAS CHANGED. `StoreController::changeStatus` writes '
            . '`$store->is_active = $request->status` with no reference to the plan, so a merchant '
            . 'on a one-store plan can switch their second store back on and exceed the allowance '
            . 'until the next assignPlan() call recomputes it. If this now refuses, the business '
            . 'rule has been decided -- invert this case and say who decided it.'
        );
    }

    public function test_MEASURED_the_store_enable_control_also_restores_outside_the_funnel(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/UserController.php');

        $start = strpos($source, 'public function UserUnable(');
        $this->assertNotFalse($start, 'premise: UserController::UserUnable() exists');

        $end = strpos($source, "\n    public function ", $start + 10);
        $body = $end === false ? substr($source, $start) : substr($source, $start, $end - $start);

        $this->assertStringContainsString(
            "Store::where('id',\$targetStore->id)->update(['is_active' => \$isActive])",
            $body,
            'the second door changed shape. It restored a store from a request-supplied flag.'
        );

        $this->assertStringNotContainsString(
            'max_stores',
            $body,
            'MEASURED BEHAVIOUR HAS CHANGED: this door now consults the plan allowance. That is '
            . 'the business rule being decided -- invert this case and say who decided it.'
        );

        $this->assertStringNotContainsString(
            'assignPlan(',
            $body,
            'this door now goes through the funnel, which makes it a declared `ASSIGN_PLAN_DOORS` '
            . 'entry rather than a finding. Move it and invert this case.'
        );
    }
}
