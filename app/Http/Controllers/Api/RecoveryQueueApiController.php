<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\OrderPickListController;
use App\Models\MarketingRecoveryCandidate;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\Marketing\MarketingSendGate;
use App\Services\Marketing\NudgeThrottle;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Marketing\RecoveryCandidates;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `MKT-007` — THE RECOVERY QUEUE, ON A PHONE. READ ONLY, AND IT SAYS NOTHING IS SENT.
 * =================================================================================================
 *
 * The merchant web panel has had the recovery queue since `MKT-007`
 * ({@see \App\Http\Controllers\RecoveryQueueController::index()}) — the abandoned baskets and
 * unfinished payments worth recovering, each carrying the reason it was HELD rather than chased. The
 * admin API had no door and the admin app no screen. This is that READ door onto the same table,
 * through the same single tenant-scoped reader ({@see MarketingRecoveryCandidate::forStore()}) the
 * web screen and the console sweep both use, so no two surfaces can disagree about the queue.
 *
 * -------------------------------------------------------------------------------------------------
 * IT DOES NOT SEND, AND IT SAYS SO IN A FIELD
 * -------------------------------------------------------------------------------------------------
 *
 * Automatic promotional sending is OFF by owner decision until consent enforcement is approved and
 * active (`D1`/`GAP-226`), and the web screen states that in words. A list of recoverable baskets
 * that did not say so would read as "these have been chased", the opposite of the truth. So the
 * envelope carries a `sending` block naming the two gates exactly as the web screen reads them —
 * {@see MarketingSendGate::mode()} and {@see NudgeThrottle::minIntervalSeconds()} — and `enabled`
 * is a literal `false`: there is NO send control on this door at all. The recovery ACTION stays the
 * web panel's existing per-cart click ({@see \App\Http\Controllers\CartController}); adding a sender
 * here would be a second engine around the gate, exactly what the web twin's docblock forbids.
 *
 * NO MONEY TRAVELS. `marketing_recovery_candidates` has no amount column — a candidate names a
 * tenant, a subject and a person and nothing else — so a candidate is an operational fact, not a
 * figure, and this door derives no basket value, revenue or refund. The absence is pinned by the
 * contract suite over the encoded body.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, LIMB FOR LIMB FROM THE WEB TWIN
 * -------------------------------------------------------------------------------------------------
 *
 * The web twin's gate ({@see \App\Http\Controllers\RecoveryQueueController} `permits()`) is
 * operator → tenant owner → `Abandon Cart`, and this mirrors it limb for limb:
 *
 *   1. The platform OPERATOR first ({@see UserPolicy::isOperator()}) — `permissions_as_gates =>
 *      false`, so `isAbleTo()` alone refuses the one principal who reads every store.
 *   2. THEN the tenant OWNER (`creatorId() === id`), because a merchant whose seeded `admin` role
 *      predates a permission name would otherwise be locked out of their OWN queue.
 *   3. THEN the named permission `Abandon Cart` — the SAME seeded name the existing one-click
 *      recovery requires ({@see \App\Http\Controllers\CartController} `abandon_carts_emailsend`),
 *      because this is that activity seen as a list. No new permission name is introduced: a name
 *      absent from `Utility::addNewData()` evaluates FALSE for everybody, the tenant owner included.
 *
 *   THEN the store, FROM THE PRINCIPAL and never the request ({@see AdminApiStore::forPrincipal()}):
 *   an operator who selected no store is refused `no_store` rather than reading store 1 by a literal
 *   (`GAP-223(b)`). This model is in no `scoped_models` list and carries no `StoreScope`, so the
 *   reader's explicit `store_id` predicate is the WHOLE tenancy control.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the tokenable
 * class, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null —
 * all three kinds are driven by `Tests\Feature\Marketing\RecoveryQueueApiDoorTest`.
 *
 * **NEVER A 401 ON ANY PATH** — the shipped app force-clears its session on one. Every refusal is
 * HTTP 200 + `{status: 0}` keyed on `data.outcome`, with the sentence translated into the reader's
 * locale via {@see StockHoldPayload::phraseFor()}.
 *
 * @see \App\Http\Controllers\RecoveryQueueController::index()  the web twin this mirrors
 */
class RecoveryQueueApiController extends Controller
{
    use ApiResponser;

    /** The seeded name the web twin and the one-click recovery both require. No new name. */
    public const PERMISSION = 'Abandon Cart';

    /** A caller who is not an authorised merchant/operator for this store. */
    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';

    /** An operator who has selected no store, or a principal that resolves to none. */
    private const OUTCOME_NO_STORE = 'no_store';

    /** Page size default and ceiling — a read door bounds its own page. */
    public const DEFAULT_LIMIT = 50;

    public const MAX_LIMIT = 100;

    /**
     * `GET api/admin/recovery-queue` — the store's held recovery candidates, newest first.
     *
     *     limit       optional; 1..100, default 50.
     *     offset      optional; >= 0, default 0.
     *     store_id    optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang        optional; the language the refusal sentences come back in.
     *
     * READ ONLY. No send control exists on this door.
     */
    public function index(Request $request, MarketingSendGate $gate, NudgeThrottle $throttle): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        /* The web twin's own predicate, as a boolean — operator, then tenant owner, then
           `Abandon Cart`. A `Customer`/`DeliveryBoy` token never reaches here (it is not a `User` on
           the `web` guard), so the operator and owner limbs read a real merchant principal. */
        if (! $this->permits($principal)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, OrderPickListController::REFUSED_NO_STORE);
        }

        $limit = AdminApiStore::integer($request->query('limit'));
        $limit = ($limit === null || $limit > self::MAX_LIMIT) ? self::DEFAULT_LIMIT : $limit;

        $offset = AdminApiStore::integer($request->query('offset'));
        // `integer()` returns null for 0 and negatives; an absent or non-positive offset is 0.
        $offset = $offset === null ? 0 : $offset;

        $base = MarketingRecoveryCandidate::forStore($storeId);
        $total = (int) $base->clone()->count();

        $rows = $base
            ->orderByDesc('detected_at')
            ->orderByDesc('id')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $candidates = $rows->map(static function (MarketingRecoveryCandidate $row): array {
            return [
                'id' => (int) $row->id,
                'kind' => (string) $row->kind,
                'subject_type' => (string) $row->subject_type,
                'subject_id' => (int) $row->subject_id,
                'customer_id' => $row->customer_id === null ? null : (int) $row->customer_id,
                'detected_at' => $row->detected_at === null ? null : $row->detected_at->toIso8601String(),
                'send_state' => (string) $row->send_state,
                'held_reason' => $row->held_reason === null ? null : (string) $row->held_reason,
            ];
        })->all();

        /* The kind vocabulary, so the app can label a row without hardcoding the two kinds. */
        $kinds = [];
        foreach (RecoveryCandidates::KINDS as $kind => $spec) {
            $kinds[] = ['kind' => (string) $kind, 'subject_type' => (string) $spec['subject_type']];
        }

        return $this->success([
            'candidates' => $candidates,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'kinds' => $kinds,
            /*
             * THE TWO GATES AS THE WEB SCREEN READS THEM, plus the literal fact that this door sends
             * nothing. The app states "nothing is being chased, and here is why" rather than leaving
             * a merchant to infer it from a queue that never empties.
             */
            'sending' => [
                'enabled' => false,
                'consent_enforced' => $gate->mode() === MarketingSendGate::MODE_ENFORCE,
                'cadence_configured' => $throttle->minIntervalSeconds() !== null,
            ],
        ], 'recovery_queue');
    }

    /**
     * The web twin's gate as a boolean: operator, then tenant owner, then `Abandon Cart`. Kept inline
     * rather than delegated because the web controller's `permits()` reads `auth('web')` itself; the
     * three limbs are reproduced here against the principal already resolved on the named guard.
     */
    private function permits(User $principal): bool
    {
        if (UserPolicy::isOperator($principal)) {
            return true;
        }

        if ((int) $principal->creatorId() === (int) $principal->id) {
            return true;
        }

        return (bool) $principal->isAbleTo(self::PERMISSION);
    }

    /**
     * A refusal naming its reason in a field as well as in a sentence — a client must not branch on
     * translated prose. A non-`User` principal is passed as null so no locale is read from it.
     */
    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
