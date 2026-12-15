<?php

namespace App\Http\Middleware\Concerns;

use Illuminate\Support\Facades\Auth;

/**
 * WHAT MAY BE WRITTEN TO THE `API_log` CHANNEL, for the two API request loggers.
 *
 * WHY THIS IS SHARED AND NOT COPIED. `APILog` logged the whole Request object and the whole
 * response body on the storefront auth routes, so `storage/logs/api-*.log` held every submitted
 * password, every password-reset OTP and every Sanctum plainTextToken in plaintext. The channel is
 * `daily` with 15-day retention (`config/logging.php`, the `API_log` channel), so a reader of the
 * log could complete somebody's password reset, or simply reuse their bearer token, for up to a
 * fortnight after the fact. That was fixed in APILog during the password-recovery emergency.
 *
 * `AdminApiLog` -- some 200 route declarations in `routes/api.php`, writing to THE SAME CHANNEL --
 * was left with the original body. Among those routes: `adminlogin` (the operator and merchant
 * login), `updatepassword` (an administrator's own password change) and
 * `deliveryboysReset-password/{id}` (a driver's password, set by an admin). So the same leak
 * continued on the HIGHER-privilege surface: administrator passwords, driver passwords and admin
 * bearer tokens on disk in plaintext. Fixing one logger and not its twin is how that happened, so
 * the logic lives in one place and both use it. (The route citations here are NAMES, not line
 * numbers: the three line numbers this docblock used to carry were stale by 87, 221 and 242 lines
 * respectively when they were re-measured, and so was the `config/logging.php` one.)
 *
 * =================================================================================================
 * THE SECOND FINDING, §3.23 OF THE SECURITY EVIDENCE PACK: KEY-NAME DENIAL IS NOT ENOUGH.
 * =================================================================================================
 *
 * The credential predicate below answers "is this key a credential". `scrubbedResponseBody()` used
 * it over the ENTIRE decoded response body, with no size cap, and logged everything it did not
 * recognise. Measured consequence: a merchant listing their segments put up to 25
 * `customer_segments.name` values into the log, and the pick-list wave put its SKU names, variant
 * names and order references there. Internal segment names are exactly the examples
 * `App\Support\Segments\ProgrammeTier`'s own docblock gives of what must not be disclosed --
 * "Whales", "High refund rate", "Chase in January" -- and the owner's PRICE-006 ruling forbids
 * disclosing customer-segment definitions and internal commercial configuration.
 *
 * A DENYLIST CANNOT CLOSE THAT, and the reason is the one CLAUDE.md §3 records twice: a list of
 * dangerous spellings is always short by the one nobody thought of. `name`, `sku`, `reference`,
 * `variant_name`, `benefit`, `definition`, and every key a handler invents next quarter, are each
 * one more spelling. So the set is INVERTED here: a value reaches the log only when its key is on
 * the allowlist, and an unknown key is omitted BY DEFAULT.
 *
 * WHAT THE ALLOWLIST IS, AS A PRINCIPLE AND NOT AS A LIST. A key earns a place only if its value is
 * a MACHINE-GENERATED STRUCTURAL TOKEN -- a primary key, a pagination number, a count, an
 * enumerated outcome, or a timestamp. Nothing a human typed, nothing that identifies a person, a
 * product or a commercial arrangement, and nothing that could be a money amount. Two consequences
 * that are deliberate rather than oversights:
 *
 *   - `total` is NOT on the list, although a pagination block uses it as a row count, because an
 *     order payload uses the same spelling for a money amount. A collection's size is reported by
 *     the walker itself (`[+20 more of 25]`), so no key is needed for it.
 *   - per-handler flags (`backorder`, `is_dynamic`, `shown_to_shoppers`) are NOT on the list. The
 *     list stays generic so that it stays reviewable; such a field is logged as `[omitted:boolean]`,
 *     which still tells a responder the field travelled and what shape it had.
 *
 * THE DENIAL STAYS ON TOP OF THE ALLOWLIST. `shouldRedact()` runs first and wins, so a credential
 * key is masked `[REDACTED]` -- named in the log as a credential that was present -- rather than
 * silently omitted as an unknown key. The two predicates answer different questions and an allowlist
 * alone would get the right answer for the wrong reason.
 *
 * WHAT IS NOT NARROWED: THE EMISSION. `.github/SECURITY-DIFF-REVIEW.md` question 4 asks whether any
 * logging emission is removed, skipped or made conditional, and question 5 whether a failure becomes
 * silent. The record of every call still reaches the channel, and it now carries MORE of what an
 * incident response needs than it did before: route, method, HTTP status, the envelope's own status
 * and message (the error classification), the authenticated principal's guard and id, the duration,
 * and the size of every collection served. What left is the free-text payload.
 */
trait RedactsApiLogFields
{
    /**
     * Field names whose VALUES must never reach the log. Matched as a case-insensitive SUBSTRING
     * of the key, so `new_password_confirmation` and `customer_otp` are covered without being
     * listed.
     */
    private const REDACT = [
        'password', 'password_confirmation', 'current_password', 'new_password', 'old_password',
        'otp', 'password_otp', 'reset_token', 'token', 'plainTextToken', 'access_token',
        'api_key', 'secret', 'authorization',
    ];

    /**
     * Whole WORDS of a key that mark a credential, matched on its segments (`user_pass`, `cardNumber`, `x-api-key`, `Cookie`) and not as a
     * substring: `pin` would otherwise redact `shipping`, `key` would redact `monkey`. P1-SEC-16 -- the original list missed every
     * password written as `pass`/`pwd`, every `key`, card field, `cvv`, `pin`, one-time `code` and `cookie`, so they reached api-*.log
     * (15-day retention) in plaintext. `code` also redacts coupon and country codes from the log: the diagnostics lost are the cheaper side.
     */
    private const REDACT_WORDS = [
        'pass', 'passwd', 'pwd', 'key', 'card', 'cvv', 'cvc', 'pin', 'code', 'cookie', 'signature', 'session', 'csrf', 'xsrf', 'bearer',
    ];

    /**
     * Keys whose value is a NUMBER by contract: a row id, a page, a count. Logged only when the
     * value really is numeric -- an id field carrying a string is a human-readable REFERENCE
     * (`orders[].reference` is one, and the pick list's are exactly what §3.23 measured), so it is
     * omitted rather than logged under cover of an id's name.
     */
    private const LOGGABLE_NUMERIC = [
        // the rows a line of the log can be correlated to
        'id', 'ids', 'order_id', 'order_ids', 'product_id', 'variant_id', 'store_id', 'customer_id',
        'user_id', 'category_id', 'segment_id', 'plan_id', 'parent_id', 'shipment_id', 'hold_id',
        'wave_id', 'tier_id', 'delivery_boy_id',
        /* `INV-001`/`INV-003`, 2026-12-15: the warehouse WRITE doors. A warehouse id is a bounded
           non-sensitive integer exactly like `hold_id` and `wave_id` above, and the one door whose
           whole subject is WHICH warehouse would otherwise log a move with its quantity and its
           product and not its two ends -- a line that reads as complete and is not. */
        'warehouse_id', 'from_warehouse_id', 'to_warehouse_id',
        /* `INV-003`, 2026-12-15: the stocktake and adjustment doors. The same argument as the
           warehouse ids above, one step stronger because these doors MOVE a sellable total: a line
           recording that product 218's figure was written, without the figure, is a line that reads
           as complete and is not. All three are bounded non-sensitive integers; `shown` in
           particular is a figure the server itself published to the client one request earlier.

           **`reason` IS DELIBERATELY NOT HERE, AND IT IS THE ONE A READER WILL LOOK FOR.** It is an
           enumerated token on THIS door (`StockCorrections::ADJUSTMENT_EVENTS`, five values) and so
           would qualify for `LOGGABLE_TEXT` on its own merits -- but the key is not this door's
           alone. `reason` carries free merchant prose on four web handlers (a subscription
           cancellation, a support-access grant, a plan request, a finance note, the last capped at
           500 characters) and an exception's own `reason` on `Api\AuthController`, and the allowlist
           is keyed on the NAME, not on the handler. Allowlisting it here would start logging those.
           Nothing is lost: `stock_corrections` records the event for every write, which is the
           history a merchant and a support engineer actually read, and the log still carries the
           store, the product, the variant, the figures and the `outcome`. */
        'counted', 'shown', 'delta',
        // pagination
        'page', 'per_page', 'current_page', 'last_page',
        // result counts -- "keep result counts" is half of what the log is for
        'count', 'quantity', 'units', 'distinct', 'returned', 'refused', 'max_orders',
        'customers_count', 'rank', 'duration_ms',
    ];

    /**
     * Keys whose value is an enumerated token or the call's own classification. Any scalar is
     * logged, and a string is capped at `MAX_LOG_STRING`.
     *
     * `message` is the one free-text key here, and it is the error classification the log exists to
     * carry -- a handler's refusal constant, `__('Something was wrong.')`, a validator's complaint.
     * It is bounded for exactly that reason. A handler must not interpolate customer data into it.
     */
    private const LOGGABLE_TEXT = [
        'status', 'message', 'success', 'kind', 'type', 'locale', 'rtl', 'method', 'surface',
        'created_at', 'updated_at', 'timestamp',
        /* 2026-12-15. `outcome` -- the refusal reason the warehouse WRITE doors return beside their
           sentence, and an "enumerated outcome" in this list's own words above. It is added because
           OMITTING it was the worse of the two options, not merely a smaller good: the omission
           form carries the length (`[omitted:string(25)]`), so the refusals were already
           distinguishable from the log by how long their names are, while the reason itself was
           unreadable. The human sentence is already logged through `message`, so this discloses no
           string the line did not already carry. */
        'outcome',
    ];

    /** The most bytes one log LINE may carry, after the allowlist has already shrunk it. */
    private const MAX_LOG_BYTES = 4096;

    /** The most characters one allowlisted string value may carry. */
    private const MAX_LOG_STRING = 120;

    /** The most elements of a LIST that are described individually; the rest become a count. */
    private const MAX_LOG_ITEMS = 5;

    /** How deep the walk goes before it reports a shape instead of descending. */
    private const MAX_LOG_DEPTH = 6;

    /**
     * Above this, a JSON body is not decoded AT ALL. The cap has to bound the WORK and not only the
     * output: decoding a multi-megabyte body into PHP arrays and walking it, inside `terminate()`,
     * is itself the denial-of-service half of "no size cap".
     */
    private const MAX_SUMMARISABLE_BYTES = 262144;

    protected function shouldRedact(string $key): bool
    {
        $needle = strtolower($key);

        foreach (self::REDACT as $sensitive) {
            if (str_contains($needle, $sensitive)) {
                return true;
            }
        }

        // split BEFORE lower-casing so camelCase boundaries survive: cardNumber -> [card, number]
        $words = preg_split('/[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', $key, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($words as $word) {
            if (in_array(strtolower($word), self::REDACT_WORDS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `numeric`, `text` or null -- null meaning "this key is not on the allowlist", which is the
     * answer for every key nobody has thought of.
     */
    protected function loggableKind(string $key): ?string
    {
        if ($this->shouldRedact($key)) {
            return null;
        }

        $needle = strtolower($key);

        if (in_array($needle, self::LOGGABLE_NUMERIC, true)) {
            return 'numeric';
        }

        return in_array($needle, self::LOGGABLE_TEXT, true) ? 'text' : null;
    }

    /**
     * The credential-masking form of the shared predicate, kept because it is the contract
     * `Tests\Feature\Security\CredentialSinksTest` drives over 32 credential names, and because
     * `FlashedCredentialScrubber` answers the same question about `_old_input`. The log path no
     * longer narrows with this alone -- see `logSafeFields()`.
     *
     * @param  mixed  $value
     * @return mixed
     */
    protected function scrub($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        $clean = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && $this->shouldRedact($key)) {
                $clean[$key] = '[REDACTED]';
                continue;
            }

            $clean[$key] = is_array($item) ? $this->scrub($item) : $item;
        }

        return $clean;
    }

    /**
     * The payload with every value that is not on the allowlist replaced by its shape.
     *
     * THE KEY NAMES SURVIVE AND THE VALUES DO NOT. A responder needs to know that a field travelled
     * and what shape it had -- that is most of what a log is read for -- and a key name is the
     * handler's own vocabulary, not the merchant's data.
     *
     * RECURSION IS UNCONDITIONAL; ONLY LEAF SCALARS ARE GATED. `data`, `segments` and `skus` are not
     * on the allowlist and must still be descended into, or the log would lose the structure as
     * well as the content. A LIST's members have no key of their own, so they inherit the verdict of
     * the nearest named ancestor: that is what keeps `skus[].orders` -- a bare list of order
     * references under a non-allowlisted key -- out of the log.
     *
     * @param  mixed  $value
     * @param  string|null  $inherited  the verdict a list member inherits from its named ancestor
     * @return mixed
     */
    protected function logSafeFields($value, ?string $inherited = null, int $depth = 0)
    {
        if (is_array($value)) {
            if ($depth >= self::MAX_LOG_DEPTH) {
                return '[omitted:array(' . count($value) . ') depth]';
            }

            $total = count($value);
            $isList = array_is_list($value);
            $clean = [];
            $seen = 0;

            foreach ($value as $key => $item) {
                if ($isList && $seen >= self::MAX_LOG_ITEMS) {
                    // the SIZE is the diagnostic; the tail's contents are not
                    $clean[] = '[+' . ($total - $seen) . ' more of ' . $total . ']';

                    break;
                }

                $seen++;

                if (is_string($key) && $this->shouldRedact($key)) {
                    $clean[$key] = '[REDACTED]';

                    continue;
                }

                $clean[$key] = $this->logSafeFields(
                    $item,
                    is_string($key) ? $this->loggableKind($key) : $inherited,
                    $depth + 1
                );
            }

            return $clean;
        }

        // a null says nothing about anybody, and reads better than a marker
        if ($value === null) {
            return null;
        }

        if (is_object($value)) {
            // an UploadedFile reaches $request->all(); its path is not for the log
            return '[omitted:object(' . get_class($value) . ')]';
        }

        if (! is_scalar($value)) {
            return '[omitted:' . gettype($value) . ']';
        }

        if ($inherited === null) {
            return is_string($value)
                ? '[omitted:string(' . strlen($value) . ')]'
                : '[omitted:' . gettype($value) . ']';
        }

        if (is_string($value)) {
            if ($inherited === 'numeric' && ! ctype_digit($value)) {
                // an id field carrying a reference, not a key
                return '[omitted:string(' . strlen($value) . ')]';
            }

            return $this->boundedLogString($value);
        }

        return $value;
    }

    /** An allowlisted string value, cut to the cap with the remainder declared. */
    protected function boundedLogString(string $value): string
    {
        if (mb_strlen($value) <= self::MAX_LOG_STRING) {
            return $value;
        }

        // mb_substr, not substr: a byte-wise cut can split a UTF-8 character, and json_encode
        // answers FALSE on invalid UTF-8 -- which would lose the whole line rather than cap it.
        return mb_substr($value, 0, self::MAX_LOG_STRING) . '[+' . (mb_strlen($value) - self::MAX_LOG_STRING) . ' chars]';
    }

    /**
     * One log line, encoded and BOUNDED, with the truncation stated in the line itself rather than
     * left for a reader to infer from a body that stops mid-word.
     *
     * @param  mixed  $payload
     */
    protected function boundedLogJson($payload): string
    {
        $json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        if (! is_string($json)) {
            return '[LOG BOUND: payload could not be encoded]';
        }

        if (strlen($json) <= self::MAX_LOG_BYTES) {
            return $json;
        }

        return '[LOG BOUND: truncated to ' . self::MAX_LOG_BYTES . ' of ' . strlen($json) . ' bytes] '
            . substr($json, 0, self::MAX_LOG_BYTES);
    }

    /**
     * The response body, summarised through the allowlist -- or a shape-only marker when it is not
     * JSON, or too large to summarise at all.
     *
     * Returns an ARRAY where it used to return a pre-encoded string, so the caller nests it inside
     * its own line: an escaped JSON blob inside a JSON string is unreadable to the human this log
     * exists for, and only the caller can apply the byte bound to the whole line.
     *
     * @return array<array-key, mixed>|string|null
     */
    protected function scrubbedResponseBody($response)
    {
        if (! is_object($response) || ! method_exists($response, 'getContent')) {
            return null;
        }

        $content = (string) $response->getContent();
        $bytes = strlen($content);

        if ($bytes > self::MAX_SUMMARISABLE_BYTES) {
            return '[response not summarised, ' . $bytes . ' bytes]';
        }

        $decoded = json_decode($content, true);

        return is_array($decoded)
            ? $this->logSafeFields($decoded)
            : '[non-JSON response, ' . $bytes . ' bytes]';
    }

    /**
     * WHO MADE THE CALL, which the log did not record at all before and which is the first thing an
     * incident response asks. The guard and the row, never an email, a name or a token -- and
     * `hasUser()` rather than `user()`, so this resolves nobody and costs no query: a guard that did
     * not authenticate this request is skipped instead of being asked to try.
     *
     * Four guards, because `CustomAuth` logs a bearer token's owner into whichever one matches the
     * tokenable class and `auth()->user()` would answer for `web` alone.
     *
     * @return array{guard: string|null, principal: string}
     */
    protected function principalForLog(): array
    {
        foreach (array_keys((array) config('auth.guards', [])) as $name) {
            try {
                $guard = Auth::guard((string) $name);
            } catch (\Throwable $e) {
                continue;
            }

            if (! method_exists($guard, 'hasUser') || ! $guard->hasUser()) {
                continue;
            }

            $user = $guard->user();

            if ($user === null) {
                continue;
            }

            return [
                'guard' => (string) $name,
                'principal' => class_basename($user) . '#' . (is_object($user) && method_exists($user, 'getKey') ? (string) $user->getKey() : '?'),
            ];
        }

        return ['guard' => null, 'principal' => 'guest'];
    }

    /**
     * How long the request took, in milliseconds.
     *
     * Read from the REQUEST and not from an instance property: the HTTP kernel's terminate pass
     * resolves the middleware from the container a second time, so a `$start` written in `handle()` belongs to a
     * different object and would be lost. `REQUEST_TIME_FLOAT` is per-request; `LARAVEL_START` is
     * the fallback and in a test process it is the suite's start, which is why it is second.
     *
     * @param  mixed  $request
     */
    protected function durationMsForLog($request): ?int
    {
        $started = is_object($request) && method_exists($request, 'server')
            ? $request->server('REQUEST_TIME_FLOAT')
            : null;

        if (! is_numeric($started) && defined('LARAVEL_START')) {
            $started = LARAVEL_START;
        }

        if (! is_numeric($started)) {
            return null;
        }

        $elapsed = (int) round((microtime(true) - (float) $started) * 1000);

        return $elapsed >= 0 ? $elapsed : null;
    }
}
