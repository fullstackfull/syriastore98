<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use App\Http\Middleware\Concerns\RedactsApiLogFields;

class APILog
{
    /**
     * The redaction lives in the trait so AdminApiLog -- 128 routes on the same log channel,
     * including adminlogin -- cannot drift away from it again. See the trait for what leaked.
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
