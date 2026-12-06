<?php

namespace App\Http\Controllers\Customer\Auth;

use App\Events\CreateCustomer;
use App\Models\Blog;
use App\Http\Controllers\Controller;
use App\Services\CustomerPasswordResetService;
use App\Services\OtpTransport;
use App\Models\PageOption;
use App\Models\Store;
use App\Models\Student;
use App\Models\User;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\Newsletter;
use App\Models\Utility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Qirolab\Theme\Theme;
use Illuminate\Support\Facades\Password;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Cookie;
use Illuminate\Support\Facades\Cache;
use App\Notifications\ResetPasswordNotification;
use App\Models\OtpIntegration;
use Illuminate\Support\Facades\Http;


class CustomerLoginController extends Controller
{
    /**
     * The literal password the seven vendored social-login modules assign to a new customer.
     *
     * Named rather than inlined so the refusal above reads as what it is, and so a grep for it
     * finds both the control and the test that drives it. It is not a secret: it is in seven
     * files under packages/workdo/ and in this project's own security queue.
     */
    private const VENDORED_SOCIAL_LOGIN_PASSWORD = '1234';

    /**
     * Wrong OTP answers allowed per issued code on the web reset flow, after which the code is
     * destroyed. Matches App\Services\CustomerPasswordResetService::MAX_ATTEMPTS, which bounds
     * the API flow, so the two surfaces of one feature do not disagree about what is allowed.
     */
    public const MAX_OTP_ATTEMPTS = 5;















    private function validator(Request $request, $slug)
    {
        $store    = getStore($slug);
        $storeId = $store->id;
        //custom validation error messages.
        $messages = [
            'email.exists' => __('These credentials do not match our records.'),
        ];
        $validate = Validator::make(
            $request->all(),
            [
                'email' => [
                    'required',
                    'string',
                    'email',
                    'min:5',
                    'max:191',
                    function ($attribute, $value, $fail) use ($storeId) {
                        $customerExists = \DB::table('customers')
                            ->where('email', $value)
                            ->where('store_id', $storeId)
                            ->exists();

                        if (!$customerExists) {
                            $fail(__("These credentials do not match our records."));
                        }
                    },
                ],
                'password' => [
                    'required',
                    'string',
                    'min:4',
                    'max:255',
                ],
            ]
        );

        $vali     = Customer::where('email', $request->email)->where('store_id', $store->id)->count();
        if ($validate->fails()) {

            $message = $validate->getMessageBag();
            return false;
        } elseif ($vali > 0) {
            return true;
        } else {
            return false;
        }
    }











public function sendPasswordOtp(Request $request, $storeSlug)
{
    $request->validate([
        'mobile' => ['required', 'string'],
    ]);

    $store = getStore($storeSlug);

    if (!$store) {
        return redirect()->back()->with('error', __('Store not available.'));
    }

$customer = Customer::where('mobile', $request->mobile)
    ->where('store_id', $store->id)
    ->first();

if (!$customer) {
    return redirect()->back()->withErrors([
        'mobile' => __('No account found with that mobile number.')
    ]);
}

$phone = $this->normalizePhone($customer->mobile);

    $integration = OtpIntegration::where('store_id', $store->id)
        ->where('is_active', true)
        ->first();

    if (!$integration) {
        return redirect()->back()->with(
            'error',
            __('OTP service is not configured for this store.')
        );
    }

    if (empty($integration->api_secret)) {
        return redirect()->back()->with(
            'error',
            __('OTP API Secret is missing.')
        );
    }

    $otp = random_int(100000, 999999);

    // A new code starts a new attempt budget; a stale counter from a previous round must not
    // lock the customer out of the code they just asked for.
    session()->forget('password_otp_attempts_' . $customer->id);

    /*
     * `P01-LEDGER-SEC-13` / `P1-MIG-02` -- THE CREDENTIAL NO LONGER GOES INTO THE BROKEN COLUMN,
     * AND THAT IS WHY THIS FLOW NOW WORKS ON MYSQL WITHOUT A MIGRATION.
     *
     * This line used to be `$customer->password_otp = Hash::make((string) $otp)`.
     * `customers.password_otp` is declared `integer()` in
     * `2023_12_15_112855_create_customers_table.php` and NO migration alters it, so on MySQL a
     * 60-character bcrypt string is stored as `0` (non-strict) or raises (strict) -- and
     * `Hash::check()` could then never match. **THE SECURE WEB RESET WAS BROKEN FOR EVERY CUSTOMER
     * ON THE PRODUCTION ENGINE, 100% OF THE TIME**, and SQLite's dynamic typing is the only reason
     * the suite did not say so. That is `P01-SEC-13`, whose remedy was recorded as a prepared,
     * unapplied migration gated on owner decision `D-15`.
     *
     * THE DECISION TAKEN HERE (2026-12-06, under the directive that put this row's open decision
     * to engineering): **do not wait for the column, stop using it.** The API flow already
     * reached that conclusion -- `CustomerPasswordResetService`'s own docblock says it keeps its
     * state in the cache precisely because it "must work on both engines today and must not
     * require a migration the running server has not had applied" -- and the web flow was the one
     * consumer still writing a hash into the integer column. Reusing that service rather than
     * writing a second OTP store is deliberate: a second cache-based credential store is the
     * duplicated-mechanism hazard this codebase records paying for repeatedly, and this one is
     * already locked, attempt-counted and expiring.
     *
     * WHAT THE REUSE ALSO BUYS, stated because it is a behaviour change and not a refactor: the
     * service caps SENDS per account per window (`MAX_SENDS_PER_WINDOW`), which this flow did not
     * have -- `throttle:auth` on the route bounds a client, not an account -- so an attacker can
     * no longer spend the attempt budget and mint a fresh code indefinitely. `issueOtp()` returns
     * false when that cap is reached, and the refusal below is the SAME shape as the other
     * failures on this screen.
     *
     * `password_otp` IS WRITTEN NULL rather than left alone, which is what `Api\AuthController`
     * already does: a stale value from before this change must not be readable as a live
     * credential, and the column is now carried by the schema and used by nothing.
     * `password_otp_datetime` IS STILL STAMPED, because this flow's own five-minute window and its
     * "no active verification code" branch read it, and because the merchant-facing UI shows it.
     */
    if (! app(CustomerPasswordResetService::class)->issueOtp($customer, (int) $store->id, (string) $otp)) {
        return redirect()->back()->with(
            'error',
            __('Too many verification codes have been requested. Please try again later.')
        );
    }

    $customer->password_otp = null;
    $customer->password_otp_datetime = now();
    $customer->save();

    $message = "Your verification code is: {$otp}";

    $baseUrl = rtrim($integration->base_url, '/');

    try {

        /*
        |--------------------------------------------------------------------------
        | SMS
        |--------------------------------------------------------------------------
        */

        if ($integration->otp_channel === 'sms') {

            if (!in_array($integration->sms_mode, ['devices', 'credits'])) {
                return redirect()->back()->with(
                    'error',
                    __('Invalid SMS mode.')
                );
            }

            $data = [
                [
                    'name' => 'secret',
                    'contents' => $integration->api_secret,
                ],
                [
                    'name' => 'mode',
                    'contents' => $integration->sms_mode,
                ],
                [
                    'name' => 'phone',
                     'contents' => $phone,
                ],
                [
                    'name' => 'message',
                    'contents' => $message,
                ],
            ];

            if ($integration->sms_mode === 'devices') {

                if (empty($integration->sms_device)) {
                    return redirect()->back()->with(
                        'error',
                        __('SMS Device ID is missing.')
                    );
                }

                $data[] = [
                    'name' => 'device',
                    'contents' => $integration->sms_device,
                ];

                if (!empty($integration->sms_sim)) {
                    $data[] = [
                        'name' => 'sim',
                        'contents' => $integration->sms_sim,
                    ];
                }

                $data[] = [
                    'name' => 'priority',
                    'contents' => $integration->sms_priority ?? 0,
                ];
            }

            if ($integration->sms_mode === 'credits') {

                if (empty($integration->sms_gateway)) {
                    return redirect()->back()->with(
                        'error',
                        __('SMS Gateway ID is missing.')
                    );
                }

                $data[] = [
                    'name' => 'gateway',
                    'contents' => $integration->sms_gateway,
                ];
            }

            /*
             * [2026-11-02, P1-SEC-55] THROUGH THE PINNED SENDER. This was
             * `Http::asMultipart()->post()` with NO destination check of any kind -- the
             * P1-SEC-45 guard was added to the merchant `test()` endpoint only, and THIS is the
             * live customer-facing send of the same `$integration->api_secret`.
             *
             * `OtpTransport` judges the complete URL through `SafeRemoteFetch::check` (no
             * private, loopback, link-local or metadata address on ANY record), PINS the
             * connection to the address it judged, and refuses redirects -- so a stored
             * `http://169.254.169.254` is refused before anything is sent, and a public host
             * cannot 307 the credential onward.
             */
            $sent = OtpTransport::post($baseUrl, '/api/send/sms', $data);
        }

        /*
        |--------------------------------------------------------------------------
        | WhatsApp
        |--------------------------------------------------------------------------
        */

        elseif ($integration->otp_channel === 'whatsapp') {

            if (empty($integration->whatsapp_account)) {
                return redirect()->back()->with(
                    'error',
                    __('WhatsApp Account ID is missing.')
                );
            }

            // Same pinned sender as the SMS branch above; see the note there.
            $sent = OtpTransport::post(
                $baseUrl,
                '/api/send/whatsapp',
                    [
                        [
                            'name' => 'secret',
                            'contents' => $integration->api_secret,
                        ],
                        [
                            'name' => 'account',
                            'contents' => $integration->whatsapp_account,
                        ],
                        [
                            'name' => 'recipient',
                            'contents' => $phone,
                        ],
                        [
                            'name' => 'type',
                            'contents' => 'text',
                        ],
                        [
                            'name' => 'message',
                            'contents' => $message,
                        ],
                        [
                            'name' => 'priority',
                            'contents' => 1,
                        ],
                    ]
            );
        }

        else {
            return redirect()->back()->with(
                'error',
                __('Invalid OTP channel.')
            );
        }

        /*
         * [2026-11-02, P1-SEC-55] NOTHING FROM THE REMOTE SIDE IS FLASHED TO THIS CALLER.
         *
         * This used to be `$result['message'] ?? __('Unable to send OTP.')`, and the route it
         * sits on -- `POST {storeSlug?}/forgot-password/otp/send` -- carries NO AUTH
         * (`web, ActiveTheme, ThemeLanguage, ThrottleRequests:auth`). So an UNAUTHENTICATED
         * caller received the remote body on success-but-not-200, and the exception text below
         * on a transport failure. MEASURED: a remote banner surfaced as
         * `session('error') = 'INTERNAL-SERVICE-BANNER: redis 7.0.11 on 127.0.0.1'`, and a
         * refusal surfaced as `'cURL error 7: ... port 6379 ... Connection refused'`. That is a
         * port and service oracle over the platform's own network, readable by anyone.
         *
         * `throttle:auth` is not a mitigation for it: it keys on ip + sha256(`email`) and this
         * route posts `mobile`, so the bucket is 10/min per IP -- a cap, not a control.
         *
         * The merchant-facing `test()` endpoint still surfaces the provider's own `message`,
         * because that caller is authenticated AND now permission-checked. This one gets one
         * fixed string, and the detail goes to the log.
         */
        /*
         * [CORRECTED] BOTH HALVES. This was
         * `!$response->successful() || ($result['status'] ?? null) != 200`, and the first move
         * onto `SafeWebhook::send()` kept only the provider's own field -- so an HTTP error with a
         * body claiming `status: 200` would have been treated as a sent OTP, and the customer
         * would have been told to check for a code that never left. `OtpTransport::succeeded()`
         * restores the HTTP 2xx test alongside it, in the same one place the merchant endpoint
         * uses.
         */
        if (! OtpTransport::succeeded($sent)) {

            \Log::warning('Customer OTP send did not succeed.', [
                'store_id' => $store->id,
                'customer_id' => $customer->id,
                'channel' => $integration->otp_channel,
                'outcome' => $sent['outcome'],
                'provider_status' => $sent['status'],
                'http_status' => $sent['http_status'],
                'provider_message' => $sent['provider_message'],
            ]);

            return redirect()->back()->with(
                'error',
                __('Unable to send OTP. Please try again later.')
            );
        }

        /*
        |--------------------------------------------------------------------------
        | حفظ بيانات مؤقتة بالـ Session
        |--------------------------------------------------------------------------
        */

        session([
            'password_otp_customer_id' => $customer->id,
            'password_otp_store_id' => $store->id,
            'password_otp_store_slug' => $storeSlug,
        ]);

        return redirect()->route(
            'customer.password.otp.form',
            $storeSlug
        )->with(
            'success',
            __('Verification code sent successfully.')
        );

    } catch (\Exception $e) {

        /*
         * [2026-11-02, P1-SEC-55] THE EXCEPTION TEXT IS NOT FLASHED TO AN ANONYMOUS CALLER.
         * It was, and that is the other half of the oracle described above -- a cURL failure
         * names the host and the port it could not reach. Logged, not returned.
         */
        \Log::warning('Customer OTP send threw.', [
            'store_slug' => $storeSlug ?? null,
            'exception' => $e->getMessage(),
        ]);

        return redirect()->back()->with(
            'error',
            __('Unable to send OTP. Please try again later.')
        );
    }
}
public function passwordOtpForm($storeSlug)
{
    $store = getStore($storeSlug);

    if (!$store) {
        return redirect()->route('customer.password.request', $storeSlug)
            ->with('error', __('Store not available.'));
    }

    $customerId = session('password_otp_customer_id');
    $storeId = session('password_otp_store_id');

    if (!$customerId || !$storeId || (int) $storeId !== (int) $store->id) {
        return redirect()->route('customer.password.request', $storeSlug)
            ->with('error', __('OTP session expired. Please request a new code.'));
    }

    return view('front_end.Auth.password-otp', compact('store', 'storeSlug'));
}
public function verifyPasswordOtp(Request $request, $storeSlug)
{
    $request->validate([
        'otp' => ['required', 'digits:6'],
    ]);

    $store = getStore($storeSlug);

    if (!$store) {
        return redirect()->route('customer.password.request', $storeSlug)
            ->with('error', __('Store not available.'));
    }

    $customerId = session('password_otp_customer_id');
    $storeId = session('password_otp_store_id');

    if (!$customerId || !$storeId || (int) $storeId !== (int) $store->id) {
        return redirect()->route('customer.password.request', $storeSlug)
            ->with('error', __('OTP session expired. Please request a new code.'));
    }

    $customer = Customer::where('id', $customerId)
        ->where('store_id', $store->id)
        ->first();

    if (!$customer) {
        return redirect()->route('customer.password.request', $storeSlug)
            ->with('error', __('Customer not found.'));
    }

    /*
     * `P1-MIG-02`: THE ACTIVE-CODE TEST IS THE TIMESTAMP, NOT THE COLUMN. `password_otp` is now
     * always NULL -- the credential lives in `CustomerPasswordResetService`'s cache record, for
     * the reason written at the send site -- so an `empty($customer->password_otp)` test would
     * refuse EVERY verification. `password_otp_datetime` is still stamped on every send and is
     * what the five-minute window below already reads, so it is the honest marker for "a code was
     * sent to this account". The credential itself is checked by the service, which fails closed
     * on an absent record, so a timestamp without a record cannot admit anybody.
     */
    if (empty($customer->password_otp_datetime)) {
        return back()->withErrors([
            'otp' => __('No active verification code found.')
        ]);
    }

    $expiresAt = \Carbon\Carbon::parse(
        $customer->password_otp_datetime
    )->addMinutes(5);

    if (now()->greaterThan($expiresAt)) {
        // The cache record goes too, so the code cannot be spent after this screen has declared
        // it dead. The service's own TTL is longer than this flow's five minutes, so without
        // this line an expired-here code would still verify if the flow were re-entered.
        app(CustomerPasswordResetService::class)->forgetOtp((int) $customer->id, (int) $store->id);

        $customer->password_otp = null;
        $customer->password_otp_datetime = null;
        $customer->save();

        return back()->withErrors([
            'otp' => __('The verification code has expired.')
        ]);
    }

    // THE ATTEMPT LIMIT. The 5-minute expiry above was the only bound on guessing: this route
    // (`routes/customer.php:133-136`) carried no throttle, unlike the sibling login route at
    // `:102-104`, and nothing counted wrong answers. A six-digit code guessed as fast as the
    // server answers, with `customer.password.otp.send` free to mint a fresh one, is
    // brute-forceable. BOTH halves are now in place: this counter, and `throttle:auth` added at
    // `:126` (send) and `:136` (verify).
    //
    // It is unreachable TODAY only because `customers.password_otp` is an INTEGER column and no
    // OTP can verify at all on MySQL -- see P01-SEC-13 and
    // database/migrations/_sec13_pending/. Fixing that column without this limit would turn a
    // dead flow into an exploitable one, which is why the two belong in one release.
    //
    // Counted in the session, which is where this flow already keeps its customer and store
    // binding (`:339-342`), so the limit needs no schema and cannot be reset by re-requesting the
    // page. Exhausting it destroys the code rather than leaving the attacker guessing against a
    // counter they cannot see.
    $attemptKey = 'password_otp_attempts_' . $customer->id;

    if ((int) session($attemptKey, 0) >= self::MAX_OTP_ATTEMPTS) {
        app(CustomerPasswordResetService::class)->forgetOtp((int) $customer->id, (int) $store->id);

        $customer->password_otp = null;
        $customer->password_otp_datetime = null;
        $customer->save();

        session()->forget($attemptKey);

        return back()->withErrors([
            'otp' => __('Too many incorrect attempts. Please request a new code.')
        ]);
    }

    /*
     * `P1-MIG-02`: THE COMPARISON MOVED TO THE SERVICE, AND IT IS STRICTLY STRONGER THAN THE LINE
     * IT REPLACES -- which was `Hash::check((string) $request->otp, $customer->password_otp)`
     * against an INTEGER column, i.e. a comparison that could never succeed on MySQL.
     *
     * `verifyOtp()` runs the read, the attempt check, the increment and the write as ONE critical
     * section under a cache lock, so concurrent guesses cannot each spend the same attempt -- the
     * session counter kept below cannot do that, because two parallel requests read the same
     * session value. BOTH bounds are kept: the service's is the real one and the session counter
     * is this screen's own, which existing tests assert and which still destroys the code when it
     * is exhausted.
     *
     * The returned reset token is DELIBERATELY DISCARDED. This flow authorises the password change
     * with the session flags written below (`P1-SEC-01` item B), not with a token, and minting a
     * second live authorisation that nothing consumes would be a credential left lying around.
     * Calling `verifyOtp()` still CONSUMES the record, so the code is single-use here exactly as
     * it is in the API flow.
     */
    if (app(CustomerPasswordResetService::class)->verifyOtp($customer, (int) $store->id, (string) $request->otp) === null) {
        session([$attemptKey => (int) session($attemptKey, 0) + 1]);

        return back()->withErrors([
            'otp' => __('The verification code is incorrect.')
        ]);
    }

    session()->forget($attemptKey);

    // P1-SEC-01 item B. A PRIVILEGE BOUNDARY THAT ROTATED NOTHING.
    //
    // The three flags written just below are, on their own, a standing authorisation to change
    // this customer's password: the reset handler reads nothing else -- not even `password_otp`.
    // The LOGIN boundary gets `migrate(true)` for free from `SessionGuard::updateSession()`, which
    // is why item B's criterion ("session id regenerated on customer login") was already satisfied
    // and needed no change. Nothing rotated the id HERE, so an attacker who could plant the
    // pre-OTP session id could replay it after the victim verified and take the account over.
    //
    // `regenerate(true)` rather than `migrate(true)`: migrate-with-destroy, so the planted
    // `sessions` row is deleted rather than left carrying pre-verify state, PLUS the CSRF-token
    // rotation that matches the house pattern at `AuthenticatedSessionController.php:77`. Measured
    // closed, with the legitimate flow preserved as an explicit oracle -- the real
    // `POST {slug}/reset-password/otp` still changes the password afterwards.
    //
    // SEQUENCING, and this is the part that matters: today the takeover is held shut only by a
    // BROKEN COLUMN. `customers.password_otp` is INTEGER while the web reset writes a 60-char
    // bcrypt hash, and the prepared-and-unapplied migration in
    // `database/migrations/_sec13_pending/` WIDENS it. Applying SEC-13 without this line arms the
    // takeover. Recorded in that directory's README.
    session()->regenerate(true);

    session([
        'password_otp_verified' => true,
        'password_otp_verified_customer_id' => $customer->id,
        'password_otp_verified_store_id' => $store->id,

        /*
         * SEC-SESS PART A -- THE AUTHORISATION IS BOUND TO THE SESSION THAT EARNED IT.
         *
         * The rotation above closes FIXATION: a planted pre-OTP id cannot be replayed. It does
         * NOT stop the flags travelling forward. Measured in vendor source: `Store::migrate()`
         * (`Store.php:606-617`) destroys the old storage record and takes a new id but NEVER
         * touches `$this->attributes`, and nothing in `migrate()` or `regenerate()` clears them --
         * only `flush()` (`:570-573`) clears the bag wholesale, and `invalidate()` is `flush()`
         * plus `migrate(true)`. (`forget()`, `remove()` and `pull()` clear INDIVIDUAL keys, which
         * is what this fix uses in `logout()` one method away.) So `regenerate()` AND
         * `regenerate(true)` both CARRY these flags across. Unbound, they stay spendable by
         * whoever holds the cookie after a change of principal, and the reset handler reads
         * nothing else, not even `password_otp`.
         *
         * THE SESSION ID IS THE ONLY IDENTITY AVAILABLE HERE, which is why this is not
         * `auth()->id()` as `RecentPages::key()` uses: at verify time and at reset time the
         * holder is a GUEST.
         *
         * WHAT IT COVERS: every principal change that rotates the id. Measured -- customer login,
         * registration and the social modules through `SessionGuard::updateSession()` ->
         * `migrate(true)`; impersonation take AND leave, through lab404's `quietLogin()`, which
         * calls the same; merchant login at `AuthenticatedSessionController.php:77`; merchant
         * logout and self-deletion, which `invalidate()` outright; and the customer logout's
         * `regenerate(true)`, though that one is GATED on having held a shopper session.
         *
         * WHAT IT DOES NOT COVER, and an earlier draft of this comment wrongly claimed it did.
         * `SessionGuard::logout()` removes the guard key and rotates NOTHING -- this file's own
         * `test_the_logout_rotates_the_session_and_is_gated_on_having_had_one` asserts that. So
         * the two FORCED merchant sign-outs, `APP_THEME()` in `app/Helper/helper.php` and the
         * chart helper in `HomeController`, change principal without rotating, and a binding
         * taken here still matches afterwards. `app/Services/RecentPages.php:29-36` had already
         * measured and recorded exactly that, and this comment must not contradict it. Nor does
         * the binding touch the commonest shared-browser case, which is NO door at all -- a
         * walk-away with neither logout nor login, where the authorisation stands for the idle
         * session lifetime -- or cookie theft, where the thief holds the id too.
         *
         * So this is a NARROWING, not a closure. What would bound the residual is a predicate on
         * the code itself or an expiry on the authorisation; both are recorded as follow-up rather
         * than smuggled into this slice, and neither replaces the binding, which is the only thing
         * that answers the rotating transitions.
         *
         * THE LEGITIMATE FLOW rotates nothing between the verify redirect and the reset POST --
         * asserted, not read -- so it is unaffected. ONE NEW COST, stated here rather than
         * discovered later: a CONCURRENT `customers`-guard login in the same cookie (a second tab,
         * a social-login button, registration) now rotates mid-flight and the reset POST is
         * refused where it previously succeeded. It fails closed and costs "request a new code".
         *
         * `invalidate()` would also drop them and must NOT be used: one cookie holds
         * `login_web_*` and `login_customers_*` at once (`config/session.php:130`, `:146`), so
         * invalidating here destroys a merchant's admin session --
         * `SessionHygieneTest::test_the_logout_rotates_the_session_and_is_gated_on_having_had_one`
         * forbids the method text in `logout()`.
         */
        'password_otp_verified_session_id' => session()->getId(),
    ]);

    return redirect()->route(
        'customer.password.otp.reset.form',
        $storeSlug
    );
}
public function resetPasswordOtpForm($storeSlug)
{
    $store = getStore($storeSlug);

    if (!$store) {
        return redirect()->route('customer.password.request', $storeSlug)
            ->with('error', __('Store not available.'));
    }

    $verified = session('password_otp_verified');
    $customerId = session('password_otp_verified_customer_id');
    $storeId = session('password_otp_verified_store_id');

    // SEC-SESS PART A: the binding written at the verify step. A flag earned in another session
    // -- one that has since changed principal -- is not an authorisation in this one.
    $boundSessionId = session('password_otp_verified_session_id');

    if (
        !$verified ||
        !$customerId ||
        !$storeId ||
        (int) $storeId !== (int) $store->id ||
        !is_string($boundSessionId) ||
        !hash_equals($boundSessionId, (string) session()->getId())
    ) {
        return redirect()->route('customer.password.request', $storeSlug)
            ->with('error', __('OTP verification is required.'));
    }

    return view(
        'front_end.Auth.reset-password-otp',
        compact('store', 'storeSlug')
    );
}

public function resetPasswordWithOtp(Request $request, $storeSlug)
{
    $request->validate([
        'password' => [
            'required',
            'confirmed',
            Rules\Password::defaults(),
        ],
    ]);

    $store = getStore($storeSlug);

    if (!$store) {
        return redirect()->route('customer.password.request', $storeSlug)
            ->with('error', __('Store not available.'));
    }

    $verified = session('password_otp_verified');
    $customerId = session('password_otp_verified_customer_id');
    $storeId = session('password_otp_verified_store_id');

    // SEC-SESS PART A: the binding written at the verify step. A flag earned in another session
    // -- one that has since changed principal -- is not an authorisation in this one.
    $boundSessionId = session('password_otp_verified_session_id');

    if (
        !$verified ||
        !$customerId ||
        !$storeId ||
        (int) $storeId !== (int) $store->id ||
        !is_string($boundSessionId) ||
        !hash_equals($boundSessionId, (string) session()->getId())
    ) {
        return redirect()->route('customer.password.request', $storeSlug)
            ->with('error', __('OTP verification is required.'));
    }

    $customer = Customer::where('id', $customerId)
        ->where('store_id', $store->id)
        ->first();

    if (!$customer) {
        return redirect()->route('customer.password.request', $storeSlug)
            ->with('error', __('Customer not found.'));
    }

    $customer->forceFill([
        'password' => Hash::make($request->password),
        'remember_token' => Str::random(60),

        // تنظيف OTP بعد الاستخدام
        'password_otp' => null,
        'password_otp_datetime' => null,
    ])->save();

    // AND THE API SESSIONS. This path rotated remember_token but left every Sanctum token alive,
    // so a customer recovering their account on the WEB -- the only recovery route they can
    // actually reach in a browser -- did not evict an attacker holding an API token. This project
    // configures no Sanctum expiry, so that token never lapses on its own. The API recovery path
    // (Api\AuthController::forgot_password_save) revokes them; this one must too, and here there
    // is no in-flight client session to preserve, so all of them go.
    $customer->tokens()->delete();

    event(new PasswordReset($customer));

    session()->forget([
        'password_otp_customer_id',
        'password_otp_store_id',
        'password_otp_store_slug',

        'password_otp_verified',
        'password_otp_verified_customer_id',
        'password_otp_verified_store_id',

        // The binding goes with them. Not exploitable on its own -- the gate also needs
        // `password_otp_verified`, which is dropped here -- but leaving one of the four behind
        // makes a reader comparing this list with `logout()`'s assume the omission means
        // something.
        'password_otp_verified_session_id',
    ]);

    return redirect()
        ->route('customer.login', $storeSlug)
        ->with(
            'success',
            __('Your password has been reset successfully. You can now login.')
        );
}



private function normalizePhone($phone)
{
    $phone = preg_replace('/\s+/', '', $phone);

    // إذا الرقم يبدأ بـ +
    if (str_starts_with($phone, '+')) {
        return $phone;
    }

    // مثال سوري: 09XXXXXXXX
    if (preg_match('/^09\d{8}$/', $phone)) {
        return '+963' . substr($phone, 1);
    }

    // إذا مكتوب 963 بدون +
    if (str_starts_with($phone, '963')) {
        return '+' . $phone;
    }

    return $phone;
}



    public function showLoginForm($slug)
    {
        $store = getStore($slug);
        // PHASE 03 M0 -- an unknown store slug on a PUBLIC storefront form is a not-found, not a
        // bounce. This was `redirect()->back()->with('error', ...)`, which with no `Referer` lands
        // the visitor on the MERCHANT login page at `/login` -- a different application, on a
        // different guard, for a different kind of user.
        //
        // This is strictly fail-closed: it refuses EARLIER and HARDER than before, grants nothing,
        // and the `customers` guard, the session and `Utility::CustomerAuthCheck()` below are
        // untouched. The already-signed-in redirect to `landing_page` still runs for a real store.
        if (empty($store)) {
            abort(404);
        }

        if (Utility::CustomerAuthCheck($slug) == true) {
            return redirect()->route('landing_page', $slug);
        } else {
            return view('front_end.Auth.login', compact('store', 'slug'));
        }
    }

    public function login(Request $request, $slug, $cart = 0)
    {
        if ($this->validator($request, $slug) === true) {
            $store = Store::where(['slug' => $slug])->first();

            $credentials = [
                'email' => $request->email,
                'password' => $request->password,
            ];

            if (!is_null($store)) {
                $credentials['store_id'] = $store->id;
            } else {
                $credentials['store_id'] = 0;
            }

            // Retrieve the user based on the email address
            $customer = Customer::where('email', $credentials['email'])->where('store_id',$credentials['store_id'])->first();

            // ============================================================================
            // P01-SEC-14 G. A SOCIAL-CREATED ROW'S MODULE-ASSIGNED PASSWORD IS NOT A CREDENTIAL.
            //
            // EIGHT vendored social-login modules create the storefront customer with a literal
            // password: packages/workdo/GoogleLogin/.../GoogleLoginController.php:118 is
            // `'password' => Hash::make(1234)`, and SignInWithFacebook (:183), SignInWithLinkedIn,
            // SignInWithSlack, SignInWithBitbucket, SignInWithOutlook, SignInWithTwitter and
            // Signinwithgithub (:111) carry the same value. The eighth is spelled `Signinwithgithub`,
            // which is why the inventory in CredentialBoundaryTest is COMPUTED from the files: every
            // hand-written `SignInWith*` glob misses it. `Customer`'s `'password' => 'hashed'` cast stores it as bcrypt of
            // that literal rather than double-hashing it -- the modules' own
            // `Auth::guard('customers')->attempt([... 'password' => 1234 ...])` depends on exactly
            // that, so this is their working flow and not a misreading.
            //
            // The check below used to be `Hash::check($posted, $customer->password)` and nothing
            // else. So anyone who knew the email address of a shopper who had ever used a web
            // social button could sign in as them with the password `1234`, from the open
            // internet, on a route carrying only `throttle:auth`.
            //
            // WHY IT IS CLOSED HERE RATHER THAN THERE. `packages/workdo/` is vendored and under a
            // modification guard: an in-place edit is reverted by the next upstream update and
            // leaves no patch record. The host app is where the control belongs.
            //
            // THE PREDICATE IS DELIBERATELY NARROW -- a social row AND the module's own literal --
            // so that nothing legitimate is refused:
            //   * a social customer who has since set a real password through forgot-password
            //     keeps logging in, because their hash no longer matches the literal;
            //   * a shopper who simply chose `1234` keeps logging in, because they have no
            //     `social_type`; the validator allows four characters, so that is a real case;
            //   * the social BUTTON keeps working, because the modules authenticate through
            //     `Auth::guard('customers')->attempt()` and never reach this controller.
            //
            // `social_type` is added by a MODULE migration, so the column is absent until that
            // module has been installed -- hence Schema::hasColumn before reading it. Without that
            // guard this would throw on any store that has never had a social module.
            //
            // Found by an adversarial review of P01-SEC-14 A, which also corrected two things the
            // security queue had recorded wrongly: the rows are storefront `customers`, not
            // merchant `users`, and the test that claimed to pin this as unreachable was vacuous.
            // See S18 and S29 in docs/security/P01-SECURITY-WORK-QUEUE.md.
            // ============================================================================
            if ($customer
                && \Illuminate\Support\Facades\Schema::hasColumn('customers', 'social_type')
                && ! empty($customer->social_type)
                && Hash::check(self::VENDORED_SOCIAL_LOGIN_PASSWORD, $customer->password)) {
                \Illuminate\Support\Facades\Log::warning('customer login: refused a social row still holding its module-assigned password', [
                    'store_id' => $store->id ?? null,
                    'customer_id' => $customer->id,
                    'social_type' => $customer->social_type,
                ]);

                return redirect()->back()->with('error', __('Please sign in with the provider you used to create this account, or reset your password.'));
            }

            try {
                // If a user with the given email exists and the password matches using Bcrypt
                if ($customer && $customer->status == 1 && Hash::check($credentials['password'], $customer->password)) {
                    auth()->guard('customers')->login($customer, $request->filled('remember'));
                    /*
                     * `MKT-005` -- ONE IDEMPOTENT, STORE-SCOPED ISSUER, and three things wrong with
                     * what this replaces.
                     *
                     * It was a `do { rand() } while (Customer::where('affiliate_code', $code)
                     * ->exists())` loop followed by `if (empty($customer->affiliate_code))`. So:
                     * (a) a code was generated on EVERY login, including for the overwhelming
                     * majority of shoppers who already had one, and then thrown away; (b) the
                     * uniqueness check had no store predicate, and `StoreScope` resolves no tenant
                     * on a storefront request, so what it asked was whichever of "unique in this
                     * store" and "unique on the platform" the request happened to make it; and
                     * (c) the loop had no attempt bound, so an exhausted code space is an infinite
                     * loop on the login path.
                     *
                     * `ReferralProgramme::codeFor()` returns the existing code untouched, issues one
                     * only when there is none, asks uniqueness per store, bounds its attempts, and
                     * refuses to issue at all where the programme cannot pay. It never throws.
                     */
                    \App\Support\Referrals\ReferralProgramme::codeFor(
                        (int) $store->id,
                        (int) $customer->id
                    );
                    $request->merge([
                        'customer_id' => auth('customers')->user()->id,
                        'store_id' => $store->id,
                        'slug' => $store->slug
                    ]);
                    $cookie_session_id = Cookie::get('cart');
                    // P1-SEC-24: only this store's rows -- the cookie is the guest's across every store, and the customer belongs to one.
                    $cartItems = Cart::forGuestCookie($cookie_session_id)->where('store_id', $store->id)->get();

                    /*
                     * P4-F011. A GUEST LINE FOR A PRODUCT THE ACCOUNT ALREADY HOLDS IS FOLDED IN,
                     * NOT RE-LABELLED INTO A SECOND LINE.
                     *
                     * This loop used to do nothing but stamp the signed-in customer's id onto each
                     * guest row and null its cookie. With the same product and variant in both
                     * baskets -- add it signed in, sign out or open a second browser, add it again
                     * as a guest, sign back in -- the account ended up with TWO rows for one
                     * product+variant. Measured: rows 2 and 1 for one product, both cookies null.
                     *
                     * This was the only producer of that duplicate. Both add-to-cart writers find
                     * the customer's existing line by the product+variant TUPLE and increment it,
                     * which is why the rest of the cart may treat the tuple as unique -- and why
                     * the duplicate did more than look untidy: `change_cart` resolves the row the
                     * shopper pressed by `cart_id` and `ApiController::cart_qty` then re-identifies
                     * it by that tuple with no `orderBy`, so measured on the two rows above, `+` on
                     * the SECOND line moved the FIRST (2 -> 3) and left the pressed one at 1.
                     *
                     * THE QUANTITIES ARE ADDED, which is the behaviour `Cart::cookie_to_cart()`
                     * already states for the same merge and what a shopper means by "I had two and
                     * added one". No stock ceiling is applied here, and the independent review of
                     * this change corrected BOTH halves of the reason first written:
                     *
                     *   The claim "both writers cap at their own door" is FALSE.
                     *   `CartController::product_cartlist` applies no quantity-versus-stock ceiling
                     *   at all -- it tests only whether the product is out of stock, then does
                     *   `$qty = $cart->qty + $qty` with no bound, so one `POST {slug}/product_cart`
                     *   with `qty=999` against a 5-stock product already stores 999. The real
                     *   argument is stronger: a shopper can ALREADY exceed stock in a single add,
                     *   so folding two lines grants them nothing new.
                     *
                     *   And something downstream DOES read `carts.qty` against stock, which the
                     *   first draft of this comment implied nothing did: `ApiController::cart_check`
                     *   refuses a line whose qty exceeds stock. So the fold has a real consequence
                     *   -- two lines of qty a and b that each passed can become one line of a+b
                     *   that is REFUSED, and the shopper must lower it before checking out. That is
                     *   the safe direction, and arguably the correct one, but it is a consequence
                     *   rather than a no-op.
                     *
                     * Capping a basket line at sign-in would still be a stock rule rather than a
                     * de-duplication, which is why none is added here.
                     *
                     * AND NO FIGURE MOVES. `carts.price` is NOT touched by the fold, which is
                     * correct and not an oversight: the column is read at five sites and every one
                     * of them is a read-modify-write accumulator INSIDE the column's own writers,
                     * so it is a drifting running total rather than a derived figure. No consumer
                     * turns it into anything anyone sees -- both cart readers re-derive each line
                     * from the product or variant price times `qty` and never look at it, and the
                     * merchant's abandoned-cart modal deliberately shows no money. This matches an
                     * existing writer: `Cart::addtocart_cookie` already bumps `qty` and leaves
                     * `price` alone. Stated as five-reads-no-consumer rather than "unused", because
                     * the shorter claim would invite somebody to delete the accumulators.
                     *
                     * THE LOOKUP IS THE PRINCIPAL'S OWN BASKET IN THIS STORE -- `forCustomer()`
                     * (which matches nothing for anything that is not a positive id) plus the store
                     * from the ROUTE, never a value from the request. The two queries carry the same
                     * pair of predicates, so the global scope cannot admit a guest row above and
                     * then hide the account's line here: where it would hide the line it has already
                     * emptied `$cartItems` and this loop does not run.
                     *
                     * The id is spelled `auth('customers')->id()` rather than held in a local
                     * because `CartScopesTest` censuses every `forCustomer()` ARGUMENT in `app/`:
                     * the scope refuses a non-id and so cannot refuse the WRONG person's id, which
                     * makes the argument the control -- it is read from the guard the lines above
                     * just signed in, exactly as the other call sites read it.
                     */
                    foreach ($cartItems as $cartItem) {
                        $alreadyInTheBasket = Cart::forCustomer(auth('customers')->id())
                            ->where('store_id', $store->id)
                            ->where('product_id', $cartItem->product_id)
                            ->where('variant_id', $cartItem->variant_id)
                            ->first();

                        if (!empty($alreadyInTheBasket)) {
                            $alreadyInTheBasket->qty = (int) $alreadyInTheBasket->qty + (int) $cartItem->qty;
                            $alreadyInTheBasket->save();
                            $cartItem->delete();

                            continue;
                        }

                        $cartItem->customer_id =  auth('customers')->user()->id;
                        $cartItem->cookie_session_id = null;
                        $cartItem->save();
                    }

                    return redirect()->route('landing_page', $slug);
                } else {
                    if ($customer && $customer->status == 0) {
                        return redirect()->back()->with('error', __('Your Account is de-activate,please contact your Administrator'));
                    }
                    return redirect()->back()->with('error', __('These credentials do not match our records'));
                }
            }
            catch(\Exception $e)
            {
                return redirect()->back()->with('error', __('These credentials do not match our records'));
            }
        } else {
            return redirect()->back()->with('error', __('These credentials do not match our records'));
        }
    }

    public function logout($slug)
    {
        $store = getStore($slug);
        if (empty($store)) {
            return redirect()->back()->with('error', __('Store not available'));
        }
        // P1-SEC-01 item A. `regenerate(true)`, NOT `invalidate()`, and only when this cookie
        // really held a shopper session.
        //
        // WHAT WAS WRONG: `SessionGuard::logout()` removes `login_customers_*` and nothing else --
        // no `migrate()`, no `regenerateToken()`. Measured on `DatabaseSessionHandler`, which is
        // the production driver (`config/session.php:21`, `.env.example:29`): after a logout the
        // OLD `sessions` ROW SURVIVED and still carried
        // `request_data = {"email": ..., "address": ...}` -- the whole checkout POST body, since
        // `PaymentService:653` stores `$request->except('attachment','payment_receipt')`. The
        // cookie the browser still holds kept addressing it, and the CSRF token was not rotated.
        // It is NOT an authentication bypass: the login key really is removed.
        //
        // AND THIS IS NOT DATA MINIMISATION. `regenerate(true)` is `migrate(true)` plus
        // `regenerateToken()`: it destroys the old record and CARRIES THE DATA ACROSS to the new
        // id. `request_data` moves, it is not deleted. What changes is that the cookie the browser
        // still holds no longer addresses anything and the token it was paired with is dead.
        // Reducing what the session carries is a separate item.
        //
        // WHY NOT `invalidate()`, which is what the acceptance criterion asked for and what the
        // web guard does. `config/session.php:130` derives ONE static cookie name from APP_NAME
        // with no per-store override and `:146` sets the path to `/`, so a single cookie can hold
        // `login_web_*` and `login_customers_*` at once. MEASURED: `invalidate()` here DESTROYS
        // the merchant's admin session.
        //
        // THE REACHABLE SURFACE IS THIS ROUTE, NOT THE BUTTON -- a correction to an earlier draft
        // of this comment, which said a merchant previewing their storefront "is exactly the
        // person this logout button is rendered to". The form at
        // `front_end/common/account-tab.blade.php:75` sits inside an `@if` at `:73` requiring
        // `auth('customers')->user()`, so a merchant not also signed in as a customer never sees
        // it. What matters is that this route carries no auth middleware (gathered: `["web",
        // ActiveTheme, "themelanguage"]`), so a guest or a merchant holding only a `web` session
        // reaches it directly and, with `invalidate()` in place, wipes the admin key.
        // Symmetry with the web guard is the wrong goal when the two guards share a cookie.
        //
        // ACCEPTED COST of the token rotation, disclosed rather than discovered later: rotating
        // `_token` kills the CSRF token in every page the shared cookie's owner has ALREADY
        // rendered, so an admin form left open in another tab answers 419 and needs a reload.
        // `invalidate()` does the same and takes the session with it.
        //
        // WHY GATED -- AND THE BASKET HALF OF THIS REASON NO LONGER HOLDS (P4-F004, 2026-11-22).
        // It used to read: a GUEST cart row is keyed to `session()->getId()` and the add path
        // rewrites the `cart` cookie to the current id, so rotating the id for a caller who never
        // had a shopper session orphans that caller's basket -- measured through
        // `POST {slug}/product_cart`: one row became two. That was true of the WRITER, and the
        // writer is where it has now been fixed: `CartController::product_cartlist` takes the
        // identifier from the `cart` cookie (`App\Support\Commerce\GuestBasketIdentity`) and no
        // longer renames the basket, so rotating a guest's session id orphans nothing.
        //
        // THE GATE STAYS, on its OTHER and independent justification, set out above: this route
        // carries no auth middleware and the two guards share one cookie, so rotating for a caller
        // who never held a shopper session wipes a `web` session -- an admin's -- that nobody
        // asked to end. A logged-in shopper has nothing to lose either way, because their row
        // carries `cookie_session_id = NULL`.
        //
        // The test is on the SESSION KEY, not `Auth::guard('customers')->check()`: no provider
        // lookup, and immune to `SessionGuard`'s `$loggedOut` memoisation, which made a
        // check()-gated probe report "never rotates" when it in fact always rotated.
        $session = request()->session();
        $hadCustomerSession = $session->has(Auth::guard('customers')->getName());

        Auth::guard('customers')->logout();

        /*
         * SEC-SESS PART A, SECOND MECHANISM -- DEFENCE IN DEPTH, AND HONESTLY LABELLED.
         *
         * It sits outside the `$hadCustomerSession` gate so that a holder who verified an OTP
         * without ever signing in also loses the authorisation. An earlier draft called that the
         * point of it; review established the sharper truth: the logout FORM is inside an
         * `auth('customers')` check (`front_end/common/account-tab.blade.php`), so where this
         * route is actually clickable the holder DID have a shopper session -- and the gated
         * `regenerate(true)` below already breaks the binding there. This mechanism is therefore
         * redundant exactly where it is reachable and reachable only by direct POST where it is
         * not redundant. Kept because it is one cheap line and correct, not because it covers the
         * OTP visitor.
         *
         * `forget()` rather than `invalidate()`/`flush()`: this one cookie also carries a
         * merchant's `web` session and lab404's impersonation keys, and clearing it wholesale is
         * a measured regression this file's own test forbids by method text.
         */
        $session->forget([
            'password_otp_verified',
            'password_otp_verified_customer_id',
            'password_otp_verified_store_id',
            'password_otp_verified_session_id',
        ]);

        if ($hadCustomerSession) {
            $session->regenerate(true);
        }

        return redirect()->route('landing_page', $slug);
    }

    public function register($slug, $ref = null)
    {
        $store = getStore($slug);
        // PHASE 03 M0 (independent review). `{slug}/register` is a public storefront GET of exactly
        // the same shape as showLoginForm/forgotPasswordForm/resetPasswordForm, and was missed in
        // the first pass because it did not appear in the route sweep's page-route filter. Measured:
        // 302 to the MERCHANT login for an unknown slug, 200 for a real one.
        if (empty($store)) {
            abort(404);
        }
        
        $topNavItems = [];

        if($ref == '')
        {
            $ref = 0;
        }
        /*
         * `MKT-005` -- THE INBOUND REFERRAL CODE IS RESOLVED AGAINST THIS STORE, AND THE READ IT
         * REPLACES WAS CROSS-TENANT AND ITS GUARD COULD NEVER FIRE.
         *
         * It was `Customer::where('affiliate_code', '=', $ref)->first()` followed by
         * `if (isset($refCode) && $refCode->affiliate_code != $ref)` -- a branch that is
         * unreachable by construction, since the query matched on exactly that equality. And the
         * query had NO store predicate: `Customer` is in `config/tenancy.php`'s `scoped_models`,
         * which is why this looked safe, but `StoreScope::resolveTenant()` reads the default `web`
         * guard and a storefront request has nobody in it, so the scope resolves no tenant and
         * `null_tenant => 'open'` adds no predicate at all. Another merchant's shopper's six-digit
         * code therefore passed here and was stored as this shopper's referrer, permanently, where
         * it can never pay -- the grant-time predicate correctly states the store. Recorded as a
         * residual in `ReferralRewards`'s docblock; this is the fix.
         *
         * AN UNRESOLVABLE CODE IS DROPPED RATHER THAN REDIRECTING. The old branch's intent was a
         * redirect to the plain registration page, which loses the shopper's place for a reason
         * they cannot see. Dropping the code shows the same page with no referral attached, which
         * is the truthful outcome and is what the storefront already does for a visitor who arrives
         * with no code at all.
         *
         * THE MODULE GATE IS GONE FROM THIS READ, deliberately. `module_is_active()` depends on the
         * store owner's PLAN, so with it the page could not even tell whether a code was real; the
         * programme's own availability is `ReferralProgramme::enabledFor()`, which asks about the
         * substrate and the merchant's rule, and `attributionFor()` answers 0 when either is absent.
         */
        $ref = \App\Support\Referrals\ReferralProgramme::attributionFor((int) $store->id, $ref);

        return view('front_end.Auth.register', compact('store', 'ref'));
    }

    protected function registerData($storeSlug, Request $request)
    {
        $store = getStore($storeSlug);
        $storeId = $store->id;
        if (empty($store)) {
            return redirect()->back()->with('error', __('Store not available'));
        }
        $validate = \Validator::make(
            $request->all(),
            [
                'first_name' => [
                    'required',
                    'string',
                    'max:255',
                ],
                'email' => [
                    'required',
                    'string',
                    'email',
                    'max:255',
                    function ($attribute, $value, $fail) use ($storeId) {
                        $customerExists = \DB::table('customers')
                            ->where('email', $value)
                            ->where('store_id', $storeId)
                            ->exists();

                        if ($customerExists) {
                            $fail(__("This Email already exist, please login."));
                        }
                    },
                ],
                'password' => [
                    'required',
                    'string',
                    'min:8',
                    'confirmed',
                ],
            ]
        );
        if ($validate->fails()) {
            $messages = $validate->getMessageBag();
            return redirect()->back()->with('error', $messages->first());
        }
        if (module_is_active('ProductAffiliate')) {
            do {
                $code = rand(100000, 999999);
            } while (Customer::where('affiliate_code', $code)->exists());
        }
        $customer = new Customer();
        $customer->first_name = $request->first_name;
        $customer->last_name = $request->last_name;
        $customer->email = $request->email;
        $customer->mobile = $request->mobile;
        $customer->password = Hash::make($request->password);
        $customer->type = 'customer';
        $customer->profile_image = 'avatar.png';
        if (module_is_active('ProductAffiliate')) {
            $customer->affiliate_code = $code;
        }

        /*
         * `MKT-005` -- ATTRIBUTION IS RESOLVED, NOT STORED AS TYPED.
         *
         * This was `$customer->used_affiliate_code = $request->ref_code ?? ''` -- request input
         * written straight into an `integer` column, with no store predicate anywhere and no check
         * that the code names anybody. Two consequences, both recorded as residuals before this
         * change and both now closed: a code from another tenant was stored as this shopper's
         * referrer where it could never pay, and the empty string survived only because
         * `config('database.connections.mysql.strict')` is false -- in strict mode every
         * referral-less registration would be error 1366. `attributionFor()` returns an int and
         * resolves the code against THIS store.
         *
         * OUTSIDE THE MODULE GATE, so a shopper's referrer is recorded even where the issuing of
         * codes is not. The attribution is only ever payable through
         * `ReferralRewards::grantFor()`, which has its own substrate and rule checks, so recording
         * it costs nothing and losing it costs the referral.
         */
        $customer->used_affiliate_code = \App\Support\Referrals\ReferralProgramme::attributionFor(
            (int) $store->id,
            $request->input('ref_code')
        );
        $customer->regiester_date = date('Y-m-d');
        $customer->last_active = date('Y-m-d');
        $customer->store_id = $store->id;
        $customer->save();

        if($request->subscribe == 'on')
        {
            try{
                $newsletters=new Newsletter();
                $newsletters->customer_id=$customer->id;
                $newsletters->email = $request->email;
                $newsletters->store_id = $store->id;
                $newsletters->save();
            }
            catch(\Exception $e)
            {
                /*
                 * P1-SEC-22 (b). This was `__($e)`, which resolves to `Translator::get(string $key, ...)`
                 * and so raises a TypeError on a Throwable -- the registration crashed with a 500 instead
                 * of flashing anything, and a shopper whose newsletter row failed to insert lost the
                 * account they had just created. The reason goes to the log; the shopper gets a message.
                 */
                \Log::warning('Newsletter subscription failed during customer registration', [
                    'store_id' => $store->id,
                    'error' => $e->getMessage(),
                ]);

                return redirect()->back()->with('error', __('Something went wrong. Please try again.'));
            }
        }

        $slug = $storeSlug;
        $email = $request->email;
        $password = $request->password;
        $store_id = $store->id;
        event(new CreateCustomer($customer));

        if (Auth::guard('customers')->attempt($request->only(['email' => $email, 'password' => $password, 'store_id' => $store_id]), $request->filled('remember'))) {
            $cart = session()->get($store->slug);
            return redirect()->route('customer.login',$slug);
        }

        return redirect()->route('customer.login',$slug);
    }

    public function forgotPasswordForm($slug)
    {
        $store = getStore($slug);
        // PHASE 03 M0 -- an unknown store slug on a PUBLIC storefront form is a not-found, not a
        // bounce. This was `redirect()->back()->with('error', ...)`, which with no `Referer` lands
        // the visitor on the MERCHANT login page at `/login` -- a different application, on a
        // different guard, for a different kind of user.
        //
        // This is strictly fail-closed: it refuses EARLIER and HARDER than before, grants nothing,
        // and the `customers` guard, the session and `Utility::CustomerAuthCheck()` below are
        // untouched. The already-signed-in redirect to `landing_page` still runs for a real store.
        if (empty($store)) {
            abort(404);
        }
       
     
        if (Utility::CustomerAuthCheck($slug) == true) {
            return redirect()->route('landing_page', $slug);
        } else {
            return view('front_end.Auth.forgot-password', compact('store', 'slug'));
        }
    }

    public function forgotPassword(Request $request, $storeSlug)
    {
        try {
            $request->validate([
                'email' => ['required', 'email'],
            ]);

            $store = getStore($storeSlug);
            $settings = Utility::Setting($store->id);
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

            $customer = Customer::where('email', $request->email)->where('store_id', $store->id)->first();

            if (!$customer) {
                return redirect()->back()->withErrors(['email' => __('No account found with that email address.')]);
            }
            $customer->storeSlug = $storeSlug; // Set the storeSlug property
            $broker = Password::broker('customers');

            // STORE-SCOPED RESOLUTION. The existence check above is scoped to this store, but the
            // broker then resolved the account from the e-mail ALONE: Laravel's
            // EloquentUserProvider::retrieveByCredentials ANDs every credential key except the
            // password ones into the query, so ['email' => ...] matched across every tenant and
            // ->first() returned the LOWEST-ID customer holding that address.
            //
            // Measured before the fix: with the same address registered in store A (id 1) and
            // store B (id 2), a reset requested through STORE B's storefront minted the token for
            // the STORE A customer, and the subsequent reset wrote store A's password. Customer
            // registration only rejects a duplicate address within one store and never consults
            // other stores (:728-737), so two such rows are ordinary rather than contrived.
            //
            // That mattered beyond correctness: this handler mails through PER-STORE SMTP that the
            // merchant sets themselves (:826-837), so a merchant could register a customer in
            // their own store carrying another store's customer's address, request a reset, read
            // the token off their own relay and take over that other tenant's customer.
            //
            // Passing store_id makes the broker resolve the customer this storefront's request is
            // actually about. The reset side does the same.
            $response = $broker->sendResetLink(
                ['email' => $request->email, 'store_id' => $store->id],
                function ($user, $token) use ($customer) {
                    $customer->sendPasswordResetNotification($token);
                }
            );

            if ($response == Password::RESET_LINK_SENT) {
                return redirect()->back()->with(['success' => __('A password reset link has been sent to your email address.')]);
            } else {
                return redirect()->back()->with(['error' => __('Unable to send password reset link. Please try again.')]);
            }
        } catch (\Exception $e) {
            return redirect()->back()->with(['error' => __('Unable to send password reset link. Please try again.')]);
        }
    }

    public function resetPasswordForm($slug)
    {
        $store = getStore($slug);
        // PHASE 03 M0 -- an unknown store slug on a PUBLIC storefront form is a not-found, not a
        // bounce. This was `redirect()->back()->with('error', ...)`, which with no `Referer` lands
        // the visitor on the MERCHANT login page at `/login` -- a different application, on a
        // different guard, for a different kind of user.
        //
        // This is strictly fail-closed: it refuses EARLIER and HARDER than before, grants nothing,
        // and the `customers` guard, the session and `Utility::CustomerAuthCheck()` below are
        // untouched. The already-signed-in redirect to `landing_page` still runs for a real store.
        if (empty($store)) {
            abort(404);
        }
       
        
        if (Utility::CustomerAuthCheck($slug) == true) {
            return redirect()->route('landing_page', $slug);
        } else {
            return view('front_end.Auth.reset-password', compact('store', 'slug'));
        }
    }

    public function resetPassword(Request $request, $storeSlug)
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $store = getStore($storeSlug);
        // Check if the user with the provided email exists in the customers table
        $customer = Customer::where('email', $request->email)->where('store_id', $store->id)->first();

        if (!$customer) {
            // User not found, handle the error accordingly (e.g., show an error message)
            return back()->withInput($request->only('email'))
                ->withErrors(['email' => __('passwords.user')]);
        }

        // Here we will attempt to reset the user's password. If it is successful we
        // will update the password on an actual user model and persist it to the
        // database. Otherwise we will parse the error and return the response.
        // Scoped for the same reason as the mint side above -- without store_id the broker resolves
        // the address across every tenant and resets the lowest-id customer holding it, which may
        // not be the account this storefront's link was issued for.
        $status = Password::broker('customers')->reset(
            $request->only('email', 'password', 'password_confirmation', 'token')
                + ['store_id' => $store->id],
            function ($user) use ($request) {
                $user->forceFill([
                    'password' => Hash::make($request->password),
                    'remember_token' => Str::random(60),
                ])->save();

                // The API sessions too -- same reason as the OTP path above. A link-based reset
                // that leaves a never-expiring Sanctum token alive has not recovered the account
                // from whoever was using it.
                $user->tokens()->delete();

                event(new PasswordReset($user));
            }
        );

        // If the password was successfully reset, we will redirect the user back to
        // the application's home authenticated view. If there is an error we can
        // redirect them back to where they came from with their error message.
        return $status == Password::PASSWORD_RESET
            ? redirect()->route('customer.login', $storeSlug)->with('status', __($status))
            : back()->withInput($request->only('email'))
            ->withErrors(['email' => __($status)]);
    }
}