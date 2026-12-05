<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    protected $table = 'audit_logs';

    protected $fillable = [
        'user_id',
        'store_id',
        'action',
        'subject_type',
        'subject_id',
        'old_values',
        'new_values',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
    ];

    /**
     * `IAM-004` — THE KEY INSIDE `new_values` THAT NAMES THE OPERATOR WHO WAS DRIVING.
     *
     * «سجل تدقيق مركزي واستجابة للحوادث.» *A central audit log and incident response.*
     *
     * THE GAP IT CLOSES WAS ALREADY WRITTEN DOWN HERE AND NEVER FIXED.
     * `App\Services\OperatorCatalogueWrite`'s docblock: *"That would be acceptable if
     * impersonation were attributable. It is not … a price edited while impersonating is
     * indistinguishable in the record from one the merchant made themselves."*
     *
     * `record()` resolves its actor from `auth('web')`, and `lab404`'s `ImpersonateManager::take()`
     * calls `quietLogin($to)` — so during an impersonated session that guard IS THE MERCHANT.
     * Every call site therefore filed an operator's action under the merchant's name. The trail did
     * not merely omit the operator, it positively asserted the merchant, which is the kind of
     * record that gets believed. `RecordImpersonation`'s start/end rows are a BRACKET, not an
     * attribution: on a shared table they interleave with every other actor's rows, so they cannot
     * say which writes between them were the operator's.
     *
     * WHY A JSON KEY AND NOT A COLUMN — measured, not chosen for convenience. `audit_logs` is a
     * GATE F table: its structure is a measurement of production in
     * `App\Support\Database\GateFProductionSchema`, `GateFSchemaGuard::differences()` reports an
     * EXTRA column as an incompatibility, and `assertCompatible()` throws on it. A new column would
     * redden `verify-gate-f-migrations-on-mysql.php`, which compares a freshly migrated database
     * against that measurement — so it is a GATE F decision, which is exactly what GATE F exists to
     * stop anybody taking in passing. Meanwhile `new_values` is a nullable JSON bag that already
     * carries non-diff context on this table (`ThemeVersionController` writes `theme` and `reason`
     * into it) and no surface renders it as a before/after diff.
     *
     * UNDERSCORE-PREFIXED so it cannot collide with a column name a caller is recording; one
     * constant, so the trail has a single spelling to query.
     *
     * CONSEQUENCE WORTH KNOWING: a marked row's `new_values` is non-null even when the action
     * recorded no values, so code that read "null new_values" as "nothing recorded" must ask about
     * the payload keys instead. `AuditTrailAttributesAnImpersonatedWriteTest` pins that case.
     */
    public const IMPERSONATED_BY = '_impersonated_by';

    public static function record(
        string $action,
        $subject = null,
        array $oldValues = [],
        array $newValues = [],
        mixed $actor = null
    ) {
        /*
         * BOTH HALVES NOW READ THE SAME ACTOR, AND IT CAN BE PASSED IN. Two changes, for two
         * different reasons.
         *
         * (a) `$actor`, OPTIONAL AND ADDITIVE -- every one of the 18 existing call sites passes at
         *     most four arguments and none of them changes. It exists because
         *     `App\Support\Audit\RecordImpersonation` CANNOT read the guard: lab404's
         *     `ImpersonateManager::take()` dispatches `TakeImpersonation` AFTER `quietLogin($to)`,
         *     so at listener time the session holds the IMPERSONATED MERCHANT and a row built from
         *     `auth()` would say the merchant impersonated themselves. The event carries the real
         *     impersonator; this parameter is how it gets here.
         *
         * (b) `user_id` NOW READS THE `web` GUARD EXPLICITLY. It was `auth()->id()` -- the DEFAULT
         *     guard -- while the store attribution beside it read `auth('web')` explicitly. CLAUDE.md
         *     records that `CustomAuth` can leave the default guard set to `customers` or
         *     `deliveryboy`, so on such a request the two disagreed and a CUSTOMER id could be
         *     written into a column that means a `users` row. LATENT rather than live, because every
         *     current call site is panel-only -- and now impossible rather than unlikely. A
         *     non-`User` principal writes `null`, which is the honest answer and fails safe.
         *
         * Only the STORE attribution moved in the previous change, and only because
         * `getCurrentStore()` fabricates one for the platform operator: it returns a hardcoded `1`
         * for `type === 'super admin'`, so every operator action was filed under store 1 whoever it
         * was taken against.
         *
         * `App\Support\Audit\AuditAttribution` has the full reasoning and the precedence order.
         * The short version: the SUBJECT's own `store_id` wins over the actor's session, an
         * operator with no store-bearing subject is `null` rather than 1, and a merchant keeps the
         * attribution they already had.
         *
         * The explicit `auth('web')` is CLAUDE.md's rule, not decoration: `auth()->user()` reads the
         * default guard, which `CustomAuth` can have set to `customers` or `deliveryboy`, and a
         * `Customer` is not a `User`.
         */
        $acting = $actor instanceof User ? $actor : auth('web')->user();

        /*
         * `IAM-004`. WAS AN OPERATOR DRIVING THIS SESSION? See {@see self::IMPERSONATED_BY} for
         * the measurement and for why the answer lives in `new_values`.
         *
         * WHEN IT IS SUPPRESSED is decided below, and the rule there is NOT the one this paragraph
         * first carried. It read "only when the actor came from the guard", which suppressed the
         * marker for every caller that passes `$actor` — including callers that had simply re-read
         * the same `web` guard. See the comment on the suppression itself for the two measured
         * sites that cost, and for why the test is now whether the named actor IS the impersonator.
         *
         * READ FROM THE SESSION, NOT FROM THE GUARD. `lab404` keeps the impersonator's id under
         * `config('laravel-impersonate.session_key')` (`impersonated_by`), which is the only place
         * the real actor survives `quietLogin()`. Read through the config rather than the literal,
         * so a project that retunes that key does not silently stop attributing; the literal is
         * still the documented default and `StoreController`'s leave path reads the same value.
         *
         * CAST TO `int` AND REFUSED WHEN NOT POSITIVE. A session value is not a verified id, and
         * writing a `0`, an empty string or an array into the trail would make a row that LOOKS
         * attributed. No marker is an honest absence; a wrong marker is not.
         */
        $sessionKey = (string) (config('laravel-impersonate.session_key') ?: 'impersonated_by');
        $candidate = session()->get($sessionKey);
        $impersonatorId = null;

        if (is_int($candidate) || (is_string($candidate) && ctype_digit($candidate))) {
            $impersonatorId = (int) $candidate > 0 ? (int) $candidate : null;
        }

        /*
         * SUPPRESSED ONLY WHEN THE CALLER HAS ALREADY NAMED THE IMPERSONATOR -- not whenever a
         * caller passed an actor at all.
         *
         * THIS CONDITION WAS `! $actor instanceof User` AND IT SUPPRESSED THE MARKER AT EXACTLY
         * THE SITES IT WAS BUILT FOR. The reasoning was that "an explicit `$actor` means the
         * caller already knows who acted", and that is false for a caller which merely re-read
         * the SAME `web` guard this marker exists to correct. Two were measured:
         *
         *   `OrderRefundController::recordCorrection()` reads `auth('web')->user()` and passes it
         *   through `RefundRecordCorrection::record()` -- a MONEY correction;
         *
         *   `KycVerificationController`'s eight handlers read `Auth::guard('web')->user()` and
         *   pass it to `KycAccessLog` and `KycDocumentStore` -- identity PII reads.
         *
         * During impersonation that guard IS THE MERCHANT, so those rows named the merchant and
         * carried no marker. That was WORSE than before the marker existed: once most rows carry
         * one, a MISSING marker reads as positive evidence that the merchant acted alone -- on a
         * refund correction and on a KYC document read.
         *
         * The real question is not "did the caller pass an actor" but "is the actor it passed
         * already the impersonator". `RecordImpersonation` passes the OPERATOR, so its two bracket
         * rows match and stay unmarked -- marking them would assert a nested impersonation that
         * did not happen. `TwoPersonApproval` and `OperatorSessionAudit` pass an operator acting as
         * themself, which matches too whenever a session is impersonating at all. A caller that
         * passed the MERCHANT does not match, and now gets the marker it should always have had.
         */
        if ($impersonatorId !== null && $actor instanceof User && $impersonatorId === $actor->id) {
            $impersonatorId = null;
        }

        /*
         * The marker travels WITH the payload: every key the caller recorded is still recorded,
         * because `+` on arrays takes the union.
         *
         * AND WHERE THE TWO COLLIDE, THE MARKER WINS -- which is the operand order, and it is
         * deliberate rather than incidental. PHP's `+` keeps the LEFT-hand value for a key present
         * in both, so a caller passing `_impersonated_by` in its own payload CANNOT overwrite or
         * suppress the attribution. That is the direction a security marker has to fail in: the
         * value is derived from the session here, and a caller's array must not be able to forge or
         * erase it. (An earlier version of this comment claimed the opposite -- that the caller's
         * key would win -- which was simply wrong about `+` and would have described a spoofable
         * marker as a feature. `AuditTrailAttributesAnImpersonatedWriteTest` now pins the real
         * behaviour, so the prose cannot drift back.)
         *
         * The underscore prefix is what makes the collision theoretical: no column is named
         * `_impersonated_by`, so in practice nothing is displaced either way.
         *
         * `old_values` is not touched at all -- it means "what the row held before", and an actor
         * is not part of that.
         */
        $newValues = $impersonatorId === null
            ? ($newValues ?: null)
            : [self::IMPERSONATED_BY => $impersonatorId] + $newValues;

        return self::create([
            'user_id' => $acting?->id,
            'store_id' => \App\Support\Audit\AuditAttribution::storeFor($subject, $acting),

            'action' => $action,
            'subject_type' => $subject ? get_class($subject) : null,
            'subject_id' => $subject?->id,

            'old_values' => $oldValues ?: null,
            'new_values' => $newValues,

            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}