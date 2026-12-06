<?php

namespace App\Support\Delivery;

use Illuminate\Support\Facades\Log;

/**
 * WHERE THE COURIER'S PARCEL API LIVES — ONE PLACE, NOT TWO LITERALS.
 * =================================================================================================
 *
 * `GAP-447`, found by `OutboundDestinationSafeSetTest`, the census that enumerates the SAFE set of
 * outbound destinations instead of hunting for a known-bad one. Two LIVE first-party calls had
 * `https://jingle-name-buddhism.ngrok-free.dev` written into them:
 *
 *   * `PaymentService::webhook()` POSTs `/api/parcel/create-with-security` — the customer's name,
 *     phone, address, governorate and the order's value — under the merchant's own bearer token;
 *   * `DeliverySyriaController::index()` GETs `/api/parcel/list-with-security` with that token.
 *
 * An `ngrok-free.dev` subdomain is a FREE tunnel name. It is ephemeral and re-registrable, so the
 * person who holds it next receives every parcel push and every merchant credential sent after that
 * moment. Nothing about either call site made that visible: a hardcoded `https://` literal is the
 * least conspicuous line in a 30-line HTTP builder, and the instrument that was supposed to catch a
 * third-party destination counted occurrences of the string `webhook.site`.
 *
 * WHAT THIS CLASS DOES AND DOES NOT DO. It gives the destination a single seam
 * (`config('delivery_syria.base_url')`, from `DELIVERY_SYRIA_BASE_URL`) and logs a warning naming
 * the tunnel every time the fallback is used. It does NOT silently repoint the calls: the courier's
 * real host appears in this repository (`https://deliverysyria.com/api/secret/state` and
 * `/api/secret/cheack`, in `AccountProfileController` and `SettingController`) but for a DIFFERENT
 * endpoint family, and the two parcel paths are known here only from the tunnel. Guessing a
 * provider's API base is exactly the class of invention this project forbids on a payment or
 * fulfilment path -- it would either break every merchant's parcel push on deploy or send the same
 * customer data to a host that does not serve those paths. The decision needs the courier to
 * confirm the base; `config/delivery_syria.php` says so and says what to set.
 *
 * SO THE WARNING IS THE PRODUCT OF THIS SLICE, not the repointing: today the destination is
 * invisible, and after it the platform tells its operator, in its own log, on every parcel push,
 * that customer data is going to a tunnel. That is a cost an operator can act on in one line of
 * `.env`.
 */
class DeliverySyriaEndpoint
{
    /**
     * THE FALLBACK IS THE TUNNEL, AND IT STAYS IN FIRST-PARTY CODE ON PURPOSE.
     *
     * Moving it into `config/` would have been tidier and would have made the defect INVISIBLE to
     * the census that found it, which only reads `app/`. A declared exception that nothing can
     * measure is the shape this repository has been bitten by eight times: a sentence recording a
     * defect, in place of the defect being observable. It is here, it is named in
     * `OutboundDestinationSafeSetTest::DECLARED_DESTINATIONS` as the one EXCEPTION entry, and that
     * test fails in BOTH directions -- when a new undeclared destination appears, and when this one
     * finally goes.
     */
    public const TUNNEL_FALLBACK = 'https://jingle-name-buddhism.ngrok-free.dev';

    /**
     * The absolute URL for one courier path.
     *
     * @param  string  $path  a path beginning with `/`, e.g. `/api/parcel/list-with-security`
     */
    public static function url(string $path): string
    {
        $configured = config('delivery_syria.base_url');
        $base = is_string($configured) ? trim($configured) : '';

        if ($base === '') {
            /*
             * ONE WARNING PER CALL, not one per process. A parcel push is a discrete disclosure of
             * one customer's address to a third party, so one line per disclosure is the honest
             * rate; a once-per-boot notice would under-report exactly the thing being reported.
             */
            Log::warning('Delivery Syria parcel request is going to the hardcoded tunnel', [
                'destination_host' => parse_url(self::TUNNEL_FALLBACK, PHP_URL_HOST),
                'path' => $path,
                'remedy' => 'set DELIVERY_SYRIA_BASE_URL to the courier\'s confirmed API base',
                'gap' => 'GAP-447',
            ]);

            return self::TUNNEL_FALLBACK . $path;
        }

        return rtrim($base, '/') . $path;
    }
}
