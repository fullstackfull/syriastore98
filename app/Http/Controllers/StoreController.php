<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Store;
use App\Models\User;
use App\Models\{Plan, PlanOrder};
use Illuminate\Support\Facades\Auth;
use App\Models\Utility;
use Illuminate\Support\Facades\Hash;
use App\Models\Role;
use App\Models\Page;
use App\Models\AppSetting;
use App\Models\Blog;
use App\Models\Order;
use App\Models\Tax;
use App\Models\Category;
use App\Models\Contact;
use App\Models\Coupon;
use App\Models\Newsletter;
use App\Models\Testimonial;
use App\Models\Setting;
use App\Models\Shipping;
use App\Models\ProductVariant;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Lab404\Impersonate\Impersonate;
use Session;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Cache;
use App\DataTables\StoreDataTable;
use App\Models\StoreWallet;
use App\Models\CurrencyRate;
use App\Models\AuditLog;

class StoreController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        if (auth()->user() && auth()->user()->type == 'super admin') {
            $users = User::select(
                [
                    'users.*',
                ]
            )->join('stores', 'stores.created_by', '=', 'users.id')->where('users.created_by', \Auth::user()->creatorId())->where('users.type', '=', 'admin')->groupBy('users.id')->paginate(7);

            return view('store.index', compact('users'));
        } else {
            return redirect()->back()->with('error', __('Something went wrong'));
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        if (auth()->user() && auth()->user()->type == 'admin') {
            $themes = ['stylique', 'greentic', 'techzonix'];
            $plan = Plan::find(auth()->user()->plan_id);
            if (!empty($plan->themes)) {
                $themes = explode(',', $plan->themes);
            }
            return view('store.create', compact('themes', 'plan'));
        } elseif (auth()->user() && auth()->user()->type == 'super admin') {
            $setting = getSuperAdminAllSetting();

            return view('store.create', compact('setting'));
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    public function userCreate()
    {
        if (auth()->user() && auth()->user()->type == 'super admin') {
            $setting = getSuperAdminAllSetting();

            return view('store.user-create', compact('setting'));
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * Store a newly created resource in storage.
     */
   public function store(Request $request)
{
    if (auth()->user() && auth()->user()->type == 'admin') {
        $validator = \Validator::make(
            $request->all(),
            [
                'storename' => 'required',
            ]
        );
    } else {
        $validator = \Validator::make(
            $request->all(),
            [
                'storename' => 'required',
                'name' => 'required',
                'email' => 'required|unique:users,email',
                'password' => 'required',
            ]
        );
    }

    if ($validator->fails()) {
        $messages = $validator->getMessageBag();

        return redirect()->back()->with('error', implode(' ', $messages->all()));
    }

    /*
    |--------------------------------------------------------------------------
    | Admin creates a new store
    |--------------------------------------------------------------------------
    */
    if (auth()->user() && auth()->user()->type == 'admin') {

        $user = auth()->user();

        $total_store = $user->countStore();

        $plan = Plan::find($user->plan_id);

        /*
         * SAAS-001. `$plan` IS NULLABLE AND THE LIMIT CHECK BELOW DEREFERENCED IT.
         *
         * Two row shapes make it null and both are real in this schema: `users.plan_id` is
         * nullable, so a merchant can hold no plan at all; and `PlanController::destroy()` calls
         * `$plan->delete()` without repointing its subscribers, so a stored `plan_id` can dangle.
         * `PlatformRevenueFiguresTest` has a case for each (`test_a_merchant_with_no_plan_is_in_no
         * _bucket`, `test_a_subscription_pointing_at_a_missing_plan_is_counted_as_unreadable`), and
         * `PlanAssignmentCascadeSafetyTest::test_a_dangling_old_plan_id_does_not_throw_before_the
         * _entitlement_is_saved` records the same shape costing a captured payment elsewhere.
         *
         * Reading `->max_stores` on null is a PHP warning that Laravel promotes to an
         * `ErrorException`, so this door answered HTTP 500 instead of enforcing the limit. Driven,
         * both shapes, by `tests/Feature/Saas/UsageLimitWithoutAPlanTest.php`.
         *
         * NO ALLOWANCE IS INVENTED HERE. `SAAS-001` names usage limits but does not say what
         * "no plan" is allowed, and that is an owner decision -- so a merchant without a readable
         * plan gets the refusal this handler already has for an exhausted allowance. That is the
         * conservative answer and it changes nothing for any merchant who has a plan.
         */
        if ($plan && ($total_store < $plan->max_stores || $plan->max_stores == -1)) {

            $slug = User::slugs($request->storename);

            $store = Store::create([
                'name' => $request->storename,
                'email' => $user->email,
                'theme_id' => $request->theme_id ?? 'stylique',
                'slug' => $slug,
                'default_language' => $user->default_language ?? 'en',
                'created_by' => $user->id,
            ]);

            /*
             * GAP-264 -- A MERCHANT WHO HAD NO STORE NOW HAS THIS ONE SELECTED.
             *
             * `users.current_store` is the tenant discriminator, and this branch never wrote it: a
             * merchant creating a store simply kept whatever was selected before. For a merchant
             * who had NOTHING selected -- the storeless principal `GAP-264` is about, and any
             * merchant creating their first store through this screen -- that left the
             * discriminator empty after the one action meant to fix it. `getCurrentStore()` has a
             * `created_by` fallback, so the panel does limp along without this; the row is the
             * fact, and a fallback existing is not a reason to leave it unwritten. Measured: with
             * the column empty, `getOrderChart()`'s raw read of it disagreed with every other
             * store resolution on the request and signed the merchant out mid-dashboard.
             *
             * ONLY WHEN IT IS EMPTY, DELIBERATELY. Switching the active store out from under a
             * merchant who already has one, as a side effect of adding a second, would be a
             * surprise on every screen they open next -- and `changeStore()` is the door for that,
             * with its own audit record (`R4-03`).
             */
            if (empty($user->current_store)) {
                $user->current_store = $store->id;
                $user->save();
            }

            /*
             * Create default store settings first
             */
            defaultSetting($store->id, 'admin', $user);

            /*
             * Force default currency to USD
             */
            $defaultCurrencySettings = [
                'defult_currancy' => 'USD',
                'defult_currancy_symbol' => '$',
                'CURRENCY_NAME' => 'USD',
                'CURRENCY' => '$',
            ];

            foreach ($defaultCurrencySettings as $key => $value) {

                Setting::updateOrCreate(
                    [
                        'name' => $key,
                        'store_id' => $store->id,
                    ],
                    [
                        'value' => $value,
                        'name' => $key,
                        'store_id' => $store->id,
                        'created_by' => $user->id,
                    ]
                );
            }

            /*
             * Create store wallet in USD
             */
            StoreWallet::firstOrCreate(
                [
                    'store_id' => $store->id,
                ],
                [
                    'currency_code' => 'USD',
                    'available_balance' => 0,
                    'pending_balance' => 0,
                    'withdrawal_pending_balance' => 0,
                    'total_income' => 0,
                    'total_withdrawn' => 0,
                ]
            );

$defaultCurrencies = [
    ['code' => 'USD', 'name' => 'US Dollar',          'symbol' => '$',   'rate' => 1],
    ['code' => 'EUR', 'name' => 'Euro',               'symbol' => '€',   'rate' => 1],
    ['code' => 'SYP', 'name' => 'Syrian Pound',       'symbol' => 'ل.س', 'rate' => 1],
    ['code' => 'LBP', 'name' => 'Lebanese Pound',     'symbol' => 'ل.ل', 'rate' => 1],
    ['code' => 'IQD', 'name' => 'Iraqi Dinar',        'symbol' => 'د.ع', 'rate' => 1],
    ['code' => 'EGP', 'name' => 'Egyptian Pound',     'symbol' => 'ج.م', 'rate' => 1],
    ['code' => 'JOD', 'name' => 'Jordanian Dinar',    'symbol' => 'د.أ', 'rate' => 1],
    ['code' => 'SAR', 'name' => 'Saudi Riyal',        'symbol' => 'ر.س', 'rate' => 1],
    ['code' => 'AED', 'name' => 'UAE Dirham',         'symbol' => 'د.إ', 'rate' => 1],
    ['code' => 'KWD', 'name' => 'Kuwaiti Dinar',      'symbol' => 'د.ك', 'rate' => 1],
    ['code' => 'QAR', 'name' => 'Qatari Riyal',       'symbol' => 'ر.ق', 'rate' => 1],
    ['code' => 'BHD', 'name' => 'Bahraini Dinar',     'symbol' => 'د.ب', 'rate' => 1],
    ['code' => 'OMR', 'name' => 'Omani Rial',         'symbol' => 'ر.ع', 'rate' => 1],
];

foreach ($defaultCurrencies as $currency) {

    CurrencyRate::updateOrCreate(
        [
            'store_id' => $store->id,
            'currency_code' => $currency['code'],
        ],
        [
            'currency_name' => $currency['name'],
            'symbol' => $currency['symbol'],
            'rate_per_usd' => $currency['rate'],
            'is_active' => 1,
            'created_by' => $user->id,
        ]
    );
}



            pageDefaultData($store->id);

            return redirect()->back()->with(
                'success',
                'Store successfully created.'
            );

        } else {

            return redirect()->back()->with(
                'error',
                __('Your Store limit is over, Please upgrade plan')
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Super Admin creates a new admin + store
    |--------------------------------------------------------------------------
    */
    else {

        if (auth()->user() && auth()->user()->type == 'super admin') {

            $superAdmin = Cache::remember(
                'super_admin_details',
                3600,
                function () {
                    return User::where('type', 'super admin')->first();
                }
            );

            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'profile_image' => 'uploads/profile/avatar.png',
                'type' => 'admin',
                'email_verified_at' => date("Y-m-d H:i:s"),
                'password' => Hash::make($request->password),
                // NO NUMBER, rather than a made-up one (B4). This wrote the literal
                // 7878787878 for every merchant Super Admin created, which is not a
                // placeholder in any meaningful sense -- it is a real, dialable number
                // belonging to somebody, sitting in the column the platform addresses its
                // operational notices from. A merchant with no number on record is reported
                // as unreachable on the Super Admin integration page and is asked to confirm
                // one; a merchant with a fabricated number looks reachable and is not.
                'mobile' => null,
                'register_type' => 'email',
                'language' => $superAdmin->default_language ?? 'en',
                'default_language' => $superAdmin->default_language ?? 'en',
                'plan_id' => '1',
                'created_by' => 1,
            ]);

            $slug = User::slugs($request->storename);

            $store = Store::create([
                'name' => $request->storename,
                'email' => $request->email,
                'theme_id' => $request->theme_id ?? 'stylique',
                'slug' => $slug,
                'default_language' => $user->default_language,
                'created_by' => $user->id,
            ]);

            /*
             * Set current store
             */
            $user->current_store = $store->id;
            $user->save();

            $user->assignPlan(1);

            /*
             * Create default store settings first
             */
            defaultSetting($store->id, 'admin', $user);

            /*
             * Force default currency to USD
             */
            $defaultCurrencySettings = [
                'defult_currancy' => 'USD',
                'defult_currancy_symbol' => '$',
                'CURRENCY_NAME' => 'USD',
                'CURRENCY' => '$',
            ];

            foreach ($defaultCurrencySettings as $key => $value) {

                Setting::updateOrCreate(
                    [
                        'name' => $key,
                        'store_id' => $store->id,
                    ],
                    [
                        'value' => $value,
                        'name' => $key,
                        'store_id' => $store->id,
                        'created_by' => $user->id,
                    ]
                );
            }

            /*
             * Create store wallet in USD
             */
            StoreWallet::firstOrCreate(
                [
                    'store_id' => $store->id,
                ],
                [
                    'currency_code' => 'USD',
                    'available_balance' => 0,
                    'pending_balance' => 0,
                    'withdrawal_pending_balance' => 0,
                    'total_income' => 0,
                    'total_withdrawn' => 0,
                ]
            );
$defaultCurrencies = [
    ['code' => 'USD', 'name' => 'US Dollar',          'symbol' => '$',   'rate' => 1],
    ['code' => 'EUR', 'name' => 'Euro',               'symbol' => '€',   'rate' => 1],
    ['code' => 'SYP', 'name' => 'Syrian Pound',       'symbol' => 'ل.س', 'rate' => 1],
    ['code' => 'LBP', 'name' => 'Lebanese Pound',     'symbol' => 'ل.ل', 'rate' => 1],
    ['code' => 'IQD', 'name' => 'Iraqi Dinar',        'symbol' => 'د.ع', 'rate' => 1],
    ['code' => 'EGP', 'name' => 'Egyptian Pound',     'symbol' => 'ج.م', 'rate' => 1],
    ['code' => 'JOD', 'name' => 'Jordanian Dinar',    'symbol' => 'د.أ', 'rate' => 1],
    ['code' => 'SAR', 'name' => 'Saudi Riyal',        'symbol' => 'ر.س', 'rate' => 1],
    ['code' => 'AED', 'name' => 'UAE Dirham',         'symbol' => 'د.إ', 'rate' => 1],
    ['code' => 'KWD', 'name' => 'Kuwaiti Dinar',      'symbol' => 'د.ك', 'rate' => 1],
    ['code' => 'QAR', 'name' => 'Qatari Riyal',       'symbol' => 'ر.ق', 'rate' => 1],
    ['code' => 'BHD', 'name' => 'Bahraini Dinar',     'symbol' => 'د.ب', 'rate' => 1],
    ['code' => 'OMR', 'name' => 'Omani Rial',         'symbol' => 'ر.ع', 'rate' => 1],
];

foreach ($defaultCurrencies as $currency) {

    CurrencyRate::updateOrCreate(
        [
            'store_id' => $store->id,
            'currency_code' => $currency['code'],
        ],
        [
            'currency_name' => $currency['name'],
            'symbol' => $currency['symbol'],
            'rate_per_usd' => $currency['rate'],
            'is_active' => 1,
            'created_by' => $user->id,
        ]
    );
}
            pageDefaultData($store->id);

            Utility::userDefaultData($user->id);

            $role_r = Role::where('name', 'admin')->first();

            $user->addRole($role_r);

            $setting = getSuperAdminAllSetting();

            if ($setting['email_verification'] == "on") {

                $user->email_verified_at = null;

                $user->save();

                config([
                    'mail.driver' => $setting['MAIL_DRIVER'] ?? '',
                    'mail.host' => $setting['MAIL_HOST'] ?? '',
                    'mail.port' => $setting['MAIL_PORT'] ?? '',
                    'mail.encryption' => $setting['MAIL_ENCRYPTION'] ?? '',
                    'mail.username' => $setting['MAIL_USERNAME'] ?? '',
                    'mail.password' => $setting['MAIL_PASSWORD'] ?? '',
                    'mail.from.address' => $setting['MAIL_FROM_ADDRESS'] ?? '',
                    'mail.from.name' => $setting['MAIL_FROM_NAME'] ?? '',
                ]);

                try {

                    // event(new Registered($user));

                    $user->sendEmailVerificationNotification();

                } catch (\Exception $e) {
                }
            }

            return redirect()->back()->with(
                'success',
                'User successfully created.'
            );

        } else {

            return redirect()->back()->with(
                'error',
                __('Permission denied.')
            );
        }
    }
}

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    /**
     * `$id` HERE IS A **USER** ID. In `update()` below it is a **STORE** ID.
     *
     * That is not a typo in this comment -- the two methods on the same resource route take
     * different kinds of id, and `resources/views/store/edit.blade.php` quietly bridges the gap by
     * submitting `$store->id` rather than echoing back the `$id` it was reached with. So the happy
     * path works, and `PUT /stores/{userId}` typed by hand writes to **whichever store happens to
     * carry that number as its own id** -- a different tenant from the one this form was opened
     * for.
     *
     * `update()` REFUSES AN UNRESOLVABLE ID AND A BROKEN OWNER LINK, NOT A MISMATCHED ONE. An
     * earlier version of this note claimed it "refuses that", which an independent review showed
     * was an overclaim: if the number is both a user id and a store id, both lookups succeed and
     * the write lands on the wrong store. Only the platform operator can reach it (they may
     * legitimately administer any store, so this is an integrity footgun rather than a cross-tenant
     * authorization hole), and nothing in the UI links `stores.edit` or `stores.update` at all --
     * the stores list links `users.edit`. A real fix means posting the owner's user id and
     * verifying `$store->created_by` against it, which is a behavioural change larger than the
     * finding warrants, so it is reported rather than taken.
     *
     * `destroy($id)` takes a USER id like this method; `show()` is empty. Both are left taking the
     * id they already take: changing the meaning of a route parameter is a behavioural change, not
     * a security fix.
     */
    public function edit($id)
    {
        if (! $this->callerMayAdministerStores()) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $user = User::find($id);

        // `User::find($id)` was dereferenced unguarded, so an unknown id was a 500 rather than a
        // refusal. `User` is not tenant-scoped and has no `store_id`, so nothing else narrows it.
        if (! $user) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $store = Store::where('created_by', $user->id)->first();
        $setting = getSuperAdminAllSetting();

        return view('store.edit', compact('store', 'user', 'setting'));
    }

    /**
     * Update the specified resource in storage.
     */
    /**
     * `$id` HERE IS A **STORE** ID, unlike `edit()` above, which takes a user id.
     *
     * THIS METHOD REWRITES A MERCHANT'S EMAIL ADDRESS, which is an account-takeover primitive:
     * change the address, then drive password reset against the new one. It also rewrites the
     * store's `slug`, which is the storefront's public identity and the key every storefront
     * handler resolves its tenant from (`getStore($slug)`, `getRouteStoreId()`).
     *
     * Shipped, it was gated on `auth()->user()->type == 'super admin'` and nothing else -- no
     * permission, no policy, and no null handling, so `Store::find($id)` returning null was a 500
     * on `$store->created_by`. Two guards are added below and both can only REFUSE more than
     * before:
     *
     *   * the operator test is routed through one named helper instead of an inline string
     *     comparison repeated across this controller, so it cannot drift method by method -- which
     *     is exactly how the operator-spelling defect in `UserPolicy` arose;
     *   * the store and its owner must both resolve, and the owner link must be consistent.
     *
     * The strictness of the operator test is UNCHANGED on purpose. `UserPolicy::isOperator()`
     * normalises case and a trailing space, and MySQL's `utf8mb4_unicode_ci` treats `'Super Admin'`
     * as equal to `'super admin'` -- so a row typed that way is the operator to the database and a
     * stranger to this `==`. Normalising here would ADMIT an actor this code currently refuses, and
     * the owner instruction of 2026-11-11 is *"Do not broaden operator permissions."* So the
     * inconsistency is recorded rather than resolved: it is an owner decision, not a cleanup.
     */
    public function update(Request $request, $id)
    {
        if (! $this->callerMayAdministerStores()) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $store = Store::find($id);

        // `edit()` is reached with a USER id and this method with a STORE id. Refusing an
        // unresolvable id, and an owner link that does not hold, removes the 500s and the
        // half-resolved writes -- but it does NOT refuse a number that happens to be a valid id of
        // both kinds. That residue is operator-only and is recorded on edit()'s docblock rather
        // than papered over here.
        if (! $store) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $user = User::find($store->created_by);

        if (! $user) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $validator = \Validator::make(
            $request->all(),
            [
                'name' => 'required|max:120',
                'storename' => 'required|max:120',
                // `required` ALONE was the rule here, while the sibling `store()` uses
                // `required|unique:users,email` (:107). Found by independent review, and it is the
                // gap in this method's own docblock: it calls email rewriting an account-takeover
                // primitive and then left off the one rule that bounds it. Without uniqueness the
                // operator could set merchant B's address to merchant C's existing one, and both
                // login and the password-reset broker resolve by
                // `User::where('email', ...)->first()` -- so a duplicate silently re-points a
                // recovery flow at the wrong row. Scoped to ignore this user's own id so saving
                // the form unchanged still works.
                'email' => 'required|email|unique:users,email,' . $user->id,
            ]
        );

        if ($validator->fails()) {
            $messages = $validator->getMessageBag();

            return redirect()->back()->with('error', implode(' ', $messages->all()));
        }

        $slug = User::slugs($request->storename);
        $ssAuditOld = ['user_name' => $user->name, 'user_email' => $user->email, 'store_name' => $store->name, 'store_slug' => $store->slug, 'store_email' => $store->email]; // `P2.5-K-04` (owner, 2026-11-30), the THIRD phrase of the decision's own diagnosis -- "Identity change with no permission, no policy and NO AUDIT BASIS." The permission and the policy are the gate at the top of this method; this is the basis, and the previous values are captured here because the five writes below destroy them. Not a new mechanism: `UserController::update()` already records the same two `users` columns through the other identity door. It refuses nothing -- a refused attempt never reaches this line, which `P25K04MerchantIdentityDoorTest::test_a_refused_attempt_records_nothing` asserts, because a log that records refusals says changes happened that did not. ON ONE LINE, IN PLACE OF A BLANK ONE, SO NO LINE NUMBER IN THIS FILE MOVES: 124 `StoreController:<n>` citations across ~40 files were measured against a block version of this change, and CLAUDE.md records that cost once already.
        $store->name = $request->storename;
        $store->slug = $slug;
        $store->email = $request->email;
        $store->update();

        $user->name = $request->name;
        $user->email = $request->email;
        $user->update();
        AuditLog::record('store_identity_updated', $store, $ssAuditOld, ['user_id' => $user->id, 'user_name' => $user->name, 'user_email' => $user->email, 'store_name' => $store->name, 'store_slug' => $store->slug, 'store_email' => $store->email]); // `P2.5-K-04`. `audit_logs.store_id` is NULL and that is MEASURED, not assumed -- an earlier draft of this comment claimed the row is "filed under the store the change was made TO". `AuditAttribution::storeOfSubject()` reads `$subject->getAttribute('store_id')` and a `Store` row has no such column, so the subject contributes nothing and the actor branch then answers null on purpose ("the operator is not a tenant"). The row is therefore attributable BY SUBJECT (`subject_type` + `subject_id`) and NOT by a store filter -- a real limit, now asserted rather than described. Left as the shared attribution helper designs it: special-casing `Store` there would change a predicate 18 other call sites read, which is wider than this decision authorises.
        return redirect()->back()->with('success', __('User Successfully Updated!'));
    }

    /**
     * May the CURRENT caller administer stores belonging to other people?
     *
     * One place, so the test cannot drift method by method. `StoreController` repeated
     * `auth()->user()->type == 'super admin'` inline across its methods, and a repeated inline
     * comparison is precisely how `UserPolicy` ended up with four methods testing operator status
     * four different ways -- three of them against a literal that MySQL's collation and PHP's
     * `===` disagree about.
     *
     * `P2.5-K-04`, OWNER DECISION 2026-11-30: *"gate the merchant-identity door."* THE ANSWER NOW COMES FROM A POLICY AND REQUIRES A PERMISSION. What stood here was the operator string comparison and nothing else, which the decision names exactly: *"it rewrites a merchant's NAME and EMAIL gated on `type == 'super admin'` alone, and in this codebase that string comparison is the only control on the door. Identity change with no permission, no policy and no audit basis."* Measured through the real route before this change, an operator holding an EMPTY permission set took `users.name`, `users.email`, `stores.name`, `stores.slug` and `stores.email` in one 302 and wrote nothing to `audit_logs`, and `GET /stores/{userId}/edit` answered 200.
     * {@see \App\Policies\StorePolicy} carries the whole account. The permission is `Edit User` -- the sibling identity door's own ability, not a new name -- and it is asked BEFORE operator status because that is the owner's recorded decision of 2026-11-10, quoted inside `P0-USER-DELETION-CASCADE.md` §8.1: *"Preserve least-privilege authorization ... Do not reorder the policy merely to bypass a permission denial."* `UserPolicy::update()` has the identical first line, so the two identity doors cannot drift, and `Utility::addNewData()` grants that name to the role named `super admin` on every successful login -- the grant part (2) of this same decision affirms.
     *
     * WHAT THIS DOCBLOCK USED TO SAY, AND WHY THE REPLACEMENT IS NOT A CONTRADICTION. It said *"Operator-only, and deliberately no `isAbleTo()` fallback ... adding a permission branch would widen a platform-level surface rather than narrow it."* That was, and remains, true of a permission offered as an ALTERNATIVE to operator status. The policy requires BOTH, so the surface is narrower and not wider: `P25K04StoreIdentityPolicyTest::test_a_permission_holding_non_operator_may_not` drives four non-operator types holding `Edit User` and refuses each, and nobody previously refused is now admitted.
     *
     * The comparison is kept byte-identical to what shipped -- `== 'super admin'`, not
     * `UserPolicy::isOperator()` -- because normalising it would admit an actor whose `type` is
     * `'Super Admin'` or carries a trailing space, and who is currently refused here. That would
     * be a broadening, and the owner instruction of 2026-11-11 is "Do not broaden operator
     * permissions." The disagreement between this test and the database's collation is real and is
     * reported as an owner decision rather than settled here; it now lives inside the policy, where `test_the_operator_test_is_not_broadened` pins all four spellings so a later cleanup cannot resolve it in the admitting direction. `Gate::forUser(...)->allows()` rather than `authorize()`, so both methods keep answering `redirect()->back()->with('error', ...)` and no caller learns a new response shape; asked of `Store::class` rather than a resolved row, so the question is answered before either method reads anything and the two pre-existing "unresolvable id" refusals keep their own place.
     */
    private function callerMayAdministerStores(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && \Illuminate\Support\Facades\Gate::forUser($actor)->allows(\App\Policies\StorePolicy::ABILITY_ADMINISTER_IDENTITY, Store::class);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {

        // THROUGH THE SHARED HELPER, not a literal comparison. `type !== 'super admin'` disagrees
        // with `UserPolicy::isOperator()` for `'Super Admin'` and for `'super admin '` -- values
        // MySQL's utf8mb4_unicode_ci treats as EQUAL to the literal, so a row typed either way is
        // the operator to the database and a stranger to this line. Found by independent review.
        if (! auth()->user() || ! \App\Policies\UserPolicy::isOperator(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        /*
         * P0-DELETE, THE THIRD DOOR. This route deletes a STORE by deleting its OWNER, which is
         * the unsafe pattern the whole P0 repair is about: `users` has no soft delete and
         * `stores.created_by` is ON DELETE CASCADE, so the row-delete takes the store AND the
         * wallet, the wallet transactions, the withdrawals and the per-order financials with it,
         * while `orders`, `customers` and `products` survive pointing at a store that is gone.
         *
         * IT IS GUARDED RATHER THAN REWRITTEN, on the owner's instruction: *"If implementing a
         * safe guard requires a breaking business decision, keep deletion disabled for the
         * affected cases and report the limitation. Never proceed with destructive behavior."*
         *
         * THE LIMITATION, STATED PLAINLY: a store owner always owns a store, so this route now
         * always refuses. That costs no shipped workflow -- a repo-wide grep finds NO view
         * linking to `stores.destroy`; it is reachable only by a crafted request. The merchant's
         * own store removal is a different route with a UI (`ownerstore-remove`,
         * AppSetting/index.blade.php:285), and that one deletes the STORE, preserving orders and
         * plan orders under owner decision D14.
         *
         * `User::find()` was also unchecked: a non-existent id reached `$user->id` and fatalled.
         */
        $user = User::find($id);

        if ($user === null) {
            return redirect()->back()->with('error', __('User not found.'));
        }

        /*
         * THE SAME TRANSACTION AND THE SAME LOCK AS THE OTHER TWO DOORS. This one was written as a
         * plain check-then-delete and independent review caught it: the reasoning recorded on
         * `UserController::destroy` -- that a store created between the count and the DELETE would
         * be destroyed by a guard that had just proved there was none -- applies here verbatim and
         * had not been applied. Operator-only, so it needs the operator plus a concurrent write;
         * that makes it a consistency hole rather than a live attack, and it is still the kind of
         * hole this whole repair exists to close.
         */
        $blockers = [];

        DB::transaction(function () use ($user, &$blockers) {
            /* `disableCache()`, or the lock is not taken at all -- `GAP-448`, measured 2026-12-06: the
               model-caching package's cache key does not include the lock clause, so on a warm
               cache `lockForUpdate()` on a `Cachable` model emits NO SQL and the code merely
               reads as locked. Pinned by `LockForUpdateSurvivesTheModelCacheTest`. */
            $locked = User::disableCache()->whereKey($user->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $blockers = \App\Services\UserDeletionSafety::blockers($locked);

            if ($blockers !== []) {
                return;
            }

            // UNREACHABLE BY DESIGN, and kept rather than deleted. `settings` is an entry in
            // ORPHAN_DEPENDENCIES, so a user with any `settings` row is already refused above and
            // this line only ever runs when there is nothing to delete. It stays because it is the
            // correct cleanup if `settings` is ever moved out of that list, and a silent gap would
            // be worse than a no-op. Same at UserController::destroy.
            Setting::where('created_by', $locked->id)->delete();

            $locked->delete();
        });

        if ($blockers !== []) {
            return redirect()->back()->with(
                'error',
                __('This account cannot be deleted because it still owns data.') . ' '
                . implode('; ', $blockers)
            );
        }

        return redirect()->back()->with('success', __('Store Successfully Deleted!'));
    }


    public function pwaSetting(Request $request, $id)
    {
        session()->put(['setting_tab' => 'pwa_setting']);

        // NEW-STORE-OWNERSHIP-01. Was `Store::find($id)` with no ownership test, so a merchant
        // could rewrite ANOTHER store's `enable_pwa_store` flag and overwrite that store's
        // published manifest.json with caller-supplied title, name and colours.
        //
        // The raw `$id` is ALSO interpolated straight into three filesystem paths further down
        // ('storage/uploads/customer_app/store_' . $id), so an id of the form `1/../../x` was a
        // path-traversal write. Every one of those sites now uses `$store->id`, an integer the
        // database returned, rather than the request string.
        $store = $this->resolveOwnedStore($id);

        if (!$store) {
            abort(403, __('You do not have permission to access this store.'));
        }

        $themeSettings = getThemeSetting($store->id, $store->theme_id);
        $favicon = $themeSettings['header_favicon'] ?? '';
        $theme_name = APP_THEME();
        
        $favicon = get_file($favicon);
        $store['enable_pwa_store'] = $request->pwa_store ?? 'off';
        if ($request->pwa_store == 'on') {
            $validator = \Validator::make(
                $request->all(),
                [
                    'pwa_app_title' => 'required|max:100',
                    'pwa_app_name' => 'required|max:50',
                    'pwa_app_background_color' => 'required|max:15',
                    'pwa_app_theme_color' => 'required|max:15',
                ]
            );
            if ($validator->fails()) {
                $messages = $validator->getMessageBag();
                return redirect()->back()->with('error', implode(' ', $messages->all()));
            }
            $enable_storelink = Utility::GetValueByName('enable_storelink', $store->id);
            $enable_domain = Utility::GetValueByName('enable_domain', $store->id);
            $enable_subdomain = Utility::GetValueByName('enable_subdomain', $store->id);
            $domains = Utility::GetValueByName('domains', $store->id);
            $subdomain = Utility::GetValueByName('subdomain', $store->id);

            if ($enable_domain == 'on') {
                $start_url = 'https://' . $domains;
            } elseif ($enable_subdomain == 'on') {
                $start_url = 'https://' . $subdomain;
            } elseif ($enable_storelink) {
                $start_url = route('landing_page', $store->slug);
            } else {
                $start_url = route('landing_page', $store->slug);
            }

            list($width, $height) = getimagesize($favicon);
            $mainfest =
                '{
                    "lang": "' . $store['lang'] . '",
                    "name": "' . $request->pwa_app_title . '",
                    "short_name": "' . $request->pwa_app_name . '",
                    "start_url": "' . $start_url.'",
                    "display": "standalone",
                    "background_color": "' . $request->pwa_app_background_color . '",
                    "theme_color": "' . $request->pwa_app_theme_color . '",
                    "orientation": "portrait",
                    "categories": [
                        "shopping"
                    ],
                    "icons": [
                        {
                            "src": "' . $favicon . '",
                            "sizes": "128x128",
                            "type": "image/png",
                            "purpose": "any"
                        },
                        {
                            "src": "' . $favicon . '",
                            "sizes": "144x144",
                            "type": "image/png",
                            "purpose": "any"
                        },
                        {
                            "src": "' . $favicon . '",
                            "sizes": "152x152",
                            "type": "image/png",
                            "purpose": "any"
                        },
                        {
                            "src": "' . $favicon . '",
                            "sizes": "192x192",
                            "type": "image/png",
                            "purpose": "any"
                        },
                        {
                            "src": "' . $favicon . '",
                            "sizes": "256x256",
                            "type": "image/png",
                            "purpose": "any"
                        },
                        {
                            "src": "' . $favicon . '",
                            "sizes": "512x512",
                            "type": "image/png",
                            "purpose": "any"
                        },
                        {
                            "src": "' . $favicon . '",
                            "sizes": "1024x1024",
                            "type": "image/png",
                            "purpose": "any"
                        },
                        {
                            "src": "' . $favicon . '",
                            "sizes": "' . ($width ?? 30) . 'x' . ($height ?? 30) . '",
                            "type": "image/png",
                            "purpose": "any"
                        }
                    ]
                }';
            // `$store->id` (an integer from the database), NOT the raw request `$id` -- see the
            // path-traversal note at the top of this method.
            if (!file_exists('storage/uploads/customer_app/store_' . $store->id)) {
                mkdir(storage_path('uploads/customer_app/store_' . $store->id), 0777, true);
            }
            if (!file_exists('storage/uploads/customer_app/store_' . $store->id . '/manifest.json')) {
                fopen('storage/uploads/customer_app/store_' . $store->id . "/manifest.json", "w");
            }
            \File::put('storage/uploads/customer_app/store_' . $store->id . '/manifest.json', $mainfest);
        }
        $store->update();
        return redirect()->back()->with('success', __('PWA setting successfully Update.'));
    }

    /**
     * NEW-STORE-OWNERSHIP-01 -- the one ownership predicate for a caller-supplied store id.
     *
     * This is `changeStore()`'s R4-03 predicate, lifted into a method so the three methods
     * below cannot drift from it. `creatorId()` resolves a staff member to their owning admin
     * (User.php:95-105), which is what keeps staff and multi-store merchants working, and the
     * platform operator is admitted unconstrained because that is the contract every other
     * method in this controller already uses (index:44, edit:439, update:456, destroy:497,
     * list:978).
     *
     * Returns null when the id names no store OR names a store the caller does not own -- the
     * two cases are DELIBERATELY indistinguishable to the caller, so this is not an oracle for
     * which store ids exist.
     */
    private function resolveOwnedStore($id): ?Store
    {
        $user = auth()->user();

        if (!$user) {
            return null;
        }

        $query = Store::where('id', $id);

        // `strtolower(trim())` rather than a bare `!== 'super admin'`. Every other type
        // predicate written for this phase normalises first -- PlatformOperatorOnly::handle()
        // (app/Http/Middleware/PlatformOperatorOnly.php:61) and
        // App\Policies\PlanOrderPolicy::isPlatformAdmin() -- and the exact-case comparison here
        // was the odd one out. It fails in the SAFE direction (a 'Super admin' row would be
        // treated as a merchant and scoped by created_by, not waved through), so this is a
        // consistency repair and not a hole being closed; it matters because the same string is
        // compared eleven different ways across this codebase and the next person copying one of
        // them should copy the normalising form.
        if (strtolower(trim((string) $user->type)) !== 'super admin') {
            // P1-SEC-66: no merchant tenant root, no owned store (see changeStore()).
            $root = \App\Policies\UserPolicy::merchantTenantRoot($user);

            if ($root === null) {
                return null;
            }

            $query->where('created_by', $root);
        }

        return $query->first();
    }

    public function changeStore($id)
    {
        $user = auth()->user();

        // R4-03: the tenant discriminator (users.current_store) is writable by the
        // caller, so this lookup MUST be constrained to stores the caller owns.
        // Without the predicate, pointing current_store at any store id nullified
        // every `where('store_id', getCurrentStore())` filter in the application.
        // UserPolicy::merchantTenantRoot() resolves staff members to their owning
        // admin (and refuses a demoted row, which is why it is not creatorId()).
        //
        // AND THE PREDICATE IS SKIPPED FOR THE PLATFORM OPERATOR BY DESIGN, so the
        // sentence above is the MERCHANT's case only: a `super admin` switches to
        // any store on the platform, and this route needs no impersonation to
        // reach. That is recorded (`operator_store_switched`, below) and it is NOT
        // gated by `config('support_access.enforce')`, which governs
        // `LoginWithAdmin()` alone. Whether it should be is owner question 1c in
        // docs/development/phase-6/PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md --
        // written here because a reader who stops at the first sentence concludes
        // the door is narrower than it is, which is exactly what happened on
        // 2026-12-05 to the support-access config heading and twice to its report.
        $query = Store::where('id', $id);

        if ($user->type !== 'super admin') {
            // P1-SEC-66: the tenant root must be a MERCHANT. `creatorId()` alone is the operator's id for a user rooted at the platform (a merchant who
            // demoted their own `type`, or staff the operator created), and the operator's own store carries `created_by = 1`: this let that user point
            // `current_store` -- the discriminator -- at the operator's store.
            $root = \App\Policies\UserPolicy::merchantTenantRoot($user);

            if ($root === null) {
                abort(403, __('You do not have permission to access this store.'));
            }

            $query->where('created_by', $root);
        }

        $store = $query->first();

        if (!$store) {
            abort(403, __('You do not have permission to access this store.'));
        }

        // `==`, not `=`: the original assignment always evaluated truthy, so the
        // is_active guard was dead code and the error branch was unreachable.
        if ($store->is_active != 1) {
            return redirect()->back()->with('error', __('Store is locked'));
        }

        $previous = $user->current_store;

        $user->current_store = $store->id;
        $user->update();

        /*
         * THE SECOND WAY INTO A MERCHANT'S TENANT, AND IT LEFT NO TRACE.
         *
         * `SUPPORT-004` of the recovered plan asks for temporary, scoped support access with merchant
         * consent and an AUDIT LOG. Only the audit half exists, and it covered one door of two:
         * `App\Support\Audit\RecordImpersonation` records `LoginWithAdmin` ("log in as this
         * merchant"). This handler is the other. For a merchant the lookup above confines the target
         * to their own tenant; for the platform operator that predicate is SKIPPED by design, so one
         * request points `users.current_store` -- the discriminator every
         * `where('store_id', getCurrentStore())` reads -- at any merchant's store, and the whole panel
         * then answers for that tenant.
         *
         * It is the LESS visible of the two, not the more: impersonation at least changes the
         * signed-in user, so later rows carry the merchant's id; a store switch leaves the OPERATOR's
         * id on them with nothing saying whose data was on the screen.
         *
         * AFTER THE WRITE, DELIBERATELY. A row written before it would claim a tenant was entered
         * when the switch was refused, and a trail that over-reports is worse than one that is
         * silent, because it will be believed.
         *
         * ONLY THE OPERATOR ENTERING SOMEBODY ELSE'S TENANT. A merchant or a staff member is confined
         * by the predicate above to stores their own tenant owns, which is ordinary product use and
         * visible to that tenant; recording it would fill the support-access trail with noise, and a
         * noisy trail is not read. `isOperator()` rather than the raw `!==` above because operator
         * status is a string comparison whose stored case and padding are not guaranteed -- and it is
         * strictly the broader test, so no cross-tenant switch escapes it.
         *
         * NO PERMISSION CHANGES. Who may switch, and the operator's bypass, are untouched; narrowing
         * either is an owner decision. The temporary, scoped and consented halves of `SUPPORT-004`
         * need storage this container may not migrate and remain open on `GAP-176`.
         */
        if (\App\Policies\UserPolicy::isOperator($user) && (int) $store->created_by !== (int) $user->id) {
            \App\Models\AuditLog::record(
                'operator_store_switched',
                $store,
                ['current_store' => $previous],
                ['current_store' => $store->id],
                $user instanceof \App\Models\User ? $user : null
            );
        }

        return redirect()->back()->with('success', __('Store Change Successfully!'));
    }

    public function storeResetPassword($id)
    {
        // SEC-F1. Crypt::decrypt() on the route parameter is NOT an
        // authorization control: APP_KEY is in git history, so an encrypted
        // parameter is forgeable for any user id. Treating it as a control is
        // exactly what produced this bug -- and note the update sibling below
        // never even used the encrypted form, it took the raw id, which is what
        // resources/views/store/reset.blade.php:1 posts.
        $eId = \Crypt::decrypt($id);
        $user = User::findOrFail($eId);

        $this->authorize('resetPassword', $user);

        return view('store.reset', compact('user'));
    }

    public function storeResetPasswordUpdate(Request $request, $id)
    {

        $validator = \Validator::make(
            $request->all(),
            [
                'password' => 'required|confirmed|same:password_confirmation',
            ]
        );

        if ($validator->fails()) {
            $messages = $validator->getMessageBag();

            return redirect()->back()->with('error', $messages->first());
        }

        // SEC-F1. This method had ZERO authorization: no permission check, no
        // ownership check, no authenticated-user check. Any caller could set the
        // password of any account on the platform, including the platform super
        // admin, and User.php casts 'password' => 'hashed' so the write produced
        // a WORKING credential.
        $user = User::findOrFail($id);

        $this->authorize('resetPassword', $user);

        $user->forceFill([
            'password' => Hash::make($request->password),
        ])->save();

        AuditLog::record('store_user_password_reset', $user);

        return redirect()->back()->with('success', 'User Password successfully updated.');
    }

    public function ownerstoredestroy($id)
    {

        $user = auth()->user();

        // NEW-STORE-OWNERSHIP-01, THE WORST OF THE THREE. This was `Store::find($id)` with NO
        // ownership test, while the `$user_stores > 1` guard below counts the CALLER's stores --
        // so the guard answered a question about the caller and the deletion then ran against a
        // store chosen by the caller. Any merchant holding two or more stores could
        // IRREVERSIBLY destroy ANY OTHER merchant's store: the block below deletes that store's
        // pages, orders, app settings, blogs, contacts, coupons, categories, newsletters, plan
        // orders, testimonials, settings, shippings, taxes, product variants and
        // shetabit_visits, runs ProductController::destroy over every product (which unlinks
        // uploaded media from disk), and finally deletes the store row. Nothing here is
        // recoverable and nothing here was authorized.
        //
        // The `$user_stores` count is left EXACTLY as it was, deliberately: it is the
        // pre-existing "you cannot delete your last store" guard, and rewriting it to
        // creatorId() would newly ALLOW a staff member to delete their employer's store. This
        // change only ever REMOVES capability.
        $store = $this->resolveOwnedStore($id);

        if (!$store) {
            abort(403, __('You do not have permission to access this store.'));
        }

        $user_stores = Store::where('created_by', $user->id)->count();

        if ($user_stores > 1) {
            Page::where('store_id', $store->id)->delete();

            /*
             * ORDERS ARE NOT DELETED.  P1-ORD-03 (#22), OWNER DECISION D14.
             *
             * This is the surface the task's own acceptance criterion names -- "deleting a MERCHANT
             * account cannot destroy order history" -- and it was still live: `Order::where('store_id',
             * $store->id)->delete()`, plus the `PlanOrder` delete further down, wiped the store's
             * entire sales and billing history along with its pages and settings.
             *
             * THE CONSEQUENCE IS STATED RATHER THAN HIDDEN: `Store` does NOT soft-delete, so orders
             * kept here will reference a `store_id` whose row is gone. That is the honest cost of
             * preserving accounting records when the store itself is destroyed, and it is the right
             * side of the trade: a dangling reference can be read, a deleted row cannot.
             */

            AppSetting::where('store_id', $store->id)->delete();
            Blog::where('store_id', $store->id)->delete();
            Contact::where('store_id', $store->id)->delete();
            Coupon::where('store_id', $store->id)->delete();
            /*
             * P1-INV-25, THE WEB TWIN. Above the Category delete, below everything else, and both
             * halves of that placement are deliberate.
             *
             * ABOVE IT because `products.category_id` is ON DELETE CASCADE against `categories.id`
             * -- the same FK P1-INV-12/D13 was built around -- so with the old order the
             * categories went first, the cascade took the products, and this loop read an EMPTY
             * collection. ProductController::destroy(), the only thing that unlinks the image
             * files and corrects the used-storage figure, never ran.
             *
             * AND THE RECLAIMER IS CALLED DIRECTLY because destroy() is gated on
             * `Delete Products` and refuses SILENTLY, which a store owner need not hold -- so the
             * reorder alone fixed nothing. The loop is kept for the rest of what destroy() does.
             *
             * `$store->created_by`, NOT `$user->creatorId()`: resolveOwnedStore() drops its
             * ownership predicate for a `super admin` (:681-683), so the operator can wipe any
             * merchant's store, and changeproductStorageLimit() debits whichever user id it is
             * handed -- the caller's id would charge the OPERATOR and leave the merchant charged
             * for ever, which is the harm this task removes. See the service's docblock.
             *
             * See Api\DashboardController::DeleteStore for the twin and
             * StoreWipeMediaOrderingTest for the measurement on both.
             */
            \App\Services\ProductMediaReclaimer::reclaimStore($store->id, $store->created_by);

            $products = Product::where('store_id', $store->id)->get();
            $pro_img = new ProductController();
            foreach ($products as $pro) {
                $pro_img->destroy($pro);
            }

            Category::where('store_id', $store->id)->delete();
            Newsletter::where('store_id', $store->id)->delete();
            // PlanOrder IS BILLING. Same decision as the `Order` delete above: these are the
            // records of what the merchant paid the platform, and they outlive the store.
            // PlanOrder::where('store_id', $store->id)->delete();
            Testimonial::where('store_id', $store->id)->delete();
            Setting::where('store_id', $store->id)->delete();
            Shipping::where('store_id', $store->id)->delete();
            Tax::where('store_id', $store->id)->delete();
            ProductVariant::where('store_id', $store->id)->delete();
            // Wishlist::where('store_id', $store->id)->delete();

            DB::table('shetabit_visits')->where('store_id', $store->id)->delete();


            $store->delete();
            $userstore = Store::where('created_by', $user->id)->first();

            $user->current_store = $userstore->id;
            $user->save();

            return redirect()->route('dashboard');
        } else {
            return redirect()->back()->with('error', __('You have only one store'));
        }
    }

    /**
     * SEC-F6 -- IMPERSONATION, PLATFORM TAKEOVER. Previously the ONLY gate here
     * was `auth()->check()`: "is ANYONE logged in", not "may YOU do this". There
     * was no ownership check, no permission check, no type check and no Policy.
     *
     * The reachability chain was: public self-registration (routes/auth.php:18)
     * grants type=admin -> forge an encrypted id, because APP_KEY is in git
     * history -> GET this route -> a fully authenticated session as ANY account,
     * including the platform super admin.
     *
     * The authorize() call below is the control. The decrypt() is not, and must
     * never again be described as one. canImpersonate()/canBeImpersonated() are
     * additionally overridden on App\Models\User so that the vendor trait's
     * unverifiable defaults are not relied upon either.
     */
    public function LoginWithAdmin(Request $request, $id)
    {
        // findOrFail so a bad or forged id is a 404 rather than a silent
        // fall-through that returned no response at all.
        $user = User::findOrFail(decrypt($id));

        $this->authorize('impersonate', $user);

        /*
         * `SUPPORT-004` / `SUPPORT-005` — THE CONSENT, EXPIRY AND SCOPE CLAUSES, CONSULTED HERE.
         *
         * Until this call the only control on "log in as this merchant" was
         * `UserPolicy::impersonate` (operator only, not self, not another operator) plus the audit
         * row `App\Support\Audit\RecordImpersonation` writes. That satisfies the AUDIT clause of
         * `SUPPORT-004` and none of the other three: the operator self-authorised, the session
         * never expired, and there was no way to ask for less than everything.
         *
         * AFTER `authorize()`, DELIBERATELY. The policy answers "is this person allowed to do
         * support work at all"; the grant answers "is there a live authorisation for THIS access".
         * A grant must never admit someone the policy refuses, so the policy runs first and this is
         * strictly narrowing. It also means a `tenant-authz-reviewer` reading the policy still sees
         * the whole permission story in one place.
         *
         * TWO MODES, AND NEITHER IS SILENT — `config('support_access.enforce')`, owner question 1:
         *
         *   ENFORCED      no live grant covering every store the merchant owns => refused, with a
         *                 `support_access_refused` audit row naming why.
         *   NOT ENFORCED  (the shipped default) the access proceeds exactly as it does today, and a
         *                 `support_access_ungranted` row is written. That row is the point: it makes
         *                 the gap `SUPPORT-004` names COUNTABLE before the owner has to decide
         *                 whether to switch enforcement on, and nobody has that number today.
         *
         * When a grant IS live, `recordUse()` writes one `support_access_used` row and advances the
         * grant's counters, so "what did support actually do with the access I gave them" has an
         * answer per use rather than per session.
         *
         * WHY THE DEFAULT IS `false` IN PRODUCTION. With the table empty, `true` refuses every
         * support login on the first deploy — support staff could not help a merchant who is on
         * the phone. Switching it on was named as owner question 1 rather than taken by this
         * change. `SupportAccessEnforcementTest` drives both modes and asserts opposite outcomes,
         * so the enforced path is executed in CI and is not dormant code.
         *
         * **TWO CORRECTIONS, 2026-12-13.** This paragraph said the consent screen *"is the half of
         * this requirement that is not built here"*. (1) It was built on 2026-11-30 under `J30` —
         * `GET /support-access`, `SupportAccessConsentController` — so the prerequisite it names is
         * met, and a reader could have taken the old sentence as "so flip the key". (2) The owner
         * ANSWERED question 1 that same day: *"measure first, then enforce"*, which authorises the
         * measurement and the screen and explicitly not enforcement. So the key stays off in
         * production by DECISION, not for want of a screen. Since 2026-12-12 the default is
         * environment-aware (`SupportAccessEnforcement::enforcedByDefaultIn()`): ON in `local`, so
         * the enforced path is exercised by a real deployment, and OFF everywhere else.
         */
        $supportAccess = \App\Support\SupportAccess\SupportAccessGate::impersonationDecision(
            $request->user(),
            $user
        );

        /*
         * THE ACTOR IS CAPTURED BEFORE `take()`, and every audit call below uses it.
         *
         * `take()` calls `quietLogin($to)`, so after it the session guard holds the IMPERSONATED
         * MERCHANT -- `RecordImpersonation`'s docblock measured this in the vendor source. A row
         * built from `$request->user()` after that point reads as the merchant having acted on
         * themselves. `AuditLog::record()` takes an explicit actor for exactly this hazard.
         */
        $actingOperator = $request->user() instanceof \App\Models\User ? $request->user() : null;

        /*
         * THE ENFORCED REFUSAL. `take()` never runs, so this row IS the fact: an access was asked
         * for and refused for want of consent.
         */
        /*
         * THE ENFORCEMENT MODE, RESOLVED ONCE AND PASSED — `SupportAccessEnforcement`.
         *
         * `isEnforced()` alone was a boolean and the door branched on it directly. Two states are
         * not enough, because `true` could not be switched on: with an empty grant table it refuses
         * every support login, and the day it is switched on is always such a day. The four states
         * that class defines make the flip survivable — see its docblock. `NOT_READY` also removes
         * the **HTTP 500** this handler really answered on a host whose migration had not run,
         * which is the state `SUPPORT-004` (c) records for production.
         *
         * RESOLVED ONCE, ABOVE BOTH BRANCHES. `mode()` is deliberately not memoised (an
         * authorization answer that is cached is an authorization answer that is stale), so asking
         * it twice could straddle a migration finishing and let the refusal and the audit row
         * disagree about which mode was in force.
         */
        $enforcementMode = \App\Support\SupportAccess\SupportAccessEnforcement::mode();

        if (! $supportAccess['allowed']
            && \App\Support\SupportAccess\SupportAccessEnforcement::refuses($enforcementMode)) {
            \App\Support\SupportAccess\SupportAccessAudit::recordUngranted(
                \App\Support\SupportAccess\SupportAccessAudit::REFUSED,
                $user,
                $actingOperator,
                ['stores' => $supportAccess['stores'], 'scope' => 'full']
            );

            return redirect()->back()->with(
                'error',
                __('Support access to that merchant needs their consent. Request access first.')
            );
        }

        /*
         * `take()` SWALLOWS EVERY EXCEPTION AND RETURNS false, and this ignored it.
         *
         * `ImpersonateManager::take()` is `catch (\Exception $e) { unset($e); return false; }`, so a
         * session failure, a guard failure or anything else inside it is silent. The old line was
         * `Impersonate::take(...)` with the result discarded, followed by an unconditional
         * `redirect('dashboard')` -- so the operator was sent to a dashboard that was still THEIR
         * dashboard, no `TakeImpersonation` event was dispatched, nothing was logged, and the screen
         * said otherwise. Checking the boolean also means the audit row and the redirect cannot
         * disagree: `App\Listeners\RecordImpersonation` writes only on the event, which only fires
         * when `take()` succeeded.
         */
        if (Impersonate::take($request->user(), $user) !== true) {
            return redirect()->back()->with('error', __('Could not sign in as that merchant.'));
        }

        /*
         * THE UNGRANTED ROW IS WRITTEN HERE, AFTER THE TAKE SUCCEEDED, AND AN EXISTING TEST IS WHY.
         *
         * It was written above, before `take()`, and that broke
         * `ImpersonationIsAuditedTest::test_an_impersonation_that_fails_is_reported_rather_than_redirected_as_success`,
         * which asserts that a FAILED impersonation leaves the trail empty. That test is right and
         * the placement was wrong: `take()` swallows every exception and returns false, so a row
         * written before it claims support reached a merchant's data when it did not.
         *
         * It is also this controller's own stated principle, stated earlier in `changeStore()`:
         * "AFTER THE WRITE, DELIBERATELY. A row written before it would claim a tenant was entered
         * when the switch was refused, and a trail that over-reports is worse than one that is
         * silent, because it will be believed." The same applies to the gap counter -- and it
         * applies with more force here, because this row's whole purpose is to be COUNTED by the
         * owner when they decide whether to switch enforcement on. A count inflated by failed
         * attempts would overstate the gap and corrupt the one number that decision needs.
         *
         * The enforced REFUSED row above is the opposite case and belongs where it is: there
         * `take()` never runs, and the refusal is itself the fact being recorded.
         */
        if (! $supportAccess['allowed']) {
            /*
             * THE ACTION NAME IS THE MODE'S, NOT A CONSTANT — and it is why the gap figure can be
             * trusted. `SupportAccessEnforcement::ungrantedAction()`:
             *
             *   MEASURING   `support_access_ungranted` — unchanged, the row (d) makes countable.
             *   NOT_READY   `support_access_enforcement_not_ready`. NOT an ungranted row: with no
             *               schema no consent CAN exist, so counting it as a missing consent would
             *               report a total gap as evidence about operator behaviour when it is
             *               only evidence that a migration has not run — and that figure is the
             *               input to the owner's enforcement decision.
             *   GRACE       `support_access_enforcement_grace` — the count of accesses that WOULD
             *               have been refused, which is what says whether the window may close.
             *   ENFORCING   null, and nothing is written. That mode never reaches here: it returned
             *               above. Writing an "admitted" row for a refusing mode is how a trail
             *               comes to claim an access that never happened.
             */
            $ungrantedAction = \App\Support\SupportAccess\SupportAccessEnforcement::ungrantedAction(
                $enforcementMode
            );

            if ($ungrantedAction !== null) {
                $details = [
                    'stores' => $supportAccess['stores'],
                    'scope' => 'full',
                    'door' => 'impersonation',
                    'enforcement_mode' => $enforcementMode,
                ];

                // WHY the mechanism could not be honoured, kept apart from the fact that it could
                // not: "run the migration" and "fix the timestamp" are different remedies, and a
                // row that says only "not ready" sends the reader to try both.
                $notReadyReason = \App\Support\SupportAccess\SupportAccessEnforcement::notReadyReason();

                if ($notReadyReason !== null) {
                    $details['not_ready_reason'] = $notReadyReason;
                }

                $graceEndsAt = \App\Support\SupportAccess\SupportAccessEnforcement::graceEndsAt();

                if ($graceEndsAt !== null) {
                    $details['enforcement_starts_at'] = $graceEndsAt->toIso8601String();
                }

                \App\Support\SupportAccess\SupportAccessAudit::recordUngranted(
                    $ungrantedAction,
                    $user,
                    $actingOperator,
                    $details
                );
            }
        }

        /*
         * ONE `support_access_used` ROW PER GRANT, AND ONLY ONCE THE TAKE SUCCEEDED.
         *
         * Same reasoning as the `operator_store_switched` row above in `changeStore()`: a row
         * written before the action would claim access was used when it was refused, and a trail
         * that over-reports is worse than one that is silent, because it will be believed.
         * `take()` returns false on any internal failure, so the boolean above is the only honest
         * signal that access actually happened.
         *
         * THE ACTOR IS CAPTURED BEFORE `take()`. CLAUDE.md and `RecordImpersonation`'s docblock both
         * record why: `take()` calls `quietLogin($to)`, so after it the session guard holds the
         * IMPERSONATED MERCHANT, and a row built from `$request->user()` here would read as the
         * merchant having used their own support grant. `AuditLog::record()` takes an explicit actor
         * for exactly this hazard; `$actingOperator` is read above the call.
         *
         * `$supportAccess['grants']` is one grant per store the merchant owns, each already checked
         * live by the gate — so a merchant with four stores sees the use recorded against all four
         * consents, which is what they consented to.
         */
        foreach ($supportAccess['grants'] as $liveGrant) {
            \App\Support\SupportAccess\SupportAccessGrants::recordUse(
                $liveGrant,
                $actingOperator,
                ['door' => 'impersonation', 'target_user_id' => (int) $user->id]
            );
        }

        return redirect('dashboard');
    }

    public function ExitAdmin(Request $request)
    {
        $actor = Auth::user();

        // Previously called leaveImpersonation() unconditionally, which raised a
        // 500 when no impersonation session was active.
        //
        // The trait's isImpersonated() is preferred, but vendor/lab404 is empty
        // in this environment so its presence could not be verified; the session
        // key the package writes is checked as the fallback. Either way this
        // fails CLOSED -- no active impersonation means no leaveImpersonation().
        $isImpersonating = method_exists($actor, 'isImpersonated')
            ? $actor->isImpersonated()
            : Session::has('impersonated_by');

        if (!$actor || !$isImpersonating) {
            return redirect('stores')->with('error', __('You are not impersonating anyone.'));
        }

        $actor->leaveImpersonation($request->user());

        return redirect('stores');
    }

    public function StoreLinks(Request $request, $id)
    {
        // NEW-STORELINKS-UNGATED-01. This method had no authorization at all. It is
        // the only one in this platform-operator family without a `type == 'super
        // admin'` test -- upgradePlan (:813), activePlan (:826), customDomain (:867),
        // subDomain, index (:44) and LoginWithAdmin (via
        // $this->authorize('impersonate')) all have one -- and it discloses every
        // store belonging to the named user.
        //
        // Exploitability was LIMITED, not absent, and the distinction is the reason
        // this is gated rather than ignored: the id is a Crypt payload, so it cannot
        // be forged without APP_KEY, and the only screens that mint one
        // (store/index.blade.php:94 and store/action.blade.php:32) are themselves
        // super-admin-only because StoreController::index refuses anyone else. But a
        // Crypt payload is a bearer capability -- it appears in a URL, so it travels
        // in browser history, proxy logs, Referer headers and anything pasted into a
        // ticket -- and any authenticated merchant holding one reached this screen.
        // APP_KEY is also committed to this repository and the owner has deferred
        // rotation (SEC-ENV-01), which removes the unforgeability argument entirely.
        //
        // Gated on the same literal the rest of the family uses, so the legitimate
        // workflow -- a platform operator clicking "store links" on the stores list
        // -- is unchanged. Both directions are pinned by
        // tests/Feature/Security/ImpersonationTest.
        if (!auth()->user() || auth()->user()->type !== 'super admin') {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        // findOrFail, not find: a valid Crypt payload for a deleted user id used to
        // reach `$user->id` on null and raise a 500.
        $user = User::findOrFail(decrypt($id));

        $stores = Store::where('created_by', $user->id)->get();

        return view('store.view-storelinks', compact('stores'));
    }

    public function upgradePlan($user_id)
    {
        if (auth()->user()->type == 'super admin') {
            $user = User::find(decrypt($user_id));
            $plans = Plan::get();

            return view('store.plan', compact('user', 'plans'));
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    public function activePlan($user_id, $plan_id)
    {
        if (auth()->user()->type == 'super admin') {

            $plan = Plan::find($plan_id);
            if ($plan->is_disable == 0) {
                return redirect()->back()->with('error', __('You are unable to upgrade this plan because it is disabled.'));
            }

            $user = User::find($user_id);
            $assignPlan = $user->assignPlan($plan->id);
            if ($assignPlan['is_success'] == true && !empty($plan)) {
                $orderID = strtoupper(str_replace('.', '', uniqid('', true)));
                PlanOrder::create(
                    [
                        'order_id' => $orderID,
                        'name' => null,
                        'card_number' => null,
                        'card_exp_month' => null,
                        'card_exp_year' => null,
                        'plan_name' => $plan->name,
                        'plan_id' => $plan->id,
                        'price' => $plan->price,
                        'price_currency' => Utility::GetValueByName('CURRENCY_NAME'),
                        'txn_id' => '',
                        'payment_type' => __('Manually'),
                        'payment_status' => 'succeeded',
                        'receipt' => null,
                        'user_id' => $user->id,
                        'store_id' => getCurrentStore(),
                    ]
                );

                return redirect()->back()->with('success', __('Plan successfully upgraded.'));
            } else {
                return redirect()->back()->with('error', __('Plan fail to upgrade.'));
            }
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    public function customDomain()
    {
        if (auth()->user() && auth()->user()->type == 'super admin') {
            $serverName = str_replace(
                [
                    'http://',
                    'https://',
                ],
                '',
                env('APP_URL')
            );
            $serverIp = gethostbyname($serverName);

            /* P2.5-WAVE-23. The same unguarded `$_SERVER['SERVER_ADDR']` read that made
             * /app-setting return HTTP 500 under a SAPI that does not set the key.
             *
             * STATED HONESTLY: this route was NOT driven, so this is prevention, not a measured
             * repair -- the crash was measured on AppSettingController::index and this is the
             * identical pattern two files away. `request()->server()` reads the same `$_SERVER`
             * bag, so where the key exists nothing changes at all; the else-branch below already
             * used the safe accessor. */
            if ($serverIp == request()->server('SERVER_ADDR')) {
                $serverIp;
            } else {
                $serverIp = request()->server('SERVER_ADDR');
            }
            $users = User::where('created_by', '=', auth()->user()->creatorId())->where('type', '=', 'admin')->get();
            $stores = Store::select('stores.*', 'settings.value as domains')->join('settings', 'settings.store_id', '=', 'stores.id')->where('settings.name', 'domains')->get();

            return view('store.custom_domain', compact('users', 'stores', 'serverIp'));
        } else {
            return redirect()->back()->with('error', __('permission Denied'));
        }
    }

    public function subDomain()
    {
        if (auth()->user() && auth()->user()->type == 'super admin') {
            $serverName = str_replace(
                [
                    'http://',
                    'https://',
                ],
                '',
                env('APP_URL')
            );
            $serverIp = gethostbyname($serverName);

            if ($serverIp != $serverName) {
                $serverIp;
            } else {
                $serverIp = request()->server('SERVER_ADDR');
            }
            $users = User::where('created_by', '=', auth()->user()->creatorId())->where('type', '=', 'admin')->get();
            $stores = Store::select('stores.*', 'settings.value as subdomain')->join('settings', 'settings.store_id', '=', 'stores.id')->where('settings.name', 'subdomain')->get();

            return view('store.subdomain', compact('users', 'stores', 'serverIp'));
        } else {
            return redirect()->back()->with('error', __('permission Denied'));
        }

    }

    public function changeStatus(Request $request)
    {
        // NEW-STORE-OWNERSHIP-01. Was `Store::find($request->id)` with no ownership test, then
        // `$store->is_active = $request->status; $store->save()` -- so ANY authenticated user
        // could take ANY store's storefront offline by posting a competitor's id. It also
        // dereferenced `$store->created_by` BEFORE its own `if ($store)` check two statements
        // later, so an unknown id was "Attempt to read property on null", not an error message.
        $store = $this->resolveOwnedStore($request->id);

        if (!$store) {
            return response()->json([
                'status' => 'error',
                'message' => __('You do not have permission to access this store.'),
            ], 403);
        }

        $adminId = $store->created_by;
        $activeStoresCount = Store::where('is_active', 1)->where('created_by', $adminId)->count();

        if ($activeStoresCount == 1 && $request->status == 0) {
            $return['status'] = 'error';
            $return['message'] = __('You cannot deactivate this store as it is the last active store.');
            return response()->json($return);
        }
     
        if ($store) {
            $store->is_active = $request->status;
            $store->save();
            $return['status'] = 'success';
            $return['message'] = __('Status change successfully.');
            return response()->json($return);
        } else {
            $return['status'] = 'error';
            $return['message'] = __('Something went wrong!!');
            return response()->json($return);
        }
    }

    public function list(Request $request, StoreDataTable $dataTable)
    {
        if (auth()->user() && auth()->user()->type == 'super admin') {
            return $dataTable->render('store.list');
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }
}