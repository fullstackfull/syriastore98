<?php

namespace App\Support\Iam;

use App\Models\Setting;
use App\Models\User;
use App\Policies\UserPolicy;

/**
 * `IAM-001` — WHICH AREAS OF THE OPERATOR SURFACE A SUPER ADMIN STAFF ACCOUNT MAY REACH.
 * =================================================================================================
 *
 * FAIL OPEN BY DEFAULT, AND THAT IS THE WHOLE SAFETY ARGUMENT. An operator account with no
 * restriction row reaches everything, exactly as it does today, byte for byte — so installing this
 * control changes nothing for anybody until somebody deliberately restricts an account. The
 * alternative (an allowlist every operator must be granted) locks the platform's own operator out
 * of their product the moment the code merges, and this project has already paid for that shape
 * once: `GAP-460` records a fixture-only operator with no role reading as an operator-first defect
 * and as a production lockout, because `StorePolicy::administerIdentity()` asks `isAbleTo()` before
 * it asks about operator status.
 *
 * SO THE ONLY DIRECTION THIS CLASS EVER ADDS IS DENIAL, and the denial is monotonic: a restriction
 * row, once written, keeps restricting whatever happens to the account that wrote it. The opposite
 * — honouring a restriction only while its author is still an operator — was considered and
 * REJECTED, because it would make a staff account silently regain the whole platform the day the
 * manager who scoped them was demoted or deleted. The cost of that choice is stated under
 * *Residual* below rather than left for somebody to find.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHERE THE RESTRICTION LIVES, AND WHY THERE IS NO NEW TABLE
 * -------------------------------------------------------------------------------------------------
 *
 * One `settings` row per restricted account: `name = 'operator_areas.<user id>'`, `store_id` NULL,
 * `value` a JSON list of areas, `created_by` the id of the operator who wrote it (audit, never a
 * predicate — see above). `App\Support\Platform\PlatformContentStore` established this pattern for
 * the official website's copy and its docblock carries the reasoning: `settings` is already the
 * platform operator's own key/value store, a NULL `store_id` is what keeps a row out of every
 * tenant's reads, and the writes go through ELOQUENT so the model layer invalidates rather than
 * leaving a raw write behind a stale read (CLAUDE.md records three measured false readings of
 * exactly that shape; `Setting` is one of the models that is NOT `Cachable`, which is why a
 * `flushCache()` is neither written nor needed here).
 *
 * The population is a handful of staff accounts, so a table, a schema guard and a model would be
 * three artefacts carrying no information the key/value row does not.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE THREE REFUSALS ON THE WRITER, EACH KEYED ON A REASON AND NOT A STATUS
 * -------------------------------------------------------------------------------------------------
 *
 *   `REASON_NOT_UNRESTRICTED`  only an UNRESTRICTED operator may change anybody's areas. A
 *                              restricted account cannot widen itself or anyone else, which is what
 *                              makes the control more than decorative. `operator-access` is also
 *                              un-grantable in `OperatorAreas`, so there are two independent
 *                              reasons a restricted account cannot reach this writer — deliberately
 *                              NOT a case of two guards covering for each other, because they are
 *                              tested separately and the second is asserted by driving a stored set
 *                              that names the area explicitly.
 *   `REASON_SELF`              an operator may not restrict themselves. Mostly this prevents an
 *                              accident, but it is also what guarantees at least one unrestricted
 *                              operator survives every single write: the actor.
 *   `REASON_NOT_AN_OPERATOR`   the subject must be an operator. Scoping a merchant's account here
 *                              would store a row no gate ever reads and read as protection.
 *
 * CLAUDE.md: *"key a refusal assertion on the REASON, because a missing row and a gate both answer
 * 302"*. These are strings, returned, not thrown and not flashed, so the caller decides the HTTP
 * shape and the test can tell the three apart.
 *
 * -------------------------------------------------------------------------------------------------
 *  RESIDUAL, STATED
 * -------------------------------------------------------------------------------------------------
 *
 * 1. A restriction governs the `platform/<area>` surface. `OperatorAreas::RESIDUAL_PREFIXES` names
 *    the operator-gated routes that are NOT under `platform/` — the Lynomia integration family and
 *    two `zid/*` routes — and a restricted account REACHES them. That is a stated boundary, pinned
 *    in both directions by `OperatorAreaCensusTest`, not an oversight: deciding which area those
 *    families belong to is a product judgement.
 * 2. Handlers that test operator status in their OWN body (CLAUDE.md names
 *    `PlanController::planDisable`, `BankTransferController::orderapprove`) are not area-governed
 *    either. `GAP-198` paid for exactly this: a governed-action list built by reading the operator
 *    SURFACE missed `plan.destroy`, which sits in the ordinary `auth` group.
 * 3. A restriction row is honoured whoever wrote it, so a forged row could DENY an operator. It
 *    could never widen one, and `store_id` NULL is not reachable by any merchant-facing settings
 *    writer (each pins `store_id` to the acting store). The asymmetry is the point: this control
 *    can only ever subtract.
 */
final class OperatorAreaAccess
{
    public const REASON_NOT_UNRESTRICTED = 'not_unrestricted';

    public const REASON_SELF = 'self';

    public const REASON_NOT_AN_OPERATOR = 'not_an_operator';

    private const NAME_PREFIX = 'operator_areas.';

    private function __construct()
    {
    }

    /**
     * May this principal reach this area?
     *
     * NOT a replacement for the operator test and never a widening of it: a non-operator is false
     * here too, so the predicate is honest when read on its own, and `PlatformOperatorOnly` keeps
     * its own `isOperator()` test rather than delegating identity to this class.
     */
    public static function permits(mixed $user, ?string $area): bool
    {
        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {
            return false;
        }

        // Nothing this control governs — a residual family, or a path with no area at all. The
        // caller's own operator gate has already spoken.
        if ($area === null) {
            return true;
        }

        if (! OperatorAreas::isKnown($area)) {
            return true;
        }

        $restriction = self::restrictionFor($user);

        if ($restriction === null) {
            return true;        // unrestricted: today's behaviour, unchanged
        }

        // THE UN-GRANTABLE AREA. Checked against the ACTUAL restriction rather than against the
        // stored list, so a hand-written row naming it grants nothing.
        if ($area === OperatorAreas::SELF_GOVERNING) {
            return false;
        }

        return in_array($area, $restriction, true);
    }

    /**
     * The areas this account is restricted to, or null when it is unrestricted.
     *
     * An empty ARRAY and null are different answers: `[]` is an operator deliberately scoped to no
     * platform area at all (a suspended staff account), null is an ordinary full operator.
     *
     * @return list<string>|null
     */
    public static function restrictionFor(mixed $user): ?array
    {
        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {
            return null;
        }

        return self::storedFor((int) $user->getKey());
    }

    /** Is this account an unrestricted operator — the only kind that may change anybody's areas? */
    public static function isUnrestrictedOperator(mixed $user): bool
    {
        return $user instanceof User
            && UserPolicy::isOperator($user)
            && self::storedFor((int) $user->getKey()) === null;
    }

    /**
     * Restrict `$subject` to `$areas`. Returns null on success, or one of the REASON_* constants.
     *
     * @param  mixed  $areas  whatever the form posted; normalised against the declared vocabulary
     */
    public static function restrict(mixed $actor, mixed $subject, mixed $areas): ?string
    {
        $refusal = self::refuseWrite($actor, $subject);

        if ($refusal !== null) {
            return $refusal;
        }

        self::put((int) $subject->getKey(), OperatorAreas::normalise($areas), (int) $actor->getKey());

        return null;
    }

    /** Remove `$subject`'s restriction, making them a full operator again. */
    public static function lift(mixed $actor, mixed $subject): ?string
    {
        $refusal = self::refuseWrite($actor, $subject);

        if ($refusal !== null) {
            return $refusal;
        }

        Setting::withoutGlobalScopes()
            ->where('name', self::NAME_PREFIX . (int) $subject->getKey())
            ->whereNull('store_id')
            ->delete();

        return null;
    }

    /** The one place the three write refusals live, so `restrict()` and `lift()` cannot differ. */
    private static function refuseWrite(mixed $actor, mixed $subject): ?string
    {
        if (! $actor instanceof User || ! self::isUnrestrictedOperator($actor)) {
            return self::REASON_NOT_UNRESTRICTED;
        }

        if (! $subject instanceof User || ! UserPolicy::isOperator($subject)) {
            return self::REASON_NOT_AN_OPERATOR;
        }

        if ((int) $actor->getKey() === (int) $subject->getKey()) {
            return self::REASON_SELF;
        }

        return null;
    }

    /**
     * @return list<string>|null
     */
    private static function storedFor(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $row = Setting::withoutGlobalScopes()
            ->where('name', self::NAME_PREFIX . $userId)
            ->whereNull('store_id')
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            return null;
        }

        $decoded = json_decode((string) $row->value, true);

        /*
         * A ROW THAT DOES NOT DECODE IS A RESTRICTION TO NOTHING, NOT AN ABSENCE OF ONE.
         *
         * The opposite reading — treat a corrupt row as "unrestricted" — would make a damaged row
         * WIDEN an account, and this class is only ever allowed to subtract. The operator who finds
         * themselves scoped to nothing has a visible, recoverable problem; one who silently regains
         * the whole platform has an invisible one.
         */
        if (! is_array($decoded)) {
            return [];
        }

        /* `recognise()`, NOT `normalise()`: the read path keeps every DECLARED area, the reserved
           one included, so that the reservation in `permits()` is the thing that refuses it rather
           than this reader quietly dropping it. A mutation run proved the difference -- see
           `OperatorAreas::recognise()`'s own docblock. */
        return OperatorAreas::recognise($decoded);
    }

    /**
     * @param  list<string>  $areas
     */
    private static function put(int $userId, array $areas, int $actorId): void
    {
        $json = json_encode(array_values($areas), JSON_UNESCAPED_SLASHES);

        $row = Setting::withoutGlobalScopes()
            ->where('name', self::NAME_PREFIX . $userId)
            ->whereNull('store_id')
            ->orderByDesc('id')
            ->first();

        /* THROUGH ELOQUENT, NOT `DB::table()`: the model layer invalidates its own reads on a write
           and a raw write does not reach it. See the class docblock. */
        if ($row !== null) {
            $row->value = $json;
            $row->created_by = (string) $actorId;
            $row->save();

            return;
        }

        Setting::create([
            'name' => self::NAME_PREFIX . $userId,
            'value' => $json,
            'store_id' => null,
            'created_by' => (string) $actorId,
        ]);
    }
}
