<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Support\Facades\DB;

/**
 * P1-SEC-32 (d) — THE RELEASE PATH FOR THE RIGHTFUL OWNER.  `P01-LEDGER-SEC-32`.
 * =================================================================================================
 *
 * OWNER DECISION `D4`, VERBATIM, AND IT IS THE WHOLE SPECIFICATION: *"forced release/transfer is
 * operator-only after verifying ownership, with previous holder, new holder, operator, reason and
 * time in the audit log; DNS change alone never transfers a claim"*.
 *
 * WHY A PATH IS NEEDED AT ALL. After `P1-SEC-32` (a) and (b) a host is held by one store and
 * `HostClaims::assertFree()` refuses every other store, permanently and with no appeal: there is no
 * expiry, no reclaim and no admin screen. So a store that saved a host it does not own -- a typo, a
 * lapsed domain, a merchant who left, or the adversarial case the finding was about -- LOCKS THE
 * RIGHTFUL OWNER OUT FOREVER. (c) then narrows who can newly take a host but changes nothing for a
 * host already taken: `HostControlProof` deliberately never touches another store's claim, because
 * that is the clause of `D4` that forbids it.
 *
 * ============================================================================================
 *  THE AUDIT RECORD, AND WHY NO NEW TABLE
 * ============================================================================================
 *
 * THE ROW THAT DISPATCHED THIS SAID *"the release path needs an audit record with five named
 * fields, and no table provides one"*, AND THAT IS MEASURED FALSE. `audit_logs` provides all five,
 * and each one is a column or an established use of one:
 *
 *   | `D4` field       | where it lands                                                          |
 *   |------------------|-------------------------------------------------------------------------|
 *   | previous holder  | `old_values` -- store id, store name, the setting row, proof state      |
 *   | new holder       | `new_values.new_holder` -- store id and name, or null for a release     |
 *   | operator         | `user_id`, written by `AuditLog::record()` from the `web` guard         |
 *   | reason           | `new_values.reason` -- free text, stored and escaped, never interpreted |
 *   | time             | `created_at`, `useCurrent()` on the column                             |
 *
 * A NEW TABLE OR COLUMN WOULD HAVE BEEN A GATE F DECISION, which is exactly what `D-15` gates and
 * what this row was waiting on. `audit_logs` is a GATE F table: its structure is a MEASUREMENT of
 * production in `App\Support\Database\GateFProductionSchema`, and `GateFSchemaGuard::differences()`
 * reports an EXTRA column as an incompatibility that `assertCompatible()` throws on -- so adding
 * one would redden `verify-gate-f-migrations-on-mysql.php`. `AuditLog::IMPERSONATED_BY` took the
 * same decision for the same reason. **So (d) is not gated on `D-15` either, and the gate is
 * recorded as withdrawn rather than waived.**
 *
 * THE ROW IS FILED AGAINST THE PREVIOUS HOLDER, not the new one and not the platform. The subject
 * is the previous holder's own `settings` row, which carries a `store_id` -- so
 * `AuditAttribution::storeFor()` reads the affected tenant off the subject, which is its documented
 * first precedence and the owner's instruction *"do not infer the affected tenant solely from an
 * operator's current UI selection"*. Passing the `Store` would attribute to NOBODY: a `Store` has
 * no `store_id` attribute, so attribution would fall through to the actor and an operator is
 * correctly not a tenant. Measured, not assumed.
 *
 * THE RECORD IS WRITTEN BEFORE THE CLAIM IS TAKEN AWAY, inside the same transaction, because the
 * subject it names is the row being deleted: afterwards there is no `settings` row to point at and
 * `subject_id` would be a dangling id or null. A transaction is what makes "the record exists or
 * the claim did not move" true rather than hoped for.
 *
 * ============================================================================================
 *  THE GATE
 * ============================================================================================
 *
 * OPERATOR-ONLY MEANS `users.type`, NOT A PERMISSION, and this service refuses on its own rather
 * than trusting its caller. `SuperAdminIncidentsController` records the reasoning in full: a
 * merchant creates their own roles through the product, so "holds permission X" is substantially
 * self-assignable, while `users.type` is not -- and there is no super-admin bypass in Laratrust
 * here, so `isAbleTo()` ALONE would refuse the platform operator, making a permission gate wrong
 * in both directions at once.
 *
 * `instanceof User` COMES FIRST AND THE ORDER IS THE CONTROL. `UserPolicy::isOperator()` takes an
 * untyped actor and reads `->type`, and `customers` HAS a `type` column with `'type'` in
 * `Customer::$fillable`, so a `Customer` row typed `super admin` satisfies it. The class clause
 * short-circuits, so the helper never reads `->type` off a non-`User`.
 *
 * ============================================================================================
 *  WHAT THIS DELIBERATELY DOES NOT DO
 * ============================================================================================
 *
 * IT DOES NOT FABRICATE A DNS PROOF FOR THE NEW HOLDER. A transfer gives the new store the host
 * row and switches the flag on -- that is what "transfer" means -- but `HostControlProof::proven()`
 * keeps answering FALSE until that store publishes the record, and the operator's screen lists
 * exactly those claims. Writing a `proven_at` on an operator's word would make the platform assert
 * a DNS measurement nobody took, in the one record whose value is that it is only ever a
 * measurement.
 *
 * IT DOES NOT SWITCH THE PREVIOUS HOLDER'S FLAG OFF. The flag is per STORE, not per host, so a
 * store holding three custom domains would lose all three. Only the host's own row is removed.
 *
 * IT WRITES THROUGH RAW `DB::table()`, AND THAT BYPASSES `HostClaims::assertFree()` ON PURPOSE.
 * Going through the model would be worse than a bypass: it would REFUSE the operator's own
 * transfer, because an unproven new holder is exactly what (c) stops a MERCHANT doing -- the
 * operator's verification of ownership is `D4`'s substitute for the DNS challenge, not an
 * exemption from the rule's existence. So the one thing the hook WOULD have caught is asked here
 * explicitly, after the transfer: `HostClaims::heldByAnotherStore()` says whether a THIRD store
 * still holds the host in the OTHER namespace -- the two names are one namespace to the storefront
 * lookup, which tries `subdomain` first and then `domains`. That case is REPORTED and not
 * refused, deliberately: the transfer the operator asked for did happen, and silently rolling it
 * back would leave them believing the host moved. The message names the remaining work.
 */
final class HostClaimRelease
{
    public const ACTION_RELEASED = 'host_claim.released';

    public const ACTION_TRANSFERRED = 'host_claim.transferred';

    /** The two names that hold a host, as `HostClaims::FLAGS` keys them. */
    public const NAMES = ['domains', 'subdomain'];

    /**
     * Every saved host claim, with its holder, whether it is LIVE and whether control was proven.
     *
     * Read for the operator's screen. A claim with the flag off is still listed, deliberately: it
     * excludes nobody today, but it is what a store would switch back on, and an operator
     * correcting a wrongly-taken host needs to see it before it goes live rather than after.
     *
     * @return list<array<string, mixed>>
     */
    public static function claims(): array
    {
        $rows = DB::table('settings')
            ->whereIn('name', self::NAMES)
            ->whereNotNull('store_id')
            ->whereNotNull('value')
            ->where('value', '<>', '')
            ->orderBy('name')
            ->orderBy('value')
            ->get(['id', 'name', 'value', 'store_id', 'created_at']);

        $storeNames = Store::query()->pluck('name', 'id');

        $claims = [];

        foreach ($rows as $row) {
            $host = HostClaims::normalise((string) $row->value);

            if ($host === '') {
                continue;
            }

            $storeId = (int) $row->store_id;
            $live = HostClaims::row((string) $row->name, $host) !== null;

            $claims[] = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'host' => $host,
                'raw_value' => (string) $row->value,
                'store_id' => $storeId,
                'store_name' => (string) ($storeNames[$storeId] ?? ''),
                'live' => $live,
                'challenge_required' => $row->name === 'domains' && HostControlProof::required($host),
                'proven' => HostControlProof::proven($storeId, $host),
                'proven_at' => HostControlProof::provenAt($storeId, $host),
                'saved_at' => $row->created_at,
            ];
        }

        return $claims;
    }

    /**
     * Take a host away from the store that holds it, optionally giving it to another.
     *
     * @param  string    $name        'domains' or 'subdomain' -- which namespace the claim is in
     * @param  string    $host        the host, in any spelling; normalised here
     * @param  User      $operator    the platform operator; refused if they are not one
     * @param  string    $reason      `D4`'s reason field; required, stored, never interpreted
     * @param  int|null  $toStoreId   the new holder, or null to release the host to nobody
     *
     * @return array{ok: bool, message: string, audit_id: int|null}
     */
    public static function release(
        string $name,
        string $host,
        User $operator,
        string $reason,
        ?int $toStoreId = null
    ): array {
        if (! self::isOperator($operator)) {
            return self::no('Only the platform operator can release a host claim.');
        }

        if (! in_array($name, self::NAMES, true)) {
            return self::no('That is not a host claim.');
        }

        $host = HostClaims::normalise($host);
        $reason = trim($reason);

        if ($host === '') {
            return self::no('Name the host to release.');
        }

        if ($reason === '') {
            // `D4` names the reason as one of the five recorded fields, so a release without one
            // is not a release this path is allowed to perform -- the record would be incomplete
            // by the decision's own terms.
            return self::no('A reason is required and is recorded in the audit log.');
        }

        $rows = DB::table('settings')
            ->where('name', $name)
            ->whereNotNull('store_id')
            ->whereRaw("REPLACE(LOWER(TRIM(value)), 'www.', '') = ?", [$host])
            ->orderBy('id')
            ->get(['id', 'store_id', 'value']);

        if ($rows->isEmpty()) {
            return self::no('No store holds that host.');
        }

        $newHolder = null;

        if ($toStoreId !== null) {
            $newHolder = Store::query()->find($toStoreId);

            if ($newHolder === null) {
                return self::no('The store to transfer the host to does not exist.');
            }

            if ($rows->contains(static fn ($r): bool => (int) $r->store_id === (int) $newHolder->id)) {
                return self::no('That store already holds the host.');
            }
        }

        $auditId = null;

        DB::transaction(function () use ($rows, $name, $host, $operator, $reason, $newHolder, &$auditId) {
            foreach ($rows as $row) {
                $previousStoreId = (int) $row->store_id;

                /*
                 * THE RECORD FIRST, INSIDE THE TRANSACTION. The subject is the row about to be
                 * deleted, which is what carries the affected tenant's `store_id`; after the
                 * delete there is nothing to point at. If the write below fails, the record rolls
                 * back with it -- the trail never claims a release that did not happen, and never
                 * omits one that did.
                 */
                $subject = Setting::query()->find($row->id);

                $log = AuditLog::record(
                    $newHolder === null ? self::ACTION_RELEASED : self::ACTION_TRANSFERRED,
                    $subject,
                    [
                        // `D4`: THE PREVIOUS HOLDER.
                        'previous_holder_store_id' => $previousStoreId,
                        'previous_holder_store_name' => (string) (Store::query()->find($previousStoreId)->name ?? ''),
                        'setting_name' => $name,
                        'host' => $host,
                        'stored_value' => (string) $row->value,
                        'was_live' => HostClaims::row($name, $host) !== null,
                        'control_was_proven' => HostControlProof::proven($previousStoreId, $host),
                    ],
                    [
                        // `D4`: THE NEW HOLDER and THE REASON. The operator is `user_id` and the
                        // time is `created_at`, so all five fields are on the row.
                        'new_holder' => $newHolder === null ? null : [
                            'store_id' => (int) $newHolder->id,
                            'store_name' => (string) $newHolder->name,
                        ],
                        'reason' => $reason,
                        'control_proven_by_this_action' => false,
                        'decision' => 'D4',
                    ],
                    $operator
                );

                $auditId = $log instanceof AuditLog ? (int) $log->id : $auditId;

                DB::table('settings')->where('id', $row->id)->delete();

                // The platform's assertion that THIS store proved control goes with the claim. The
                // token is kept, so a store that re-takes the host publishes the record it has.
                HostControlProof::withdrawProof($previousStoreId, $host);
            }

            if ($newHolder !== null) {
                self::give($name, $host, (int) $newHolder->id);
            }
        });

        if ($newHolder !== null && HostClaims::heldByAnotherStore($host, (int) $newHolder->id)) {
            /*
             * A THIRD STORE STILL HOLDS IT, in the other namespace -- the two names are ONE
             * namespace to the storefront lookup, which tries `subdomain` first and then `domains`.
             * Reported rather than silently left: the transfer did happen for the name asked
             * about, and the operator has to clear the other one too or the host still resolves
             * elsewhere.
             */
            return [
                'ok' => true,
                'message' => __('The host was transferred, but another store still holds it under the other setting. Release that one too.'),
                'audit_id' => $auditId,
            ];
        }

        return [
            'ok' => true,
            'message' => $newHolder === null
                ? __('The host claim was released and the action was recorded in the audit log.')
                : __('The host claim was transferred and the action was recorded in the audit log.'),
            'audit_id' => $auditId,
        ];
    }

    /** Give the host to the new holder, row and flag, so the transfer is effective immediately. */
    private static function give(string $name, string $host, int $storeId): void
    {
        $flag = $name === 'domains' ? 'enable_domain' : 'enable_subdomain';

        $existing = DB::table('settings')->where('name', $name)->where('store_id', $storeId)->orderBy('id')->value('id');

        if ($existing !== null) {
            DB::table('settings')->where('id', $existing)->update(['value' => $host, 'updated_at' => now()]);
        } else {
            DB::table('settings')->insert([
                'name' => $name,
                'value' => $host,
                'created_by' => (string) $storeId,
                'store_id' => $storeId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $flagRow = DB::table('settings')->where('name', $flag)->where('store_id', $storeId)->orderBy('id')->value('id');

        if ($flagRow !== null) {
            DB::table('settings')->where('id', $flagRow)->update(['value' => 'on', 'updated_at' => now()]);

            return;
        }

        DB::table('settings')->insert([
            'name' => $flag,
            'value' => 'on',
            'created_by' => (string) $storeId,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{ok: bool, message: string, audit_id: null} */
    private static function no(string $message): array
    {
        return ['ok' => false, 'message' => __($message), 'audit_id' => null];
    }

    /** The operator test, class clause first -- see this class's docblock for why the order is it. */
    private static function isOperator(mixed $user): bool
    {
        return $user instanceof User && UserPolicy::isOperator($user);
    }
}
