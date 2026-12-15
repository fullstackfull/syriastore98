<?php

namespace App\Support\Segments;

use App\Models\Order;
use App\Support\Money\CurrencySymbol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * MKT-004 — A DYNAMIC SEGMENT'S RULE, AND THE ONLY PLACE THAT DECIDES WHAT A RULE MAY BE.
 *
 * A dynamic segment is a SAVED PREDICATE, not a stored list: its membership is whatever matches when
 * it is read. That is the whole difference from a static segment, and it is why this class exists
 * separately from the model — the predicate has to be sanitised on READ, every time, against the
 * vocabulary the code currently knows.
 *
 * WHY SANITISE ON READ AND NOT ONLY ON WRITE. The row outlives the code that wrote it. A rule name
 * that was valid last year must not reach a query builder this year merely because it is in the
 * table, and a row can be edited by hand, restored from a dump, or written by a future version with
 * a wider vocabulary. `SavedView::appliedFilters()` already applies exactly this discipline to a
 * saved filter, for exactly this reason, and this follows it rather than inventing a second posture.
 *
 * NOTHING HERE IS INTERPOLATED INTO SQL. Every rule maps to a fixed Eloquent expression with bound
 * parameters; the stored JSON supplies only VALUES, and each value goes through its own coercion
 * (`nonNegativeInt`, `date`). There is no column name, no operator and no fragment taken from the
 * row. `APP_KEY` is in git history, so `Crypt::encrypt()` is an encoding rather than a control and a
 * `decrypt()` or `unserialize()` over stored bytes is a deserialization door — which is why the
 * column is plain JSON read through an allowlist instead.
 *
 * THE VOCABULARY IS COUNTS, DATES AND — SINCE MKT-005 — ONE PER-CURRENCY SPEND THRESHOLD.
 *
 * THE SPEND RULE'S HISTORY, KEPT BECAUSE IT IS THE WHOLE REASON THE RULE IS SHAPED AS IT IS.
 * A SPEND rule ("customers who spent more than X") is currency-sensitive. `J37`/`J381` recorded it
 * as "deliberately not offered" on the sound observation that the metric layer REFUSES a
 * mixed-currency total rather than summing one, which is right for a figure — but a segment cannot
 * refuse, so a naive `SUM(final_price) >= X` across a customer's orders would silently add USD to
 * SYP and hand the merchant a VIP list computed from a number with no unit. Either direction of that
 * bug is wrong: adding across currencies invents a figure, and excluding the second currency
 * silently omits customers the merchant never sees omitted.
 *
 * THE DELEGATED DECISION (2026-12-12), recorded here beside the original reasoning it replaces:
 * the rule IS now offered, as a SINGLE-SETTLEMENT-CURRENCY threshold. `min_spend` carries BOTH a
 * currency code AND an amount, and {@see applySpend()} sums only the orders taken in THAT ONE
 * currency — the currency is a bound `WHERE orders.currency_code = ?` applied BEFORE the `SUM`, so
 * the aggregate is a per-currency sum by construction and a second currency can never leak into it.
 * This is "evaluate spend via a per-currency sum, never a naive cross-currency SUM": the mixed total
 * the metric layer refuses is never built, because the predicate is scoped to one denomination.
 *
 * THE LIMITATION IS STATED, NOT HIDDEN: spend in any OTHER currency is not counted toward this rule.
 * A merchant who tiers on two currencies makes two segments. That is the honest shape of "spent at
 * least X" — "X" only means something once its currency is named — and it is why the rule asks for
 * the currency rather than guessing one. `orders.currency_code` (ISO-4217, stamped per order) is the
 * denomination; it sits on the same row as `customer_id`, `is_guest`, `final_price` and `store_id`,
 * so the predicate is the order-count subquery's shape with one more bound column.
 *
 * `min_spend` IS CAPABILITY-GATED on `orders.currency_code` existing: a currency-scoped sum is
 * meaningless without the column, so where it is absent the rule is not offered and a stored one
 * narrows to NOTHING — never ignored, which is the same doctrine `min_loyalty_points` follows.
 *
 * NO RULE SHIPS A THRESHOLD. Every value in a rule is one the merchant typed. "At least how many
 * orders" and "not since when" are marketing policy, and this project does not invent those — the
 * same rule ANA-009 is built on.
 */
final class SegmentDefinition
{
    /**
     * The rules a dynamic segment may be built from.
     *
     * Each entry declares what the merchant must supply, so the form, the validator and the
     * evaluator all read one list rather than three that can drift.
     *
     *   `value`  — 'int'  a whole number the merchant types (a count)
     *            — 'date' a calendar date the merchant picks
     *            — null   the rule takes no value
     *
     *   `needs_capability`
     *            — OPTIONAL. A named capability the rule cannot be evaluated without — a substrate
     *              a vendored module or a first-party programme may or may not have brought with
     *              it. Absent for a rule that depends on nothing.
     *              {@see self::availableRules()} and {@see self::capabilityMet()}.
     */
    public const RULES = [
        'min_orders' => ['value' => 'int', 'label' => 'Has placed at least this many orders'],
        'max_orders' => ['value' => 'int', 'label' => 'Has placed at most this many orders'],
        'ordered_since' => ['value' => 'date', 'label' => 'Has ordered on or after'],
        'not_ordered_since' => ['value' => 'date', 'label' => 'Has NOT ordered on or after'],
        'has_abandoned_cart' => ['value' => null, 'label' => 'Has a basket left behind'],
        /*
         * MKT-005 — THE VIP RULE. «نقاط ولاء وVIP وإحالات» names loyalty points and VIP in one
         * clause, and `create_customer_segments_tables`' own docblock uses "VIP customers" as its
         * worked example of a shared segment — which this vocabulary could not express until now.
         *
         * A SEGMENT RULE AND NOT A SECOND ENGINE: `ARCH-002` forbids one, and a VIP tier IS a saved
         * predicate over customers, which is what a dynamic segment is.
         *
         * CURRENCY-FREE, which is why this rule is offered where a SPEND rule still is not. The
         * paragraph above states the spend problem — a segment cannot refuse a mixed-currency total
         * the way the metric layer does, so it would silently exclude customers whose orders are in
         * another currency. Points carry no denomination, so none of that applies.
         *
         * `needs_capability` IS LOAD-BEARING, AND `GAP-966` IS WHY IT IS A CAPABILITY RATHER THAN A
         * COLUMN. This entry read `'needs' => 'total_club_point'` — the column declared by
         * `packages/workdo/RewardClubPoint/src/database/migrations/2024_04_17_105551_…`, a VENDORED
         * module migration that only runs when that module is installed, and which is ABSENT from
         * this application's own schema. Naming a missing column unconditionally would throw
         * `no such column`, so the gate itself was right.
         *
         * WHAT WAS WRONG WAS WHICH BALANCE IT ASKED ABOUT. `LoyaltyProgramme::substrateAvailable()`
         * is `LoyaltyLedger::available() && ! LoyaltyBalance::available()`, so the state in which
         * that column is absent is precisely the state in which the FIRST-PARTY programme is the
         * authority and shoppers hold real balances. The only expression of «VIP» in the product
         * was therefore unavailable on every store running the programme that works — the same
         * one-of-two-readers fault `GAP-965` fixed one surface along.
         *
         * So the question is *"is ANY loyalty balance observable here"*, which is a capability and
         * not a column, and {@see self::applyLoyaltyPoints()} answers it against whichever
         * programme is in force. The column branch of `capabilityMet()` is gone with its last user
         * rather than left dead: a rule that needs a column can declare a capability that asks for
         * one, and an unused branch in a gate is a loaded gun this project has records of.
         */
        'min_loyalty_points' => [
            'value' => 'int',
            'label' => 'Has at least this many loyalty points',
            'needs_capability' => self::CAPABILITY_LOYALTY_BALANCE,
        ],
        /*
         * MKT-005 (delegated 2026-12-12) -- THE SPEND-BASED VIP TIER, the clause-mate of the loyalty
         * rule above. See the class docblock for why this replaces `J37`/`J381`'s "deliberately not
         * offered", and `applySpend()` for how the currency problem is answered rather than ducked.
         *
         * `value => 'money'` is a STRUCTURED value and the only one in the vocabulary: `fromArray()`
         * reads `['amount' => int, 'currency' => CODE]` from the stored row, where every other rule
         * reads a scalar. A single rule carrying both is right because a threshold without its
         * currency is not a threshold -- "spent at least 500" is meaningless until "500 what" is
         * named -- so the two travel together and are sanitised together.
         */
        'min_spend' => [
            'value' => 'money',
            'label' => 'Has spent at least this much (in one currency)',
            'needs_capability' => self::CAPABILITY_ORDER_CURRENCY,
        ],
    ];

    /**
     * The rules a form may OFFER right now — `RULES` minus the ones whose column is not there.
     *
     * TWO LISTS, DELIBERATELY, AND THEY ANSWER DIFFERENT QUESTIONS:
     *
     *   `RULES`           what a stored definition MAY contain, i.e. what sanitising reads against.
     *   `availableRules()` what a merchant may newly choose.
     *
     * Collapsing them would do real damage in both directions. Sanitising against the narrow list
     * would DELETE a merchant's saved threshold the first time the segment was opened in an
     * environment without the module — and installing the module later would not bring it back,
     * because the row would already have been rewritten. Offering the wide list would let a merchant
     * save a rule that silently matches nobody with nothing on screen to explain it.
     *
     * `Schema::hasColumn()` AND NOT A MODULE CHECK. `module_is_active()` resolves its principal from
     * `Auth::check()` first, so it answers false from a console command or a test body with nobody
     * signed in while the `add_on_managers` row reads true (`CLAUDE.md` §1) — and the thing this
     * rule actually needs is the COLUMN, which outlives the activation either way: a store that
     * installs the module, earns points and then deactivates it still has balances worth segmenting.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function availableRules(): array
    {
        return array_filter(
            self::RULES,
            static fn (array $spec): bool => self::capabilityMet($spec)
        );
    }

    /**
     * IS A LOYALTY BALANCE OBSERVABLE AT ALL — by either programme?
     *
     * Named rather than spelled at the two call sites, because the question is asked by the form
     * gate and by the evaluator and they must not be able to disagree.
     */
    public const CAPABILITY_LOYALTY_BALANCE = 'loyalty_balance';

    /**
     * MKT-005 -- IS A PER-ORDER CURRENCY OBSERVABLE AT ALL?
     *
     * The spend rule sums `orders.final_price` scoped to ONE `orders.currency_code`. The column is
     * declared by a first-party migration (ISO-4217, stamped per order), but it is still asked for
     * rather than assumed: a currency-scoped sum is meaningless where the column is absent, and the
     * safe answer there is to withhold the rule, not to sum across an unknown denomination.
     *
     * `Schema::hasColumn()` AND NOT a module check, for the same reason `CAPABILITY_LOYALTY_BALANCE`
     * reads the schema: `module_is_active()` resolves its principal from `Auth::check()` and answers
     * false from a console command or a test body with nobody signed in, while the column it needs
     * outlives any activation.
     */
    public const CAPABILITY_ORDER_CURRENCY = 'order_currency';

    /** @param array<string, mixed> $spec */
    private static function capabilityMet(array $spec): bool
    {
        if (! isset($spec['needs_capability'])) {
            return true;
        }

        /*
         * EACH CAPABILITY HITS THE SCHEMA, so it is asked once per rule per evaluation rather than
         * per customer row — the callers are a form render and `applyTo()`, both of which run it a
         * fixed number of times. Not memoised on purpose: a static cache would survive
         * `RefreshDatabase` between tests in one process and make the capability answer for the
         * previous test's schema, which is this project's `Cachable` trap in another costume.
         *
         * AN UNKNOWN CAPABILITY IS NOT MET. A rule added later with a capability nobody taught this
         * method is then withheld from the form and narrows to nothing, which is the safe direction
         * — the other way round, a typo in a capability name would make a rule unconditionally
         * available and silently unevaluable.
         */
        return match ((string) $spec['needs_capability']) {
            self::CAPABILITY_LOYALTY_BALANCE => \App\Support\Loyalty\LoyaltyBalance::available()
                || \App\Support\Loyalty\LoyaltyProgramme::substrateAvailable(),
            self::CAPABILITY_ORDER_CURRENCY => Schema::hasColumn('orders', 'currency_code'),
            default => false,
        };
    }

    /**
     * @var array<string, int|string|bool|array{amount:int,currency:string}> rule key => the
     *      merchant's value. A count is an int, a date a string, a valueless rule `true`, and the
     *      `money` rule the `{amount, currency}` pair `fromArray()` sanitised.
     */
    private array $rules;

    private function __construct(array $rules)
    {
        $this->rules = $rules;
    }

    /**
     * Read a stored definition, keeping only what the vocabulary still knows.
     *
     * A malformed, unknown or out-of-range rule is DROPPED rather than refused, because this is the
     * read path: a segment whose row has one stale rule must still list its other rules rather than
     * throwing on a screen the merchant opened to fix it. `isEmpty()` then lets the caller say so.
     */
    public static function fromStored(?string $json): self
    {
        if ($json === null || trim($json) === '') {
            return new self([]);
        }

        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            return new self([]);
        }

        return self::fromArray($decoded);
    }

    /** @param array<mixed> $input */
    public static function fromArray(array $input): self
    {
        $rules = [];

        foreach (self::RULES as $key => $spec) {
            if (! array_key_exists($key, $input)) {
                continue;
            }

            if ($spec['value'] === null) {
                /*
                 * A VALUELESS RULE IS ON OR ABSENT, and only a true-ish marker turns it on. A form
                 * posts an unchecked box as absent, but a hand-written row could carry `false` or
                 * `"0"`, and treating those as "on" would silently widen the segment.
                 */
                if (filter_var($input[$key], FILTER_VALIDATE_BOOLEAN)) {
                    $rules[$key] = true;
                }

                continue;
            }

            if ($spec['value'] === 'int') {
                $count = self::nonNegativeInt($input[$key]);

                if ($count !== null) {
                    $rules[$key] = $count;
                }

                continue;
            }

            if ($spec['value'] === 'money') {
                /*
                 * MKT-005. A MONEY RULE IS A THRESHOLD AND A CURRENCY, OR IT IS NOTHING. `money()`
                 * returns null unless BOTH are usable, and a null is dropped on this read path the
                 * same way a bad count or a bad date is: a half-stated spend rule (an amount with no
                 * currency, or a currency with no positive amount) cannot be evaluated, so it must
                 * not reach a query builder because it is in the row.
                 */
                $money = self::money($input[$key]);

                if ($money !== null) {
                    $rules[$key] = $money;
                }

                continue;
            }

            $date = self::date($input[$key]);

            if ($date !== null) {
                $rules[$key] = $date;
            }
        }

        return new self($rules);
    }

    public function isEmpty(): bool
    {
        return $this->rules === [];
    }

    /** @return array<string, int|string|bool|array{amount:int,currency:string}> */
    public function rules(): array
    {
        return $this->rules;
    }

    /** What goes in the column: the sanitised rules, so a round trip cannot widen a segment. */
    public function toStored(): ?string
    {
        return $this->isEmpty() ? null : json_encode($this->rules);
    }

    /**
     * Narrow a `Customer` query to this store's customers that the rules match.
     *
     * THE STORE IS A PARAMETER AND NOT `getCurrentStore()`. `Customer` IS in
     * `config/tenancy.php`'s `scoped_models`, so a global scope does normally filter it — but
     * `null_tenant => 'open'` means it adds NO predicate when no tenant resolves, which is the case
     * for a console command and for any principal whose `current_store` is unset. A predicate that
     * is present for some callers and absent for others is not a tenant check, so the id is passed
     * in and applied here regardless.
     *
     * RULES COMBINE WITH AND, and that is stated rather than assumed: "at least 2 orders" plus "not
     * since 1 June" means both, which is how a merchant reads a list of conditions. OR would need
     * its own vocabulary (groups) and is not offered, so nothing here has to guess.
     *
     * AN EMPTY DEFINITION MATCHES NOTHING, not everything. A dynamic segment with no rules is
     * unconfigured, and the dangerous reading — "no filter, so all customers" — would silently
     * address a store's entire customer base. `whereRaw('1 = 0')` is a literal with no input.
     */
    public function applyTo(Builder $query, int $storeId): Builder
    {
        $query->where('customers.store_id', $storeId);

        if ($this->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        foreach ($this->rules as $key => $value) {
            match ($key) {
                'min_orders' => $this->applyOrderCount($query, $storeId, '>=', (int) $value),
                'max_orders' => $this->applyOrderCount($query, $storeId, '<=', (int) $value),
                'ordered_since' => $this->applyOrderedSince($query, $storeId, (string) $value, true),
                'not_ordered_since' => $this->applyOrderedSince($query, $storeId, (string) $value, false),
                'has_abandoned_cart' => $this->applyAbandonedCart($query, $storeId),
                'min_loyalty_points' => $this->applyLoyaltyPoints($query, $storeId, (int) $value),
                'min_spend' => $this->applySpend($query, $storeId, (array) $value),
                default => null,
            };
        }

        return $query;
    }

    /**
     * MKT-005 — at least this many loyalty points.
     *
     * TWO THINGS HAPPEN HERE AND BOTH ARE DECISIONS.
     *
     * 1. **AN UNEVALUABLE RULE NARROWS TO NOTHING, IT IS NEVER IGNORED.** With `RewardClubPoint`
     *    not installed the column is absent, and this method cannot answer. Skipping it would leave
     *    the segment as whatever the OTHER rules allow — so a merchant who asked for "at least 2
     *    orders AND at least 500 points" would be handed, and could message, every two-order
     *    customer in the store. That is exactly the failure this class's docblock forbids for an
     *    empty definition ("the dangerous reading — no filter, so all customers"), so it gets the
     *    same answer: `1 = 0`, a literal with no input.
     *
     * 2. **A NULL BALANCE IS ZERO POINTS, AND SQL DOES NOT THINK SO.** A customer who never earned
     *    holds NULL, and `NULL >= 0` is NULL, i.e. excluded — so "at least zero points" would omit
     *    precisely the customers it plainly includes. That is the `max_orders` lesson in another
     *    column (`whereHas(..., '<=', N)` needs a related row to be false about), and it is handled
     *    the same way: explicitly, at the one threshold where it can matter. `orWhereNull` rather
     *    than a `COALESCE` fragment, because this class takes no SQL text from anywhere.
     */
    private function applyLoyaltyPoints(Builder $query, int $storeId, int $points): void
    {
        if (! self::capabilityMet(self::RULES['min_loyalty_points'])) {
            $query->whereRaw('1 = 0');

            return;
        }

        if (\App\Support\Loyalty\LoyaltyBalance::available()) {
            $query->where(function ($inner) use ($points): void {
                $inner->where('customers.total_club_point', '>=', $points);

                if ($points <= 0) {
                    $inner->orWhereNull('customers.total_club_point');
                }
            });

            return;
        }

        /*
         * `GAP-966` — THE FIRST-PARTY TIER, OVER A BALANCE THAT IS NOT STORED ANYWHERE.
         *
         * `LoyaltyProgramme::balanceFor()` is the sum of this source's own signed deltas, by the
         * one-authority invariant: there is no first-party balance column to compare with, so the
         * predicate is an aggregate over the log. That has the property a stored tier column could
         * not have — membership follows a reversal with nothing to recompute, which
         * `VipLoyaltySegmentFirstPartyTest` drives through a real exchange.
         *
         * THREE PREDICATES, EACH ONE LOAD-BEARING AND EACH THE SAME AS `balanceFor()`'s, so the
         * tier and the figure on the merchant's screen cannot disagree:
         *
         *   `store_id`  — this model is absent from `config/tenancy.php`'s `scoped_models`, so NO
         *                 global scope filters it for ANY principal, and `customers.id` values
         *                 repeat across tenants in a shared database. The store is `applyTo()`'s
         *                 parameter and never `getCurrentStore()`.
         *   `source`    — the same table holds the VENDORED observer's rows, whose deltas describe
         *                 the OTHER balance. Summing both would invent a third figure that belongs
         *                 to neither programme.
         *   the SUM     — the threshold is a balance, not a number of movements.
         *
         * A ZERO THRESHOLD NARROWS NOTHING, which is the vendored branch's `orWhereNull` in the
         * shape this branch has. A customer who never earned contributes no group to the aggregate,
         * so the subquery would omit precisely the customers "at least zero points" plainly
         * includes — the `max_orders` lesson a third time.
         *
         * THE ONE RAW FRAGMENT IS A CONSTANT WITH A BOUND PARAMETER, and it is here because an
         * aggregate comparison has no builder spelling: `having()` names a column. Nothing from the
         * stored definition reaches it — `$points` is coerced by `nonNegativeInt` and bound, never
         * interpolated — so the statement is static for the raw-SQL census, which is the property
         * that census asks about.
         */
        if ($points <= 0) {
            return;
        }

        $query->whereIn('customers.id', function ($sub) use ($storeId, $points): void {
            $sub->from('loyalty_point_transactions')
                ->where('store_id', $storeId)
                ->where('source', \App\Support\Loyalty\LoyaltyProgramme::SOURCE)
                ->groupBy('customer_id')
                ->havingRaw('SUM(points_delta) >= ?', [$points])
                ->select('customer_id');
        });
    }

    /**
     * MKT-005 -- SPENT AT LEAST `$amount` IN ONE NAMED CURRENCY. Three things happen here and each
     * is a decision the class docblock sets out.
     *
     * 1. **AN UNEVALUABLE RULE NARROWS TO NOTHING, NEVER IGNORED — one refusal, two routes to it.**
     *    Either the capability is absent (no `orders.currency_code`, so the sum cannot be scoped to
     *    a denomination) or the stored pair is malformed (`fromArray()` only ever stores a
     *    well-formed `{amount, currency}`, but `applyTo()` is public and a future caller could hand
     *    it a hand-built definition). Both converge on a single `1 = 0` — the same answer an empty
     *    definition and the loyalty rule give, and for the same reason: skipping the rule would
     *    leave the segment as whatever the OTHER rules allow and hand the merchant a VIP list on no
     *    spend evidence at all. ONE `whereRaw` rather than two, so the refusal reads once and the
     *    raw-SQL census counts one static refusal here.
     *
     * 2. **THE CURRENCY IS A BOUND PREDICATE APPLIED BEFORE THE SUM, which is the whole of the
     *    currency answer.** The subquery sums `orders.final_price` only over rows whose
     *    `currency_code` equals the merchant's chosen code, so it is a per-currency sum by
     *    construction -- the mixed total the metric layer refuses is never built, and a customer's
     *    spend in a SECOND currency cannot be added in. The only projection fragment is the constant
     *    `COALESCE(SUM(orders.final_price), 0)`; `$amount` is bound by `where(..., '>=', $amount)`
     *    and `$currency` by `where('orders.currency_code', $currency)`, so nothing from the stored
     *    definition is interpolated and both raw fragments are static for the raw-SQL census.
     *
     * `is_guest = 0` AND `store_id`, exactly as {@see orderCount()}: a guest checkout carries a
     * `customer_id` that is not a customer, and `orders` is absent from `scoped_models` so no global
     * scope adds the store for any principal. `$amount >= 1` is guaranteed by {@see money()}, so a
     * customer with no order in this currency (SUM coalesced to 0) falls below any threshold and is
     * out -- which is correct for a spend tier and sidesteps the `NULL >= 0` trap the loyalty rule
     * handles explicitly, because a spend threshold is never zero.
     *
     * @param  array<string, mixed>  $value  the `{amount, currency}` pair
     */
    private function applySpend(Builder $query, int $storeId, array $value): void
    {
        $money = self::capabilityMet(self::RULES['min_spend']) ? self::money($value) : null;

        if ($money === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $amount = $money['amount'];
        $currency = $money['currency'];

        // DATA-007: a reissue (OrderReplacement) copies final_price onto a second row, so this
        // customer-history figure must count it ONCE. Order::withoutReissues() adds
        // whereNull('orders.replaced_order_id'); imported history is kept -- it is real spend.
        $spend = static function ($sub) use ($storeId, $currency): void {
            Order::withoutReissues(
                $sub->selectRaw('COALESCE(SUM(orders.final_price), 0)')
                    ->from('orders')
                    ->whereColumn('orders.customer_id', 'customers.id')
                    ->where('orders.store_id', $storeId)
                    ->where('orders.is_guest', 0)
                    ->where('orders.currency_code', $currency)
            );
        };

        $query->where($spend, '>=', $amount);
    }

    /**
     * Orders counted in THIS store only, and `is_guest = 0` on purpose.
     *
     * `orders.customer_id` is an `integer` with a DEFAULT OF 0 and a sibling `is_guest` flag, so a
     * guest checkout carries a customer_id that is not a customer. Counting guest rows would
     * attribute a stranger's order to whichever customer happens to hold that id -- and customer
     * ids are reused across tenants in a shared database, which is how a cross-tenant read has
     * happened in this codebase before.
     *
     * A CORRELATED SUBQUERY AND NOT `whereHas`, because `Customer` DECLARES NO `orders` RELATION --
     * checked, not assumed: the model has no `orders()`, `carts()` or `wishlist()` method at all, so
     * `whereHas('orders', ...)` would throw. The subquery also puts the `store_id` predicate in
     * plain sight next to the join condition, which is the shape this codebase keeps getting wrong
     * when a predicate sits on the far side of a relation.
     */
    private function orderCount(int $storeId): \Closure
    {
        return static function ($sub) use ($storeId): void {
            $sub->selectRaw('count(*)')
                ->from('orders')
                ->whereColumn('orders.customer_id', 'customers.id')
                ->where('orders.store_id', $storeId)
                ->where('orders.is_guest', 0);
        };
    }

    private function applyOrderCount(Builder $query, int $storeId, string $operator, int $count): void
    {
        if ($operator === '>=' && $count <= 0) {
            /*
             * "At least 0 orders" is every customer in the store. Returning early rather than
             * adding a predicate that is always true keeps the intent readable -- and the rule is
             * still honoured, because the store predicate is applied by `applyTo()` regardless.
             */
            return;
        }

        /*
         * A COUNT COMPARISON, not an existence test, and the difference decides whether "at most N
         * orders" includes the people who have never ordered. `whereHas(..., '<=', N)` requires at
         * least one related row, so it would silently skip exactly the customers a merchant most
         * wants to reach. A count subquery answers 0 for them and 0 <= N is true.
         *
         * `$operator` is one of two literals chosen by `applyTo()`'s `match`, never caller input.
         */
        $query->where($this->orderCount($storeId), $operator, $count);
    }

    private function applyOrderedSince(Builder $query, int $storeId, string $date, bool $has): void
    {
        $recent = static function ($sub) use ($storeId, $date): void {
            $sub->selectRaw('1')
                ->from('orders')
                ->whereColumn('orders.customer_id', 'customers.id')
                ->where('orders.store_id', $storeId)
                ->where('orders.is_guest', 0)
                ->whereDate('orders.order_date', '>=', $date);
        };

        /*
         * `whereNotExists` FOR THE NEGATIVE, which is what makes "has NOT ordered since" include a
         * customer with no orders at all. A `whereDate(..., '<', $date)` would not: it needs a row
         * to be false about, so it would quietly report a store's dormant customers as active.
         */
        $has ? $query->whereExists($recent) : $query->whereNotExists($recent);
    }

    private function applyAbandonedCart(Builder $query, int $storeId): void
    {
        /*
         * `carts` is the basket table and a row in it IS a basket left behind -- the merchant's
         * abandoned-cart screen reads the same rows. Store-scoped explicitly: `Cart` is allowlisted
         * in `config/tenancy.php`, but the scope adds no predicate when no tenant resolves, and
         * `carts.customer_id` is an `integer` whose ids are reused across tenants.
         */
        $query->whereExists(static function ($sub) use ($storeId): void {
            $sub->selectRaw('1')
                ->from('carts')
                ->whereColumn('carts.customer_id', 'customers.id')
                ->where('carts.store_id', $storeId);
        });
    }

    /**
     * MKT-005 -- A SPEND THRESHOLD AND ITS CURRENCY, OR NULL.
     *
     * Null unless the input is an array carrying BOTH a positive whole-number amount AND a value
     * `CurrencySymbol::code()` accepts as a currency code. Partial input (an amount with no currency,
     * a currency with no amount, a zero or negative amount) is null, because a spend rule that cannot
     * name its denomination or its bound is not a rule -- the sanitise-on-read discipline the whole
     * class follows.
     *
     *   AMOUNT is a WHOLE NUMBER and not a decimal, matching every other numeric rule in the
     *   vocabulary and keeping `SUM(final_price) >= amount` well-defined; "500" means "at least
     *   500.00". The cap is a billion rather than `nonNegativeInt`'s 100,000, because a VIP spend
     *   threshold in a low-denomination currency is legitimately large, while a figure past a billion
     *   is a typo, not a tier.
     *
     *   AMOUNT MUST BE POSITIVE (>= 1). A zero spend threshold would mean "spent at least nothing",
     *   i.e. every customer who ordered in the currency, which is not a tier -- and it would reopen
     *   the `NULL >= 0` question the loyalty rule has to handle. A spend tier is a positive amount by
     *   decision, so {@see applySpend()} never meets a zero.
     *
     *   CURRENCY goes through `CurrencySymbol::code()`, this application's one definition of "is a
     *   currency code" (`Metric::currencyBucketKey()` uses the same), which cleans and upper-cases a
     *   three-letter code and returns '' for anything else. The stored code is therefore always the
     *   canonical upper-case form, so the bound `WHERE orders.currency_code = ?` compares like with
     *   like.
     *
     * @return array{amount:int,currency:string}|null
     */
    private static function money($value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $amount = self::nonNegativeInt($value['amount'] ?? null, 1_000_000_000);

        if ($amount === null || $amount < 1) {
            return null;
        }

        $currency = CurrencySymbol::code($value['currency'] ?? null);

        if ($currency === '') {
            return null;
        }

        return ['amount' => $amount, 'currency' => $currency];
    }

    /**
     * A count may be 0 — "has never ordered" is a real rule — but never negative.
     *
     * `$max` is a parameter so the spend threshold can share this coercion with a far higher ceiling
     * ({@see money()}): the whole-number parsing, the `is_bool`/`''`/non-numeric guard and the
     * lower bound are identical, and only the upper bound differs. The default is the count rules'
     * 100,000 — a count in the millions is a typo, not a segment.
     */
    private static function nonNegativeInt($value, int $max = 100000): ?int
    {
        if (is_bool($value) || $value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $count = (int) $value;

        return ($count >= 0 && $count <= $max) ? $count : null;
    }

    /**
     * A calendar date, normalised, or null.
     *
     * `Carbon::createFromFormat('Y-m-d', ...)` fills the unspecified time components FROM THE
     * CURRENT CLOCK — measured in this repository at 14:22:48, where `2026-11-18` parsed as
     * `2026-11-18 14:22:48`, so an un-normalised bound moved through the day and a filter's answer
     * depended on when the merchant looked. `startOfDay()` and a strict format check both matter.
     */
    private static function date($value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $date = \Carbon\CarbonImmutable::createFromFormat('Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }

        /*
         * Carbon ROLLS a date like `2026-02-30` forward to 1 March rather than refusing it, so the
         * round trip is compared: a value that does not spell itself back was not a date.
         */
        return $date->toDateString() === $value ? $date->startOfDay()->toDateString() : null;
    }
}
