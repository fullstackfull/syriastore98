<?php

namespace App\Support\Saas;

use App\Models\Plan;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Database\RetriedTransaction;
use App\Support\Storage\StorageUsage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * SAAS-001 — «حدود الاستخدام» : THE ONE PLACE THAT ANSWERS "MAY THIS ACCOUNT HAVE ONE MORE?"
 * =================================================================================================
 *
 * `SAAS-001` names four limbs — plans, trials, invoices and usage limits. This class is the fourth,
 * and it exists because the fourth was spread across four handlers that each did their own
 * arithmetic, each read the plan themselves, and did not agree about what a missing plan means.
 *
 * MEASURED BEFORE THIS CLASS EXISTED. Four doors enforce a plan quota:
 *
 *   StoreController::store()      `$plan && ($total_store < $plan->max_stores || ... == -1)`
 *   ProductController::store()    `$total_products < $plan->max_products || $plan->max_products == -1`
 *   ProductController::update()   the same expression again
 *   UserController::store()       `$total_users < $plan->max_users || $plan->max_users == -1`
 *
 * `GAP-354` closed the first two against a **null plan** — `users.plan_id` is nullable, so a
 * merchant can hold none at all — and `PlanRequestController` was closed as its third site.
 * **The fourth was never found.**
 * `UserController::store()` still read `->max_users` on a plan that may not exist, so a merchant
 * with no readable plan who invited a staff member got an `ErrorException` and HTTP 500 at the
 * staff-seat door. It is closed by routing that door through this class.
 *
 * -------------------------------------------------------------------------------------------------
 * OWNER DECISION `J29` IS ANSWERED HERE, AND THE ANSWER IS RECORDED RATHER THAN IMPLIED.
 * -------------------------------------------------------------------------------------------------
 *
 * `J29` asked what allowance a merchant with **no readable plan** gets: zero, one, or a free-plan
 * allowance. It had been open since the requirement was written, and three handlers were carrying a
 * comment saying an allowance must not be invented while the fourth answered HTTP 500.
 *
 * **DECIDED (Phase 06, 2026-12-06): no readable plan grants no NEW resource, and the refusal says
 * so in the merchant's own language.** Three reasons, in the project's tie-break order:
 *
 *  1. *Master Plan completeness.* `SAAS-001` says a merchant "is held to the plan's usage limits".
 *     An account with no plan has no limits to be held to, so inventing a number would be inventing
 *     a plan — and `SAAS-006` forbids the platform destroying what already exists, which this
 *     answer honours: nothing existing is touched, only creation of something NEW is refused.
 *  2. *Merchant interest.* The population is a data anomaly, not a product state: registration
 *     assigns a plan and a lapse assigns plan 1, so the ways to reach it are a `NULL` column or a
 *     hand-edited row. The merchant-visible fix is to say which it is and link to plan selection,
 *     which is what `refusal()` does — the old message ("Your Product limit is over, Please upgrade
 *     plan") was false for this population, because no limit was reached.
 *  3. *Financial correctness.* A free-plan allowance would hand an un-subscribed account the free
 *     plan's quota without any row recording that it holds it, so the platform's own revenue
 *     figures (`SaasRevenueFigures::subscriptions()`) would count it `unreadable` while the product
 *     treated it as subscribed.
 *
 * **AND ONE PREMISE OF `GAP-354` IS STALE AT HEAD, RE-MEASURED HERE RATHER THAN REPEATED.** Three
 * places say the dangling id is produced by *"`PlanController::destroy()` deletes a plan without
 * repointing its subscribers"*. Read in this pass: `destroy()` refuses with *"The company has
 * subscribed to this plan, so it cannot be deleted"* whenever any `users.plan_id` names it, and
 * `App\Support\Iam\Executors\DeletePlanExecutor` carries the same refusal
 * (`REASON_SUBSCRIBED`) on the governed path. So **no deletion path dangles a subscriber's id at
 * HEAD**, and nothing was changed here on the strength of the stale sentence — which is the point
 * of re-measuring it. The population that remains is a `NULL` column and a hand-edited row, and the
 * decision above is the answer for both. The one shape the guard provably missed —
 * `DELETE /plan/5.0` against a VARCHAR `users.plan_id` — is closed by that handler's own
 * `filter_var` parse, and its docblock records the measurement.
 *
 * -------------------------------------------------------------------------------------------------
 * `-1` IS THE SENTINEL FOR UNLIMITED AND `0` IS NOT A SYNONYM FOR IT.
 * -------------------------------------------------------------------------------------------------
 *
 * `App\Support\Platform\PlatformCapabilities` records the measurement: every one of the four doors
 * reads `== -1` as "no cap", so a plan storing `0` refuses everything rather than allowing
 * everything. `plans.max_users` is a **string** column with DEFAULT `0` and NOT NULL, so a plan
 * inserted without that field holds `'0'` — a real row shape, not a hypothetical. This class keeps
 * that reading exactly (`0` is a real limit of zero) and never normalises one into the other,
 * because `User::assignPlan()`'s seat cascade depends on the same reading and a disagreement
 * between the two would switch staff off that this class had just admitted.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SUBJECT IS THE TENANT ROOT, NEVER THE ACTING PRINCIPAL, AND THE TWO DIVERGE IN PRODUCTION.
 * -------------------------------------------------------------------------------------------------
 *
 * A quota belongs to the account that pays for it. `User::creatorId()` returns `$this->id` for a
 * type-`admin` or `super admin` row and `created_by` otherwise, so a staff member's quota is their
 * merchant's. `ProductController::store()` already reads `User::find($user->creatorId())->plan_id`
 * while `StoreController::store()` and `UserController::store()` read the acting user's own
 * `plan_id` — a divergence that is invisible for a merchant acting on their own account and wrong
 * for a staff member. `forActor()` resolves the root for every caller, so the four doors agree.
 *
 * `created_by = 1` IS NOT A TENANT (CLAUDE.md §1): every merchant is created with `created_by = 1`.
 * This class never selects by `created_by` to decide ownership — it only counts the rows each
 * door's own existing count counts, so a change here cannot widen what a door sees.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CLASS DELIBERATELY DOES NOT DO.
 * -------------------------------------------------------------------------------------------------
 *
 * It does not decide the WORDING at a door that already has one. `StoreController::store()` and
 * `ProductController::store()` keep their own refusal strings byte-identical, because those strings
 * are driven by existing tests and changing them is a separate, visible product change. This class
 * decides the ANSWER; `refusal()` is offered for a door that has no wording of its own, which today
 * is the staff seat and the merchant's own billing screen.
 *
 * It writes nothing, with one exception: `saveOneMore()` saves the new row a door hands it, because
 * counting and saving have to be one step or two requests both get the last place.
 *
 * -------------------------------------------------------------------------------------------------
 * `D-30` ADDED A SECOND QUESTION: NOT ONLY "HOW MANY", BUT "HOW MANY OF WHAT".
 * -------------------------------------------------------------------------------------------------
 *
 * A plan now declares whether its product cap counts per storefront or across the whole account
 * (`App\Support\Saas\QuotaScope`), because `GAP-1415` measured that every door counted per
 * storefront — so a plan sold as "50 products" permitted 50 in each of a merchant's storefronts.
 * `countProductsAgainstQuota()` is the single predicate that decides it and
 * `User::countProducts()` delegates to it, which is how the three VENDORED module doors obey the
 * ruling without `packages/workdo/` being edited.
 */
final class PlanEntitlements
{
    /** The merchant's storefronts. `plans.max_stores` ↔ `User::countStore()`. */
    public const STORES = 'stores';

    /** Products in the store the caller is in. `plans.max_products` ↔ `User::countProducts()`. */
    public const PRODUCTS = 'products';

    /** Staff seats. `plans.max_users` ↔ the seat count `UserController::store()` takes. */
    public const STAFF = 'staff';

    /** Uploaded media, in mebibytes. `plans.storage_limit` ↔ `users.storage_limit` CONSUMED. */
    public const STORAGE = 'storage';

    /**
     * The sentinel every existing door reads as "no cap". Never `0`; see the class docblock.
     */
    public const UNLIMITED = -1;

    /**
     * The quotas, in the order a merchant reads them on their own billing screen.
     *
     * @var list<string>
     */
    public const QUOTAS = [self::STORES, self::PRODUCTS, self::STAFF, self::STORAGE];

    /**
     * quota key => the `plans` column that caps it.
     *
     * @var array<string, string>
     */
    private const COLUMNS = [
        self::STORES => 'max_stores',
        self::PRODUCTS => 'max_products',
        self::STAFF => 'max_users',
        self::STORAGE => 'storage_limit',
    ];

    private function __construct(
        private readonly ?User $owner,
        private readonly ?Plan $plan
    ) {
    }

    /**
     * The entitlements of the account that OWNS the given principal's tenant.
     *
     * Pass whoever is acting; the tenant root is resolved here so that a staff member and their
     * merchant get the same answer. A null principal resolves no plan, which refuses — the same
     * direction a missing login takes everywhere else in this product.
     */
    public static function forActor(?User $actor): self
    {
        if (! $actor instanceof User) {
            return new self(null, null);
        }

        $owner = self::tenantRoot($actor);

        return new self($owner, self::readPlan($owner));
    }

    /**
     * The entitlements of a named account, which IS the tenant root.
     *
     * Used by the operator's Store 360 view and by the merchant's own billing screen, where the
     * subject is already the owner and resolving `creatorId()` again would be a no-op that reads
     * as though it might not be.
     */
    public static function forOwner(?User $owner): self
    {
        return new self($owner, self::readPlan($owner));
    }

    /**
     * The tenant root of an actor.
     *
     * DELEGATED TO `QuotaOwner::forActor()` BY `P1-SEC-64b (f)`, and the delegation IS the fix.
     * This body was `creatorId()` with an unreadable-creator fallback to the actor, and `creatorId()`
     * is `created_by` for any row whose type is not `admin`/`super admin` -- which for every merchant
     * is the PLATFORM OPERATOR. So a merchant who used the product's own supported self-demotion had
     * their whole quota answered about the operator: MEASURED through `POST /product`, a merchant
     * capped at one product created a second, because the operator's plan says `-1` and the operator
     * owns no products in that store.
     *
     * `QuotaOwner` keeps every answer this method already gave -- the operator themselves, a merchant
     * themselves, a merchant's staff their merchant -- and resolves anybody else to THEMSELVES rather
     * than to the operator. It is one definition for the quota-owner question, shared with the five
     * first-party doors that used to read `User::find($user->creatorId())` and with the storage
     * counters inside `Utility`, so none of them can drift from this class again.
     *
     * The principle this method's old docblock stated is unchanged and is why the fallback is the
     * actor and not null: usage must never move silently onto a different account.
     */
    private static function tenantRoot(User $actor): User
    {
        return QuotaOwner::forActor($actor) ?? $actor;
    }

    /**
     * The owner's plan row, or null.
     *
     * `Plan::find()` and not a relation: `currentPlan()` is a `hasOne` whose result is cached on
     * the model, and a caller that has just changed `plan_id` in memory would read the old row.
     */
    private static function readPlan(?User $owner): ?Plan
    {
        if (! $owner instanceof User) {
            return null;
        }

        $planId = $owner->plan_id;

        if ($planId === null || $planId === '') {
            return null;
        }

        return Plan::find($planId);
    }

    public function owner(): ?User
    {
        return $this->owner;
    }

    public function plan(): ?Plan
    {
        return $this->plan;
    }

    /**
     * Is there a plan row to read limits off at all?
     *
     * False for the `J29` population: no `plan_id`, or one naming no row.
     */
    public function hasReadablePlan(): bool
    {
        return $this->plan instanceof Plan;
    }

    /**
     * The cap on a quota: `-1` unlimited, `0`..n a real cap, or null when there is no plan to read.
     *
     * NULL AND `0` ARE DIFFERENT ANSWERS and the difference is the whole of `J29`. Null means "we
     * cannot say what this account is allowed"; `0` means "this plan allows none".
     */
    public function limit(string $quota): ?float
    {
        if (! $this->plan instanceof Plan || ! isset(self::COLUMNS[$quota])) {
            return null;
        }

        $raw = $this->plan->{self::COLUMNS[$quota]};

        if ($raw === null || $raw === '' || ! is_numeric($raw)) {
            /* A non-numeric cap is unreadable, not unlimited. `plans.max_users` is a string column,
               so an imported row can hold anything; reading it as `-1` would hand out an unlimited
               allowance on a typo. */
            return null;
        }

        return (float) $raw;
    }

    public function isUnlimited(string $quota): bool
    {
        return $this->limit($quota) === (float) self::UNLIMITED;
    }

    /**
     * What the account is using now.
     *
     * Each figure is taken the way the door that enforces it takes it, deliberately, so that this
     * class cannot disagree with the handler it answers for:
     *
     *   stores   `Store::where('created_by', creatorId())->count()`  — `User::countStore()`
     *   products the same count `ProductController` takes, scoped to the store the caller is in
     *   staff    the same count `UserController::store()` takes
     *   storage  `users.storage_limit`, which holds CONSUMED mebibytes (`StorageUsage`)
     */
    public function used(string $quota): ?float
    {
        return $this->usedInStore($quota, getCurrentStore());
    }

    /**
     * The same figures, for a NAMED store rather than the caller's resolved one.
     *
     * WHY THIS EXISTS, AND WHY IT IS NOT A SECOND IMPLEMENTATION. `getCurrentStore()` reads
     * `users.current_store`, which is whatever the merchant's WEB PANEL last set -- so a client
     * that names the store in its request (the admin app sends `store_id`, ownership-checked by
     * `Api\DashboardController::resolveOwnedStore()`) would otherwise get the products figure for
     * a different store than the one it asked about, or null when the column is empty. That is how
     * the app came to report the whole tenant's catalogue instead: the handler gave up on this
     * class and counted by `created_by` alone.
     *
     * `used()` IS NOW THIS METHOD with the resolved store, so there is one count per quota and the
     * door, the web screen and the app cannot drift. Only the PRODUCTS figure is per-store at all;
     * stores, staff and storage are per account and ignore the argument, which is stated here
     * rather than left for a caller to assume.
     *
     * THE STORE ID IS NOT A TENANT PREDICATE HERE. It narrows a count that is ALREADY predicated on
     * the owner, so an id from another tenant answers 0 and never another tenant's catalogue.
     * CLAUDE.md records four defects from a predicate built out of caller input; this is why the
     * owner term stays and the store term is only ever an additional `where`.
     */
    public function usedInStore(string $quota, mixed $storeId): ?float
    {
        if (! $this->owner instanceof User) {
            return null;
        }

        $ownerId = $this->owner->getKey();

        switch ($quota) {
            case self::STORES:
                return (float) Store::disableCache()->where('created_by', '=', $ownerId)->count();

            case self::PRODUCTS:
                /* An unresolved store would count the whole tenant's catalogue, which is a
                   different figure from the one the door enforces -- but ONLY while the plan is
                   sold on the per-storefront basis. Under `QuotaScope::ACCOUNT` the whole
                   catalogue IS the figure, and there is nothing to be unable to resolve, so the
                   `null` below would report "unknown" about a number this class knows exactly. */
                if ($this->quotaScope() === QuotaScope::STORE
                    && ($storeId === null || $storeId === '')) {
                    return null;
                }

                return (float) $this->countProductsAgainstQuota($storeId);

            case self::STAFF:
                return (float) User::disableCache()->where('type', '!=', 'super admin')
                    ->where('type', '!=', 'admin')
                    ->where('created_by', '=', $ownerId)
                    ->count();

            case self::STORAGE:
                return StorageUsage::stored($this->owner->storage_limit);

            default:
                return null;
        }
    }

    /**
     * `D-30` — THE BASIS THIS ACCOUNT'S PLAN IS SOLD ON.
     *
     * A plan with no readable row has no basis to read, so it answers the fallback. That is not a
     * guess standing in for a refusal: `limit()` already returns null for such an account and every
     * door refuses on it, so the basis is never the thing that decides the outcome there.
     */
    public function quotaScope(): string
    {
        return QuotaScope::normalise($this->plan?->quota_scope);
    }

    /**
     * `D-30` — THE ONE PLACE THAT DECIDES WHICH PRODUCTS COUNT AGAINST THE PLAN'S PRODUCT QUOTA.
     *
     * -------------------------------------------------------------------------------------------
     * WHY THIS METHOD EXISTS RATHER THAN A CHANGE AT EACH DOOR.
     * -------------------------------------------------------------------------------------------
     *
     * The ruling's first condition is that ONE place computes the quota, asked by every door, so
     * that a seventh door cannot disagree. Measured, every product-quota door in the product
     * already reaches its count through `User::countProducts()`:
     *
     *   ProductController::store()            first party
     *   ProductController::update()           first party
     *   Api\DashboardController::AddProduct() first party, the admin app: asks here directly, for the store it was given
     *   WoocomProductController::show()       first party, the import preview
     *   ShopifyProductController::show()      first party, the import preview
     *   AuctionProduct  (two sites)           VENDORED -- `packages/workdo/`, not ours to edit
     *   DigitalProduct  (one site)            VENDORED -- likewise
     *
     * So `countProducts()` now delegates here, and the three VENDORED doors get the account basis
     * without `packages/workdo/` being touched at all. That is the strongest available form of the
     * condition: a door cannot disagree with this decision without first stopping using the
     * counter the whole product already uses.
     *
     * -------------------------------------------------------------------------------------------
     * THE ACCOUNT TERM IS FROM THE PRINCIPAL; THE STORE TERM IS ONLY EVER AN EXTRA `where`.
     * -------------------------------------------------------------------------------------------
     *
     * The ruling's fourth condition. `$ownerId` is resolved from the authenticated principal by
     * `forActor()`/`forOwner()` via `User::creatorId()` and never from request input. The store id
     * MAY come from a request (the admin app sends one, ownership-checked by
     * `Api\DashboardController::resolveOwnedStore()`), and it only ever NARROWS a query that is
     * already predicated on the owner -- so an id belonging to another tenant answers 0 and can
     * never reach another tenant's catalogue. CLAUDE.md §1 records four defects from a predicate
     * built out of caller input; this is the shape that is not one.
     *
     * -------------------------------------------------------------------------------------------
     * THE `store` BRANCH IS BYTE-IDENTICAL TO THE EXPRESSION IT REPLACES, NULL STORE INCLUDED.
     * -------------------------------------------------------------------------------------------
     *
     * `User::countProducts()` was `Product::where('created_by', creatorId())->where('store_id',
     * getCurrentStore())->count()`. With an unresolved store that is `where('store_id', null)`,
     * which matches no row and counts **0** -- so the door ADMITTED. That reading is preserved
     * exactly here, deliberately, because changing it would turn an admission into a refusal for
     * every merchant whose `current_store` is empty, which is a live behaviour change with nothing
     * to do with `D-30`. The DISPLAY path keeps saying "unknown" for the same input
     * (`usedInStore()` above), because a screen that renders an unknown as `0` is the misleading
     * shape `<x-ss.stat>` exists to prevent. Two different needs, one predicate, both stated.
     */
    public function countProductsAgainstQuota(mixed $storeId): int
    {
        if (! $this->owner instanceof User) {
            return 0;
        }

        $query = Product::disableCache()->where('created_by', '=', $this->owner->getKey());

        if ($this->quotaScope() === QuotaScope::STORE) {
            $query->where('store_id', $storeId);
        }

        return (int) $query->count();
    }

    /**
     * May this account add one more of this quota?
     *
     * `$used` may be passed by a door that has already counted, so that the count is taken once and
     * the decision is taken against the figure the door will report.
     */
    public function allowsOneMore(string $quota, ?float $used = null): bool
    {
        $limit = $this->limit($quota);

        if ($limit === null) {
            return false;
        }

        if ($limit === (float) self::UNLIMITED) {
            return true;
        }

        $current = $used ?? $this->used($quota);

        if ($current === null) {
            return false;
        }

        return $current < $limit;
    }

    /**
     * Saves $new if the plan still has room for it, one request of this account at a time.
     *
     * A door looks at the count before it starts working. Two requests that looked at the same moment both found
     * the last place free, so the count is taken again here, while the other request waits.
     *
     * $finish is called right before the save, for a value that must differ from what is stored already.
     */
    public function saveOneMore(string $quota, Model $new, ?callable $finish = null): bool
    {
        if (! $this->owner instanceof User) {
            return false;
        }

        return RetriedTransaction::run(function () use ($quota, $new, $finish): bool {
            DB::table('users')->where('id', $this->owner->getKey())->lockForUpdate()->value('id');

            $used = $quota === self::PRODUCTS
                ? (float) $this->countProductsAgainstQuota($new->getAttribute('store_id'))
                : $this->usedInStore($quota, null);

            if (! $this->allowsOneMore($quota, $used)) {
                return false;
            }

            if ($finish !== null) {
                $finish();
            }

            return $new->save();
        }, $new);
    }

    /**
     * Would adding this much of a measured quota (storage) stay inside the plan?
     *
     * Storage is the one quota that is not counted in whole items, so "one more" is meaningless for
     * it. `Utility::updateStorageLimit()` already compares `consumed + size` against the cap with
     * `<=`, i.e. a file that would land exactly on the cap is refused; that reading is preserved.
     */
    public function allowsAdditional(string $quota, float $amount): bool
    {
        $limit = $this->limit($quota);

        if ($limit === null) {
            return false;
        }

        if ($limit === (float) self::UNLIMITED) {
            return true;
        }

        $current = $this->used($quota);

        if ($current === null) {
            return false;
        }

        return ($current + $amount) < $limit;
    }

    /**
     * WHY the account may not have one more, in the reader's language.
     *
     * Two causes, never one message, because they need different actions from the merchant:
     *
     *   no readable plan  -> choose a plan (`J29`)
     *   cap reached       -> upgrade, and the message says WHICH cap and what it is
     *
     * A cap of `0` is worded as "does not include" rather than "is used up", because a merchant who
     * has never created one has not used anything up. Measured on the staff seat: the free plan
     * ships `max_users = 0`, so the commonest reading of this message is the zero one.
     */
    public function refusal(string $quota): string
    {
        if (! $this->hasReadablePlan()) {
            return __('Your account has no subscription at the moment, so this cannot be created. Choose a plan to continue.');
        }

        $limit = $this->limit($quota);
        $name = $this->plan?->name ?? '';

        if ($limit === null) {
            return __("Your plan :plan does not record a limit for this, so it cannot be created. Please contact support.", ['plan' => $name]);
        }

        if ($limit === 0.0) {
            return match ($quota) {
                self::STORES => __('Your plan :plan does not include any storefront. Upgrade to open one.', ['plan' => $name]),
                self::PRODUCTS => __('Your plan :plan does not include any product. Upgrade to add one.', ['plan' => $name]),
                self::STAFF => __('Your plan :plan does not include a staff account. Upgrade to invite one.', ['plan' => $name]),
                self::STORAGE => __('Your plan :plan does not include any file storage. Upgrade to upload files.', ['plan' => $name]),
                default => __('Your plan :plan does not include this.', ['plan' => $name]),
            };
        }

        $cap = rtrim(rtrim(number_format($limit, 2, '.', ''), '0'), '.');

        return match ($quota) {
            self::STORES => __('Your plan :plan includes :limit storefronts and you are using all of them. Upgrade to open another.', ['plan' => $name, 'limit' => $cap]),
            self::PRODUCTS => __('Your plan :plan includes :limit products and you are using all of them. Upgrade to add another.', ['plan' => $name, 'limit' => $cap]),
            self::STAFF => __('Your plan :plan includes :limit staff accounts and you are using all of them. Upgrade to invite another.', ['plan' => $name, 'limit' => $cap]),
            self::STORAGE => __('Your plan :plan includes :limit MB of file storage and it is full. Upgrade for more.', ['plan' => $name, 'limit' => $cap]),
            default => __('Your plan :plan does not allow another of these.', ['plan' => $name]),
        };
    }

    /**
     * The merchant-readable name of a quota.
     */
    public static function label(string $quota): string
    {
        return match ($quota) {
            self::STORES => __('Storefronts'),
            self::PRODUCTS => __('Products in this store'),
            self::STAFF => __('Staff accounts'),
            self::STORAGE => __('File storage'),
            default => $quota,
        };
    }

    /**
     * Does the plan grant a named module?
     *
     * `plans.modules` is a comma-separated list and `User::assignPlan()` syncs `userActiveModule`
     * from it, so this answers the same question the sidebar gates answer — but it answers it
     * READABLY, which is the point. CLAUDE.md §1: a module gate answers
     * `redirect()->route('dashboard')`, i.e. HTTP 200 on another screen, so a merchant whose plan
     * does not include a feature is bounced with no statement of why. The billing screen uses this
     * to say which features the plan includes before the merchant goes looking for one.
     *
     * The comparison is on the trimmed name because the column is hand-edited through a multi-select
     * and a stored `' Pos'` must not read as a different module from `'Pos'`.
     */
    public function grantsModule(string $module): bool
    {
        if (! $this->plan instanceof Plan) {
            return false;
        }

        return in_array($module, $this->moduleNames(), true);
    }

    /**
     * Every module name the plan grants, trimmed and de-duplicated, in the stored order.
     *
     * @return list<string>
     */
    public function moduleNames(): array
    {
        if (! $this->plan instanceof Plan) {
            return [];
        }

        $raw = (string) ($this->plan->modules ?? '');

        if (trim($raw) === '') {
            return [];
        }

        $names = array_map('trim', explode(',', $raw));
        $names = array_values(array_filter($names, static fn (string $n): bool => $n !== ''));

        return array_values(array_unique($names));
    }

    /**
     * One row per quota, for a screen: the label, the cap, the usage, and whether it is exhausted.
     *
     * `limit` of null and `used` of null are both passed through rather than zeroed, because a
     * screen that renders an unknown as `0` is the dashboard-misleading shape `<x-ss.stat>`'s
     * docblock exists to prevent.
     *
     * @return list<array{quota: string, label: string, limit: float|null, used: float|null, unlimited: bool, exhausted: bool, unit: string|null, basis: string|null}>
     */
    public function rows(): array
    {
        $rows = [];

        foreach (self::QUOTAS as $quota) {
            $limit = $this->limit($quota);
            $used = $this->used($quota);

            $rows[] = [
                'quota' => $quota,
                'label' => self::label($quota),
                'limit' => $limit,
                'used' => $used,
                'unlimited' => $limit === (float) self::UNLIMITED,
                'exhausted' => ! $this->allowsOneMore($quota, $used),
                'unit' => $quota === self::STORAGE ? __('MB') : null,
                /*
                 * `D-30`: *"a limit whose basis is invisible is a support ticket"*. Carried on the
                 * ROW rather than written into one screen, so every surface that renders these
                 * rows states the basis, and null for the three quotas that have only one basis
                 * to state -- a sentence under each of those would be noise that teaches a reader
                 * to stop reading the one that matters.
                 */
                'basis' => QuotaScope::governs($quota)
                    ? QuotaScope::merchantSentence($this->quotaScope())
                    : null,
            ];
        }

        return $rows;
    }
}
