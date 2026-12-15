<?php

namespace Tests\Support\Commerce;

use App\Models\Senangpay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * `P04-PAY-03` — ONE HOME FOR THE SENANGPAY RETURN FIXTURE, AND ONE CALL TO THE REAL FORMULA.
 * =================================================================================================
 *
 * Two suites need a storefront SenangPay return that the handler will accept:
 * `GatewayReturnStoreAuthorityTest`, which is about the check itself, and
 * `ProviderCaptureReferencePersistedTest`, which is about the reference carried on the accepted
 * path and whose accepted case STOPPED PASSING the moment the check landed — which is the honest
 * signal that the change alters which payments are accepted, arriving in a test rather than in a
 * production incident.
 *
 * WHY A TRAIT AND NOT A COPY IN EACH. The fixture is a settings bag and a cache flush, which would
 * be harmless to duplicate; `returnHash()` is not. It must invoke the PRODUCTION formula, never
 * restate it, because `Senangpay::generateReturnHash()` appends a literal `&hash=[HASH]` to the
 * signed string and that constant has never been confirmed against a real SenangPay payment. A test
 * that spelled the formula out would assert the constant it was copied from and pass while the
 * product refused every real return; two such copies would also be a second thing to keep in step,
 * which is this project's recorded duplicated-decision hazard.
 */
trait SignsSenangpayReturns
{
    /**
     * The platform's SenangPay settings — which is WHOSE secret signs a storefront payment.
     *
     * NOT THE STORE'S, AND THAT IS MEASURED. `PaymentService::processSenagePay()` calls
     * `setSendPaymentDetails($request, $name, $orderID, $price)` with no `$user_id`, so the
     * storefront rail signs with `payment_setting(null)`, and both arms of that method resolve
     * `senang_pay_secret_key` from `getSuperAdminAllSetting()`.
     *
     * @return string the secret a storefront return must be signed with
     */
    protected function configurePlatformSenangpay(): string
    {
        $admin = $this->makePlatformAdmin();
        $secret = 'sp-secret-' . uniqid();

        foreach ([
            'senang_pay_merchant_id' => 'sp-merchant',
            'senang_pay_secret_key' => $secret,
            'Senangpay_mode' => 'sandbox',
            'CURRENCY_NAME' => 'USD',
            'defult_currancy' => 'USD',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name,
                'value' => $value,
                'created_by' => $admin->id,
                'store_id' => $admin->current_store,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        /*
         * A raw write leaves every Eloquent read -- `getSuperAdminAllSetting()` included -- serving
         * the pre-write rows for the rest of the test, and `super_admin_details` is its own
         * `Cache::remember`. Both are measured hazards in this project; both are cleared.
         */
        (new \App\Models\Setting())->flushCache();
        Cache::forget('super_admin_details');
        Cache::forget('admin_details');

        return $secret;
    }

    /** The production formula, invoked rather than restated. */
    protected function senangpayReturnHash(Request $request): string
    {
        $senangPay = new Senangpay();
        $senangPay->payment_setting(null);

        $method = new \ReflectionMethod(Senangpay::class, 'generateReturnHash');
        $method->setAccessible(true);

        return (string) $method->invoke($senangPay, $request);
    }
}
