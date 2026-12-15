<?php

namespace App\Http\Controllers;

use App\Models\Store;

use App\Models\AccountProfile;
use App\Models\AppSetting;
use App\Models\Country;
use App\Models\State;
use App\Models\City;
use App\Models\Category;
use App\Models\Page;
use App\Models\User;
use App\Models\Wishlist;
use App\Models\Product;
use App\Models\Customer;
use App\Models\DeliveryAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use App\Rules\UsablePhoneNumber;
use App\Http\Controllers\Api\ApiController;
use App\Models\Newsletter;
use App\Models\Order;
use App\Models\Utility;
use App\Models\SupportConversion;
use App\Models\SupportTicket;
use App\Mail\ProdcutMail;
use App\Models\OrderRefund;
use App\Models\OrderRefundSetting;
use App\Models\ProductVariant;
use App\Models\Setting;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Crypt;
use Qirolab\Theme\Theme;
use App\Models\OrderNote;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Http;
class AccountProfileController extends Controller
{

    public function index(Request $request)
    {
        $store = getStore($request->route('storeSlug'));
        $customer = $this->shopper($store);

        if ($customer) {
            /*
             * THE SAME SHAPE THE TICKET LIST AND BOTH ORDER PICKERS WERE JUST REPAIRED FOR, one
             * screen away and unrepaired. Raised by the independent review of that change.
             *
             * This read `Order::where('customer_id', …)` with NO store predicate and
             * `auth('customers')->user()` as a bare presence test. `Order` is absent from
             * `config/tenancy.php`'s `scoped_models` and the storefront resolves no tenant, so
             * nothing narrowed it: the account dashboard printed the reference, date, status and
             * total of this shopper's orders from EVERY store they had ever used, into whichever
             * storefront they happened to open -- and `account.blade.php` links each one to
             * `route('order.details', [$store->slug, …])`, i.e. the CURRENT store's order door for
             * another store's order. The list and the door it links to disagreed, which is exactly
             * the classification the ticket list carried.
             *
             * `shopper($store)` rather than a presence test, for the reason CLAUDE.md records: a
             * merchant's or driver's Sanctum token passes `custom.auth` while `auth('customers')`
             * stays null, and a presence test cannot refuse a customer bound to another store.
             * The three neighbouring handlers already carry the store; this one was the odd one out.
             *
             * `is_guest` is deliberately NOT added here. That is the read-versus-write question
             * `ownedOrder()`'s own docblock reasons about, and the store predicate is the hole.
             */
            $recent_orders = Order::where('customer_id', $customer->id)
                ->where('store_id', $store->id)
                ->take(10)
                ->orderBy('created_at', 'desc')
                ->get();

            /*
             * `MKT-005` -- THE SHOPPER'S REFERRAL PANEL. The store and the customer both come from
             * the resolution above (`getStore($request->route('storeSlug'))` and `shopper($store)`),
             * never from request input, which is the same predicate this handler was repaired to
             * use for the order list.
             *
             * `codeFor()` ISSUES A CODE ON DEMAND and is why this is called here rather than only
             * read. Registration-time issuance is gated on `module_is_active('ProductAffiliate')`,
             * which depends on the store owner's PLAN, so every shopper who registered while that
             * module was outside the plan has no code at all -- and a merchant who upgrades would
             * find their existing customers unable to refer anybody. It returns null, and the panel
             * renders nothing, where the programme cannot pay.
             */
            $referralCode = \App\Support\Referrals\ReferralProgramme::codeFor(
                (int) $store->id,
                (int) $customer->id
            );

            $referralRule = \App\Support\Referrals\ReferralRewards::rewardRule((int) $store->id);

            /*
             * `MKT-005` -- THE SHOPPER'S LOYALTY PANEL. Same resolution, same reasons.
             *
             * `quoteFor()` IS THE ONE PLACE THAT DECIDES WHETHER THE BUTTON IS OFFERED, and the
             * redemption handler asks it again rather than trusting the form: a disabled button is
             * a UI fact and not a control.
             */
            $loyalty = \App\Support\Loyalty\LoyaltyProgramme::forStore((int) $store->id);

            return view('front_end.pages.account', compact('store', 'recent_orders') + [
                'loyaltyProgramme' => $loyalty,
                'loyaltyQuote' => $loyalty->quoteFor((int) $customer->id),
                'loyaltyHistory' => \App\Support\Loyalty\LoyaltyProgramme::historyFor(
                    (int) $store->id,
                    (int) $customer->id
                ),
                'referralCode' => $referralCode,
                'referralPercentage' => $referralRule === null ? null : $referralRule['percentage'],
                'referralLink' => $referralCode === null
                    ? null
                    : \App\Support\Referrals\ReferralProgramme::linkFor((string) $store->slug, $referralCode),
                'referralResults' => \App\Support\Referrals\ReferralProgramme::resultsFor(
                    (int) $store->id,
                    (int) $customer->id
                ),
            ]);
        } else {
            return redirect()->back()->with('error', __('kindly please login  and explore our website'));
        }
    }

    public function create()
    {
    }

    /**
     * A SIGNED-IN SHOPPER EDITS THEIR OWN ACCOUNT. Nothing else.
     *
     * THE DEFECT THIS REPLACES was the third instance of one pattern, after
     * Api\ApiController::change_password and Api\DeliveryBoyApiController::resetPassword, and it
     * was the worst of the three because it took the E-MAIL as well as the password. The body was:
     *
     *     $customer = Customer::Where('id', $request->customer_id)->first();   // request input
     *     if ($request->old_password && !Hash::check($request->old_password, $customer->password))
     *         return ... error ...                                            // SKIPPED if absent
     *     $customer->email    = $request->email;
     *     if ($request->new_password) $customer->password = Hash::make($request->new_password);
     *
     * Three separate failures, each sufficient on its own:
     *
     *   1. THE TARGET CAME FROM THE REQUEST. `customer_id` was read straight off the body, with no
     *      store predicate and never compared to auth('customers')->id(). The route carries
     *      `auth:customers` (routes/customer.php:202-204) -- authentication, not authorization --
     *      and the `customers` guard is session-only with no store binding, so a session from any
     *      storefront satisfies it for every storefront.
     *   2. THE OLD-PASSWORD CHECK WAS OPTIONAL. Both the rule at the top and the Hash::check were
     *      guarded by `if ($request->old_password ...)`, so OMITTING the field skipped verification
     *      entirely rather than failing. A rule that is only applied when the attacker supplies the
     *      field it validates is not a rule.
     *   3. $store WAS RESOLVED AND NEVER READ, so the handler was indifferent to which storefront
     *      it was called through.
     *
     * Together: any shopper with any account could POST their own session plus
     * `customer_id=<victim>` and take over any customer in any store -- and because it rewrote the
     * e-mail too, the attacker then owned the address that every recovery flow trusts. The slug is
     * optional in the route, so it could be omitted altogether.
     *
     * A null $customer was also an unguarded dereference, so an unknown id was a 500.
     *
     * COMPATIBILITY. The account form at resources/views/front_end/pages/account.blade.php:162-211
     * posts `customer_id` as a hidden field holding the signed-in customer's OWN id, along with
     * first_name, last_name, email, mobile and the three password fields. It still posts all of
     * them and every legitimate submission still succeeds -- `customer_id` is simply no longer
     * trusted. A submission that changes only the profile fields, with the password boxes left
     * empty, still saves, which is the common case.
     */
    public function store(Request $request)
    {
        // THE PRINCIPAL IS THE AUTHENTICATED SESSION, never the request body.
        $customer = auth('customers')->user();

        if (! $customer instanceof Customer) {
            return redirect()->back()->with('error', __('Please login to continue.'));
        }

        // Defence in depth: the slug was resolved and never read. A shopper reaching this check is
        // only ever editing their own account, so this closes no demonstrated hole -- but a
        // handler that ignores its own tenant parameter is how the next defect gets in.
        $store = getStore($request->route('storeSlug'));

        if (! empty($store) && (int) $customer->store_id !== (int) $store->id) {
            return redirect()->back()->with('error', __('Please login to continue.'));
        }

        $rule = [
            'first_name' => 'required',
            // Scoped to this customer's own store and excluding themselves, matching the rule
            // registration already enforces (Customer\Auth\CustomerLoginController:728-737).
            // Without it a shopper could take over another shopper's address in the same store and
            // break both accounts' login and recovery.
            'email' => [
                'required',
                'email',
                Rule::unique('customers', 'email')
                    ->where(fn ($query) => $query->where('store_id', $customer->store_id))
                    ->ignore($customer->id),
            ],
            /*
             * `GAP-215` (i) — THE MOBILE NUMBER IS VALIDATED. It had no rule of any kind, so this
             * handler wrote whatever was posted. `nullable` is load-bearing: the form posts the field
             * on every submission, so refusing a blank would stop a shopper who has given no number
             * from saving their own name. See the rule for why it asks the consent normaliser.
             */
            'mobile' => ['nullable', 'string', new UsablePhoneNumber],
        ];

        // REQUIRED WHENEVER A NEW PASSWORD IS ASKED FOR, not merely when the caller chose to send
        // it. This is the whole of failure 2 above.
        if ($request->filled('new_password')) {
            $rule['old_password'] = 'required';
            $rule['new_password'] = 'required|confirmed';
        }

        $validator = Validator::make($request->all(), $rule);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return redirect()->back()->with('error', $messages->first());
        }

        if ($request->filled('new_password')
            && ! Hash::check($request->old_password, (string) $customer->password)) {
            return redirect()->back()->with('error', __("Old Password Does not match!"));
        }

        $customer->first_name   = $request->first_name;
        $customer->last_name    = $request->last_name;
        $customer->email        = $request->email;
        $customer->mobile       = $request->mobile;

        if ($request->filled('new_password')) {
            $customer->password = Hash::make($request->new_password);
        }
        $customer->save();

        /*
         * F1 ON THE DOOR THAT IS ACTUALLY CALLED -- AND THE FIRST ROUND OF THIS FIX MISSED IT.
         * =========================================================================================
         *
         * `password_change()` below was given this revocation first, and an independent review
         * found that NO VIEW POSTS TO IT: the shipped account page posts here
         * (`front_end/pages/account.blade.php`, `route('my-account.store', $store->slug)`, with
         * `old_password`, `new_password` and `new_password_confirmation`), and a repo-wide search
         * for `customer_password_change` across `resources/views` and all four themes returns zero
         * hits -- no theme carries a password form at all. So the finding was closed on a dead door
         * and stayed live on the only one a shopper can reach.
         *
         * WHY ANY SESSION MUST GO AT ALL. `Customer` carries `HasApiTokens`, customer tokens are
         * minted at three sites in `Api\AuthController`, and this project configures NO Sanctum
         * expiry -- there is no `config/sanctum.php` and `config('sanctum.expiration')` is null --
         * so a bearer token lives for ever unless a row is deleted. `remember_token` is the second
         * credential, and Laravel's remember cookie defaults to five years. An attacker holding
         * either one survived the password change made because of them.
         *
         * CREDENTIAL CHANGE, NOT PASSWORD CHANGE, and that distinction is the whole of it. This one
         * form saves a display name, a phone number, an e-mail and a password:
         *
         *   - Revoking on EVERY submission would sign a shopper out of their phone for editing
         *     their own surname. A control case asserts a profile-only save revokes nothing.
         *   - Revoking on the PASSWORD alone would leave an attacker who has just moved the
         *     recovery address holding every session. `email` is the address every recovery flow
         *     trusts -- this handler's own docblock above calls it exactly that, which is why the
         *     unique rule is scoped to the store.
         *
         * `Customer\Auth\CustomerLoginController::resetPasswordWithOtp()` revokes on any
         * credential change, so this follows the established precedent rather than inventing a
         * trigger.
         *
         * `wasChanged()` RATHER THAN COMPARING THE REQUEST, because the request is what the caller
         * typed and this asks what was actually written: re-submitting the same e-mail is not a
         * credential change, and `$request->filled('new_password')` would be true for a submission
         * the old-password gate above has already refused. It is read AFTER `save()`, which is
         * where Eloquent populates it.
         *
         * ALL OF THEM GO, as on the sibling door: the caller is a browser on a session cookie, so
         * there is no in-flight API session to preserve, and a shopper who changes a credential in
         * a browser SHOULD be signed out of the mobile app. The session making this request
         * survives -- no `AuthenticateSession` middleware is registered anywhere in this
         * application, so neither the rotated `remember_token` nor the new hash evicts it.
         *
         * Pinned in both directions, including the profile-only control, by
         * `PasswordChangeRevokesOtherSessionsTest`.
         */
        if ($customer->wasChanged('password') || $customer->wasChanged('email')) {
            $customer->forceFill(['remember_token' => \Illuminate\Support\Str::random(60)])->save();
            $customer->tokens()->delete();
        }

        return redirect()->back()->with('success', __('Account details saved successfully.'));
    }


    public function profile_update(Request $request, $slug)
    {
        $store = getStore($slug);
        
        $customer = auth('customers')->user();

        if (! $customer instanceof Customer) {
            return redirect()->back()->with('error', __('Please login to continue.'));
        }

        $rule['first_name'] = 'required';
        // Same store-scoped uniqueness as store() above and as registration: without it a shopper
        // can take over another shopper's address in their store and break both accounts' login
        // and recovery. This handler already derived its target from the session, so that was its
        // only gap.
        $rule['email'] = [
            'required',
            'email',
            Rule::unique('customers', 'email')
                ->where(fn ($query) => $query->where('store_id', $customer->store_id))
                ->ignore($customer->id),
        ];
        // `GAP-215` (i), the same rule as store() above and for the same reason: this handler wrote
        // `$request->mobile` with no format check at all.
        $rule['mobile'] = ['nullable', 'string', new UsablePhoneNumber];

        $validator = \Validator::make($request->all(), $rule);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return redirect()->back()->with('error', $messages->first());
        }

        $user = $customer;
        $user->first_name   = $request->first_name;
        $user->last_name    = $request->last_name;
        $user->email        = $request->email;
        $user->mobile       = $request->mobile;
        $user->save();

        return redirect()->back()->with('success', __('Contact successfully created.'));
    }

    public function password_change(Request $request, $slug = '')
    {

        $store = getStore($slug);
        
        # Validation
        $rule['old_password'] = 'required';
        $rule['new_password'] = 'required|confirmed';

        $validator = \Validator::make($request->all(), $rule);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return redirect()->back()->with('error', $messages->first());
        }

        /*
         * P4-F102 -- THE BRANCH THAT CHOSE ITS PRINCIPAL FROM A REQUEST KEY IS GONE.
         * =========================================================================================
         *
         * What stood here was:
         *
         *     if (!empty($request->type) && ($request->type != 'admin' || $request->type != 'superadmin')) {
         *         ... auth('customers') ... Customer::whereId(...)->update(...)
         *     } else {
         *         ... auth() ...          User::whereId(...)->update(...)
         *     }
         *
         * THREE DEFECTS IN FOUR LINES, and they interact, so the obvious repair was the wrong one.
         *
         *   1. THE CONDITION WAS A TAUTOLOGY. `$x != 'admin' || $x != 'superadmin'` is true for
         *      every value -- no string is both -- so the whole test collapsed to
         *      `!empty($request->type)`.
         *
         *   2. THE `else` ARM WAS THE REACHABLE HARM, and it was reached by sending NOTHING. This
         *      route is routed inside the storefront's `EnsureCustomerAuthenticated` group and has
         *      no first-party caller, so a direct post omits `type` -- landing in the arm that reads
         *      `auth()->user()`, the DEFAULT guard, which is `web`. For a plain shopper that is
         *      null, so the handler read `->password` off null and answered 500. For a visitor who
         *      also holds a panel login -- registration is open and the two guards are separate
         *      sessions, so one browser holds both -- it was the MERCHANT, and this storefront
         *      endpoint rewrote `users.password` while answering "Password update succefully."
         *      MEASURED, not reasoned: `CustomerPasswordChangeHandlerTest` drives it.
         *
         *   3. SO FIXING THE `||` TO `&&` WOULD HAVE MADE IT WORSE -- `type=admin` is caller-supplied
         *      and would then have reached the `users` write. The branch was not wrong in its
         *      condition; the branch should not have existed.
         *
         * The principal now comes from `shopper($store)`, the same P1-SEC-12 predicate the rest of
         * this controller uses, so a shopper whose row belongs to another store is also refused --
         * one session cookie is domain-wide here, and the old customer arm never asked. The route
         * is kept rather than deleted: a working password change is a better answer than a 500.
         *
         * The write stays an Eloquent `update()` so the `Cachable` model's cache flushes; a
         * `DB::table()` write would leave later Eloquent reads serving the pre-write row.
         *
         * AND `$store` REALLY IS THIS ROUTE'S STORE, which does not look true on a read and is
         * therefore measured rather than assumed. The route parameter is `storeSlug` while this
         * method's second argument is `$slug`, so the names do not match and `getStore('')` would
         * resolve nothing -- but Laravel fills a non-matching controller argument POSITIONALLY from
         * the route's parameter values, so `$slug` arrives as the slug. The cross-store case in
         * `CustomerPasswordChangeHandlerTest` is what proves it: a store-A shopper posting to store
         * B's slug is refused AND a shopper posting to their own store's slug succeeds, which
         * cannot both hold if `$store` were null or wrong.
         */
        $customer = $this->shopper($store);

        if (! $customer instanceof Customer) {
            return redirect()->back()->with('error', __('Please login to continue.'));
        }

        #Match The Old Password
        if (!Hash::check($request->old_password, $customer->password)) {
            return redirect()->back()->with('error', __("Old Password Does not match!"));
        }

        /*
         * F2 -- `withoutGlobalScopes()`, AS DEFENCE IN DEPTH. THE HARM IT WOULD PREVENT IS NOT
         * REACHABLE ON A REAL REQUEST, AND THE FIRST VERSION OF THIS COMMENT SAID OTHERWISE.
         * =========================================================================================
         *
         * WHAT IS TRUE. `Customer` IS one of the eleven models `config/tenancy.php` really scopes.
         * On a plain shopper request no tenant resolves and `null_tenant => 'open'` adds no
         * predicate; in a DUAL SESSION (`web` holding a merchant, `customers` holding a shopper --
         * one browser can hold both, because registration is open and the guards are separate
         * sessions) `StoreScope` resolves the MERCHANT's store and adds `store_id IN (...)`.
         *
         * WHAT WAS OVERCLAIMED, and the independent review of this change measured it: that a
         * NULL-`store_id` shopper could therefore be loaded and then fail to update, leaving the
         * handler reporting success over a zero-row write. It cannot. `EloquentUserProvider::
         * retrieveById()` goes through `$model->newQuery()`, which APPLIES global scopes, so in
         * that same dual session the row cannot be RETRIEVED either: `shopper($store)` returns null
         * and this handler answers "Please login to continue." Retrieval and write share one
         * predicate set, so there is no principal that can be loaded and then missed.
         *
         * The test that covers this reaches the write only because `actingAs()` installs an
         * in-memory principal with no provider read -- so its mutation shows the line is
         * load-bearing for the TEST, not that a hole was live. Said plainly here because this
         * project has corrected an overclaim of exactly this shape twice before.
         *
         * SO WHY KEEP IT. It is the convention `ownedAddress()` and `ownedTicket()` already follow
         * in this controller: the row is identified by the signed-in principal, so a tenant scope
         * can only ever subtract, and a write that depends on an unrelated guard's session for its
         * predicate is a defect waiting on a change to the provider. It costs nothing and it makes
         * the write's reach independent of who else is signed in.
         */
        #Update the new Password
        Customer::withoutGlobalScopes()->whereId($customer->id)->update([
            'password' => Hash::make($request->new_password)
        ]);

        /*
         * F1 -- AND EVERY OTHER SESSION ON THE ACCOUNT ENDS HERE.
         * =========================================================================================
         *
         * This handler wrote the hash and stopped. `Customer` carries `HasApiTokens`, customer
         * tokens are minted at three sites in `Api\AuthController`, and this project configures NO
         * Sanctum expiry -- there is no `config/sanctum.php` and `config('sanctum.expiration')` is
         * null -- so a bearer token lives for ever unless a row is deleted. `remember_token` is the
         * second credential: the storefront login calls `auth('customers')->login($customer, true)`
         * when "remember me" is ticked and Laravel's remember cookie defaults to five years.
         *
         * SO AN ATTACKER HOLDING EITHER ONE KEPT FULL ACCESS AFTER THE VICTIM CHANGED THEIR
         * PASSWORD FOR PRECISELY THAT REASON, and the product told them it had worked. Raised by
         * the independent authorization review of the `P4-F102` fix as the larger finding behind it.
         *
         * MIRRORED FROM THE RESET PATHS RATHER THAN INVENTED. Both already do this:
         * `Customer\Auth\CustomerLoginController::resetPasswordWithOtp()` rotates
         * `remember_token` and calls `$customer->tokens()->delete()`, and
         * `Api\AuthController::forgot_password_save()` deletes every token except the one the
         * caller holds and rotates `remember_token`.
         *
         * ALL OF THEM GO ON THIS PATH, unlike the API one. The caller here is a browser on a
         * session cookie, so there is no in-flight API session to preserve -- and a shopper who
         * changes their password in a browser SHOULD be signed out of the mobile app. That is the
         * intended security behaviour.
         *
         * THE SHOPPER'S OWN SESSION SURVIVES, and that is measured rather than hoped for: no
         * `AuthenticateSession` middleware is registered anywhere in this application (zero
         * occurrences in `app/`, `config/`, `routes/`, `bootstrap/`), so neither the rotated
         * `remember_token` nor the new password hash evicts the session making the request.
         * `PasswordChangeRevokesOtherSessionsTest` drives a follow-up request to prove it.
         *
         * AFTER THE WRITE, NEVER BESIDE THE ATTEMPT. A revocation placed before the
         * `Hash::check()` above would let anyone who can reach this form sign a shopper out of
         * every device by guessing. A control case asserts a refused change revokes nothing.
         *
         * NO OBSERVER, DELIBERATELY. The write above is a builder `update()`, which fires no model
         * events at all -- CLAUDE.md's measurement is that `Model::query()->…` flushes the caching
         * package's cache but dispatches nothing -- so an observer would never run and would read
         * as covered.
         *
         * `forceFill` on the model, not a second builder write, so the caching package invalidates
         * the row the same way the reset paths do.
         */
        $customer->forceFill(['remember_token' => \Illuminate\Support\Str::random(60)])->save();
        $customer->tokens()->delete();

        return redirect()->back()->with('success', __('Password update succefully.'));
    }

    public function states_list(Request $request, $slug)
    {
        $store = getStore($slug);
       
        $country_id = $request->country_id;

        $state_list = State::orderBy('name','ASC')->where('country_id', $country_id)->pluck('name', 'id')->prepend(__('Select State'), '')->toArray();

        return response()->json($state_list);
    }


public function city_list(Request $request, $slug)
{



    $store = getStore($slug);
    $secret = User::find($store->created_by);

    // 1. محاولة جلب البيانات من الـ API الخارجي إذا كان التوكن موجوداً
    if ($secret && $secret->deliverysyria_secret && $request->shipping_label == 'Delivery Syria') {
        try {
            $response = Http::post('https://deliverysyria.com/api/secret/state', [
                'secret' => $secret->deliverysyria_secret,
                'state'  => $request->state_id, // القيمة القادمة من الفيو
            ]);

            // إذا نجح الاتصال بالـ API
            if ($response->successful()) {
                // جلب الداتا المرجعة كـ Array (مثل {"8": "damascusetest"})
                $remoteCities = $response->json();

                // دمج الخيار الافتراضي "Select City" مع القائمة المرجعة
                $city_list = ['' => __('Select City')] + $remoteCities;

                return response()->json($city_list);
            }
        } catch (\Exception $e) {
            // في حال حدوث خطأ بالاتصال، يمكنك تسجيل الخطأ أو التجاوز لجلب المدن من القاعدة المحلية
            \Log::error('DeliverySyria API Connection Error: ' . $e->getMessage());
        }
    }

    // 2. Fallback (الخيار البديل): في حال فشل الـ API أو عدم وجود secret، نجلب من القاعدة المحلية
    $state_id = $request->state_id;
    
    $city_list = City::where('state_id', $state_id)
                     ->orderBy('name', 'ASC')
                     ->pluck('name', 'id')
                     ->prepend(__('Select City'), '')
                     ->toArray();

    return response()->json($city_list);
}


    public function city_list00(Request $request, $slug)
    {



        $store = getStore($slug);
       
        $state_id = $request->state_id;
        $city_list = City::where('state_id', $state_id)->orderBy('name','ASC')->pluck('name', 'id')->prepend(__('Select City'), '')->toArray();
        return response()->json($city_list);
    }

    // Addressbook start
    public function add_address(Request $request, $slug)
    {
        $store = getStore($slug);
       
        $request->request->add(['store_id' => $store->id, 'slug' => $slug]);
        $api = new ApiController();
        $request['customer_id'] = auth('customers')->user()->id ?? null;
        $data = $api->add_address($request, $slug);
        $response = $data->getData();
        if ($response->status == 1) {
            return redirect()->back()->with('success', $response->data->message);
        } else {
            return redirect()->back()->with('error', $response->data->message);
        }
    }

    public function address(Request $request, $slug)
    {
        // if (auth('customers')->user()) {
            $store = getStore($slug);

            if (auth('customers')->user()) {
                $addresses = DeliveryAddress::where('customer_id', auth('customers')->user()->id)->orderBy('id', 'desc')->get();
            } else {
                $addresses = collect();
            }

            return view('front_end.pages.address', compact('store', 'addresses'));
        // } else {
        //     return redirect()->back()->with('error', __('kindly please login  and explore our website'));
        // }
    }

    public function addressForm(Request $request)
    {
        $store = getStore($request->route('storeSlug'));
        $address = null;
        $id = $request->route('id');
        
        $countries = Country::get();
        if ($id) {
            $address = $this->ownedAddress($store, $this->shopper($store), $id);
            if (! $address) {
                return $this->notFoundJson(__('Address not found'));
            }
        }

        $return['html'] = view('front_end.pages.address-form', compact('store', 'address', 'countries'))->render();
        return response()->json($return);
    }

    public function saveAddress(Request $request)
    {
        if (!$request->has('is_default')) {
            $validator = \Validator::make($request->all(), [
                'address_type' => 'required',
                'full_name' => 'required',
                'phone' => 'required',
                'address' => 'required',
                'city_id' => 'required',
                'state_id' => 'required',
                'postcode' => 'required',
                'country_id' => 'required',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => $validator->errors()->first()
                ]);
            }
        }

        // P1-SEC-12: the owner and the store come from the session and the route, never from the post
        $store = getStore($request->route('storeSlug'));
        $customer = $this->shopper($store);
        if (! $customer) {
            return response()->json(['status' => false, 'message' => __('You must be logged in to do that.')], 403);
        }

        try {
            $data = $request->all();
            $data['customer_id'] = $customer->id;   // the owner and the store are assigned AFTER the post is read: nothing posted can name them
            $data['store_id'] = $store->id;
            $data['default_address'] = $request->has('default_address') ? 1 : 0;

            /*
             * P4-F097 / P4-F098 -- THE TWO FIELDS THE FORM ASKS FOR AND THIS HANDLER THREW AWAY.
             * =====================================================================================
             *
             * `resources/views/front_end/pages/address-form.blade.php` posts `address_type` (the
             * label, and `'required'` in the validator above) and `instructions` (the shopper's
             * delivery guidance). The columns are `type` and `delivery_instructions`, and
             * `DeliveryAddress::$fillable` lists the COLUMNS -- so mass-assigning `$request->all()`
             * dropped both in silence, on every create and every update. The label was required and
             * discarded; the instructions were shipping guidance that never reached the merchant.
             *
             * AN EXPLICIT MAP, NOT A WIDER `$fillable`. Adding the posted spellings to `$fillable`
             * would make the request key authoritative over the column name, and a second spelling
             * of a column is how this bug exists at all. The merchant API already does it this way
             * (`Api\DashboardController::addCustomer()` writes
             * `'type' => $validated['address_type']`), so this is the established direction.
             *
             * GUARDED ON `has()` so a caller that sends neither key -- the branch above skips
             * validation for one -- does not have a stored label or stored instructions wiped by an
             * update that was never about them.
             *
             * THE FORM'S NAME WINS over a request that also carries the column spelling. Whichever
             * way round it resolved it had to be ONE way: the form's name is the input the product
             * actually has, and leaving both live would make the authoritative name depend on the
             * caller. Nothing posted can still name the owner or the store -- those two are
             * assigned above, after the post is read (P1-SEC-12).
             *
             * Pinned in both directions by `tests/Feature/Commerce/StorefrontAddressLabelTest`,
             * which also asserts the two VIEW reads, because a write-only fix leaves the card
             * heading blank and every address re-opening as "Home".
             */
            if ($request->has('address_type')) {
                $data['type'] = (int) $request->input('address_type');
            }

            if ($request->has('instructions')) {
                $data['delivery_instructions'] = $request->input('instructions');
            }

            // If setting as default, update all other addresses to not default
            if ($data['default_address'] == 1) {
                DeliveryAddress::where('customer_id', $data['customer_id'])
                    ->where('id', '!=', $request->id)
                    ->update(['default_address' => 0]);
            }

            if ($request->has('id')) {
                // Update existing address
                $address = $this->ownedAddress($store, $customer, $request->id);
                
                if (!$address) {
                    return response()->json([
                        'status' => false,
                        'message' => __('Address not found')
                    ]);
                }

                $address->update($data);
                $message = __('Address updated successfully');
                $address_id = $address->id;
            } else {
                // Create new address
                $address = DeliveryAddress::create($data);
                $message = __('Address added successfully');
                $address_id = $address->id;
            }

            return response()->json([
                'status' => true,
                'message' => $message,
                'address_id' => $address_id
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => __('Something went wrong!')
            ]);
        }
    }
    
    public function remove_address(Request $request)
    {
        $store = getStore($request->route('storeSlug'));
        $address = $this->ownedAddress($store, $this->shopper($store), $request->id);
        if (! $address) {
            return $this->notFoundJson(__('Address not found'));
        }
        $address->delete();

         return response()->json([
            'status' => true,
            'message' =>__('Address removed successfully.')
        ]);
    }

    public function get_addressbook_data(Request $request, $slug)
    {
        $store = getStore($slug);
        if (!$store) {
            $return['html_data'] = null;
            $return['message'] = __('Store not found.');
            return response()->json($return);
        }
        
        $country_option = Country::orderBy('name','ASC')->pluck('name', 'id');
        $DeliveryAddress = $this->ownedAddress($store, $this->shopper($store), $request->get('id'));
        $return['html'] = '';
        if (empty($DeliveryAddress)) {
            $DeliveryAddress = [];
            $state_option = State::where('country_id',1)->orderBy('name','ASC')->pluck('name', 'id');
            $city_option = City::where('country_id',1)->orderBy('name','ASC')->pluck('name', 'id');
        } else {
            $state_option = State::where('country_id',$DeliveryAddress->country_id)->orderBy('name','ASC')->pluck('name', 'id');
            $city_option = City::where('state_id',$DeliveryAddress->state_id)->where('country_id',$DeliveryAddress->country_id)->orderBy('name','ASC')->pluck('name', 'id');
            
            $DeliveryAddress->country = $DeliveryAddress->country_id;
            $DeliveryAddress->state = $DeliveryAddress->state_id;
            $DeliveryAddress->city = $DeliveryAddress->city_id;


            $return['html'] = view('front_end.sections.addressbook_edit', compact('slug', 'DeliveryAddress', 'country_option','state_option','city_option'))->render();
        }

        $return['addressbook_checkout_edit'] = view('front_end.sections.addressbook_checkout_edit', compact('DeliveryAddress', 'country_option','state_option','city_option'))->render();
        $return['form_title'] = '<h2>' . __('Edit address') . '</h2>';
        return response()->json($return);
    }

    public function update_addressbook_data(Request $request,$slug, $id)
    {
        $store = getStore($slug);
        
        $request->merge(['address_id' => $id, 'slug' => $slug, 'store_id' => $store->id]);
        $api = new ApiController();
        $data = $api->update_address($request, $slug);
        $response = $data->getData();
        if ($response->status == 1) {
            return redirect()->back()->with('success', $response->data->message);
        } else {
            return redirect()->back()->with('error', $response->data->message);
        }
    }

    public function delete_addressbook(Request $request, $slug)
    {
        $store = getStore($slug);
        $this->ownedAddress($store, $this->shopper($store), $request->id)?->delete();
    }
    // Addressbook end

    // Newsletter start
    public function add_newsletter(Request $request)
    {
        /*
         * D-27 (`P01-LEDGER-MIG-04`, 2026-12-06). THE STORE IS RESOLVED ONCE, BEFORE VALIDATION,
         * AND THE SAME VALUE IS BOTH THE DUPLICATE PREDICATE AND WHAT THE INSERT RECORDS.
         *
         * The rule was `['required', 'unique:newsletters']` -- platform-wide, so one merchant's
         * subscriber was refused by every other merchant, and the refusal disclosed as much. See
         * `App\Services\NewsletterSubscription`, which holds the rule for all three writers.
         *
         * This endpoint declares NO `{storeSlug}` (`routes/customer.php`, `add.newsletter`), so the
         * store can only come from the authenticated SHOPPER -- never from request input, and never
         * from `getCurrentStore()`, which reads the mutable default guard. For a guest it stays
         * NULL, and the predicate is then `store_id IS NULL`: equality never matches NULL, so a
         * `where('store_id', null)` would have made this endpoint accept any address repeatedly.
         */
        $shopper = auth('customers')->user();
        $storeId = \App\Services\NewsletterSubscription::shopperStoreId($shopper);

        $validator = \Validator::make(
            $request->all(),
            [
                'email' => [
                    'required',
                    \App\Services\NewsletterSubscription::uniqueEmailRule($storeId),
                ],
            ]
        );
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            $return['status'] = 'error';
            $return['message'] = $messages->first();
            return response()->json($return);
        }

        $newsletter                 = new Newsletter();
        $newsletter->email         = $request->email;

        /*
         * F3 -- THE QUESTION WAS ASKED OF ONE GUARD AND ANSWERED FROM ANOTHER.
         * =========================================================================================
         *
         * This read:
         *
         *     if (auth()->user()) {
         *         $newsletter->user_id = auth('customers')->user()->id;
         *     } else {
         *         $newsletter->user_id = '0';
         *     }
         *
         * `auth()` is the DEFAULT guard, which is `web`. So the condition asked "is a MERCHANT
         * signed in?" and the body used "the SHOPPER's id". Two defects fall out of that, in
         * opposite directions, and both are measured in `NewsletterSubscribeGuardTest`:
         *
         *   A CRASH ON AN UNGATED ROUTE. A browser holding only a panel session -- which one
         *   browser legitimately holds, because registration is open and `web` and `customers` are
         *   separate sessions -- took the TRUE branch and dereferenced null. `add-newsletter`
         *   carries no gate at all, so that HTTP 500 was reachable by anyone who had ever signed
         *   into the panel in the same browser.
         *
         *   AND THE ATTRIBUTION WAS BACKWARDS IN THE COMMON CASE. A signed-in SHOPPER on the
         *   storefront has no `web` session, so the condition was false and their subscription was
         *   recorded as a guest's (`'0'`). The ONLY case that attributed correctly was the dual
         *   session -- the one nobody designs for.
         *
         * The mirror image of `P4-F102`'s `else` arm in this same controller: there the default
         * guard produced the WRONG principal and the handler wrote to it; here it produces NO
         * principal and the handler crashed on it. One guard, asked and answered.
         *
         * `user_id` NAMED A CUSTOMER, so a merchant was `'0'` and not their own id: `users` and
         * `customers` are different tables with different id spaces, and a merchant id written here
         * would silently name some other shopper.
         *
         * =========================================================================================
         *  `P01-LEDGER-MIG-04`, 2026-12-06 -- THE COLUMN WAS NEVER THE PROBLEM. THE COLUMN NAME WAS.
         * =========================================================================================
         *
         * The two paragraphs that used to stand here reported this write as broken and left it,
         * because both halves looked like schema decisions: `newsletters.user_id` is declared by NO
         * migration, so in a fresh environment this insert named a column that is not there and
         * **500'd for every caller**; and `newsletters.store_id` IS declared and was never written,
         * so a subscription was attributed to no store. `P01-LEDGER-MIG-04` carried the same
         * reading and dispatched *"measure `newsletters.user_id` on a restored copy, add it to
         * `docs/GATE-F-VERIFIED-SCHEMA.md`, then migrate"* -- i.e. a production restore, which
         * incident #120 forbids bringing into this container.
         *
         * THAT REMEDY WAS AIMED AT THE WRONG THING, and four measurements say so:
         *
         *   1. `newsletters` ALREADY DECLARES `customer_id`, `unsignedBigInteger`, nullable
         *      (`2023_12_18_032417_create_newsletters_table.php`). The docblock above says
         *      `user_id` *"NAMES A CUSTOMER"* -- so the value this handler holds is exactly what
         *      the declared column is for.
         *   2. THE OTHER WRITER ALREADY USES IT. `NewsletterController::store()` writes
         *      `customer_id` and `store_id`. The storefront themes post THERE, which is why footer
         *      signup works in production while this endpoint 500s -- recorded in
         *      `CustomerAccountBoundaryTest`'s own skip reason.
         *   3. EVERY READER USES IT. `NewsletterDataTable::query()` filters on `store_id` and its
         *      source filter reads `newsletters.customer_id`; its own comment says the table holds
         *      *"`customer_id`, `email` and `store_id` and nothing else"*. `NewsletterExport` reads
         *      `store_id`.
         *   4. NOTHING ANYWHERE READS `user_id`. Measured across `app/`, `packages/workdo/` and
         *      `resources/`: this line was the ONLY occurrence of it on this table.
         *
         * So this write was the outlier, and it is now brought into line with the convention the
         * rest of the application already follows. NO COLUMN IS DECLARED and NO TYPE IS GUESSED,
         * which is what GATE F exists to forbid; production's existing `user_id` values are left
         * exactly where they are -- no backfill, no destructive operation, and no reader loses
         * anything, because there was no reader.
         *
         * `store_id` COMES FROM THE SHOPPER, NOT FROM THE REQUEST, and for an anonymous caller it
         * stays NULL rather than being guessed. `add-newsletter` is declared with NO `{storeSlug}`
         * (`routes/customer.php`, `add.newsletter`), so the only other sources would be request
         * input -- which `CLAUDE.md` records as having produced four separate defects -- or
         * `getCurrentStore()`, which reads the MUTABLE DEFAULT guard and would answer for whichever
         * merchant happens to hold a panel session in the same browser. A NULL is honest and is
         * strictly better than today, where EVERY row is NULL and therefore invisible to the
         * merchant's own list.
         *
         * THE PLATFORM-WIDE UNIQUENESS RULE NAMED HERE IS NOW FIXED, IN ALL THREE WRITERS AT ONCE.
         * This paragraph used to read *"REPORTED AND DELIBERATELY NOT CHANGED HERE"*, on the
         * grounds that narrowing `'email' => ['required', 'unique:newsletters']` in one writer
         * would leave the writers disagreeing about what a duplicate is. That reasoning held and
         * the answer was to own all of them: ruled `D-27`, the rule is per `store_id` and lives in
         * `App\Services\NewsletterSubscription` so there is one statement of it. It WIDENS what
         * is accepted and refuses nothing it accepted before.
         */
        $newsletter->customer_id = $shopper instanceof Customer ? (int) $shopper->id : 0;

        // The same `$storeId` the uniqueness predicate above used. Resolved once at the top of the
        // handler so the two cannot drift: a predicate over one store and an insert into another
        // would make the duplicate check decorative.
        if ($storeId !== null) {
            $newsletter->store_id = $storeId;
        }

        $newsletter->save();

        $return['status'] = 'success';
        $return['message'] = __('Newsletter successfully subscribe.');
        return response()->json($return);
    }
    // Newsletter end

    // order list start
    public function order_list(Request $request, $slug)
    {
        // if (auth('customers')->user()) {
            $store = getStore($slug);

            // PHASE 03 M0 (independent review). A SIGNED-IN customer on an unknown slug got a 500
            // here: the query below reads `$store->id`, which runs BEFORE any view, so the
            // composer's not-found guard could never reach it. A guest took the `collect()` branch
            // and was refused later by the composer -- so the same URL answered 404 or 500
            // depending on who asked.
            if (! $store) {
                abort(404);
            }

            $filter_order = $request->get('filter_order') !== 'undefined' ?  $request->get('filter_order') : 'all';
			if (auth('customers')->user()) {
                $orders = Order::with(['refund'])->where('customer_id', auth('customers')->user()->id)->orderBy('id', 'desc')->where('store_id', $store->id)->paginate(10);
			} else {
				$orders = collect(); // Create an empty collection instead of an empty array
			}

            return view('front_end.pages.order', compact('orders','store', 'filter_order'));
        // } else {
        //     return redirect()->back();
        // }
    }
    // order list end

    public function order_page_filter(Request $request, $storeSlug)
    {
        $store = Store::where('slug', $storeSlug)->firstOrFail();
        $store_id = $store->id;;

        $page = $request->page ?? 1;

        // Clean parameters
        $filter_value = $request->filter_order !== 'undefined' ? $request->filter_order : 'all';

        $orders_query = Order::with(['refund'])->where('customer_id', auth('customers')->user()->id)->orderBy('id', 'desc')->where('store_id', $store->id);

        if (!empty($filter_value)) {
            switch ($filter_value) {
                case 'processing':
                    $orders_query->where('delivered_status', 0);
                    break;
                case 'delivered':
                    $orders_query->where('delivered_status', 1);
                    break;
                case 'cancelled':
                    $orders_query->where('delivered_status', 2);
                    break;
                case 'return':
                    $orders_query->where('delivered_status', 3);
                    break;
                case 'confirmed':
                    $orders_query->where('delivered_status', 4);
                    break;
                case 'picked':
                    $orders_query->where('delivered_status', 5);
                    break;
                case 'shipped':
                    $orders_query->where('delivered_status', 6);
                    break;
                case 'partiallyPaid':
                    $orders_query->where('delivered_status', 7);
                    break;
                case 'preOrder':
                    $orders_query->where('delivered_status', 8);
                    break;
            }
        }
        $orders = $orders_query->paginate(5);

        $data['html'] = view('front_end.pages.order_list_filter', compact(
            'storeSlug',
            'orders', 'store', // GAP-274: `store` for the thumbnail's variant lookup. ON THIS LINE, so the file's line numbers do not move -- four documents cite `AccountProfileController.php:<n>`.
        ))->render();
        return $data;
    }

    // reward list start
    public function reward_list(Request $request, $slug)
    {
        // if (auth('customers')->user()) {
            $store = getStore($slug);
			if (auth('customers')->user()) {
				 $orders = Order::where('customer_id', auth('customers')->user()->id)->where('store_id',$store->id)->orderBy('id', 'desc')->paginate(10);
			} else {
				$orders = collect(); // Create an empty collection instead of an empty array
			}

            $return['html'] = view('front_end.sections.reward_list', compact('orders'))->render();
            return response()->json($return);
        // } else {
        //     return redirect()->back()->with('error', __('kindly please login  and explore our website'));
        // }
    }
    // reward list end

    // order return list start
    public function order_return_list(Request $request, $slug)
    {
        // if (auth('customers')->user()) {
            $store = getStore($slug);

            if (! $store) {
                abort(404);
            }

            // P1-ORD-07. This listed EVERY refund request in the store -- the store predicate was
            // there, a CUSTOMER predicate was not, so one shopper saw every other shopper's refund
            // reasons, statuses and order numbers. The shopper's own order ids are resolved in a
            // separate query rather than as a subquery: Order is Cachable, and a whereIn() over a
            // Cachable model's builder has already 500'd once in this codebase.
            $ownOrderIds = [];
            $customer = auth('customers')->user();

            if ($customer) {
                $ownOrderIds = Order::where('store_id', $store->id)
                    ->where('customer_id', $customer->id)
                    ->pluck('id')
                    ->all();
            }

            $order_refunds = OrderRefund::where('store_id', $store->id)
                ->whereIn('order_id', $ownOrderIds)
                ->paginate(10);


            $orders = collect();

            // RET-003 / RET-004 / RET-007 -- THE SHOPPER'S OWN VIEW OF AN EXCHANGE.
            //
            // Owner ruling J41 records exchanges as auditable operations linked to the original
            // delivered order, and `App\Services\OrderExchange` deliberately writes NOTHING onto
            // `orders` -- a second order row would be a second sale in every revenue reader. The
            // consequence for this screen is that a shopper whose returned goods were swapped saw
            // only their refund request: same status, no replacement item, and -- when the
            // replacement costs more -- no statement anywhere that they owe a difference. The
            // merchant has had both figures since J41; the shopper had neither.
            //
            // THE TENANT AND OWNERSHIP PREDICATES ARE BORROWED, NOT REBUILT. The store comes from
            // `getStore($slug)` -- the ROUTE -- because `getCurrentStore()` and `auth()->user()`
            // read the default `web` guard, which is null for a shopper and answers for the
            // MERCHANT of a shopper who also holds a panel login. The order ids come from
            // `$order_refunds`, which is already bounded by this customer's own `$ownOrderIds` and
            // by the store above, so nothing here widens what this handler may already read and
            // no identifier is taken from request input.
            $exchangesByOrder = [];
            $exchangeProductNames = [];

            foreach ($order_refunds as $refundOnThisPage) {
                $refundedOrderId = (int) ($refundOnThisPage->order_id ?? 0);

                if ($refundedOrderId <= 0 || isset($exchangesByOrder[$refundedOrderId])) {
                    continue;
                }

                $recorded = \App\Services\OrderExchange::forOrder($store->id, $refundedOrderId);

                if ($recorded === []) {
                    continue;
                }

                $exchangesByOrder[$refundedOrderId] = $recorded;

                foreach ($recorded as $exchange) {
                    foreach (['product_id', 'replacement_product_id'] as $nameKey) {
                        if (! empty($exchange->{$nameKey})) {
                            $exchangeProductNames[(int) $exchange->{$nameKey}] = null;
                        }
                    }
                }
            }

            if ($exchangeProductNames !== []) {
                // `Product` carries `StoreScope` but is ABSENT from `config/tenancy.php`'s
                // `scoped_models`, so the scope adds no predicate for any principal and a bare
                // `whereIn` would reach every tenant's catalogue. The store predicate is written
                // out for that reason.
                $exchangeProductNames = \App\Models\Product::whereIn('id', array_keys($exchangeProductNames))
                    ->where('store_id', $store->id)
                    ->pluck('name', 'id')
                    ->all();
            }

            // `J330` -- WHAT THE SHOPPER IS BEING ASKED TO PAY, AND WHETHER IT HAS ARRIVED.
            //
            // Owner ruling, 2026-12-05: *"Provide an explicit payment request and customer
            // acceptance flow ... Until the difference is genuinely settled, display an honest
            // pending-payment state."* This screen used to assert "You owe the difference." with a
            // figure and NO NEXT STEP -- the finding the ruling answers.
            //
            // THE CUSTOMER PREDICATE IS NOT OPTIONAL. `P1-ORD-07` is the recorded defect where this
            // very handler carried the store predicate and no customer predicate, so one shopper
            // read every other shopper's refunds. The read below is bounded by the signed-in
            // shopper's own id AND by `$ownOrderIds`, which is already bounded by that id and by
            // this store -- so it widens nothing this handler may already read, and no identifier
            // comes from request input.
            $exchangeRequests = [];

            if ($customer && $ownOrderIds !== []) {
                $exchangeRequests = app(\App\Services\ExchangeDifferenceCollection::class)
                    ->governingRequestsForCustomer($store->id, $customer->id, $ownOrderIds);
            }

            $return['html'] = view('front_end.sections.order_return_list', compact(
                'orders',
                'order_refunds',
                'store',
                'exchangesByOrder',
                'exchangeProductNames',
                'exchangeRequests'
            ))->render();
            return response()->json($return);
        // } else {
        //     return redirect()->back()->with('error', __('kindly please login  and explore our website'));
        // }
    }

    /**
     * THE PAGE A SHOPPER CAN ACTUALLY REACH THEIR RETURNS AND EXCHANGES FROM.
     *
     * `P04-RET-03`. `order_return_list()` above and `reward_list()` before it were built, tenant-
     * safe, customer-scoped and covered by tests -- and a shopper could not get to either.
     * Measured across `resources/`, `themes/`, `public/` and `app/`: the route names
     * `order.return.list` and `reward.list` were referenced by NOTHING, neither handler has a page
     * route, both answer `response()->json(['html' => ...])` rather than a document, and
     * `front_end/common/account-tab.blade.php` offered Orders, Address, Wishlist, My Account,
     * Support Ticket, Communication preferences and Logout -- no Returns and no Rewards. The
     * screens existed; the entrance did not. A backend alone is not a finished feature.
     *
     * DELIBERATELY THIN, AND THAT IS THE DESIGN RATHER THAN LAZINESS. Neither handler re-reads any
     * order, refund or exchange. `order_return_list()` carries the `P1-ORD-07` customer predicate
     * (the recorded defect where this store-scoped list had no customer predicate and one shopper
     * read every other shopper's refund reasons), the `J41`/`RET-003` exchange reads and the
     * `J330` settlement reads, all under predicates that took two security fixes to get right.
     * Copying any of that into a page handler would create a second place for it to drift, which
     * is the duplicated-decision hazard this project records repeatedly. So the page renders a
     * container and the existing fragment route fills it -- exactly how `order_list()` and
     * `order_page_filter()` already divide the order list.
     *
     * THE STORE, THE LOCALE, THE THEME SETTINGS AND THE UNKNOWN-SLUG 404 ALL COME FROM THE
     * `front_end.pages.*` VIEW COMPOSER (`ViewServiceProvider`), which is why there is no store
     * lookup here: a lookup in this method would be a SECOND resolution of the same question, and
     * the composer's is the one that aborts 404 before any property is read on a null store.
     *
     * `{storeSlug}` IS REQUIRED ON BOTH ROUTES, NOT OPTIONAL, and that is a fix borrowed rather
     * than a preference. Both sit behind `EnsureCustomerAuthenticated`; with an OPTIONAL slug the
     * bare `/returns` is a valid URL and is the one `route()` generates with no argument, and for
     * that shape the middleware has no slug to build the store's customer login from -- so it
     * sends a signed-out shopper to `route('customer.login')` without a slug, i.e. `/login`, which
     * `routes/auth.php` claims first and is the MERCHANT login. `marketing.preferences.show`
     * records the same correction after the D8-3 tenant-authz review found it.
     */
    public function returns_page(Request $request, $storeSlug)
    {
        return view('front_end.pages.returns');
    }

    /**
     * The same, for the reward-point history: see `returns_page()` above for why both page
     * handlers read nothing. `reward_list()` holds this screen's store and customer predicates.
     */
    public function rewards_page(Request $request, $storeSlug)
    {
        return view('front_end.pages.rewards');
    }

    

    /**
     * Remove ONE row from the signed-in shopper's own wishlist.
     *
     * P2.5-PKG-C. THIS DELETED BY CALLER-SUPPLIED ID WITH NO OWNERSHIP PREDICATE AT ALL --
     * `Wishlist::where('id', $request->id)->delete()`, and `Wishlist` is absent from
     * `config/tenancy.php`'s `scoped_models`, so no global scope stood behind it either. Any
     * registered shopper could delete ANY wishlist row on the platform, in any store. Driven:
     * both a foreign store's row and another shopper's row in the caller's own store were deleted
     * before the two predicates below existed, while the owner's own delete still worked -- so the
     * feature was not merely broken, it was working for everybody's rows.
     *
     * AND IT IS A DESTRUCTIVE WRITE ON A GET ROUTE (`routes/customer.php:338`), so no CSRF token
     * is involved: an `<img src=".../delete-wishlist?id=123">` on any page a signed-in shopper
     * loads fires it. The verb is NOT changed here -- `StateChangingGetInventoryTest` carries this
     * route as a declared state-changing GET needing "its own caller sweep", and the storefront's
     * own caller is `front-theme.js:1162-1178`. Converting it is that sweep's job; the missing
     * predicate is this one's.
     *
     * WHY IT SURVIVED AN EARLIER PASS, which is the part worth recording: `routes/customer.php`
     * :303-306 shows this exact line was looked at and left, reasoned as "delete.wishlist proves
     * guests cannot own wishlist rows at all", and the route was put behind customer
     * authentication. That reasoning is about GUESTS and is sound as far as it goes -- but
     * authenticating a handler that trusts a caller-supplied id only narrows the attacker from
     * "anyone on the internet" to "anyone with an account", which on a public storefront is
     * barely a narrowing. Found by the tenant-authz review of the two merchant-side wishlist send
     * handlers, as the third member of a family of which I had repaired two.
     *
     * BOTH PREDICATES ARE NEEDED AND FAIL FOR DIFFERENT REASONS: `store_id` alone still lets a
     * shopper delete another shopper's row in the SAME store, and `customer_id` alone relies on
     * customer ids not repeating across tenants, which in a shared database they do.
     * `$slug` is deliberately not used: the route's placeholder is `storeSlug`, so that parameter
     * never binds, and the neighbouring methods read `$request->route('storeSlug')` for the same
     * reason.
     *
     * The return stays void. The only caller ignores the response and refetches the list, so the
     * contract is unchanged; a refused delete simply leaves the row on screen.
     */
    public function delete_wishlist(Request $request, $slug)
    {
        $customer = auth('customers')->user();
        $store = getStore($request->route('storeSlug'));

        if (! $customer || ! $store) {
            return;
        }

        Wishlist::where('id', $request->id)
            ->where('customer_id', $customer->id)
            ->where('store_id', $store->id)
            ->delete();
    }
    // wishlist end

    //support-ticket start
    /**
     * THE ONE TICKET HANDLER THAT HAD NO OWNERSHIP PREDICATE, AND IT IS THE SCREEN ALL THE OTHERS
     * ARE REACHED FROM.
     *
     * It read `SupportTicket::where('customer_id', auth('customers')->user()->id)` -- the customer
     * and nothing else. `StoreScope` adds no predicate on a storefront request (`MODE_UNRESOLVED` ->
     * `null_tenant => 'open'`), so the list had no store bound from any source, while every door it
     * links to -- edit, reply, update, delete, attachment-delete -- resolves through `ownedTicket()`,
     * which requires the ROUTE's store. The screen therefore printed Edit and Reply buttons for
     * rows those handlers answer "Ticket not found" for. Two shapes of it, both structural and now
     * driven in `ShopperTicketDeskStoreBoundaryTest`:
     *
     *   - the `customers` guard is ONE session across every storefront, so a store-A shopper opening
     *     store B's support page was served their own store-A ticket titles in store B's chrome; and
     *   - `customers.store_id` is NULLABLE and `shopper()` admits a NULL-store customer at every
     *     store, so such a shopper's list genuinely spanned the stores they had used.
     *
     * The list now asks the same question `ownedTicket()` does, minus the id: this customer, and
     * (this store OR a NULL store), with the store from the ROUTE. `withoutGlobalScopes()` for the
     * same reason as there -- the isolation is THESE predicates, and leaving the scope attached would
     * let it substitute for them under a test whose default guard is `customers`.
     *
     * NOT A PRESENCE TEST: the principal comes from `shopper($store)`, which is the `customers` guard
     * only and refuses a customer bound to another store, so a merchant's or driver's token (which
     * `CustomAuth` logs into `web`/`deliveryboy`) resolves no shopper here and gets the guest branch.
     *
     * A NULL customer `store_id` still passes `shopper()`, deliberately: P1-SEC-71 (f, 5) records
     * that requiring a non-null one is a behaviour change for legacy rows, and this is a read.
     *
     * AND `$store` IS NEVER NULL ON A REACHABLE REQUEST -- measured rather than assumed, because the
     * route parameter is optional (`{storeSlug?}/support-ticket`) and the obvious reading is that a
     * slug-less or unknown-slug visit falls into the guest branch and silently stops listing a
     * signed-in shopper's tickets. Both were driven: `GET /support-ticket` and
     * `GET /no-such-store-slug/support-ticket` each raise `NotFoundHttpException` before this handler
     * runs, so there is no request for which the narrowing takes a working page away.
     */
    public function support_ticket(Request $request, $slug)
    {
        $store = getStore($slug);
        $customer = $this->shopper($store);
        if ($customer) {
            $tickets = SupportTicket::withoutGlobalScopes()
                ->where('customer_id', $customer->id)
                ->where(fn ($q) => $q->where('store_id', $store->id)->orWhereNull('store_id'))
                ->orderBy('id', 'desc')
                ->paginate(10);
        } else {
            /*
             * AN EMPTY PAGINATOR, NOT `collect()` -- THIS WAS AN HTTP 500 FOR EVERY ANONYMOUS
             * VISITOR. This route is declared OUTSIDE the `EnsureCustomerAuthenticated` group in
             * `routes/customer.php` (it opens on the next line), deliberately, so a guest reaches
             * this handler. The branch above hands the view a `LengthAwarePaginator`; this one
             * handed it a bare `Collection`, and `front_end/pages/support_ticket.blade.php` calls
             * `->onFirstPage()`, `->currentPage()` and `->lastPage()` with no guard. `Collection`
             * has none of them, so the view raised `BadMethodCallException`. Measured by driving
             * the real route with no session: 500.
             *
             * ITS SIBLINGS WERE CHECKED AND ARE FINE -- `order_list()` and `address()` both answer
             * 200 for a guest, because `address()` uses `->get()` on both branches so its view
             * never sees a paginator. The extent is this one route.
             *
             * THE EMPTY PAGINATOR RATHER THAN THREE GUARDS IN THE VIEW: the view is written for a
             * paginator, three separate call sites would each need one, and the next person to add
             * a fourth would not know to. This also finally makes
             * `CustomerAccountBoundaryTest`'s stated justification for leaving this route
             * unauthenticated TRUE -- it says the page "renders an empty list for a guest", which
             * it did not; it threw.
             */
            $tickets = new \Illuminate\Pagination\LengthAwarePaginator([], 0, 10, 1, [
                'path' => $request->url(),
                'pageName' => 'page',
            ]);
        }
        return view('front_end.pages.support_ticket', compact('store', 'slug', 'tickets'));
        // $return['html'] = view('front_end.pages.support_ticket', compact('slug', 'tickets'))->render();
        // return response()->json($return);
    }

    public function add_support_ticket(Request $request, $slug)
    {
        $store = getStore($slug);
        $order_id = 0;
        if(isset($request->order_id) && !empty($request->order_id)){
            $order_id = $request->order_id;
        }
        // SEC-INTAKE #188: the two ticket WRITERS resolve through `ownedOrder()`, which now
        // requires `is_guest = 0`, so without this the picker would offer an order the server
        // then answers "Order not found." for -- a UI that disagrees with its own handler. This is
        // the same rule, not a new one. The store half of that rule is `pickableOrders()` below --
        // the "separate, pre-existing observation about this query" this comment used to defer.
        $orders = $this->pickableOrders($store, $this->shopper($store));

        $return['html'] = view('front_end.pages.add_tickets', compact('orders', 'slug', 'order_id'))->render();
        return response()->json($return);
    }

    public function support_ticket_store(Request $request, $slug)
    {
        $store = getStore($slug);

        $validator = \Validator::make(
            $request->all(),
            [
                'title' => 'required',
                'description' => 'required',
            ]
        );
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return redirect()->back()->with('error', $messages->first());
        }
        $customer = $this->shopper($store);
        if (! $customer) {
            return redirect()->back()->with('error', __('You must be logged in to do that.'));
        }
        // P1-SEC-12: a ticket may name only one of THIS shopper's orders in THIS store (the order number is rendered back on the ticket page)
        if (! empty($request->order_id) && ! $this->ownedOrder($store, $customer, $request->order_id)) {
            return redirect()->back()->with('error', __('Order not found.'));
        }
        $tickets                 = new SupportTicket();
        $tickets->title          = $request->title;
        $tickets->order_id          = $request->order_id;
        // `time()` alone gave two shoppers who submitted in the same second one number. The unique
        // index is now prepared (SUPPORT-001), which turns the remaining 1-in-16,777,216 collision
        // from a silent duplicate into a QueryException on this unwrapped save -- so this asks for
        // a reference that is actually free. See SupportTicket::newUniqueReference(), whose
        // docblock records that the INDEX, not this probe, is the control.
        $tickets->ticket_id = SupportTicket::newUniqueReference();
        $tickets->description    = $request->description;
        $tickets->status        = 'open';
        $tickets->customer_id       = $customer->id;
        $tickets->store_id      = $store->id;
        $tickets->created_by    = $customer->id;
        $tickets->save();

        $data              = [];
        // P1-SEC-71. The folder is THIS STORE'S, taken from the route's store like every other id in this handler. It was assigned inside the
        // loop below, so the singular `attachment` branch read an undefined variable whenever the plural field was absent.
        $dir               = $this->shopperAttachmentDir($store, 'tickets');
        $refused           = $this->rejectedByPhp($request, 'attachments');
        $planFull          = false;
        if($request->hasfile('attachments'))
        {
                 foreach($request->file('attachments') as $filekey => $file)
                {
                    $file_size = $file->getSize();
                    $result = Utility::updateStorageLimit(auth('customers')->user()->creatorId(), $file_size);
                    if($result==1)
                    {
                        // P1-SEC-71: a name the SERVER builds (a random part), never the client's own -- two shoppers who both attached `proof.png` were one file.
                        $imageName = \App\Services\PlatformUploadPolicy::storedName($file, 'attachment');
                        $path = Utility::keyWiseUpload_file($request,'attachments',$imageName,$dir,$filekey,[]);

                        if($path['flag'] == 1){
                            $data[] = $path['url'];

                        }
                        else{
                            // P1-SEC-71: counted and SAID. The answer was assigned to a variable nobody read, so a dropped file looked like a saved one.
                            $refused++;
                        }
                    }
                    else
                    {
                        // The state of the merchant's PLAN is not a shopper's business (P1-SEC-72 answered the avatar door the same way): the file is
                        // refused like any other, and the shopper is told to contact the store, not to upgrade a plan that is not theirs.
                        $refused++;
                        $planFull = true;
                    }
                }


                $tickets->attachment    =  json_encode($data);
                $tickets->save();

        }

        if ($request->attachment) {
            $fileName = \App\Services\PlatformUploadPolicy::storedName($request->attachment, 'attachment');
            $path = Utility::upload_file($request, 'attachment', $fileName, $dir, []);
            if ($path['flag'] == '0') {
                $refused++;
            } else {
                $tickets->attachment    = $path['url'];
                $tickets->save();
            }
        }

        return $this->withTheAttachmentRefusal(redirect()->back()->with('success', __('Ticket successfully created.')), $refused, ! $planFull);
    }

    public function edit_support_ticket(SupportTicket $tickets, $slug, $id)
    {
        $store = getStore($slug);
        $tickets = $this->ownedTicket($store, $this->shopper($store), $id);
        if (! $tickets) {
            return $this->notFoundJson(__('Ticket not found'));
        }
        // The same picker as `add_support_ticket()`, and it was the same unbounded query: see
        // `pickableOrders()`.
        $orders = $this->pickableOrders($store, $this->shopper($store));
        $return['html'] = view('front_end.pages.support_ticket_edit', compact('tickets', 'slug', 'orders'))->render();
        return response()->json($return);
    }

    public function update_support_ticket(Request $request, $slug, $id)
    {

        $store = getStore($slug);

        $validator = \Validator::make(
            $request->all(),
            [
                'title' => 'required',
                'description' => 'required',
            ]
        );

        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return redirect()->back()->with('error', $messages->first());
        }
        $customer = $this->shopper($store);
        $ticket = $this->ownedTicket($store, $customer, $id);
        if (! $ticket) {
            return redirect()->back()->with('error', __('Ticket not found'));
        }
        if (! empty($request->order_id) && ! $this->ownedOrder($store, $customer, $request->order_id)) {
            return redirect()->back()->with('error', __('Order not found.'));
        }
        // P1-SEC-71. The folder is THIS STORE'S, from the route. These two sites asked `getCurrentStore()`, which reads the DEFAULT guard (`web`):
        // for a shopper it is null, so the file went to `uploads/tickets` -- a folder no store's id is part of -- and for a shopper who also
        // holds a panel login it is THAT merchant's own store, a folder of a tenant the shopper has nothing to do with.
        $dir     = $this->shopperAttachmentDir($store, 'tickets');
        $refused = $this->rejectedByPhp($request, 'attachments');
        $planFull = false;
        if ($request->attachment) {
            $fileName = \App\Services\PlatformUploadPolicy::storedName($request->attachment, 'attachment');
            $path = Utility::upload_file($request, 'attachment', $fileName, $dir, []);
            if ($path['flag'] == '0') {
                $refused++;
            } else {
                $ticket->attachment      = $path['url'];
            }
        }

        // the existing attachments are kept: `$data` started as [] and the save below wrote json_encode($data), so editing a ticket's title wiped them
        $data              = json_decode((string) $ticket->attachment, true);
        $data              = is_array($data) ? $data : [];
        if ($request->hasfile('attachments')) {

            foreach ($request->file('attachments') as $filekey => $file) {
                $file_size = $file->getSize();
                $result = Utility::updateStorageLimit(auth('customers')->user()->creatorId(), $file_size);
                if ($result == 1) {
                    $imageName = \App\Services\PlatformUploadPolicy::storedName($file, 'attachment');
                    $path = Utility::keyWiseUpload_file($request, 'attachments', $imageName, $dir, $filekey, []);
                    if ($path['flag'] == 1) {
                        $data[] = $path['url'];
                    } else {
                        $refused++;
                    }
                } else {
                    $refused++;        // the merchant's plan is full: refused like any other file, and said so without naming the plan
                    $planFull = true;
                }
            }
        }
        $ticket->attachment      = json_encode($data);
        $ticket->title     = $request->title;
        $ticket->order_id     = $request->order_id;
        $ticket->description   = $request->description;
        // no `customer_id` write: the owner of a ticket is never taken from the post (it re-parented the ticket to any customer id)
        $ticket->save();

        return $this->withTheAttachmentRefusal(redirect()->back()->with('success', __('Ticket successfully updated.')), $refused, ! $planFull);
    }

    public function destroy_support_ticket(Request $request, $slug, $id)
    {
        $store = getStore($slug);
        $ticket = $this->ownedTicket($store, $this->shopper($store), $id);
        if (! $ticket) {
            return redirect()->back()->with('error', __('Ticket not found'));
        }
        $ticket->delete();

        return redirect()->back()->with('error', __('Ticket successfully deleted.'));
    }

    public function attachmentDestroy($slug, $ticket_id, $id)
    {

        $store = getStore($slug);
        $customer = $this->shopper($store);
        $ticket = $this->ownedTicket($store, $customer, $ticket_id);
        if (! $ticket) {
            return redirect()->back()->with('error', __('Ticket not found'));
        }
        $attachments = json_decode($ticket->attachment);
        if (isset($attachments[$id])) {
            $file_path = $attachments[$id];
            // the shopper's session is the `customers` guard: auth()->user() is the merchant guard and is null here (it crashed)
            $result = Utility::changeStorageLimit($customer->creatorId(), $file_path);
            $file_path = '/tickets/' . $ticket->ticket_id . '/' . $attachments[$id];
            unset($attachments[$id]);
            $ticket->attachment = json_encode(array_values($attachments));

            $ticket->save();

            return redirect()->back()->with('success', __('Attachment deleted successfully'));
        } else {
            return redirect()->back()->with('error', __('Attachment is missing'));
        }
    }

    public function reply_support_ticket(Request $request, $slug, $id)
    {
        $store = getStore($slug);
        $ticket = $this->ownedTicket($store, $this->shopper($store), $id);
        if ($ticket) {
            $return['html'] = view('front_end.pages.reply_support_ticket', compact('ticket', 'slug'))->render();
            return response()->json($return);
        } else {
            return redirect()->back()->with('error', __('Some thing is wrong'));
        }
    }

    public function ticket_reply(Request $request, $slug, $id)
    {
        $store = getStore($slug);
        if (!$store) {
            return redirect()->back()->with('error', __('Something went wrong!'));
        }
        $customer = $this->shopper($store);
        $ticket = $this->ownedTicket($store, $customer, $id);
        if (!$ticket) {
            return redirect()->back()->with('error', __('Something went wrong!'));
        }
        $user = auth()->user();
        if ($ticket) {
            $validator = \Validator::make(
                $request->all(),
                [
                    'reply_description' => 'required',
                ]
            );

            if ($validator->fails()) {
                $messages = $validator->getMessageBag();
                return redirect()->back()->with('error', $messages->first());
            }
            $post                = [];
            $post['sender']      = 'user';
            $post['ticket_id']   = $ticket->id;
            $post['description'] = $request->reply_description;
            $data                = [];
            $refused             = $this->rejectedByPhp($request, 'reply_attachments');
            if ($request->hasfile('reply_attachments')) {


                foreach ($request->file('reply_attachments') as $filekey => $file) {
                    // P1-SEC-71: THIS store's folder (from the route) and a name the server builds. This asked `getCurrentStore()` -- null for a shopper --
                    // and wrote the client's own name to `uploads/reply_tickets`, ONE folder for every store: two stores' replies named
                    // `proof.png` replaced each other (executed on this route).
                    $imageName = \App\Services\PlatformUploadPolicy::storedName($file, 'attachment');
                    $dir    = $this->shopperAttachmentDir($store, 'reply_tickets');
                    $path = Utility::keyWiseUpload_file($request, 'reply_attachments', $imageName, $dir, $filekey, []);
                    if ($path['flag'] == 1) {
                        $data[] = $path['url'];
                    } else {
                        $refused++;
                    }
                }
            }
            $post['attachments'] = json_encode($data);
            $post['customer_id'] = $customer->id;
            $post['store_id'] = $store->id;
            $conversion          = SupportConversion::create($post);
            $ticket->status = 'In Progress';
            $ticket->update();

            return $this->withTheAttachmentRefusal(redirect()->back()->with('success', __('Reply added successfully') . ((isset($error_msg)) ? '<br> <span class="text-danger">' . $error_msg . '</span>' : '') . ((isset($result) && $result != 1) ? '<br> <span class="text-danger">' . $result . '</span>' : '')), $refused);
        } else {
            return redirect()->back()->with('error', __('Something is wrong'));
        }
    }

    public function customerorder($slug, $order_id)
    {
        $id = Crypt::decrypt($order_id);
        $store = getStore($slug);
        if (empty($store)) {
            return redirect()->back()->with('error', __('Store not available'));
        }
        $order = Order::order_detail($id);
        $order_note = OrderNote::where('order_id', $id)
        ->where('note_type', 'to_customer')
        ->get();
        return view('front_end.sections.order_view', compact('slug', 'store', 'order','order_note'));
    }

    public function downloadable_prodcut(Request $request, $slug)
    {
        $store = getStore($slug);
        if (empty($store)) {
            return response()->json(
                [
                    'status' => __('error'),
                    'message' => __('Page Not Found.'),
                ]
            );
        }
        // P1-ORD-10. The order is the signed-in shopper's own, in THIS store (id + store + customer, the predicate every handler of this
        // group uses -- ownedOrder()). It used to be a raw request integer: a shopper of any store could name any store's order and have
        // that store's SMTP relay mail the order's customer a link the shopper chose. The refusal keeps the handler's own error shape.
        $customer = $this->shopper($store);
        $o_data = $this->ownedOrder($store, $customer, $request->order_id);

        // The link is derived from the ORDER'S OWN product rows, never from the request.
        //
        // F217 [2026-10-30]: THIS NO LONGER MAILS A PUBLIC FILE URL. It used to be
        // `get_file($path)` -- a URL under `public/uploads`, which is a symlink to `../uploads`, so
        // the web server served it directly with no controller in the path. The entitlement check
        // two lines above gated *who may request the mail*; the file itself was public, behind a
        // name of `rand(10, 100) . '_' . time() . '_' . $originalName`, i.e. 91 prefixes times a
        // one-second timestamp times a filename the product page often reveals. Anyone forwarded
        // the mail, or guessing, downloaded paid goods with no order and no account.
        //
        // The link now points at `paid.download`, which re-asks entitlement AT DOWNLOAD TIME and
        // streams the bytes with `Content-Disposition: attachment` and `nosniff`. The grant is an
        // opaque server-held record rather than a signed URL, because `APP_KEY` is in git history
        // and unrotated, so anything derived from it is forgeable -- the same reasoning
        // `VariantRemovalConsent` records.
        //
        // THE GRANT IS WHAT MAKES A GUEST ORDER WORK. A registered buyer is authorised at download
        // time by their own session; a guest has no account, so the only thing that can carry
        // entitlement to them is something sent to the address that placed the order.
        $downloadLink = null;
        $downloadPath = $o_data === null ? null : $this->downloadablePathOf($o_data);

        if ($o_data !== null && $downloadPath !== null) {
            if (\App\Services\DownloadGrant::servesFromLocalDocumentRoot()) {
                $downloadLink = route('paid.download', [
                    'storeSlug' => $store->slug,
                    'order' => $o_data->id,
                    \App\Services\DownloadGrant::FIELD => \App\Services\DownloadGrant::issue(
                        $o_data,
                        $downloadPath,
                        $o_data->customer_id
                    ),
                ]);
            } else {
                /*
                 * REMOTE STORAGE KEEPS THE LINK IT HAD, and the reason is in
                 * DownloadGrant::servesFromLocalDocumentRoot()'s docblock: the file is in a bucket,
                 * never in this application's document root, so F217's `public/uploads` exposure
                 * does not arise for it -- and `PaidDownloadController` serves local files only, so
                 * routing it there would 404 every paid download a wasabi/s3 merchant has sold.
                 *
                 * The residual weakness is recorded rather than papered over: an unexpiring bucket
                 * URL is still a guessable link. Closing it needs a signed temporary URL, which
                 * cannot be verified without bucket credentials this container does not have.
                 */
                $downloadLink = get_file($downloadPath);
            }
        }

        if ($o_data === null || $downloadLink === null) {
            return response()->json(
                [
                    'status' => __('error'),
                    'msg' => __('Please contact your shop owner'),
                    'message' => $o_data === null ? __('Order Not Found.') : __('There is nothing to download on this order.'),
                ]
            );
        }

        $order = Order::order_detail($o_data->id);

        $settings = Setting::where('store_id', $o_data->store_id)->pluck('value', 'name')->toArray();
        if ($o_data->delivered_status == 1) {

            if (isset($settings['MAIL_DRIVER']) && !empty($settings['MAIL_DRIVER'])) {
                try {
                    config(
                        [
                            'mail.driver' => $settings['MAIL_DRIVER'],
                            'mail.host' => $settings['MAIL_HOST'],
                            'mail.port' => $settings['MAIL_PORT'],
                            'mail.encryption' => $settings['MAIL_ENCRYPTION'],
                            'mail.username' => $settings['MAIL_USERNAME'],
                            'mail.password' => $settings['MAIL_PASSWORD'],
                            'mail.from.address' => $settings['MAIL_FROM_ADDRESS'],
                            'mail.from.name' => $settings['MAIL_FROM_NAME'],
                        ]
                    );


                    Mail::to(
                        [
                            $order['billing_informations']['email'],
                        ]
                    )->send(new ProdcutMail($order, $downloadLink, $store));

                    return response()->json(
                        [
                            'status' => __('success'),
                            'msg' => __('Please check your email'),
                            'message' => __('successfully send'),
                        ]
                    );
                } catch (\Exception $e) {
                    return response()->json(
                        [
                            'status' => __('error'),
                            'msg' => __('Please contact your shop owner'),
                            'message' => __('E-Mail has been not sent due to SMTP configuration'),
                        ]
                    );
                }
            } else {
                return response()->json(
                    [
                        'status' => __('error'),
                        'msg' => __('Please contact your shop owner'),
                        'message' => __('E-Mail has been not sent due to SMTP configuration'),
                    ]
                );
            }
        }
    }

    /**
     * The download link for an order, from its own product rows: the first line whose variant (or, failing that, product) of THIS store carries
     * a `downloadable_product` file. Null when nothing on the order is downloadable. P1-ORD-10.
     */
    /**
     * The order's own downloadable file PATH, or null.
     *
     * F217. `downloadLinkFor()` returns a public URL and is kept only for whatever still reads it;
     * this returns the stored path, which is what a `DownloadGrant` must be bound to and what
     * `PaidDownloadController` resolves independently. The derivation is identical on purpose --
     * two ways of answering "what does this order let you download" would drift, and the one that
     * drifted would be the one serving bytes.
     */
    private function downloadablePathOf(Order $order): ?string
    {
        $lines = json_decode((string) $order->product_json, true);

        foreach (is_array($lines) ? $lines : [] as $line) {
            if (! is_array($line) || empty($line['product_id'])) {
                continue;
            }

            $path = null;

            if (! empty($line['variant_id'])) {
                $path = \App\Models\ProductVariant::where('id', $line['variant_id'])
                    ->where('product_id', $line['product_id'])
                    ->where('store_id', $order->store_id)
                    ->value('downloadable_product');
            }

            if (empty($path)) {
                $path = Product::where('id', $line['product_id'])
                    ->where('store_id', $order->store_id)
                    ->value('downloadable_product');
            }

            if (! empty($path)) {
                return (string) $path;
            }
        }

        return null;
    }

    private function downloadLinkFor(Order $order): ?string
    {
        $lines = json_decode((string) $order->product_json, true);

        foreach (is_array($lines) ? $lines : [] as $line) {
            if (! is_array($line) || empty($line['product_id'])) {
                continue;
            }

            $path = null;

            if (! empty($line['variant_id'])) {
                $path = \App\Models\ProductVariant::where('id', $line['variant_id'])->where('product_id', $line['product_id'])
                    ->where('store_id', $order->store_id)->value('downloadable_product');
            }

            if (empty($path)) {
                $path = Product::where('id', $line['product_id'])->where('store_id', $order->store_id)->value('downloadable_product');
            }

            if (! empty($path)) {
                return get_file($path);
            }
        }

        return null;
    }

    /**
     * The order this shopper may act on: this id, in THIS store, attached to THIS customer, and
     * placed by somebody who was SIGNED IN -- the four-column predicate
     * `OrderController::status_cancel()` uses on the sibling web door.
     *
     * P1-ORD-07. `EnsureCustomerAuthenticated` asks only whether SOME customer is signed in, and
     * registration is free, so on its own it is not an ownership check. `Order` is in no
     * `scoped_models` list, so `Order::find($id)` reaches every tenant for every principal.
     *
     * SEC-INTAKE #188 -- THE FOURTH COLUMN, AND WHY THIS DOCBLOCK'S OWN FIRST SENTENCE IS WHAT
     * KEPT IT MISSING. That sentence said "the three-column predicate status_cancel() already
     * uses", and it was TRUE WHEN WRITTEN -- checkable rather than asserted, because a reviewer
     * rightly objected that a security docblock claiming an unverifiable chronology is itself the
     * class of claim #188 is about: the sentence entered in `4e878b8d`, and `status_cancel` gained
     * `->where('is_guest', 0)` in `25339527`, two commits before this one. So for that interval
     * the one sentence a reader consults before copying the predicate went on asserting a parity
     * that no longer held. A stale claim at a security check is not a documentation defect here;
     * it is the mechanism by which the check stays wrong.
     *
     * THE TWO COLUMNS ANSWER DIFFERENT QUESTIONS. `orders.customer_id` records whose record an
     * order is ATTACHED TO; `orders.is_guest` records whether anybody was SIGNED IN when it was
     * placed. A guest checkout whose billing e-mail matches an existing customer OF THE SAME
     * STORE is written with that customer's REAL id together with `is_guest = 1`, because nobody
     * is signed in -- see `PaymentController::handleCustomerRegistration()`'s guest branch, whose
     * `Customer::where('email', ...)->where('store_id', ...)` result becomes the order's customer,
     * and `PaymentService`'s order writer, which takes the guest branch because
     * `auth('customers')->check()` is false. So this predicate was satisfied by orders the caller
     * may never have placed, and nobody ever asked them to prove they own that address.
     *
     * The e-mail match itself is CORRECT and is not what this refuses: it is the returning-guest
     * flow, it follows from per-store e-mail uniqueness (an owner decision), and
     * `UnscopedCustomerEmailLookupTest` pins it. Only what this handler group will act on changes.
     *
     * FIXED CENTRALLY RATHER THAN AT EACH DOOR, deliberately, and the alternative was considered.
     * Five handlers share this helper and FOUR of them write or mint something -- the two support
     * ticket writers, the refund request, and the downloadable-product route, which issues a
     * `DownloadGrant` and so mints a capability rather than reading one. A per-door limb would be
     * a second copy of the rule for the two to drift apart, which is exactly how the parity above
     * was lost. One predicate, one place.
     *
     * AND THE API HALF OF THIS SAME INTAKE CHOSE THE OPPOSITE SHAPE, ON PURPOSE. There,
     * `Api\ApiController::resolveViewableOrder` serves ONE pure read and TWO writes, so the limb
     * went into a separate `resolveMutableOrder` and the shared read was left alone. Here four of
     * five callers write and the fifth is covered twice over, so merging is the lower-risk shape.
     * Both are recorded as considered choices, and they are named in each other's docblock
     * BECAUSE the platform now carries two opposite shapes for one rule: without the
     * cross-reference the next person to compare them reads one of the two as a bug. The
     * forward-looking consequence of this file's choice is the thing to remember -- A NEW PURE
     * READ ADDED TO THIS GROUP WILL INHERIT A WRITE-GRADE NARROWING by reaching for this helper.
     * If one is added that should not be narrowed, split it the way the API side did; do not
     * loosen this.
     *
     * THE PREDICATE IS SQL HERE AND A PHP TEST THERE, AND THAT TOO IS DELIBERATE. The four
     * sibling fixes (`resolveMutableOrder`, `paid_download_url`, `PaidDownloadController` and
     * `OrderDocumentAccessGuard`) read `(int) ($row->is_guest ?? 0) !== 0`, which is FAIL-OPEN: an
     * absent column admits, which is what keeps suites that hand-build their own `orders` table
     * working. A SQL `->where('is_guest', 0)` fails CLOSED -- a NULL matches nothing, and an
     * absent column is MySQL error 1054. That is the right direction for a helper whose callers
     * mostly write, and it matches `status_cancel`, the door this one is paired with. Not
     * producible today: the column is `integer NOT NULL default 0` and no first-party code writes
     * it after insert (every writer sets it at creation; `OrderReplacement` copies it onto a NEW
     * row). The live hazard is a future test that hand-builds an `orders` table WITHOUT this
     * column and drives one of these five routes -- today the two sets of files are disjoint, and
     * two of the hand-built tables already declare it. Note the deliberate contrast with this
     * file's own `ownedAddress()` and `ownedTicket()`, which DO tolerate a null `store_id`: that
     * is a column legacy rows really can leave empty, and this is not.
     *
     * DISCLOSED CONSEQUENCES, all three of them, because one is a real refusal of a real person:
     *   - a shopper who has an account and simply did NOT sign in before buying loses
     *     self-service on that order -- refund request, download link, and attaching it to a
     *     support ticket. They are indistinguishable from an impostor here, by construction, and
     *     refusing both is still the right answer. The merchant remains the remedy, which is what
     *     the sibling web door says in its own disclosure.
     *   - the ONE read this also narrows is the refund VIEW's refund-id branch, AND OVER HTTP IT
     *     NARROWS NOTHING NEW -- a first draft of this paragraph said it would, and then said two
     *     lines later that the guard already refuses the case, which made the first claim a
     *     no-op. `OrderDocumentAccessGuard` lists that route, resolves `{id}` through
     *     `order_refunds.order_id` and refuses a guest order on its shopper limb with a 403
     *     BEFORE this handler runs. The narrowing is observable only on a direct controller call,
     *     which is what one test in `StorefrontOrderRefundOwnershipTest` does.
     *   - WHAT DOES CHANGE FOR A PRE-EXISTING ROW is an inconsistency rather than a refusal, and
     *     it is stated because it is visible to a real person: the return LIST is a different
     *     handler with its own query, which this change does not touch, so a refund row created
     *     on such an order before today stays in the shopper's return list while the detail view
     *     declines to open it. The row is that shopper's own earlier request and the list grants
     *     nothing the detail view would -- it is an inconsistency, not a door.
     *     Narrowing the list too would be a change to a pure read on a different handler, which
     *     is the shape this file's own reasoning says to keep out of a write-path fix; it is
     *     recorded for the intake instead.
     */
    private function ownedOrder($store, $customer, $orderId): ?Order
    {
        if (! $store || ! $customer || ! is_scalar($orderId)) {
            return null;
        }

        return Order::where('id', $orderId)
            ->where('store_id', $store->id)
            ->where('customer_id', $customer->id)
            // SEC-INTAKE #188: the fact the rule above actually depends on. A guest order carries
            // `is_guest = 1` whatever its `customer_id` happens to be.
            ->where('is_guest', 0)
            ->first();
    }

    /**
     * THE ORDERS THE TICKET FORM MAY OFFER: exactly the set `ownedOrder()` will accept one from.
     *
     * Both pickers (`add_support_ticket()`, `edit_support_ticket()`) asked
     * `Order::where('customer_id', auth('customers')->user()->id)->where('is_guest', 0)` -- the
     * customer and the guest flag, no store. `Order` is NOT in `config/tenancy.php`'s
     * `scoped_models`, so `StoreScope` adds nothing for ANY principal, and on a storefront request
     * it would add nothing anyway. So a shopper's order references from every store they had used
     * were printed into whichever storefront's form they opened, and picking one of them made the
     * writer answer "Order not found." -- the UI disagreeing with its own handler, which is the
     * reason the `is_guest` half of this rule was added to these pickers in the first place.
     *
     * An empty set when there is no shopper or no store, rather than an unbounded query: these are
     * the two pickers, and a picker that cannot name the principal has nothing to offer.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function pickableOrders($store, ?\App\Models\Customer $customer): \Illuminate\Support\Collection
    {
        if (! $store || ! $customer) {
            return collect();
        }

        return Order::where('customer_id', $customer->id)
            ->where('store_id', $store->id)
            ->where('is_guest', 0)
            ->pluck('product_order_id', 'id');
    }

    /**
     * The signed-in shopper of THIS store, or null. Mirrors ApiController::resolveStoreCustomer(): the `customers` guard only (a merchant or
     * driver session leaves it null), and a customer bound to another store is not this store's shopper.
     *
     * P1-SEC-12. `EnsureCustomerAuthenticated` asks only whether SOME customer is signed in, and registration is free.
     */
    private function shopper($store): ?\App\Models\Customer
    {
        $customer = auth('customers')->user();

        if (! $customer instanceof \App\Models\Customer || ! $store) {
            return null;
        }

        if ($customer->store_id !== null && (int) $customer->store_id !== (int) $store->id) {
            return null;
        }

        return $customer;
    }

    /** The address this shopper may act on: this id AND this customer (and this store where the row records one). P1-SEC-12. */
    private function ownedAddress($store, $customer, $id): ?DeliveryAddress
    {
        if (! $store || ! $customer || ! is_scalar($id)) {
            return null;
        }

        return DeliveryAddress::withoutGlobalScopes()->where('id', $id)
            ->where('customer_id', $customer->id)
            ->where(fn ($q) => $q->where('store_id', $store->id)->orWhereNull('store_id'))
            ->first();
    }

    /** The support ticket this shopper may act on: this id AND this customer (and this store where the row records one). P1-SEC-12. */
    private function ownedTicket($store, $customer, $id): ?SupportTicket
    {
        if (! $store || ! $customer || ! is_scalar($id)) {
            return null;
        }

        // withoutGlobalScopes: the isolation is THESE predicates, not the StoreScope (which is absent wherever no tenant resolves)
        return SupportTicket::withoutGlobalScopes()->where('id', $id)
            ->where('customer_id', $customer->id)
            ->where(fn ($q) => $q->where('store_id', $store->id)->orWhereNull('store_id'))
            ->first();
    }

    /**
     * The folder a shopper's attachment is stored under: THIS store's, taken from the route's store (P1-SEC-71). `getCurrentStore()` reads the
     * DEFAULT guard, which is `web`, so for a shopper it answers null and for a shopper who also holds a panel login it answers for that
     * merchant -- neither is the store the shopper is writing to.
     */
    /**
     * `MKT-005` — «نقاط ولاء». THE SHOPPER SPENDS THEIR POINTS.
     * =============================================================================================
     *
     * THE STORE COMES FROM THE ROUTE AND THE SHOPPER FROM THE `customers` GUARD, through the same
     * `getStore()` + `shopper($store)` pair every repaired handler on this screen uses. CLAUDE.md's
     * most productive defect class in this codebase is a handler of the shape
     * `if (! auth('customers')->user()) { $id = $request->some_id; }` — a merchant's or a driver's
     * Sanctum token passes `custom.auth` while `auth('customers')` stays null, and the attacker
     * takes the request-input branch. There is NO request input here at all: the whole balance is
     * redeemed, so there is no amount to tamper with.
     *
     * THE ENTITLEMENT IS RE-ASKED AND NOT INHERITED FROM THE FORM. `quoteFor()` inside
     * `redeemFor()` answers again at write time, so a button that was rendered while the programme
     * was live and pressed after the merchant switched it off redeems nothing.
     *
     * THE REFUSALS NAME THEIR REASON, because "nothing happened" on a points screen is
     * indistinguishable from a bug to the person whose points they are.
     */
    public function redeemLoyaltyPoints(Request $request)
    {
        $store = getStore($request->route('storeSlug'));
        $customer = $this->shopper($store);

        if (! $customer) {
            return redirect()->back()->with('error', __('kindly please login  and explore our website'));
        }

        $programme = \App\Support\Loyalty\LoyaltyProgramme::forStore((int) $store->id);
        $quote = $programme->quoteFor((int) $customer->id);

        if (! $quote['can_redeem']) {
            return redirect()->back()->with('error', $quote['reason'] === 'below_minimum'
                ? __('You need at least :points points before you can turn them into a discount.', ['points' => $quote['min']])
                : __('This shop is not giving out loyalty rewards at the moment.'));
        }

        $code = $programme->redeemFor((int) $customer->id);

        if ($code === null) {
            return redirect()->back()->with('error', __('Your points could not be turned into a discount just now. Nothing was taken from your balance; please try again.'));
        }

        return redirect()->back()->with('success', __('Your :points points are now a discount code: :code. Use it at checkout before it expires.', [
            'points' => $quote['balance'],
            'code' => $code,
        ]));
    }

    private function shopperAttachmentDir($store, string $kind): string
    {
        return 'uploads/' . $store->id . '/' . $kind;
    }

    /**
     * An attachment the uploader refused used to be assigned to a variable nobody read, so the shopper was told the ticket, the reply or the
     * refund had succeeded and never that a file was dropped (P1-SEC-71). ONE FIXED SENTENCE and nothing of the file's name or of the
     * uploader's own message: the storefront prints a flash inside a script as raw HTML (`notifier.show('Error', '{!! $message !!}')`), so
     * text that came from the client, or from an exception that quotes a path, is not a thing to put in one. The reason is in the log
     * (`a platform upload was refused`).
     */
    private function withTheAttachmentRefusal($response, int $refused, bool $mayTryAgain = true)
    {
        if ($refused === 0) {
            return $response;
        }

        return $response->with('error', $mayTryAgain
            ? __('An attachment was not accepted. Check its type and size and try again.')
            : __('Your request was sent, but an attachment was not accepted. Check its type and size, then contact the store to add it.'));
    }

    /**
     * PHP ITSELF REJECTS A FILE BEFORE ANY OF THIS RUNS -- one larger than `upload_max_filesize`, a partial upload -- and hands the framework an
     * UploadedFile with an EMPTY path and an error code. `hasFile()` asks for a non-empty path, so it answers false and the whole block under
     * `if ($request->hasfile(...))` is skipped: the ticket, reply or refund was recorded, nothing counted the file, and the shopper was told it had
     * succeeded -- the defect the sentence above exists for, for what is probably the commonest cause of a dropped photo (P1-SEC-71 review, BYP-1).
     *
     * A rejected file that sits NEXT TO a good one needs no special case in the loops: `getSize()` answers false for it (executed, PHP 8.3.6; the
     * accounting then adds 0.00 MB), the uploader refuses it as not a valid upload, and it is counted a second time -- which does no harm, since
     * the count only decides whether the sentence is said. (A first form skipped it, on the premise that `getSize()` raises; it does not, and the
     * skip could not be told from its absence by any test.)
     */
    private function rejectedByPhp(Request $request, string $field): int
    {
        $count = 0;

        foreach (\Illuminate\Support\Arr::wrap($request->file($field)) as $file) {
            if ($file instanceof \Illuminate\Http\UploadedFile && ! $file->isValid()) {
                $count++;
            }
        }

        return $count;
    }

    private function notFoundJson(string $message)
    {
        // 403/404, never 401: the shipped clients log the user out on a 401
        return response()->json(['status' => false, 'message' => $message], 404);
    }

    public function order_refund(Request $request, $slug, $id)
    {
        $order_refunds = null;
        $store = getStore($slug);

        if (! $store) {
            abort(404);
        }

        if(isset($request->refund) && $request->refund == true)
        {
            // Guarded by OrderDocumentAccessGuard::TARGETS (`{id}` IS an order id on this branch),
            // proven by OrderDocumentAccessTest. Deliberately not repeated here: a second copy of a
            // control that cannot be isolated by a test is only a second place to drift.
            $order = Order::order_detail($id);
        }
        else
        {
            // `{id}` is a REFUND id on this branch, and the guard resolves it as `orders.id`
            // whatever the query string says -- so it asks "does order #<refundId> belong to me?",
            // which an attacker answers by choosing a refund id equal to an order they own.
            // OrderRefund carries a store scope and no customer scope, so the owner is derived
            // here, from the refund's own order. A foreign, unknown and unowned refund answer
            // identically (404): this branch used to dereference null for an unknown id.
            $customer = auth('customers')->user();

            $order_refunds = OrderRefund::where('id', $id)
                ->where('store_id', $store->id)
                ->first();

            if (! $order_refunds || ! $this->ownedOrder($store, $customer, $order_refunds->order_id)) {
                abort(404);
            }

            $order = Order::order_detail($order_refunds->order_id);
        }
        $pages = Page::where('store_id', $store->id)->get();
        /* `GAP-1102`: ordered for the same reason as the merchant screen's read -- see
           `OrderRefundController::show()`. This screen reads `attachment`, not `shiping_deduct`. */
        $RefundStatus = OrderRefundSetting::where('store_id',$store->id)
                    ->orderBy('id')
                    ->pluck('is_active', 'name')->toArray();
        $refund_order = OrderRefund::RefundReason();
        $return['html'] = view('front_end.pages.refund_order', compact('order', 'store', 'order_refunds', 'pages', 'RefundStatus', 'refund_order'))->render();
        return response()->json($return);
    }


    /**
     * `J330` — THE SHOPPER ANSWERS A PAYMENT REQUEST FOR AN EXCHANGE DIFFERENCE.
     *
     * Owner ruling, 2026-12-05: *"Provide an explicit payment request and customer acceptance
     * flow."* Before this the shopper's own returns screen told them **"You owe the difference."**
     * with a figure and no next step of any kind — an obligation this platform had, by its own
     * record, no rail to collect, stated to a customer with no acceptance step. This is the
     * acceptance step.
     *
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     * THE PRINCIPAL IS THE PREDICATE, AND THE SERVICE REFUSES A NON-CUSTOMER BY TYPE
     * ═════════════════════════════════════════════════════════════════════════════════════════════
     *
     * `auth('customers')->user()` is passed straight through and **no identifier is taken from the
     * body except the request id**, which the service validates against that customer's own row.
     * `CLAUDE.md` records the shape this avoids: `app/Http/Middleware/CustomAuth.php` logs a
     * Sanctum token's owner into whichever guard matches the TOKENABLE CLASS, so a merchant's or a
     * driver's token reaches storefront handlers while `auth('customers')` stays null — and a
     * handler shaped `if (! auth('customers')->user()) { $id = $request->some_id; }` takes the
     * attacker-controlled branch. There is no such fallback here: a null principal is refused,
     * and `ExchangeDifferenceCollection::accept()`/`decline()` require
     * `$principal instanceof Customer` before anything is read.
     *
     * **`getStore($slug)` AND NOT `getCurrentStore()`**, for the reason the exchange read in
     * `order_return_list()` records: `getCurrentStore()` and `auth()->user()` read the DEFAULT
     * `web` guard, which is null for a shopper and answers for the MERCHANT of a shopper who also
     * holds a panel login. The slug decides nothing about authorisation here — the service's
     * predicate is the signed-in customer's own id — it only keeps the redirect inside the store
     * the shopper was browsing.
     *
     * **IT MOVES NO MONEY.** Accepting records that the shopper agreed to pay; paying is the
     * gateway's, and only a provider's own confirmation through
     * `ExchangeDifferenceCollection::confirm()` can mark it settled.
     */
    public function exchange_payment_response(Request $request, $slug)
    {
        $store = getStore($slug);

        if (! $store) {
            abort(404);
        }

        $customer = auth('customers')->user();

        if (! $customer) {
            /* NO FALLBACK BRANCH, deliberately -- see the docblock. 404 uniformly, as the refund
               doors on this controller answer, so this door discloses nothing about which request
               ids exist. */
            abort(404);
        }

        $rail = app(\App\Services\ExchangeDifferenceCollection::class);
        $action = strtolower(trim((string) $request->input('action')));

        /* TWO ACTIONS AND NO DEFAULT: a spelling nobody thought of is refused rather than silently
           taking the first branch, which on this door would be agreeing to pay. */
        if ($action === 'accept') {
            [$state] = $rail->accept($request->input('request_id'), $customer);
        } elseif ($action === 'decline') {
            [$state] = $rail->decline($request->input('request_id'), $customer);
        } else {
            return redirect()->back()->with('error', __('That action is not recognised.'));
        }

        $message = match ($state) {
            \App\Services\ExchangeDifferenceCollection::ACCEPTED =>
                __('Thank you. We have recorded that you will pay the difference; the store will send you payment instructions.'),
            \App\Services\ExchangeDifferenceCollection::DECLINED =>
                __('You have declined to pay the difference. The store has been told.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_ALREADY_SETTLED =>
                __('This difference has already been paid.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_NOT_OPEN =>
                __('This payment request is no longer open.'),
            \App\Services\ExchangeDifferenceCollection::REFUSED_MECHANISM_UNAVAILABLE =>
                __('Paying an exchange difference is not available on this store.'),
            /*
             * A DEFAULT, AND HERE THAT IS THE POINT RATHER THAN AN OVERSIGHT. The merchant's own
             * door uses a `match` with NO default, so a new state has to be given a sentence; this
             * one answers a SHOPPER, and every remaining arm -- the request does not exist, the
             * request is somebody else's -- must read the same, or the difference between them
             * tells a stranger which request ids are real. The sibling refund doors on this
             * controller answer 404 uniformly for the same reason.
             */
            default => __('That payment request is not yours.'),
        };

        return redirect()->back()->with(
            in_array($state, [
                \App\Services\ExchangeDifferenceCollection::ACCEPTED,
                \App\Services\ExchangeDifferenceCollection::DECLINED,
            ], true) ? 'success' : 'error',
            $message
        );
    }

    public function order_refund_request(Request $request, $slug, $id)
    {
        $validator = \Validator::make(
            $request->all(),
            [
                'product_refund_id' => 'required',
                'order_id' => 'required',
            ]
        );

        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return redirect()->back()->with('error', $messages->first());
        }
        // Every list this handler indexes is cast ONCE, here, and only the casts are used below.
        // The first version validated the casts and then wrote from `$request->quantity[...]`,
        // which is null when the field is omitted and a string when it is scalar: a TypeError or an
        // "Undefined array key" raised AFTER the order had been saved.
        $productRefundIds = (array) $request->product_refund_id;
        $quantities = (array) $request->quantity;
        $returnPrices = (array) $request->return_price;

        // P1-ORD-07. THE ORDER WRITTEN IS THE ORDER RECORDED IS THE ORDER THIS SHOPPER OWNS.
        //
        // This handler took `order_id` from the BODY, loaded it with `Order::find()` on a model no
        // global scope filters, and rewrote final_price / product_price / product_json -- while the
        // refund RECORD below was written against the PATH `$id`. MEASURED (P1-SEC-03 round 2, and
        // again by this task's own RED run): a store-A shopper naming a store-B order in the body
        // took it from 440 to 140, and the victim merchant had no refund row to explain the drop.
        //
        // So: the path id is the ONLY order this request may name, the body must agree with it
        // (the real form posts the same value in both), and the order must belong to THIS store AND
        // THIS shopper. Everything else answers 404, uniformly, as status_cancel does.
        $store = getStore($slug);
        $customer = auth('customers')->user();

        if (! $store) {
            abort(404);
        }

        if (! $customer) {
            abort(403);
        }

        // is_scalar() first: `order_id[]=5` satisfies `required` and then stringifies to a 500.
        if (! is_scalar($request->order_id) || (string) $request->order_id !== (string) $id) {
            abort(404);
        }

        $order = $this->ownedOrder($store, $customer, $id);

        if (! $order) {
            abort(404);
        }

        /*
         * OWNER DECISION D3 -- ELIGIBILITY, ENFORCED HERE AND NOT ONLY IN BLADE. P1-ORD-11.
         *
         * D3: "Prevent duplicated refunds and stock restoration." Until this block the POST
         * enforced NONE of what the storefront enforces when it decides whether to OFFER a refund.
         * `resources/views/front_end/pages/order_list_filter.blade.php` -- the block opening
         * `@if ($order->delivered_status == 1)` and closing on its `data-title="{{ __('Order
         * Refund') }}"` button -- shows the *Order Refund* button only when
         * `delivered_status == 1` AND the order has no refund at all;
         * (THE LINE RANGE THAT USED TO BE HERE, `:173-198`, WAS ALREADY STALE BY EIGHT -- the block
         * was at `:181-205` on 2026-12-13 before this change and is at `:185-209` after it, GAP-274
         * having inserted four lines above it to wrap that view's thumbnail in `<picture>`. Both
         * halves were measured against the commit's own parent; the first attempt at this note said
         * `:177-202`, computed as "cited + 4", which assumes the citation was right to begin with
         * and is exactly the arithmetic that makes a stale citation worse than a wrong one.
         * Nothing said so -- this citation is in no census -- which is why it is keyed
         * on the markup the sentence is ABOUT, as CLAUDE.md §3 requires: cite the symbol, not the
         * line. SIX MORE citations of `order_list_filter.blade.php:<n>` in `docs/` are stale by the
         * same four and are disclosed, not rewritten, in
         * `docs/development/phase-3/PHASE-03-GAP-274-IMAGE-DELIVERY.md`: each is a dated reading of
         * the tree of its own day, which this repository preserves rather than re-points.
         *
         * AND THESE SIX LINES ARE SAFE TO INSERT, MEASURED RATHER THAN ASSUMED: of the 115
         * `AccountProfileController(.php):<n>` citations in `app/`, `docs/`, `tests/` and
         * `resources/`, NONE points below 2365 -- the highest is this block itself. So the earlier
         * slice's reason for leaving the order list alone, that an insertion here "moves every
         * `AccountProfileController.php:<n>` citation below it", was the third of its claims to
         * measure false.)
         * where one exists it renders that refund's status and no button, `Cancel` included. So the
         * product's workflow is ONE REFUND PER DELIVERED ORDER, ever -- and the POST accepted a
         * request on a Pending, a Cancelled and a Confirmed order, and wrote a SECOND
         * `order_refunds` row on a repeat.
         *
         * THE DATA MODEL AGREES WITH THE BLADE, which is what makes this a correctness fix rather
         * than a policy choice imposed from outside: `Order::refund()` is a **hasOne**
         * (app/Models/Order.php:881). With two rows `$order->refund` resolves by default ordering,
         * so the merchant's screen, the shopper's return list and the Blade branch above each start
         * reading an arbitrary one of them.
         *
         * THE CANCELLED CASE IS THE ONE JUDGEMENT CALL, and it is settled the same way: the Blade
         * renders "Refund request was cancelled." with no button, so a shopper is never offered a
         * second attempt and the server now says the same. Re-opening a cancelled refund would be a
         * product decision.
         *
         * WHY A CANCELLED ORDER MATTERS MOST among the ineligible statuses: `status_cancel` has
         * already restored that order's stock, so a refund accepted on it reaches
         * `RefundStock` and restocks the same units a SECOND time.
         *
         * NO STORE PREDICATE ON THE REFUND LOOKUP, deliberately. The rule exists because
         * `$order->refund` is ambiguous with more than one row, and that relation filters on
         * `order_id` alone -- so this must see exactly what it sees. The order itself is already
         * proven to be this store's and this shopper's by `ownedOrder()` above.
         *
         * RAW, because `OrderRefund` is `Cachable` (app/Models/OrderRefund.php:12): an Eloquent
         * read could miss a row written moments earlier and admit the duplicate this refuses.
         *
         * A FLASH ERROR RATHER THAN A 404: this is not an ownership failure. `ownedOrder()` answers
         * those, uniformly, above.
         */
        if ((int) $order->delivered_status !== 1) {
            return redirect()->back()->with('error', __('A refund can only be requested for a delivered order.'));
        }

        if (\DB::table('order_refunds')->where('order_id', $order->id)->exists()) {
            return redirect()->back()->with('error', __('A refund has already been requested for this order.'));
        }

        /*
         * THE RETURN WINDOW.  OWNER DECISION 10, 2026-12-05.  `P04-RET-02`.
         * =========================================================================================
         *
         * *"Authorize a configurable return window. The proposed initial default is 14 calendar
         * days from confirmed delivery, not from order creation. ... Do not use the setting to
         * remove mandatory rights relating to defective, incorrect or otherwise protected goods."*
         *
         * ONE OF THE **TWO** SHOPPER DOORS, and this sentence used to say *"THIS IS THE ONE PLACE
         * IT IS ENFORCED"* on the premise that this is *"the only one that creates an
         * `order_refunds` row from a shopper's request"*. THE PREMISE IS TRUE AND THE CONCLUSION
         * WAS NOT: `Api\ApiController::product_return()` (`POST api/{slug}/product-return`, the
         * storefront and app return door) creates no refund row and does something LARGER --
         * `Order::product_return()` credits `products.product_stock` and subtracts the line from
         * `orders.return_price` and `orders.final_price` -- and it consulted no window at all.
         * Measured before the fix: a shopper's own token, 60 days after delivery against a 14-day
         * window, answered `status: 1` and took stock 5 -> 7 and `final_price` 50.00 -> 0.00
         * (`P4-F154`, closed 2026-12-06; `ReturnWindowApiDoorTest`). So the merchant's configured
         * window bounded the website and not the API that the storefront and the shipped app
         * actually call. Corrected here rather than only there, because a reader checking whether a
         * second door needs the gate would have stopped at the old sentence -- which is what makes
         * a false survey worse than no survey.
         *
         * THE WINDOW IS A BOUND ON THE SHOPPER'S DISCRETIONARY PERIOD, and THAT is why it is on
         * these two doors and no others. A merchant marking a late return -- through
         * `Order::order_status_change()`, `OrderController::order_return()` (the admin AJAX door at
         * `order.return`) or `LotteryOrderController::order_return()` -- is NOT gated: accepting one
         * is a merchant's prerogative, and refusing it there would be a new restriction on the
         * merchant dressed as a customer protection. Those are the only other callers of the
         * line-level writer, censused 2026-12-06, and all three are panel doors. Stated so the
         * absence is not read as an oversight -- and so that the next reader has the census rather
         * than a claim about it.
         *
         * PLACED AFTER the delivery and duplicate rules above, so a window refusal is only ever
         * shown to a shopper whose request would otherwise have been accepted -- and so that the
         * established messages for those two conditions are unchanged.
         *
         * EVERY UNCERTAINTY FAVOURS THE SHOPPER. `refusalFor()` answers null -- permit -- when the
         * snapshot table does not exist (production until an owner runs the migration), when the
         * order has no recorded policy (every order placed before this change: *"no retrospective
         * denial of existing legitimate return rights"*), when the delivery date is not recorded
         * (*"do not invent a delivery date for historical orders where evidence is missing"*), and
         * for the three statutory reasons the setting cannot bound. So this block can only ever
         * refuse an order whose terms were recorded, whose delivery is evidenced, and whose stated
         * reason is discretionary.
         *
         * A FLASH ERROR AND NOT A 404, matching the two rules above it: this is not an ownership
         * failure. `ownedOrder()` answers those, uniformly, further up.
         */
        $ssReturnWindowRefusal = \App\Services\ReturnWindowPolicy::refusalFor(
            $order,
            $request->refund_reason
        );

        if ($ssReturnWindowRefusal !== null) {
            return redirect()->back()->with('error', $ssReturnWindowRefusal);
        }

        $productJson = json_decode($order->product_json, true);

        if (! is_array($productJson)) {
            return redirect()->back()->with('error', __('This order has no refundable items.'));
        }

        // WHAT IS BEING REFUNDED, decided in ONE pass over the ORDER'S OWN LINES and BEFORE anything
        // is written (review E1). A ticked box is a product id; a line is a position in
        // `product_json`; `quantity[]` and `return_price[]` are posted for EVERY line, so they are
        // indexed by LINE. The first version bounded `$quantities[$line]` and then recorded
        // `$request->quantity[$tick]` -- a position in the list of TICKED boxes -- so with one of
        // two lines ticked the record carried the other line's number, and a hostile client chose
        // what went in the slot the bound never read. `OrderRefundController::RefundStock`
        // restocks the recorded quantity. So the record below is built from `$units` and nothing
        // else: the same numbers that were bounded are the numbers that are applied and recorded.
        $tickedIds = [];
        foreach ($productRefundIds as $ticked) {
            if (! is_scalar($ticked)) {
                return redirect()->back()->with('error', __('Invalid refund item.'));
            }

            $tickedIds[] = (string) $ticked;
        }

        // QUANTITY BOUNDS, enforced BEFORE anything is written. The totals below are recomputed from
        // the CURRENT row on every call, and `$quantities` was trusted verbatim, so MEASURED on this
        // head: a quantity above the line's remaining qty drove the order NEGATIVE (qty -1, total
        // -60); a NEGATIVE quantity INFLATED it (440 -> 640); and a replay of a full refund divided
        // by the line's now-zero qty -- a DivisionByZeroError, 500. The form's own input is
        // `min="1" max="{item qty}"`, so [0, remaining qty] refuses nothing a real form can send.
        $units = [];
        $matchedIds = [];
        foreach ($productJson as $key => $line) {
            if (! is_array($line) || ! isset($line['product_id']) || ! in_array((string) $line['product_id'], $tickedIds, true)) {
                continue;
            }

            $matchedIds[] = (string) $line['product_id'];

            // A ticked line must come with its quantity. The real form posts one for every line; a
            // missing entry was silently read as 0 and then crashed the record loop.
            $requested = array_key_exists($key, $quantities) ? $quantities[$key] : null;

            // is_numeric() + a whole-number test rather than FILTER_VALIDATE_INT, which rejects a
            // LEADING ZERO -- and a number input hands back exactly what was typed, so a shopper
            // entering `03` would have been refused a valid refund.
            if (! is_numeric($requested)
                || (float) $requested != floor((float) $requested)
                || (float) $requested < 0
                || (float) $requested > (float) ($line['qty'] ?? 0)) {
                return redirect()->back()->with('error', __('Invalid refund quantity.'));
            }

            $units[$key] = (int) (float) $requested;
        }

        // A ticked product that is on NO line of this order: the old record would carry it, and
        // RefundStock would restock `Product where id = <that>`.
        if (array_diff($tickedIds, $matchedIds) !== []) {
            return redirect()->back()->with('error', __('Invalid refund item.'));
        }

        // A request that removes nothing is not a refund request, and would give the merchant a row
        // to action for an order that never changed.
        if (array_sum($units) <= 0) {
            return redirect()->back()->with('error', __('Invalid refund quantity.'));
        }

        // The recorded figures that are the SHOPPER'S OWN display strings (`return_price[]`,
        // `product_sub_total`) stay as posted -- the merchant's payout is typed by the merchant and
        // capped server-side by RefundIntegrityService -- but they are type-guarded and capped at 32
        // CHARACTERS. That bounds a padded string; it does not guarantee the record fits
        // `order_refunds.product_refund_id`, a VARCHAR(255) holding this JSON, because json_encode
        // escapes non-ASCII as \uXXXX (six bytes each) and three or more lines overflow it on MySQL
        // whatever is typed -- recorded under P1-ORD-11. mb_substr also substitutes '?' for invalid
        // UTF-8, which is what keeps the encode below from failing on shopper text (measured).
        $display = static fn ($value): string => is_scalar($value) ? mb_substr((string) $value, 0, 32) : '';

        $total_product_price = 0.0;
        $product_refund_data = [];
        foreach ($productJson as $key => &$product)
        {
            $old_qty = $product['qty'];
            if (array_key_exists($key, $units))
            {
                $product['qty'] = $product['qty'] - $units[$key];

                if ($units[$key] > 0) {
                    // P1-ORD-14: what this line has LOST (qty + refunded_qty is what it started with). The merchant side gives back at most
                    // this, onto the line that lost it, so a record read by position, a hand-written one or two variants of one product
                    // cannot move the wrong units.
                    $product['refunded_qty'] = (int) ($product['refunded_qty'] ?? 0) + $units[$key];

                    $product_refund_data[] = [
                        'product_refund_id' => $product['product_id'],
                        'return_price' => $display($returnPrices[$key] ?? null),
                        'quantity' => $units[$key],
                    ];
                }
            }
            // A line already at qty 0 has nothing left to scale; dividing by it was the replay 500.
            if ((float) $old_qty != 0.0) {
                $priceBefore = $product['final_price'];
                $product['final_price'] = ($product['final_price'] * $product['qty']) / $old_qty;

                // P1-ORD-14: the VALUE the line lost, so cancelling the request can put a fully refunded line's price back exactly
                if (isset($product['refunded_qty']) && ($units[$key] ?? 0) > 0) {
                    $product['refunded_value'] = (float) ($product['refunded_value'] ?? 0) + ((float) $priceBefore - (float) $product['final_price']);
                }
            }

            $total_product_price = $total_product_price + $product['final_price'];
        }
        unset($product);
        $grand_total_price = ($total_product_price + $order->delivery_price + $order->tax_price) - $order->coupon_price;

        // ONE TRANSACTION for the order's new totals and the row that records the request.
        // `$order->save()` used to run first and the refund row second with nothing joining them, so
        // anything that failed in between (an omitted field, a rejected insert) left a shrunken
        // order and NO refund row for the merchant to see. (Whether the merchant's CANCEL then
        // restores the right line is a separate defect on the merchant side, P1-ORD-14: it reads this
        // record by line position.) Uploads wait for the commit: a rolled-back request must not
        // leave files behind.
        try {
            $order_refund = \DB::transaction(function () use ($order, $store, $request, $productJson, $total_product_price, $grand_total_price, $product_refund_data, $display) {
                // FRESHNESS (review F2). Everything above was computed from the row `ownedOrder()` read
                // BEFORE this transaction, with no lock, so two identical requests passing together both
                // clear the quantity bound against the same snapshot: the order is written once, last
                // write wins, while two refund rows each record the units. Re-read the row FOR UPDATE --
                // the second request waits here on MySQL -- and refuse if the lines are no longer what
                // this request was computed from. A raw read, not the Cachable model, so a cached copy
                // can never make a stale row look current. SQLite ignores FOR UPDATE, so the PHPUnit test pins
                // the COMPARISON with a deterministic interleave; the lock itself -- the second request
                // blocks, then reads the committed row while a plain read in an older snapshot would not --
                // was executed against a real InnoDB server by
                // tests/Support/Security/bin/verify-refund-freshness-lock-and-limiter-keys-on-mysql.php.
                $current = \DB::table('orders')
                    ->where('id', $order->id)
                    ->where('store_id', $store->id)
                    ->where('customer_id', $order->customer_id)
                    ->lockForUpdate()
                    ->first(['product_json', 'delivery_price', 'tax_price', 'coupon_price']);

                // The lines AND the three components the new total is computed from: a concurrent change to
                // delivery, tax or coupon with the lines untouched would otherwise be overwritten by a total
                // built on the values read before the lock (review round 3).
                if (! $current
                    || $current->product_json !== $order->getRawOriginal('product_json')
                    || (float) $current->delivery_price !== (float) $order->getRawOriginal('delivery_price')
                    || (float) $current->tax_price !== (float) $order->getRawOriginal('tax_price')
                    || (float) $current->coupon_price !== (float) $order->getRawOriginal('coupon_price')) {
                    return null;
                }

                /*
                 * OWNER DECISION D3 -- THE TOTALS ARE NOT WRITTEN HERE ANY MORE. P1-ORD-11.
                 *
                 * "Never overwrite original order totals... Track approval, execution and financial
                 * adjustment separately. Adjust only on reliable execution."
                 *
                 * `final_price` and `product_price` ARE the financial adjustment, and they used to
                 * move the moment a shopper submitted -- refund still `Processing`, no merchant
                 * having acted, recorded revenue already reduced. They are now written by
                 * `OrderRefundController::RefundAmonut` on the `Refunded` transition, which is the
                 * only point at which money has actually moved: `RefundIntegrityService::
                 * resolveRefundStatus()` returns `Accept` rather than `Refunded` for an online
                 * gateway payment, because no gateway refund driver exists anywhere in this
                 * platform -- so an unsettled refund now leaves the order's totals alone, which is
                 * exactly what D3 asks for.
                 *
                 * `$grand_total_price` and `$total_product_price` are still computed above and
                 * still used: the computation is what the quantity bounds and the freshness check
                 * are built on, and the lines it produces are written below.
                 *
                 * `product_json` IS STILL WRITTEN HERE, deliberately, and the reason is a measured
                 * control rather than convenience. The per-line `refunded_qty` counter it carries
                 * is what bounds `RefundStock`'s clamp (`unitsLostByProduct`) and
                 * `restorationPlan`'s bound on cancel -- and that clamp is NULL-PERMISSIVE: with no
                 * line carrying a counter it is skipped entirely and the recorded quantity restocks
                 * unbounded. Move the counter to execution and every new refund becomes an
                 * all-legacy order, turning P1-ORD-14's documented edge-case residual into the
                 * default for every refund. Pinned from both sides by
                 * StorefrontOrderRefundOwnershipTest::test_a_refund_request_does_not_touch_the_orders_totals.
                 *
                 * THE RESIDUAL, recorded rather than hidden: between request and execution the
                 * order's totals are the ORIGINAL ones while its lines sum to less. The totals are
                 * what D3 protects and what `RefundAmonut` caps against, so this is the safe
                 * direction, but it is an inconsistency a merchant can see.
                 */
                $order->product_json = json_encode($productJson, JSON_THROW_ON_ERROR);
                $order->save();

                // The `refund_status     = 'Processing'` spelling is asserted verbatim by
                // RefundStateMachineTest::test_the_state_vocabulary_is_the_one_production_code_writes
                // (it reads this file), so the first four lines keep the original column alignment.
                $order_refund                    = new OrderRefund();
                $order_refund->order_id          = $order->id;
                $order_refund->refund_status     = 'Processing';
                $order_refund->product_refund_id = json_encode($product_refund_data, JSON_THROW_ON_ERROR);
                $order_refund->store_id          = $store->id;
                // Passed through as before. A non-scalar value fails the INSERT, and the transaction
                // makes that a handled refusal with the order untouched instead of a half-write.
                $order_refund->refund_reason = $request->refund_reason;
                $order_refund->custom_refund_reason = $request->custom_refund_reason;
                $order_refund->product_refund_price = str_replace('$', '', $display($request->product_sub_total));
                $order_refund->save();

                return $order_refund;
            });
        } catch (\Throwable $e) {
            \Log::error('Storefront refund request rolled back', [
                'order_id' => $order->id,
                'store_id' => $store->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->back()->with('error', __('Something Went wrong.'));
        }

        // A concurrent request changed this order's lines between the read and the lock: nothing was
        // written. The shopper reloads and sees the order as it now is.
        if ($order_refund === null) {
            return redirect()->back()->with('error', __('This order was just updated. Please review it and try again.'));
        }

        /*
         * `P4-F093` — TELL THE MERCHANT. Nothing did.
         *
         * This handler wrote the `order_refunds` row and returned, so the merchant got no
         * notification of any kind and found out by opening the refund list on their own
         * initiative — while `StoreNotificationService::orderCreated()` notifies on the comparable
         * shopper-initiated event. A refund request is the more urgent of the two: it is a claim on
         * money the merchant already holds.
         *
         * PLACED HERE, AND THE POSITION IS THE WHOLE OF ITS CORRECTNESS:
         *
         *   - AFTER the transaction, so a rolled-back request notifies nobody. Inside it, a
         *     notification would be written and then vanish with the rollback — or worse, survive a
         *     rollback of the refund and announce a request that does not exist.
         *   - AFTER the `null` guard, which is the concurrent-update refusal: no row was written,
         *     so there is nothing to announce.
         *   - BEFORE the attachment loop, which saves the refund again ONCE PER FILE. A call
         *     inside that loop, or hung off a model event, would put one bell entry in the
         *     merchant's feed per uploaded image.
         *     `RefundRequestNotifiesMerchantTest::test_a_refund_request_with_attachments_still_notifies_once()`
         *     drives that.
         *
         * IT CHANGES NO AMOUNT, NO REFUND STATE, NO ENTITLEMENT AND NO CAP, and the notification
         * deliberately carries no money figure at all: what a refund request is worth is the open
         * owner decision `GAP-398` / `J49`, and `RefundIntegrityService` is the only thing that may
         * answer it. See the service method's own docblock.
         *
         * THE RETURN VALUE IS IGNORED ON PURPOSE. The service swallows and logs its own failure,
         * and a shopper whose refund request was recorded must not be told it failed because a
         * bell entry could not be written.
         */
        app(\App\Services\StoreNotificationService::class)->refundRequested($order_refund, $order);

        /*
         * THE STORE'S OWN ATTACHMENT POLICY, ENFORCED HERE AND NOT ONLY IN BLADE.
         * GAP-140 / P4-F086.
         *
         * `resources/views/front_end/pages/refund_order.blade.php:156` renders the file input only
         * when this store's `attachment` refund setting is on, and that was the WHOLE of the
         * control: measured at HEAD, no writer anywhere consulted the setting, so a request
         * carrying `attachments[]` was accepted and the files were stored in the store's own
         * `order_refund` folder for a merchant who had switched attachments off -- and the
         * merchant's refund screen then rendered them as "Refund Image". The input was hidden and
         * the uploader was open.
         *
         * WHAT THIS CHANGES FOR A MERCHANT WHO HAD IT OFF: files posted to this door are no longer
         * stored. It touches no money, no stock and no status -- the refund request itself is
         * still recorded in full, because an intake policy is not a reason to lose a shopper's
         * return.
         *
         * NO FLASH MESSAGE, AND THAT IS A DECISION WITH A MEASUREMENT BEHIND IT RATHER THAN AN
         * OVERSIGHT. P1-SEC-71's rule is that a shopper must be told when their file was dropped,
         * and `withTheAttachmentRefusal()` below exists for exactly that. It does not apply here:
         * with the policy off the form renders NO file input, so no shopper using the product can
         * attach anything, and a request that carries files did not come from the form. Its two
         * sentences would also both be false here -- they name the file's type and size, and the
         * reason is neither. The anomaly goes to the log instead. (The residual, recorded: a
         * shopper whose page was rendered while the policy was still on loses the file silently.
         * Telling them needs a new translated sentence in both language files.)
         */
        $attachmentsAllowed = \App\Services\RefundPolicy::allows(
            \App\Services\RefundPolicy::ATTACHMENT,
            $store->id
        );

        if (! $attachmentsAllowed
            && ($request->hasfile('attachments') || $this->rejectedByPhp($request, 'attachments') > 0)) {
            \Log::warning('A refund request carried attachments to a store that accepts none; nothing was stored', [
                'store_id' => $store->id,
                'order_id' => $order->id,
                'customer_id' => $customer->id,
            ]);
        }

        $data              = [];
        $refused           = $attachmentsAllowed ? $this->rejectedByPhp($request, 'attachments') : 0;
        if ($attachmentsAllowed && $request->hasfile('attachments')) {
            foreach ($request->file('attachments') as $filekey => $file) {
                // P1-SEC-71: a name the server builds. The folder was already this store's, but the name was the client's own, so a second
                // refund with `proof.png` -- anybody's, in the same store -- replaced the first one's evidence under its database row.
                $imageName = \App\Services\PlatformUploadPolicy::storedName($file, 'attachment');
                $dir        = $this->shopperAttachmentDir($store, 'order_refund');
                $path = Utility::keyWiseUpload_file($request, 'attachments', $imageName, $dir, $filekey, []);

                if ($path['flag'] == 1) {
                    $data[] = $path['url'];
                } else {
                    $refused++;
                }
                $order_refund->attachments    =  json_encode($data);
                $order_refund->save();
            }
        }

        // `false`: one refund is allowed per delivered order, so "try again" would send the shopper to a refusal -- this door says so differently
        return $this->withTheAttachmentRefusal(redirect()->back()->with('success', __('Refund Request Send successfully!')), $refused, false);
    }

    public function change_refund_cart(Request $request, $slug)
    {
        $quantity = $request->quantity;
        $CURRENCY = \App\Models\Utility::GetValueByName('CURRENCY', getCurrentStore());
        $final_price = 0;

        $product = Product::find($request->product_id);
        if ($product->variant_product == 0) {
            $product_orginal_price = $product->price - $product->discount_amount;
            $final_price = $product_orginal_price * $quantity;
        } else {
            $product = ProductVariant::where('id', $product->id)->first();
            $final_price += $product->price * $quantity;
        }
        $order = Order::order_detail($request->order_id);
        if (!$order) {
            return response()->json(['error' => __('Order or product not found')], 404);
        }

        $return['product_price'] = currency_format_with_sym( $final_price, getCurrentStore()) ?? SetNumberFormat($final_price);
        $return['CURRENCY'] = $CURRENCY;
        $return['tax_price'] = currency_format_with_sym( $order['tax_price'], getCurrentStore()) ?? SetNumberFormat($order['tax_price']);
        $return['discount_price'] = currency_format_with_sym( (($order['coupon_info']) ?  $order['coupon_info']['discount_amount'] : 0), getCurrentStore()) ?? SetNumberFormat(($order['coupon_info']) ?  $order['coupon_info']['discount_amount'] : 0);
        $return['delivered_charge'] = currency_format_with_sym( $order['delivered_charge'], getCurrentStore()) ?? SetNumberFormat($order['delivered_charge']);

        return response()->json($return);
    }

    public function add_address_form(Request $request, $slug) {
        $store = getStore($slug);
        $country_option = Country::orderBy('name', 'ASC')->pluck('name', 'id')->toArray();
        return view('front_end.sections.addressbook_add', compact('country_option', 'slug'));
    }

    public function edit_address_form(Request $request, $slug)
    {
        // P1-SEC-12. `auth('customers')->user()` is a PRESENCE test, not an identity test: it proves some
        // customer of some store is signed in and nothing more, and `DeliveryAddress::find($request->id)`
        // then rendered any address row on the platform -- no customer predicate, no store predicate, and
        // the model carries no global scope and is absent from `scoped_models`, so nothing supplied one.
        // The first sweep missed this one by keying on handler names instead of on the routed actions.
        //
        // HOW IT IS REACHED, corrected after review. An earlier version of this comment said this is the
        // handler the shipped address book's Edit control calls. That is FALSE, and measured:
        // `front_end/sections/addressbook.blade.php` is the only view naming `edit.address.form`, and it is
        // rendered from nowhere -- no `@include`, no `view()` call -- and could not render if it were,
        // because its `route('add.address.form', ...)` names a route declared in no route file. The LIVE
        // address page is `front_end/pages/address.blade.php`, which wires Edit to `address-form`
        // (`addressForm`), one of the handlers already guarded.
        //
        // The hole was real and live regardless: the route is declared, `EnsureCustomerAuthenticated`
        // admits any `customers` session, and an attacker issues `GET /{slug}/edit-address-form?id=N`
        // directly. It needs no UI. But "the path a shopper exercises normally" was an overclaim.
        //
        // `input()` rather than `get()`: Symfony 7.4 deprecates `Request::get()`, and on this route the two
        // are equivalent (there is no `{id}` route segment, and route parameters never reach `get()`).
        // If an `{id}` segment is ever added, read `$request->route('id')` as `addressForm` does.
        $store = getStore($slug);
        $DeliveryAddress = $this->ownedAddress($store, $this->shopper($store), $request->input('id'));
        if (empty($DeliveryAddress)) {
            // The same uniform refusal the other six handlers give: a redirect-with-error, never a 401
            // (the shipped clients log the user out on a 401) and never a message that distinguishes
            // "not yours" from "no such row", so the id space cannot be enumerated. Review confirmed the
            // two cases are indistinguishable in status, target, flash key, message and query count.
            return redirect()->back()->with('error', __('Address not found.'));
        }

        $country_option = Country::orderBy('name','ASC')->pluck('name', 'id');
        $DeliveryAddress->country = $DeliveryAddress->country_id;
        $DeliveryAddress->state = $DeliveryAddress->state_id;
        $DeliveryAddress->city = $DeliveryAddress->city_id;

        return view('front_end.sections.addressbook_edit', compact('slug', 'DeliveryAddress', 'country_option'));
    }

    public function getStates(Request $request)
    {
        $countryId = $request->country_id;
        $states = State::where('country_id', $countryId)
            ->orderBy('name')
            ->get(['id', 'name']);
        
        return response()->json($states);
    }

    public function getCities(Request $request)
    {
        $stateId = $request->state_id;
        $cities = City::where('state_id', $stateId)
            ->orderBy('name')
            ->get(['id', 'name']);
        
        return response()->json($cities);
    }
}