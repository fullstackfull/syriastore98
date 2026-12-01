<?php

namespace App\Services;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

/**
 * P1-SEC-22 (b). The answer to a payment that could not be started.
 *
 * Seven gateway handlers ended by flashing the caught exception variable itself into the session error -- the exception OBJECT. The layouts print the session error unescaped,
 * so the shopper was shown the exception's string form (message plus stack trace, with call arguments when `zend.exception_ignore_args` is off:
 * the SEC-17 reviewer printed fifteen characters of a gateway key that way), and the object was serialised into the session row. Midtrans was the
 * worst: `Config::$isProduction = false` is hard-coded, so every production-key merchant took that path on every checkout.
 *
 * A shopper gets a fixed sentence; the operator gets the class and the message in the log (never the trace and never the arguments).
 *
 * AND SINCE OPS-001 / `GAP-368`, THE PLATFORM GETS A ROW. This method is the single answer to a payment that could not be started —
 * EIGHT call sites across five classes (asserted, not counted by hand) — which is why the integration-failure record is written HERE and nowhere else: `GAP-368`
 * deferred the work on the stated ground that it meant editing five payment controllers' return points, and the funnel this class
 * already is makes that premise false. The record carries the gateway, the exception CLASS, the rail and the time; it carries no
 * message, because a provider's message is provider payload and these rows are rendered on a cross-tenant operator screen (the
 * P1-SEC-17 reviewer printed fifteen characters of a gateway key out of one such message). The write cannot throw and cannot change
 * this method's answer: `PlatformIntegrationFailureLog::record()` catches everything, including its own table check, because the
 * migration is approved for development only and every production deployment today is the table-absent case.
 */
final class PaymentFailure
{
    public static function redirectBack(\Throwable $e, string $gateway): RedirectResponse
    {
        PlatformIntegrationFailureLog::record($gateway, $e);

        Log::warning('Payment could not be started', [
            'gateway' => $gateway,
            'exception' => get_class($e),
            'message' => substr($e->getMessage(), 0, 300),
        ]);

        return redirect()->back()->with('error', __('The payment could not be started. Please try again or choose another payment method.'));
    }
}
