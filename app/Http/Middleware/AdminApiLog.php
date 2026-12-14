<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use App\Http\Middleware\Concerns\RedactsApiLogFields;

class AdminApiLog
{
    /**
     * THE SAME LEAK AS APILog, ON THE HIGHER-PRIVILEGE SURFACE, and it survived the
     * password-recovery emergency because only the storefront logger was looked at.
     *
     * terminate() logged `$request` -- the whole object, which stringifies to the complete HTTP
     * request including the Authorization header and the body -- and `$response` verbatim, to the
     * `API_log` channel (daily, 15-day retention). This middleware guards some 200 route
     * declarations in routes/api.php, among them `adminlogin`, `updatepassword` and
     * `deliveryboysReset-password/{id}`. So administrator passwords, delivery-driver passwords and
     * admin bearer tokens were written to disk in plaintext and kept for a fortnight. (Those three
     * routes were cited by LINE here and all three citations had rotted -- by 87, 221 and 242
     * lines. A name cannot rot and a grep finds it.)
     *
     * Found by the independent review of the password-recovery fix, under its brief to check
     * "relevant API request logging for exposure of OTPs, passwords or reset credentials".
     *
     * AND THE SECOND FINDING ON THE SAME SURFACE, §3.23: the body that remained after the
     * credential keys were taken out still carried the response's free text -- up to 25
     * `customer_segments.name` values on one segment page, and the pick-list wave's SKU names and
     * order references. The owner's ruling is "safe, bounded, allowlisted API logging without
     * sensitive response bodies", and the whole of it lives in the trait: the key ALLOWLIST, the
     * size bound and the visible truncation. What stays here is the emission, which is deliberately
     * not conditional on anything.
     */
    use RedactsApiLogFields;

    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\Http\RedirectResponse)  $next
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }

    public function terminate($request, $response)
    {
        // The Authorization header is not part of $request->all(), and logging the Request object
        // included it. Only the summarised INPUT is logged, never the raw object -- and `url()`,
        // not `fullUrl()`, because a query string carries the caller's own search terms.
        //
        // ALLOWLISTED ON BOTH LEGS. §3.23 was filed against the response body, but the same
        // material travels on the REQUEST of every create and update door on this surface -- a
        // product name, a segment name, a customer's address -- so narrowing one leg only would
        // leave the finding open on the other. See `RedactsApiLogFields::logSafeFields()`.
        $input = $this->logSafeFields($request->all());
        $body = $this->scrubbedResponseBody($response);

        Log::channel('API_log')->info(' *********************************** API START *********************************** ');
        Log::channel('API_log')->info('API URL');
        Log::channel('API_log')->info($request->url());
        Log::channel('API_log')->info('request');
        Log::channel('API_log')->info($this->boundedLogJson([
            'method' => $request->method(),
            // WHO, which this log never recorded before: narrowing the content is not a licence to
            // make the record useless, and attribution is the first question of an incident.
            'principal' => $this->principalForLog(),
            'input' => $input,
        ]));
        Log::channel('API_log')->info(PHP_EOL);
        Log::channel('API_log')->info('response');
        Log::channel('API_log')->info($this->boundedLogJson([
            // `http_status`, because the envelope inside `body` has a `status` of its own and the
            // two are different facts -- one of them is the transport, the other the outcome.
            'http_status' => is_object($response) && method_exists($response, 'getStatusCode') ? $response->getStatusCode() : null,
            'duration_ms' => $this->durationMsForLog($request),
            'body' => $body,
        ]));
        Log::channel('API_log')->info(' *********************************** API END *********************************** ');
    }
}
