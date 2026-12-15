<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * ONE SHOPIFY ADMIN API READ, WITH THE REDIRECT CLOSED.  P1-SEC-06 acceptance 3.
 * =================================================================================================
 *
 * WHAT THIS ROW'S FIRST PASS CLOSED, AND WHAT IT LEFT OPEN. `ImportStoreUrl::shopifyLabel()` made the
 * stored shop name a bare DNS label, so `169.254.169.254#` can no longer be stored and reached -- a
 * `#`, `/` or `?` used to end the host and comment the `.myshopify.com` suffix out of it. That closed
 * the FIRST hop. It did not close the SECOND: all thirteen call sites set
 *
 *     CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 10, CURLOPT_TIMEOUT => 0
 *
 * with no CURLOPT_REDIR_PROTOCOLS, so a response from a perfectly valid `*.myshopify.com` host could
 * still walk the platform's own server to `169.254.169.254` across up to ten hops, with no deadline.
 * `CURLOPT_REDIR_PROTOCOLS` does not help -- https to a private address is still https.
 *
 * AND THE REDIRECT CARRIES THE TOKEN. libcurl forwards `CURLOPT_HTTPHEADER` on a followed redirect, so
 * every one of those hops was sent `X-Shopify-Access-Token: <the merchant's token>`. A redirect to an
 * attacker-controlled host was therefore a credential leak as well as an SSRF, which is why refusing
 * the redirect is worth more here than re-validating each hop would be.
 *
 * WHY REFUSE RATHER THAN FOLLOW-AND-RE-CHECK. `SafeRemoteFetch::send()` follows redirects itself,
 * validating every hop, and that is the right design for fetching a merchant's IMAGE from an address
 * the merchant chose. It is the wrong design here: this is a JSON API on a FIXED host under a fixed
 * suffix, and the Shopify Admin API does not answer an API call with a redirect. A 3xx from it means
 * the stored shop name is stale or something is in the path -- an error worth surfacing, not a hop
 * worth taking. So FOLLOWLOCATION is off, MAXREDIRS is 0, and a 3xx is reported as a failure.
 *
 * SEVERITY, which this row corrected twice and is worth keeping straight: the exposure is NOT
 * cross-tenant. `shopify_store_url` is already in `SettingsRestrictedWriteTest`'s restricted-name
 * list, so writing it needs `Manage Setting` in the caller's own store. The request is made by the
 * PLATFORM'S server, so a breakout reaches the PLATFORM's cloud IAM credentials -- merchant versus
 * platform, regardless of tenancy.
 *
 * THE RETURN SHAPE IS THE CALL SITES' EXISTING ONE. Twelve of the thirteen handlers already read
 *
 *     $response = curl_exec($curl);
 *     if ($response == false) { return redirect()->back()->with('error', 'Something went wrong.'); }
 *
 * so this returns the raw body or `false` and no handler needs new control flow -- the same reasoning
 * that made `ImportStoreUrl` a one-line change at each read site. The thirteenth is
 * `ShopifyCouponController::show`, which never tests `$response` at all: it tests
 * `isset($customer['errors'])` against an UNDEFINED variable, and `json_decode(false, true)` is null, so
 * its `!empty($coupons)` test is false and the handler answers "Coupon Not Found." with no write and no
 * 500. Safe -- but it is twelve, not thirteen, corrected after a review caught the overclaim, because a
 * census that says "every one" and means "all but one" is how the next reader is misled.
 */
final class ShopifyAdminApi
{
    /** The whole request, not one hop: these calls had CURLOPT_TIMEOUT => 0, i.e. no deadline at all. */
    private const TIMEOUT = 20;

    private const CONNECT_TIMEOUT = 5;

    /**
     * The address this service will dial, or null when the stored shop name is not a usable DNS label.
     *
     * PUBLIC AND SEPARATE so it can be asserted on directly. The host is assembled HERE, from the
     * validated label plus the fixed suffix, and the caller's `$path` is appended AFTER a `/` with its own
     * leading slashes stripped -- so no path value can move the host. That matters because the path at
     * several call sites interpolates request-derived values (`?ids=$id`, `&page_info=$page_info`), and
     * because the address is then judged and PINNED by SafeRemoteFetch: the pin is only as good as the
     * guarantee that the host it names is the host that will be dialled.
     */
    public static function urlFor(?string $shopName, string $path): ?string
    {
        $label = ImportStoreUrl::shopifyLabel($shopName);

        if ($label === '') {
            return null;
        }

        /*
         * Control characters stripped, matching what `shopifyLabel()` does to the label and
         * `woocommerceBase()` to a whole URL. Several call sites interpolate request-derived values into
         * the path (`?ids=$id`, `&page_info=$page_info`) and Laravel raw-url-decodes route parameters, so
         * a CRLF can arrive here. Modern libcurl refuses a URL containing one, which would fail closed
         * through the existing `== false` branch -- but relying on the transport to reject what this layer
         * can remove is the weaker arrangement, and the sibling helpers already remove it.
         */
        $path = str_replace(["\0", "\r", "\n", "\t"], '', $path);

        return 'https://' . $label . '.myshopify.com/' . ltrim($path, '/');
    }

    /**
     * @param  string|null  $shopName  the stored `shopify_store_url` value, unvalidated
     * @param  string  $path  the API path, e.g. 'admin/api/2023-07/products.json?ids=1,2'
     * @param  string|null  $accessToken  the merchant's `shopify_access_token`
     * @return string|false the response body, or false -- the two shapes every call site already handles
     */
    public static function get(?string $shopName, string $path, ?string $accessToken)
    {
        $result = self::request($shopName, $path, $accessToken, false);

        return $result === false ? false : $result['raw'];
    }

    /**
     * The same request, for the ONE call site that needs the response HEADERS.
     *
     * `ShopifyProductController::fetchProducts()` is that site. Shopify's cursor pagination lives in the
     * `Link` header, so `request()` below passes `CURLOPT_HEADER => true` and reads `CURLINFO_HEADER_SIZE`
     * off the handle before closing it. The size is returned with the bytes rather than left to be asked
     * for afterwards, and the caller splits the two on it.
     *
     * @return array{raw: string, header_size: int}|false
     */
    public static function getWithHeaders(?string $shopName, string $path, ?string $accessToken)
    {
        return self::request($shopName, $path, $accessToken, true);
    }

    /**
     * AN OUTWARD WRITE -- `CHAN-001`..`CHAN-004` OBLIGATION 2, THE CLIENT CAPABILITY THAT WAS MISSING.
     *
     * §04-G's second bullet is «مزامنة ثنائية محكومة مع ملكية واضحة للبيانات» -- GOVERNED TWO-WAY
     * sync. `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `P04-CH-01` row measured the outbound half
     * as absent: *"`App\Services\ShopifyAdminApi` exposes `get()` and `getWithHeaders()` and sets
     * `CURLOPT_CUSTOMREQUEST => 'GET'`; there is no `post`/`put` to Shopify or WooCommerce anywhere
     * in their controllers. So nothing is pushed outward"*. That was correct, and the owner refused
     * the recommendation to leave the obligation out: *"A provider capability you cannot exercise
     * without credentials is a dependency to record; it is not permission to leave the code
     * unwritten."* This is that code.
     *
     * **NOTHING IN THE PRODUCT CALLS IT EXCEPT `ChannelOutboundSync`**, which refuses before it
     * dials unless the channel is registered, ready, the platform owns the field, the product is
     * published to that channel, and a stored Shopify token exists. Each refusal names its reason,
     * so the credential dependency is visible at the door rather than discovered in a stack trace.
     * `ChannelOutboundSyncTest::test_the_default_transport_is_the_real_shopify_client` pins that
     * this method is the one the door would use.
     *
     * **THE SAFETY POSTURE IS THE READ'S, UNCHANGED, BECAUSE IT IS LITERALLY THE SAME CODE PATH.**
     * {@see request()} below is shared: the address is judged by `SafeRemoteFetch::check()` before
     * the handle is built, the connection is pinned with `CURLOPT_RESOLVE` so a second DNS answer
     * cannot aim it, redirects are not followed (`FOLLOWLOCATION => false`, `MAXREDIRS => 0`), a 3xx
     * is reported as a failure, and the deadline is `self::TIMEOUT`. That matters MORE for a write
     * than for a read: a followed redirect forwards `X-Shopify-Access-Token` to the new host, and a
     * write would forward the merchant's catalogue with it.
     *
     * **WHAT IS DELIBERATELY NOT HERE.** No retry, no idempotency key and no queue. A retried write
     * to a third party's catalogue can duplicate a product, and deciding what to do with a half-sent
     * push is the owner's (`J291`). This method makes ONE attempt and reports what happened.
     *
     * @param  string  $method  'POST' or 'PUT'; anything else is refused before a byte leaves
     * @param  array<string, mixed>  $body  JSON-encoded as the request body
     * @return string|false the response body, or false -- the same two shapes {@see get()} answers
     */
    public static function write(?string $shopName, string $path, ?string $accessToken, string $method, array $body)
    {
        if (! in_array($method, ['POST', 'PUT'], true)) {
            Log::warning('a Shopify Admin API write used a method this client does not make', [
                'method' => $method,
            ]);

            return false;
        }

        $result = self::request($shopName, $path, $accessToken, false, $method, $body);

        return $result === false ? false : $result['raw'];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{raw: string, header_size: int}|false
     */
    private static function request(
        ?string $shopName,
        string $path,
        ?string $accessToken,
        bool $withHeaders,
        string $method = 'GET',
        array $body = []
    ) {
        $url = self::urlFor($shopName, $path);

        if ($url === null) {
            // The settings WRITE validates the syntax and gives the merchant a readable message; this is
            // the read side failing closed for a value stored before that validation existed.
            return false;
        }

        $label = ImportStoreUrl::shopifyLabel($shopName);

        try {
            $target = SafeRemoteFetch::check($url);
        } catch (\Throwable $e) {
            Log::warning('a Shopify Admin API address was refused before the request was made', [
                'shop' => $label,
                'reason' => $e->getMessage(),
            ]);

            return false;
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => SafeRemoteFetch::pinnedUrl($url, $target),
            // the connection is pinned to the address check() judged, so a second DNS answer cannot aim it
            CURLOPT_RESOLVE => [SafeRemoteFetch::resolveEntry($target)],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array_merge(
                ['X-Shopify-Access-Token: ' . (string) $accessToken],
                // Content-Type only on a write: a GET with a JSON content type is a request the
                // provider may answer differently, and the thirteen reads must not change.
                $method === 'GET' ? [] : ['Content-Type: application/json']
            ),
            CURLOPT_HEADER => $withHeaders,
            // Empty on a GET, so the read path is byte-identical to what it was.
            CURLOPT_POSTFIELDS => $method === 'GET' ? null : json_encode($body, JSON_UNESCAPED_UNICODE),
            // Parity with SafeRemoteFetch::requestOptions(), which caps a GET body. The peer is a host
            // check() has judged public under a fixed suffix, so a decompression bomb needs Shopify to
            // serve one -- but CURLOPT_ENCODING is '' above, and the cap costs nothing.
            CURLOPT_MAXFILESIZE => SafeRemoteFetch::MAX_BYTES,
        ]);

        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        curl_close($curl);

        if ($status >= 300 && $status < 400) {
            Log::warning('a Shopify Admin API call answered with a redirect, which was not followed', [
                'shop' => $label,
                'status' => $status,
            ]);

            return false;
        }

        return is_string($raw) ? ['raw' => $raw, 'header_size' => $withHeaders ? $headerSize : 0] : false;
    }
}
