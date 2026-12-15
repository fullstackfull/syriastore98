<?php

namespace App\Support\SupportAccess;

use App\Models\Store;
use App\Models\SupportAccessGrant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * `SUPPORT-004`'s FOURTH CLAUSE — A READ SURFACE THAT HONOURS A NARROW SCOPE.
 * =================================================================================================
 *
 * WHAT WAS MISSING, IN THE WORDS OF THE TWO DOCUMENTS THAT NAMED IT.
 * `PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md`, "what is NOT built", item 4: *"Read surfaces that
 * honour a narrow scope. The narrow scopes are expressible, consentable and refused at the
 * impersonation door, but no surface yet SERVES a scoped grant."* And
 * {@see SupportAccessScope}'s own header: *"Narrower scopes are enforced by whichever read surface
 * consults the gate with that scope name; the only door wired today is impersonation."*
 *
 * SO THE SCOPE COLUMN WAS HALF A CONTROL. It could refuse — a grant for `orders` is refused at the
 * impersonation door — and it could authorise nothing, because no door asked it a positive
 * question. That is exactly the failure `SUPPORT-005`'s row names for the duration ceiling:
 * *"a number in a column, which is the 'stores a scope nothing reads' failure"*. Its practical
 * consequence was worse than a dead column: with nothing served by a narrow grant, every real
 * support interaction had to ask for `full`, which is impersonation — so the mechanism's own
 * vocabulary pushed every request to the widest setting it offers, and «محدد» (*scoped*) was
 * decorative in the direction that matters.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS SERVES, AND THE ONE SCOPE IT DELIBERATELY REFUSES TO SERVE
 * -------------------------------------------------------------------------------------------------
 *
 * Three slices: `orders`, `catalogue`, `customers`. Each is READ-ONLY, bounded, and confined to the
 * grant's own store by an explicit predicate.
 *
 * **`settings` IS NOT SERVED, AND THAT IS A RECORDED DECISION RATHER THAN AN OMISSION.** The
 * `settings` table is a name/value store whose key set is OPEN: `SettingController` writes
 * `$request->all()` into it at five call sites, and `app/` alone reads **315** distinct setting
 * names. Gateway credentials live in exactly that table. So neither shape of reader is honest:
 *
 *   - a reader over the whole key set is a credential-disclosure surface, and no denylist can be
 *     complete over a key set the product itself extends from request input — CLAUDE.md's
 *     *"a list of dangerous spellings is always short by the one nobody thought of"*; and
 *   - a reader over a hand-picked allowlist silently stops showing whatever is added next, so it
 *     reads as a complete view of a store's settings while being an arbitrary subset — a support
 *     person would draw conclusions from an absence that is an artefact of the list.
 *
 * CLAUDE.md's rule is to enumerate the safe set; where a safe set cannot be enumerated and kept
 * true, the honest answer is to serve nothing and say so. So a `settings` grant stays exactly what
 * it is today — consentable, and refused at every door — and the console says that in words rather
 * than rendering an empty page a reader would mistake for "this store has no settings".
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY `full` IS SERVED HERE TOO
 * -------------------------------------------------------------------------------------------------
 *
 * {@see SupportAccessScope::covers()} makes `full` satisfy every request, so a `full` grant opens
 * all three slices. That grants nothing new: `full` is the only scope that admits impersonation,
 * and an operator who may sign in AS the merchant can already read every one of these rows through
 * the merchant's own screens. Refusing it here would make the narrow surface unavailable to the
 * widest grant, which reads as a rule and is only a quirk.
 *
 * -------------------------------------------------------------------------------------------------
 *  TENANCY IS EXPLICIT, AND NOT ONE READ LEANS ON A SCOPE
 * -------------------------------------------------------------------------------------------------
 *
 * `Order` and `Product` are in NEITHER `config/tenancy.php`'s `scoped_models` nor registered with
 * `StoreScope`, so they add no predicate for any principal; `Customer` IS scoped, and for the
 * platform operator `StoreScope` returns `MODE_SUPER_ADMIN` and adds no predicate either. With
 * `null_tenant => 'open'` there is no third case where the scope would help. So every query here
 * is `DB::table()` with `where('store_id', …)` written out, taken from the GRANT's row and never
 * from request input — CLAUDE.md's standing rule, and the one the whole support-access mechanism
 * exists to make true for the operator.
 *
 * `DB::table()` rather than Eloquent on purpose, for a reader: these are display rows, nothing is
 * written, and a builder read cannot serve a mutated cached model. (The converse — a builder WRITE
 * leaving Eloquent reads stale — is the hazard CLAUDE.md records, and there are no writes here.)
 */
final class SupportAccessConsole
{
    /** The orders slice: what was ordered and what happened to it, with no shopper identity in it. */
    public const SLICE_ORDERS = SupportAccessScope::ORDERS;

    /** The catalogue slice: the store's products, their prices and their stock. */
    public const SLICE_CATALOGUE = SupportAccessScope::CATALOGUE;

    /** The customers slice: the shoppers registered with this store. */
    public const SLICE_CUSTOMERS = SupportAccessScope::CUSTOMERS;

    /**
     * How many rows a slice shows.
     *
     * A SUPPORT VIEW IS A LOOK AT A STORE, NOT AN EXPORT OF IT. The ceiling is stated on the screen
     * rather than hidden, because a reader who does not know a list is cut will read the oldest row
     * shown as the oldest row there is. It is also what keeps a grant from being a bulk extraction
     * channel: the merchant consented to support being shown their orders, and 50 of them is a look.
     */
    public const ROW_LIMIT = 50;

    /**
     * The `door` values this surface writes into the use trail, one per slice.
     *
     * DISTINCT VALUES RATHER THAN ONE `console` PLUS A SECOND KEY, because `door` is the trail's own
     * CLOSED vocabulary — {@see SupportAccessTrail::SHOWN_DETAILS} prints it and
     * {@see SupportAccessTrail::detailValue()} gives every value a sentence, asserted by
     * `SupportAccessTrailTest::test_every_closed_vocabulary_value_has_a_sentence`. A key that is not
     * in the shown set is dropped from the merchant's screen, so `['door' => 'console', 'slice' =>
     * 'orders']` would have told the merchant that support read *something*. The whole promise of
     * `recordUse()` is *"a merchant gets a list rather than a yes"*, and which slice was opened is
     * the content of that list.
     */
    public const DOORS = [
        self::SLICE_ORDERS => 'console_orders',
        self::SLICE_CATALOGUE => 'console_catalogue',
        self::SLICE_CUSTOMERS => 'console_customers',
    ];

    /**
     * The slices this surface serves, in the order the screen offers them.
     *
     * Derived from {@see DOORS} rather than written twice: a slice with no door value would record
     * no readable use, which is the one property this surface may not ship without.
     *
     * @return array<int, string>
     */
    public static function slices(): array
    {
        return array_keys(self::DOORS);
    }

    public static function servesSlice(?string $slice): bool
    {
        return $slice !== null && array_key_exists($slice, self::DOORS);
    }

    /**
     * Is this scope one the console can never serve? — `settings` today.
     *
     * Asked positively so the screen can SAY SO for such a grant instead of listing it with no
     * link, which reads as a bug. A scope the vocabulary does not know at all is neither served nor
     * "unservable": it is unknown, and {@see SupportAccessScope::isKnown()} is that question.
     */
    public static function isKnownButUnserved(?string $scope): bool
    {
        return SupportAccessScope::isKnown($scope)
            && ! self::servesSlice($scope)
            && $scope !== SupportAccessScope::FULL;
    }

    /**
     * Which slices a grant opens: its own, or all three for `full`, or none.
     *
     * ASKED THROUGH {@see SupportAccessScope::covers()} AND NOT BY COMPARING STRINGS, so the one
     * place that decides what a scope covers stays the one place. A hierarchy added there — the
     * class says there is none today and why — would be honoured here without an edit.
     *
     * @return array<int, string>
     */
    public static function slicesFor(?string $grantedScope): array
    {
        return array_values(array_filter(
            self::slices(),
            fn (string $slice) => SupportAccessScope::covers($grantedScope, $slice)
        ));
    }

    /**
     * The grants this operator can actually open right now.
     *
     * THE GRANTEE PREDICATE IS THE PRINCIPAL'S OWN ID, and the liveness question is the gate's, not
     * a re-reading of the columns: `grantIsActive()` is where consent, revocation, expiry, the
     * emergency approval rule and the per-kind ceiling all live, and a second opinion assembled
     * here would be a second place for them to be right today and wrong after the next change.
     *
     * NO SCHEMA, NO GRANTS — the migration is `SUPPORT-004` (c)'s owner escalation and is not
     * applied to production, so this surface must answer "nothing" there rather than 500. That is
     * the live defect `SupportAccessGate::activeGrant()` records fixing on the impersonation door.
     *
     * @return Collection<int, SupportAccessGrant>
     */
    public static function openableGrants(User $operator): Collection
    {
        if (! SupportAccessSchema::isApplied()) {
            return new Collection;
        }

        return SupportAccessGrant::query()
            ->where('grantee_id', $operator->id)
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->filter(fn (SupportAccessGrant $grant) => SupportAccessGate::grantIsActive($grant, (string) $grant->scope))
            ->values();
    }

    /**
     * The store names for a set of grants, keyed by id.
     *
     * `withoutGlobalScopes()` because `Store` carries none that would help and the question is
     * deliberately platform-wide: these are stores the operator holds a live grant over, which is
     * the only reason they are named at all.
     *
     * @param  Collection<int, SupportAccessGrant>  $grants
     * @return Collection<int, string>
     */
    public static function storeNames(Collection $grants): Collection
    {
        return Store::withoutGlobalScopes()
            ->whereIn('id', $grants->pluck('store_id')->filter()->unique()->all())
            ->pluck('name', 'id');
    }

    /**
     * One slice of one store, as display rows.
     *
     * THE CALLER HAS ALREADY BEEN AUTHORISED AND THIS METHOD DOES NOT RE-ASK — said plainly, because
     * a reader that looked authorising and was not is worse than one that obviously is not. The
     * authorisation is {@see \App\Http\Controllers\SupportAccessConsoleController::show()}'s three
     * clauses, and this is given a store id that came off the grant row they checked.
     *
     * @return array{rows: list<object>, truncated: bool, total: int}
     */
    public static function slice(string $slice, int $storeId): array
    {
        if (! self::servesSlice($slice) || $storeId < 1) {
            return ['rows' => [], 'truncated' => false, 'total' => 0];
        }

        $query = match ($slice) {
            self::SLICE_ORDERS => DB::table('orders')
                ->where('store_id', $storeId)
                ->orderByDesc('id')
                ->select([
                    'id',
                    'product_order_id',
                    'order_date',
                    'payment_type',
                    'payment_status',
                    'delivered_status',
                    'final_price',
                    /*
                     * THE ORDER'S OWN RECORDED CURRENCY, AND NOT THE ACTING PRINCIPAL'S.
                     *
                     * `orders` carries `currency_code` and `currency_symbol` per row, so the amount
                     * can be printed in the currency the shopper was charged in. Formatting it
                     * through the admin's currency helper would read the ACTING principal's resolved
                     * store, which for the platform operator is a hardcoded `1`
                     * (`app/Helper/helper.php`) — so every merchant's totals would be labelled with
                     * store 1's symbol. An amount with the wrong currency beside it is worse than an
                     * amount with none, because it reads as a fact.
                     */
                    'currency_code',
                    'currency_symbol',
                    'created_at',
                ]),
            self::SLICE_CATALOGUE => DB::table('products')
                ->where('store_id', $storeId)
                ->orderByDesc('id')
                ->select([
                    'id',
                    'name',
                    'price',
                    'sale_price',
                    'product_stock',
                    'stock_status',
                    'status',
                    'created_at',
                ]),
            self::SLICE_CUSTOMERS => DB::table('customers')
                ->where('store_id', $storeId)
                /*
                 * SOFT-DELETED SHOPPERS ARE NOT SHOWN, AND THIS PREDICATE IS WHY THE READ IS NOT
                 * JUST A SELECT. `customers` has `deleted_at` and the model carries
                 * `SoftDeletingScope`; `DB::table()` reaches the model layer not at all, so without
                 * this line the console would show support a set of people the MERCHANT cannot see
                 * on their own screen. The merchant consented to support seeing their customers —
                 * the ones they have, not the ones they removed. `orders` and `products` have no
                 * `deleted_at` at all (measured against the built schema), so neither needs one.
                 */
                ->whereNull('deleted_at')
                ->orderByDesc('id')
                ->select([
                    'id',
                    'first_name',
                    'last_name',
                    'email',
                    'mobile',
                    'status',
                    'created_at',
                ]),
        };

        /*
         * THE TOTAL IS COUNTED SEPARATELY SO THE CUT CAN BE STATED HONESTLY. "50 of 2,310" and "50"
         * are different facts to a support person deciding whether what they are looking at is the
         * whole picture, and `count($rows)` can only ever tell them the second.
         */
        $total = (int) (clone $query)->count();

        $rows = $query->limit(self::ROW_LIMIT)->get()->all();

        return [
            'rows' => $rows,
            'truncated' => $total > self::ROW_LIMIT,
            'total' => $total,
        ];
    }
}
