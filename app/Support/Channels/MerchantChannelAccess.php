<?php

namespace App\Support\Channels;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * `P04-CH-01` / `CHAN-001`…`CHAN-004` — THE DOOR TO THE MERCHANT'S OWN CHANNEL SCREENS.
 * =================================================================================================
 *
 * §04-G's five obligations are all built as ENGINES — `ChannelCatalogue`, `ChannelDataOwnership`,
 * `ChannelOutboundSync`, `ExternalOrderImport`, `ChannelOrderConflicts`. Every one of them takes
 * `int $storeId` as its first argument and names it in the WHERE clause of every statement, so each
 * is safe for whatever store id it is GIVEN. That design pushes the entire tenancy question of a
 * merchant-facing surface into one place:
 *
 *     WHERE DOES THAT INTEGER COME FROM?
 *
 * This class is the only answer, and it is deliberately the only one: a second way to work it out
 * is how two definitions of "this merchant's store" come to disagree, which `StoreScope`'s own
 * docblock records happening once already (*"two different definitions of 'this merchant's stores'
 * is how the previous attempt failed"*).
 *
 * -------------------------------------------------------------------------------------------------
 * WHY NOT `getCurrentStore()`, WHICH IS WHAT EVERY OTHER PANEL SCREEN CALLS
 * -------------------------------------------------------------------------------------------------
 *
 * Because `users.current_store` is attacker-writable, and this codebase says so in two places:
 *
 *   - `app/Models/Concerns/BelongsToStore.php`: *"`current_store` is the MUTABLE,
 *     ATTACKER-WRITABLE switch pointer"*.
 *   - `App\Scopes\StoreScope::admissibleStoreIds()`: *"`current_store` is a mutable,
 *     attacker-writable column (R4-03), and including it keeps the scope keyed partly on
 *     attacker-controlled state … Fixing `current_store` integrity is the authorization
 *     workstream's, not this scope's."*
 *
 * A merchant reaches their own user row through the product. `getCurrentStore()` returns that column
 * verbatim, so a screen that used it as its tenant would hand a merchant who wrote another store's
 * id into it the OTHER merchant's channel visibility, publication and PRICING — and the engines
 * would co-operate, because their job is to trust the integer. CLAUDE.md: *"A tenant predicate built
 * from caller-supplied input is not a tenant check — it only compares the caller's own two values"*,
 * four defects. A column the caller can write is caller-supplied input wearing a session's clothes.
 *
 * SO OWNERSHIP DECIDES AND THE POINTER ONLY CHOOSES. The admitted set is
 * `{stores whose created_by = creatorId()}`, and `current_store` is used only to pick WITHIN it.
 * That is exactly `Api\DashboardController::resolveOwnedStore()`'s discipline, which `StoreScope`
 * describes as filtering *"BY OWNERSHIP, and deliberately NOT by `current_store`"*. A pointer at a
 * store outside the set is not an error to shout about — it resolves to the principal's own store,
 * so a multi-store merchant's screen keeps working and the foreign store is simply unreachable.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TENANT ROOT MUST BE A TYPE-`admin` ROW (P1-SEC-67b)
 * -------------------------------------------------------------------------------------------------
 *
 * `User::creatorId()` returns `$this->id` for `admin`/`super admin` and `created_by` otherwise, and
 * CLAUDE.md records what follows: *"every merchant has `created_by = 1`, and a merchant can demote
 * their own `type` through the product … which drops `creatorId()` to 1"* — the OPERATOR. So
 * `stores where created_by = creatorId()` would, for a demoted principal, answer the operator's
 * stores. `UserPolicy::tenantRootIsAMerchant()` and `StoreScope::rootIsAMerchant()` both ask the
 * same question for the same reason; this asks it a third time rather than widening either of their
 * visibilities, and the answer is the one that FAILS CLOSED: a root that is not a merchant owns
 * nothing here.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ORDER OF THE QUESTIONS IS ITSELF A CONTROL
 * -------------------------------------------------------------------------------------------------
 *
 *   1. IS THIS A PANEL PRINCIPAL? A `Customer` has no `isAbleTo()`, so asking the permission first
 *      would be a TypeError rather than a refusal. CLAUDE.md records a `Customer` typed
 *      `super admin` reaching a real handler and disabling a plan at HTTP 200 (`GAP-307`), so this
 *      limb is not theoretical.
 *   2. MAY THEY MANAGE PRODUCTS? Operator-first, because *"`isAbleTo()` alone REFUSES the platform
 *      operator"* and reversing the two limbs is a lockout rather than a tightening.
 *   3. IS THERE A STORE? Last, so a principal with no grant is told the thing they can act on
 *      rather than told — falsely — that their employer has no store.
 *
 * `MerchantChannelAccessTest` asserts all three orderings, each by its REASON: three different
 * facts would otherwise be one `null`, and a resolver that refused everything would satisfy a test
 * that only asked whether it refused.
 *
 * -------------------------------------------------------------------------------------------------
 * `Manage Products`, AND NOT A NEW PERMISSION NAME
 * -------------------------------------------------------------------------------------------------
 *
 * Per-channel publication and pricing IS product management: the same merchant, the same catalogue,
 * one more axis. And the skill's rule is decisive against inventing a name — *"A permission that no
 * row exists for can be held by no role, so gating on it is a permanent 403"*. `Manage Products` is
 * the name `ProductController` already gates on and `CompanyMenuListener` already attaches to five
 * menu entries (the warehouse screen took it for the same reason: *"`Manage Products` is one
 * `Utility::addNewData()` really seeds; a name absent from it can be held by no role and would hide
 * the item from everybody including the tenant owner"*).
 *
 * WHAT THE OPERATOR GETS FROM THIS IS NOTHING NEW. They are admitted on limb 2 and then resolve a
 * store the same way they do on every other panel screen, through their own `current_store`. An
 * operator already edits every store's products through `ProductController`'s identical
 * operator-first clause, so no capability is created here — only a lockout avoided. The
 * OPERATOR-ONLY surfaces of §04-G stay where `J294` put them: `ChannelOrderConflicts` reads
 * `zid_orders`, which has no column tying a channel store to a tenant, so it is not reachable from
 * this class and no merchant screen may be built over it until that column exists.
 */
final class MerchantChannelAccess
{
    /**
     * The permission a non-operator principal must hold. See the docblock for why it is this name
     * and not a new one.
     */
    public const PERMISSION = 'Manage Products';

    /** Not a `User` at all: a shopper, a driver, or nobody. */
    public const REFUSED_NOT_A_PANEL_PRINCIPAL = 'refused_not_a_panel_principal';

    /** A panel principal without `Manage Products` and not the platform operator. */
    public const REFUSED_NO_PERMISSION = 'refused_no_permission';

    /** Admitted, but no store resolves: no owned store, or a root that is not a merchant. */
    public const REFUSED_NO_STORE = 'refused_no_store';

    /**
     * Null when the principal may use the channel screens, else the REASON they may not.
     *
     * @param  mixed  $user  whatever `auth()->user()` answered — any guard, or null
     */
    public function refusalFor($user): ?string
    {
        if (! $user instanceof User) {
            return self::REFUSED_NOT_A_PANEL_PRINCIPAL;
        }

        if (! $this->isOperator($user) && ! $user->isAbleTo(self::PERMISSION)) {
            return self::REFUSED_NO_PERMISSION;
        }

        return $this->resolveStoreId($user) === null ? self::REFUSED_NO_STORE : null;
    }

    /**
     * The one store id every channel engine is to be called with, or null when none resolves.
     *
     * Callers MUST treat null as a refusal rather than as "store 0" or "every store": `0` would
     * make `ChannelCatalogue::registerChannel()` return null silently, and there is no spelling of
     * "every store" that this surface is allowed to mean.
     *
     * @param  mixed  $user
     */
    public function storeIdFor($user): ?int
    {
        return $user instanceof User ? $this->resolveStoreId($user) : null;
    }

    /**
     * CLAUDE.md's exact comparison, and not `$user->type === 'super admin'`: the column is a string
     * whose stored value has carried trailing space in this database.
     */
    private function isOperator(User $user): bool
    {
        return strtolower(trim((string) $user->type)) === 'super admin';
    }

    private function resolveStoreId(User $user): ?int
    {
        $pointer = (int) ($user->current_store ?? 0);

        /*
         * THE OPERATOR IS NOT A TENANT AND HAS NO OWNED SET.
         *
         * `StoreScope::rootIsAMerchant()` excludes them by construction — their root is not a
         * type-`admin` row — so running them through the owned-set branch below would resolve
         * nothing and lock the operator out of a screen they are admitted to, which is the
         * reversed-limbs lockout one axis along. They resolve the pointer, and only if it names a
         * store row that really exists, so an operator whose column is stale or zero gets a stated
         * refusal rather than a query against a store id that is not there.
         *
         * NO FALLBACK TO THE LITERAL 1. `getCurrentStore()` hands an operator with an empty column
         * the hardcoded store 1; this does not, because picking a tenant's store for a principal
         * who named none is a guess, and the guess would be *somebody's live catalogue*.
         */
        if ($this->isOperator($user)) {
            return $pointer > 0 && $this->storeRowExists($pointer) ? $pointer : null;
        }

        $owned = $this->ownedStoreIds($user);

        if ($owned === []) {
            return null;
        }

        // The pointer CHOOSES within the owned set and never widens it. A pointer outside the set
        // falls through to the principal's own lowest-numbered store: the screen works, and the
        // store it was pointed at is unreachable.
        if ($pointer > 0 && in_array($pointer, $owned, true)) {
            return $pointer;
        }

        return $owned[0];
    }

    /**
     * `{stores whose created_by = creatorId()}`, and empty unless that root is a type-`admin` row.
     *
     * RAW `DB::table()`, deliberately: `Store` is not in `config/tenancy.php`'s `scoped_models` so
     * there is no scope to drop, but a model read here would put a `Cachable` query between this
     * answer and the table — and this answer is a tenancy decision, so it is taken from the table.
     * `StoreScope::ownedStoreIds()` gives the same reason for the same read.
     *
     * @return array<int, int> ascending, possibly empty
     */
    private function ownedStoreIds(User $user): array
    {
        try {
            $root = (int) $user->creatorId();

            if ($root <= 0 || ! $this->rootIsAMerchant($root)) {
                return [];
            }

            $ids = array_map(
                static fn ($id) => (int) $id,
                DB::table('stores')->where('created_by', $root)->pluck('id')->all()
            );

            sort($ids);

            return array_values($ids);
        } catch (Throwable $e) {
            // No connection, or a tree mid-migration. Fail CLOSED: an empty owned set is a stated
            // refusal, where any other degradation would be a store id nobody authorised.
            return [];
        }
    }

    /**
     * P1-SEC-67b's question. `rtrim` and not `trim`, matching `StoreScope::rootIsAMerchant()`
     * exactly: a leading space would be a different stored value and the two readers must agree.
     */
    private function rootIsAMerchant(int $rootId): bool
    {
        $type = DB::table('users')->where('id', $rootId)->value('type');

        return is_string($type) && strtolower(rtrim($type, ' ')) === 'admin';
    }

    private function storeRowExists(int $storeId): bool
    {
        try {
            return DB::table('stores')->where('id', $storeId)->exists();
        } catch (Throwable $e) {
            return false;
        }
    }
}
