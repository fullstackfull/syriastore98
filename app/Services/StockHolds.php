<?php

namespace App\Services;

use App\Support\Commerce\BackorderPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * `INV-002` — THE RESERVATION LEDGER. UNITS PROMISED TO SOMETHING THAT HAS NOT TAKEN THEM YET.
 * =================================================================================================
 *
 * Plan text, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md` §04-B:
 *
 *     INV-002  مصدر موحد للكميات الفعلية والمحجوزة والمتاحة.
 *              A single source for actual, reserved and available quantities
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS IS NOT, AND IT IS THE FIRST THING TO SAY ABOUT IT
 * -------------------------------------------------------------------------------------------------
 *
 * **IT IS NOT A SECOND STOCK TOTAL AND IT IS NOT IN THE SALE GATE.**
 * `ProductStockService`'s conditional `UPDATE ... WHERE product_stock >= ?` remains the only thing
 * that decides whether a sale proceeds, and the four mutation methods of that service remain the
 * only writers of `products.product_stock` / `product_variants.stock`. Nothing here is consulted by
 * either. So a hold cannot fail a checkout that is already under way, and no figure here can
 * disagree with the column, because no figure here is a stock total.
 *
 * What a hold changes is what a READER is told is available, and what the NEXT hold may claim:
 *
 *     available = max(0, recorded − held)
 *
 * computed in exactly one place — {@see \App\Support\Commerce\InventoryQuantities::availableUnits()}
 * — which every reader calls. **With no holds that is `max(0, recorded)`, byte-identical to the
 * behaviour before this ledger existed**, which is the requirement the instruction of 2026-12-06
 * states in those terms: the absence of holds must mean available equals actual. `StockHoldLedgerTest`
 * asserts that control positively rather than leaving it as prose.
 *
 * -------------------------------------------------------------------------------------------------
 *  EVERY HOLD NAMES THE THING THAT JUSTIFIES IT, AND EVERY HOLD EXPIRES
 * -------------------------------------------------------------------------------------------------
 *
 * The failure mode of a reservation ledger is not a wrong number, it is **a hold nobody can account
 * for**. Once a row exists that no event will ever end, nobody dares release it, and the shop slowly
 * stops selling goods it physically has — a fault with nothing missing anywhere to find. So:
 *
 *   * a hold carries `holder_type` + `holder_id`, the thing it is for, out of {@see HOLDER_TYPES};
 *   * a hold carries an OWNER (`held_by`, a `users.id`) wherever a person placed it;
 *   * a hold carries an EXPIRY, and {@see place()} refuses one without it;
 *   * **expiry is honoured ON READ, not by a sweep.** {@see activeFor()} filters on it, so the day a
 *     hold lapses it simply stops counting — no cron, no migration, no job that can be not running.
 *     The same posture `BackorderPromises::promises()` takes towards a promised date that has passed;
 *   * and {@see release()} is keyed on that same pair, so the event that ends a hold can always find
 *     it without knowing its id.
 *
 * **A NULL `expires_at` COUNTS AS EXPIRED, NOT AS FOREVER.** This code cannot create one — the
 * column is nullable only because a `timestamp NOT NULL` with no default is promoted to
 * `ON UPDATE CURRENT_TIMESTAMP` on a server with `explicit_defaults_for_timestamp` off — so the
 * schema's tolerance fails safe in the direction that releases stock rather than withholds it.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE OVERSELL VOCABULARY IS NOT RE-DECIDED HERE
 * -------------------------------------------------------------------------------------------------
 *
 * Whether units may be held BEYOND what is recorded is the same question as whether they may be
 * sold beyond it, so it is asked in the same place: {@see BackorderPolicy::permitsOversell()}, which
 * `J74` governs. A product that refuses backorders refuses a hold it cannot cover; one whose
 * merchant explicitly permitted them may be held past zero, because the merchant has already said
 * that selling past zero is acceptable for that product. A second rule here would be a second
 * oversell vocabulary for one column, which `ARCH-002` forbids.
 *
 * -------------------------------------------------------------------------------------------------
 *  NO ELOQUENT MODEL, AND THE REASONS ARE MEASURED
 * -------------------------------------------------------------------------------------------------
 *
 * The three {@see StockMovement} gives, and all three bite harder here: most of `app/Models/` is
 * `Cachable`, and a hold written and read back inside one request would be served pre-write — which
 * for a ledger whose whole purpose is *how much is already promised* is the difference between
 * refusing a second hold and granting it twice; `BelongsToStore` would register a `StoreScope` that
 * adds NO predicate while `getGlobalScopes()` reported one, because `StoreScope::isActiveFor()`
 * short-circuits for a model absent from `config/tenancy.php`'s `scoped_models`; and
 * `ClaudeMdCachableModelClaimTest` asserts CLAUDE.md's figures against `glob('app/Models/*.php')`,
 * so a new file there reddens a required CI test.
 *
 * Every statement names `store_id` explicitly. `Product` is not in `scoped_models`, so nothing
 * supplies a tenant predicate for free, and the store id always arrives from an authorised caller or
 * from the product row — never from request input, which CLAUDE.md records as having produced four
 * separate defects. **A VARIANT'S STORE IS READ FROM ITS PRODUCT AND NEVER FROM
 * `product_variants.store_id`**, which is `->nullable()`: a null tenant column read as a tenant
 * predicate is the `null_tenant => 'open'` leak in a different costume.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE TABLE IS DEVELOPMENT-AND-TEST ONLY, AND {@see available()} IS WHAT KEEPS THAT HONEST
 * -------------------------------------------------------------------------------------------------
 *
 * No production migration is authorised, so in production the table does not exist. Every method
 * here answers as though the store holds no holds — which is exactly the pre-ledger behaviour — and
 * never raises. A caller that treated a missing table as an error would turn an un-migrated
 * installation into a 500 on the stock screen; one that treated it as "zero held" without saying so
 * would be making a claim it cannot support, which is why {@see available()} is public and the
 * screen prints what it answers.
 *
 * @see \App\Support\Commerce\InventoryQuantities  the single source that composes this with the column
 * @see \App\Services\ProductStockService           the only writer of the actual figure
 * @see \Tests\Unit\Commerce\StockHoldLedgerTest
 * @see \Tests\Feature\Commerce\StockHoldScreenTest
 */
final class StockHolds
{
    private const TABLE = 'product_stock_holds';

    /** The variant id a simple product's line carries in a {@see lineKey()}. */
    public const NO_VARIANT = 0;

    /** A merchant has promised these units to somebody, in their own words. */
    public const HOLDER_MERCHANT_COMMITMENT = 'merchant_commitment';

    /** Units set aside for an order that is waiting to be fulfilled. */
    public const HOLDER_ORDER_FULFILMENT = 'order_fulfilment';

    /**
     * Units a shopper has in a basket.
     *
     * **DECLARED, AND NOT YET PLACED BY ANY DOOR IN THIS REPOSITORY.** The vocabulary carries it and
     * {@see release()} honours it, so a cart-side producer needs no schema change and no change here
     * — but no code places one today, and saying so is the point: a holder type with a producer
     * nobody wrote is how a ledger acquires rows nothing will ever end. `INV-005` is also why it is
     * not urgent: stock is decremented at ORDER CONFIRMATION, not at add-to-cart, so a basket holds
     * nothing today and the platform's behaviour is unchanged by this absence.
     */
    public const HOLDER_CART_LINE = 'cart_line';

    /** Units on an order whose money has not arrived. Declared; see {@see HOLDER_CART_LINE}. */
    public const HOLDER_UNPAID_ORDER = 'unpaid_order';

    /** @var list<string> the whole vocabulary. A holder type outside it is refused. */
    public const HOLDER_TYPES = [
        self::HOLDER_MERCHANT_COMMITMENT,
        self::HOLDER_ORDER_FULFILMENT,
        self::HOLDER_CART_LINE,
        self::HOLDER_UNPAID_ORDER,
    ];

    /** The two a merchant places by hand, from the stock screen. */
    public const MERCHANT_HOLDER_TYPES = [
        self::HOLDER_MERCHANT_COMMITMENT,
        self::HOLDER_ORDER_FULFILMENT,
    ];

    /**
     * The furthest ahead a hold may be kept, in days.
     *
     * A bound rather than none, for the reason the whole class exists: an unbounded hold is a hold
     * nobody will ever end. Ninety days is past any legitimate layaway or restock commitment and
     * short enough that a mistyped year lapses rather than withholding stock for a century.
     */
    public const MAX_DAYS = 90;

    public const MALFORMED = 'malformed_hold';

    public const UNKNOWN_HOLDER_TYPE = 'unknown_holder_type';

    public const UNKNOWN_PRODUCT = 'unknown_product';

    public const FOREIGN_PRODUCT = 'product_belongs_to_another_store';

    public const UNKNOWN_VARIANT = 'unknown_variant';

    public const NOT_ENOUGH_AVAILABLE = 'not_enough_available_to_hold';

    public const NO_EXPIRY = 'a_hold_must_expire';

    public const EXPIRY_IN_THE_PAST = 'expiry_is_not_in_the_future';

    public const EXPIRY_TOO_FAR_AHEAD = 'expiry_is_too_far_ahead';

    public const LEDGER_UNAVAILABLE = 'hold_ledger_not_installed';

    public const NOTHING_TO_RELEASE = 'no_such_hold';

    /**
     * A HOLD THAT EXISTS IN ANOTHER TENANT'S STORE.
     *
     * Added 2026-12-06 because `refusalPhrase()` became the one vocabulary and BOTH release doors
     * were spelling this sentence out themselves -- found by the place door's own census, in code
     * written the same day. `release()` never returns it (it returns a row count); it is the
     * CALLER's outcome, named here so the sentence has one home.
     */
    public const FOREIGN_HOLD = 'hold_belongs_to_another_store';

    /**
     * Is the ledger installed at all?
     *
     * **This is the method that keeps the development-and-test status honest.** In production the
     * table does not exist, every read answers zero, and a caller must be able to say *"this
     * installation has no hold ledger"* rather than *"nothing is held"*. `StockMovement::available()`
     * exists for the same reason and the same `D-15` rule: absence of a record is reported as
     * absence of a record.
     */
    public static function available(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable $theSchemaIsUnreadable) {
            return false;
        }
    }

    /** The key for a product / variant pair. The same shape `InventoryQuantities::key()` uses. */
    public static function lineKey(int $productId, int $variantId = self::NO_VARIANT): string
    {
        return $productId . ':' . $variantId;
    }

    /**
     * THE MERCHANT-FACING PHRASE FOR A HOLDER TYPE — the translation KEY, never the translation.
     *
     * One vocabulary for both clients, which is the same rule `ShipmentState::fulfilmentPhrase()`
     * follows and for the same measured reason: `resources/views/stock_hold/index.blade.php` spelled
     * these four phrases out in an `@if` chain of its own, and the admin API door added on
     * 2026-12-06 would have been a SECOND copy. A phrase map duplicated across a Blade and a JSON
     * payload is how a merchant's phone and their browser come to describe the same hold
     * differently — and the app's copy would be the one nobody reviews.
     *
     * IT RETURNS THE KEY AND DOES NOT TRANSLATE. The web door is inside `SetLocate` and wants
     * `__()`; the admin API never runs that middleware, so a bare `__()` there would answer in the
     * application default language rather than the merchant's and must be
     * `trans($key, [], $locale)`. Returning the key lets each caller translate in its own way
     * without either one owning the words.
     *
     * ALL FOUR DECLARED TYPES ARE NAMED AND THE DEFAULT SAYS NOTHING IT CANNOT SUPPORT, which is a
     * CORRECTION of the Blade this replaces: its `@else` limb printed *"An order awaiting
     * payment"* for every type it had not listed, so an unrecognised holder type would have been
     * described to the merchant as an unpaid order — a false statement about somebody's money
     * rather than a missing one. {@see place()} refuses to write a type outside
     * {@see HOLDER_TYPES}, so the default limb is unreachable for any row this code created; a row
     * that got there another way is reported as a commitment of an unnamed kind, which is all that
     * is known about it.
     */
    public static function holderPhrase(mixed $holderType): string
    {
        return match ((string) $holderType) {
            self::HOLDER_ORDER_FULFILMENT => 'An order waiting to be fulfilled',
            self::HOLDER_MERCHANT_COMMITMENT => 'A promise I have made to a customer',
            self::HOLDER_CART_LINE => 'A basket',
            self::HOLDER_UNPAID_ORDER => 'An order awaiting payment',
            default => 'Another commitment',
        };
    }

    /**
     * THE SENTENCE FOR ONE REFUSAL OUTCOME — the TRANSLATION KEY, not the translated string.
     *
     * **ONE VOCABULARY FOR BOTH DOORS, FOR THE REASON {@see holderPhrase()} EXISTS.** The web
     * controller spelled all ten of these out in a `match`, which left an API door a choice between
     * a second copy and none — and a second copy is how a merchant's phone and their browser come
     * to describe one refusal differently, which is worse than either describing it badly. The key
     * is returned rather than the string because the two doors translate differently: the web runs
     * inside `SetLocate` and uses `__()`, while the API, which never runs it, must pass the
     * merchant's own locale explicitly.
     *
     * EVERY OUTCOME HAS ITS OWN SENTENCE AND THE DEFAULT IS THE MALFORMED ONE, because these are
     * different FACTS and a merchant can act on only one of them: *"that is not your product"* and
     * *"you do not have that many free"* are the same HTTP status on both doors — a 302 on the web
     * and a 200 with `status: 0` on the API — so the status can tell neither apart and the words
     * are the whole of the answer.
     *
     * @param  string  $outcome  one of this class's refusal constants
     */
    public static function refusalPhrase(string $outcome): string
    {
        return match ($outcome) {
            self::LEDGER_UNAVAILABLE => 'Reserved stock is not available on this installation.',
            self::UNKNOWN_PRODUCT => 'That product no longer exists.',
            self::FOREIGN_PRODUCT => 'That product is not in your store.',
            self::UNKNOWN_VARIANT => 'That option does not belong to that product.',
            self::NOT_ENOUGH_AVAILABLE => 'You do not have that many units free to reserve.',
            self::NO_EXPIRY => 'Say when the reservation ends.',
            self::EXPIRY_IN_THE_PAST => 'Choose a date that has not already passed.',
            self::EXPIRY_TOO_FAR_AHEAD => 'A reservation cannot be kept that long.',
            self::UNKNOWN_HOLDER_TYPE => 'Choose what the units are being held for.',
            /* THE RELEASE DOORS' TWO, which are a CALLER's outcomes rather than `place()`'s -- see
               FOREIGN_HOLD. They live here so that one vocabulary covers every refusal either door
               can give about a hold, which is what makes the census over both doors meaningful. */
            self::NOTHING_TO_RELEASE => 'That reservation no longer exists.',
            self::FOREIGN_HOLD => 'That reservation is not in your store.',
            default => 'Give a product, a quantity and what the units are for.',
        };
    }

    /**
     * UNITS CURRENTLY HELD ON ONE LINE IN ONE STORE.
     *
     * Zero for an uninstalled ledger, a store with nothing held, and a line whose holds have all
     * lapsed or been released — three different facts that are all honestly zero held units.
     */
    public static function heldFor(mixed $storeId, mixed $productId, mixed $variantId = self::NO_VARIANT): int
    {
        $store = self::id($storeId);
        $product = self::id($productId);

        if ($store === null || $product === null || ! self::available()) {
            return 0;
        }

        return (int) self::activeFor($store)
            ->where('line_key', self::lineKey($product, self::id($variantId) ?? self::NO_VARIANT))
            ->sum('quantity');
    }

    /**
     * `D-05` — THE BINDING HELD UNITS ON ONE LINE, AS A SCALAR SUBQUERY FOR THE SALE GATE TO EMBED.
     *
     * Returns a builder that SELECTs one number, or `null` when there is nothing for the gate to
     * subtract: no ledger table, an unreadable id, or a store whose policy binds no holder type.
     * A caller receiving `null` must add NO predicate — not a predicate that subtracts zero — which
     * is the difference between "this store has no binding holds" and "this store has turned
     * binding off", and only the second should cost a subquery on every checkout line.
     *
     * -----------------------------------------------------------------------------------------
     * WHY A SUBQUERY AND NOT A NUMBER, WHICH IS THE WHOLE POINT OF THIS METHOD.
     *
     * {@see heldFor()} answers the same question as an `int`, and handing that int to the gate is
     * the obvious shape. **IT IS ALSO THE COUPON-CAP FAILURE `CLAUDE.md` section 1 MEASURED**, in
     * the form that looks safest: a decision resting on a SUM over rows other writers add to,
     * taken BEFORE the write. Measured there on MariaDB 10.11 with 8 concurrent redemptions of a
     * coupon capped at 1 — a plain read answers the snapshot pinned at the transaction's first
     * consistent read, so `lockForUpdate()` on the parent row followed by plain counts wrote
     * **8 of 1**, MORE than the unguarded code wrote in the same run, because every waiter on a
     * lock wakes holding a pre-queue snapshot and the duplicate becomes deterministic.
     *
     * Embedding the sum in the UPDATE's own `WHERE` removes the gap rather than guarding it. An
     * InnoDB UPDATE's reads are CURRENT reads, not snapshot reads, so the subquery sees the latest
     * committed holds and takes locks on the rows it examines; and the decision and the write are
     * then one statement, with nothing between them for a concurrent writer to slip into. There is
     * no transaction to open and no lock to order, which is the mistake *"put the lock first"*
     * would have been.
     *
     * **IT LOCKS ONLY THE ROWS IT EXAMINES BECAUSE OF THE `line_key` INDEX**, and that is not an
     * optimisation note — `CLAUDE.md` section 1 records a locking read over a JOIN onto an
     * UNINDEXED table locking the whole of `order_billing_details`, i.e. every tenant's rows. The
     * `(store_id, line_key)` index (`product_stock_holds_store_line_index`) is what keeps this to
     * one line of one store, and the predicate is written in that column order for that reason.
     *
     * -----------------------------------------------------------------------------------------
     * THE PREDICATE IS {@see activeFor()}'s, WHICH IS WHY THIS LIVES HERE AND NOT IN THE SERVICE.
     *
     * Released, expired and no-expiry holds are excluded by the one private predicate every reader
     * of this ledger shares. `D-05` names expiry-on-read as load-bearing for the binding decision
     * precisely because once a hold can refuse a sale, a forgotten hold with no expiry would make
     * a product unsellable forever. A second copy of that predicate in the stock service would be
     * a second place to forget it, and the thing it would be forgotten in is a money path.
     *
     * --------------------------------------------------------------------------------------------
     * THE HOLD THIS SALE IS CONSUMING MUST NOT BE SUBTRACTED FROM IT, AND THAT IS NOT HYPOTHETICAL.
     *
     * {@see releaseConsumed()} already reads `hold_holder_type` and `hold_holder_id` out of the
     * stock evidence array and ends exactly that hold one statement AFTER the decrement — it is a
     * no-op for every caller on the platform as it stands, because none passes those keys. The
     * moment one does, a binding gate that counted the sale's OWN hold against it would refuse the
     * sale the hold exists to guarantee: the merchant promises four units, the fulfilment writer
     * comes to take them, and the gate says there are four promised and refuses. **A reservation
     * that blocks its own beneficiary is worse than no reservation**, and it would present as
     * *"out of stock"* on a line with stock on the shelf.
     *
     * So `$consuming` is read from the same two evidence keys, by the same reader, and excluded
     * here. The pair is required together: a holder type with no id, or an id with no type, names
     * no hold and excludes nothing rather than excluding a whole holder type.
     *
     * @param  list<string>  $bindingTypes  from {@see \App\Services\Commerce\HoldBindingPreference::bindingTypesFor()}
     * @param  array<string, mixed>  $evidence  the stock-write evidence, read for the consumed hold only
     * @return \Illuminate\Database\Query\Builder|null
     */
    public static function bindingHeldQuery(
        mixed $storeId,
        mixed $productId,
        mixed $variantId,
        array $bindingTypes,
        array $evidence = []
    ) {
        $store = self::id($storeId);
        $product = self::id($productId);

        $types = array_values(array_filter(
            $bindingTypes,
            static fn ($type): bool => is_string($type) && in_array($type, self::HOLDER_TYPES, true)
        ));

        if ($store === null || $product === null || $types === [] || ! self::available()) {
            return null;
        }

        $query = self::activeFor($store)
            ->where('line_key', self::lineKey($product, self::id($variantId) ?? self::NO_VARIANT))
            ->whereIn('holder_type', $types);

        /* THE SALE'S OWN HOLD, EXCLUDED. Read with the same two keys and the same strictness as
           {@see releaseConsumed()}, so the hold this gate ignores is exactly the hold that method
           will end a moment later -- two readers of one fact, and if they ever disagreed the sale
           would either be refused by its own promise or leave a hold behind it. */
        $consumingType = $evidence['hold_holder_type'] ?? null;
        $consumingId = $evidence['hold_holder_id'] ?? null;

        if (is_string($consumingType) && $consumingType !== '' && $consumingId !== null && $consumingId !== '') {
            $query->whereNot(static function ($holdOfThisSale) use ($consumingType, $consumingId): void {
                $holdOfThisSale->where('holder_type', $consumingType)
                    ->where('holder_id', (string) $consumingId);
            });
        }

        /* `COALESCE`, because `SUM()` over no rows is NULL and a NULL in the gate's comparison makes
           the whole predicate NULL -- which SQL treats as false, so a line with no holds at all
           would be refused. A projection over an already-filtered query, so it cannot add a row to
           any result and is declared as such in `BuilderRawQueryVisibilityTest`'s `projection`
           bucket. **ONLY THE EMBEDDED FORM NEEDS IT**: {@see bindingHeldFor()} reads the same rows
           with `sum('quantity')`, where PHP turns the NULL into 0 and no raw fragment is needed. */
        return $query->selectRaw('COALESCE(SUM(quantity), 0)');
    }

    /**
     * `D-05` — THE BINDING HELD UNITS ON ONE LINE, AS A NUMBER, FOR A SCREEN RATHER THAN A GATE.
     *
     * The same rows {@see bindingHeldQuery()} sums, read as their own statement. **A PLAIN READ IS
     * CORRECT HERE AND WRONG THERE, AND THE DIFFERENCE IS WHAT THE ANSWER IS USED FOR.** This one
     * feeds a LABEL -- *in stock*, *out of stock*, *available to order* -- and a label a few
     * milliseconds stale is a label, not a defect. The gate's answer decides whether units leave a
     * column, so it has to be part of the UPDATE that takes them; that is why there are two shapes
     * and not one, and it is also why only one of them carries a raw fragment.
     *
     * NO `$evidence` ARGUMENT, DELIBERATELY. The consumed-hold exclusion exists so a sale is not
     * refused by its own promise; a shopper's label has no sale in flight and no hold of its own,
     * so there is nothing to exclude and an argument nobody can fill correctly would only invite a
     * caller to pass the wrong thing.
     *
     * Zero for an uninstalled ledger, a store that binds no holder type, a line with no holds, and
     * a line whose holds have all lapsed or been released -- four different facts that are all
     * honestly zero binding units.
     *
     * @param  list<string>  $bindingTypes  from {@see \App\Services\Commerce\HoldBindingPreference::bindingTypesFor()}
     */
    public static function bindingHeldFor(
        mixed $storeId,
        mixed $productId,
        mixed $variantId,
        array $bindingTypes
    ): int {
        $store = self::id($storeId);
        $product = self::id($productId);

        $types = array_values(array_filter(
            $bindingTypes,
            static fn ($type): bool => is_string($type) && in_array($type, self::HOLDER_TYPES, true)
        ));

        if ($store === null || $product === null || $types === [] || ! self::available()) {
            return 0;
        }

        return (int) self::activeFor($store)
            ->where('line_key', self::lineKey($product, self::id($variantId) ?? self::NO_VARIANT))
            ->whereIn('holder_type', $types)
            ->sum('quantity');
    }

    /**
     * EVERY HELD FIGURE IN ONE STORE, IN ONE PASS, keyed by {@see lineKey()}.
     *
     * One aggregate query whatever the size of the catalogue, which is the shape
     * `InventoryQuantities::reservedAcross()` needs: that projection reads a store's whole open
     * order book, and asking the ledger per product inside it would be a query per row.
     *
     * @return array<string, int>
     */
    public static function heldAcross(mixed $storeId): array
    {
        $store = self::id($storeId);

        if ($store === null || ! self::available()) {
            return [];
        }

        $out = [];

        foreach (
            self::activeFor($store)
                ->select('line_key', DB::raw('SUM(quantity) as units'))
                ->groupBy('line_key')
                ->get() as $row
        ) {
            $out[(string) $row->line_key] = (int) $row->units;
        }

        return $out;
    }

    /**
     * PLACE OR EXTEND A HOLD. Returns `''` on success, else a reason.
     *
     * IDEMPOTENT BY THE SAME KEY THE TABLE IS UNIQUE ON. One justification holds one line once: a
     * retried checkout, a double-submitted form or a webhook delivered twice REPLACES the quantity
     * rather than adding a second row. The unique key is the backstop if two requests race, so the
     * loser's INSERT fails rather than succeeding.
     *
     * **THE AVAILABILITY CHECK IS INSIDE A TRANSACTION THAT LOCKS THE PRODUCT ROW**, because
     * "read the held sum, then insert" is a lost update exactly as the pre-service stock decrement
     * was: two holds for the last unit would both read one available and both be granted. The lock
     * is taken on the stock row the figure is derived from, which is the only row both racers are
     * guaranteed to agree on. **On SQLite `lockForUpdate()` compiles to nothing**, so the race is
     * proved on a real server by `verify-inv002-stock-holds-on-mysql.php` and not by the suite.
     *
     * @param  array{
     *     store_id: mixed, product_id: mixed, variant_id?: mixed, quantity: mixed,
     *     holder_type: mixed, holder_id: mixed, expires_at: mixed, held_by?: mixed, note?: mixed
     * }  $hold
     */
    public static function place(array $hold): string
    {
        if (! self::available()) {
            return self::LEDGER_UNAVAILABLE;
        }

        $store = self::id($hold['store_id'] ?? null);
        $product = self::id($hold['product_id'] ?? null);
        $variant = self::id($hold['variant_id'] ?? null) ?? self::NO_VARIANT;
        $quantity = self::id($hold['quantity'] ?? null);
        $holderId = trim((string) ($hold['holder_id'] ?? ''));
        $holderType = is_string($hold['holder_type'] ?? null) ? $hold['holder_type'] : '';

        if ($store === null || $product === null || $quantity === null || $holderId === '' || strlen($holderId) > 64) {
            return self::MALFORMED;
        }

        if (! in_array($holderType, self::HOLDER_TYPES, true)) {
            return self::UNKNOWN_HOLDER_TYPE;
        }

        $expiry = self::expiry($hold['expires_at'] ?? null);

        if (is_string($expiry)) {
            return $expiry;
        }

        return DB::transaction(function () use ($store, $product, $variant, $quantity, $holderType, $holderId, $expiry, $hold) {
            $target = self::lockedTarget($store, $product, $variant);

            if (is_string($target)) {
                return $target;
            }

            /*
             * THE HEADROOM IS COMPUTED AGAINST THE OTHER HOLDS, NOT ALL OF THEM. This holder's own
             * existing hold is excluded, because `place()` REPLACES it: counting it would make
             * re-confirming the same three units look like asking for six, and a merchant correcting
             * a note on a hold would be refused for stock they already hold.
             */
            $otherHolds = (int) self::activeFor($store)
                ->where('line_key', self::lineKey($product, $variant))
                ->where(function ($q) use ($holderType, $holderId) {
                    $q->where('holder_type', '!=', $holderType)->orWhere('holder_id', '!=', $holderId);
                })
                ->sum('quantity');

            /*
             * ONE VOCABULARY FOR OVERSELL. A product whose merchant explicitly permitted backorders
             * may be held past zero -- they have already said selling past zero is acceptable for it.
             * Everything else, a legacy NULL included, refuses: `J74`, *"overselling must require
             * explicit permission"*.
             */
            if (! BackorderPolicy::permitsOversell($target['row'])
                && $otherHolds + $quantity > max(0, $target['recorded'])) {
                return self::NOT_ENOUGH_AVAILABLE;
            }

            $now = now();

            /*
             * `updateOrInsert` ON THE UNIQUE KEY'S OWN COLUMNS. `released_at` is reset, so a holder
             * that releases and then re-places gets a live hold again rather than a resurrected row
             * that reads as released; `created_at` is only set on the insert branch, which is why the
             * two arrays differ.
             */
            $exists = DB::table(self::TABLE)
                ->where('store_id', $store)
                ->where('holder_type', $holderType)
                ->where('holder_id', $holderId)
                ->where('line_key', self::lineKey($product, $variant))
                ->exists();

            $values = [
                'product_id' => $product,
                'variant_id' => $variant === self::NO_VARIANT ? null : $variant,
                'quantity' => $quantity,
                'held_by' => self::id($hold['held_by'] ?? null),
                'note' => self::note($hold['note'] ?? null),
                'expires_at' => $expiry,
                'released_at' => null,
                'updated_at' => $now,
            ];

            if (! $exists) {
                $values['created_at'] = $now;
            }

            DB::table(self::TABLE)->updateOrInsert([
                'store_id' => $store,
                'holder_type' => $holderType,
                'holder_id' => $holderId,
                'line_key' => self::lineKey($product, $variant),
            ], $values);

            return '';
        });
    }

    /**
     * RELEASE EVERY LIVE HOLD FOR ONE JUSTIFICATION, and return how many rows it ended.
     *
     * Keyed on the holder rather than on a row id, so **the event that ends a hold can always find
     * it** — an order being paid, cancelled or fulfilled knows its own id and nothing else. Pass
     * `$lineKey` to release one line of a multi-line justification.
     *
     * NOT A DELETE. The row is stamped, because *"the hold was released when the order was paid"* and
     * *"there was never a hold"* are different facts and a merchant asking where their stock went
     * needs the first.
     *
     * ALREADY-RELEASED AND NEVER-EXISTED BOTH ANSWER ZERO, which is the honest answer for a caller
     * that only needs the units back: a retried release is success, not an error. A caller that must
     * distinguish them reads {@see liveHold()} first.
     */
    public static function release(
        mixed $storeId,
        mixed $holderType,
        mixed $holderId,
        ?string $lineKey = null
    ): int {
        $store = self::id($storeId);

        if ($store === null || ! self::available()) {
            return 0;
        }

        $query = DB::table(self::TABLE)
            ->where('store_id', $store)
            ->where('holder_type', (string) $holderType)
            ->where('holder_id', (string) $holderId)
            ->whereNull('released_at');

        if ($lineKey !== null) {
            $query->where('line_key', $lineKey);
        }

        return (int) $query->update(['released_at' => now(), 'updated_at' => now()]);
    }

    /**
     * RELEASE THE HOLDS AN APPLIED STOCK DECREMENT HAS JUST CONSUMED.
     *
     * Called by {@see ProductStockService} after a successful decrement, from the holder the caller
     * named in its evidence. **A NO-OP FOR EVERY CALLER THAT HOLDS NOTHING**, which is every caller
     * on the platform as it stands — so this is additive in the strict sense and no existing stock
     * path changes behaviour.
     *
     * WHY IT MATTERS THE MOMENT A HOLD EXISTS: the units have now left the column, so a hold that
     * survived the sale would subtract them a second time and the shop would stop selling stock it
     * has. Double-counting in a reservation ledger is the whole hazard, and the sale is the event
     * that ends the hold.
     */
    public static function releaseConsumed(array $evidence, int $productId, int $variantId = self::NO_VARIANT): int
    {
        $holderType = $evidence['hold_holder_type'] ?? null;
        $holderId = $evidence['hold_holder_id'] ?? null;

        if (! is_string($holderType) || $holderType === '' || $holderId === null || $holderId === '') {
            return 0;
        }

        return self::release(
            $evidence['store_id'] ?? null,
            $holderType,
            (string) $holderId,
            self::lineKey($productId, $variantId)
        );
    }

    /**
     * One live hold, or null. Used where "already released" must be told from "never existed".
     *
     * @return object|null
     */
    public static function liveHold(mixed $storeId, mixed $holderType, mixed $holderId, ?string $lineKey = null)
    {
        $store = self::id($storeId);

        if ($store === null || ! self::available()) {
            return null;
        }

        $query = self::activeFor($store)
            ->where('holder_type', (string) $holderType)
            ->where('holder_id', (string) $holderId);

        if ($lineKey !== null) {
            $query->where('line_key', $lineKey);
        }

        return $query->first();
    }

    /**
     * EVERY LIVE HOLD IN ONE STORE, soonest to lapse first, for the merchant's screen.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    public static function live(mixed $storeId, int $limit = 200)
    {
        $store = self::id($storeId);

        if ($store === null || ! self::available()) {
            return collect();
        }

        return self::activeFor($store)
            ->orderBy('expires_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * ONE HOLD BY ITS OWN ID, WITH NO STORE FILTER, so a caller can tell *"that is not yours"* from
     * *"that is gone"*.
     *
     * **THE MISSING STORE FILTER IS THE POINT AND IS NOT AN OVERSIGHT.** CLAUDE.md's rule is to ask
     * about the ROW rather than about the values: a lookup that carries the caller's own store in
     * its WHERE answers "no such reservation" for another store's row, which is a different fact
     * from "no such reservation at all" and sends a merchant looking for a row that is sitting
     * right there in somebody else's shop. The CALLER compares `store_id` and refuses; this method
     * never decides anything.
     *
     * It is also deliberately NOT filtered by `released_at` or `expires_at`. A merchant pressing
     * Release on a row that lapsed while the page was open should be told the reservation is over,
     * not that it never existed — {@see \App\Http\Controllers\StockHoldController::release()}
     * is where that sentence is chosen.
     *
     * Added 2026-12-06 because `InventoryQuantitySourceAndWarehouseTest::test_the_reserved_quantity_has_exactly_one_source`
     * refused the controller's own `DB::table('product_stock_holds')` read: `INV-002` asks for one
     * source for the reserved quantity, and one source means one file naming the table.
     *
     * @return object|null the raw row, or null where the id is unusable or the ledger is absent
     */
    public static function rowById(mixed $holdId)
    {
        $id = self::id($holdId);

        if ($id === null || ! self::available()) {
            return null;
        }

        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    /**
     * THE ONE PREDICATE EVERY READ SHARES: this store's holds that are neither released nor lapsed.
     *
     * **EXPIRY IS HONOURED HERE AND NOWHERE ELSE**, which is what makes "no cron" true rather than
     * aspirational. `whereNotNull('expires_at')` is deliberate and is the safe direction: a row this
     * code cannot create counts against nothing, so a NULL reads as expired rather than as forever.
     */
    private static function activeFor(int $storeId)
    {
        return DB::table(self::TABLE)
            ->where('store_id', $storeId)
            ->whereNull('released_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now());
    }

    /**
     * LOCK THE STOCK ROW THE AVAILABLE FIGURE IS DERIVED FROM, and answer the recorded quantity.
     *
     * ASK ABOUT THE ROW, NOT THE VALUE: the product lookup carries NO store filter, so a product
     * belonging to another store is refused AS foreign rather than reported as missing — two
     * different facts and the merchant can act on only one. `Product` is outside `scoped_models`, so
     * this query reaches every tenant's catalogue by design, and that is exactly what makes the
     * distinction possible.
     *
     * A VARIANT'S STORE COMES FROM ITS PRODUCT. `product_variants.store_id` is `->nullable()`, so
     * reading it as the tenant predicate would let a null-stored variant match any store.
     *
     * @return array{row: object, recorded: int}|string  the reason, when it cannot be held
     */
    private static function lockedTarget(int $storeId, int $productId, int $variantId)
    {
        $product = DB::table('products')
            ->where('id', $productId)
            ->lockForUpdate()
            ->first(['id', 'store_id', 'product_stock', 'track_stock', 'stock_order_status']);

        if ($product === null) {
            return self::UNKNOWN_PRODUCT;
        }

        if ($product->store_id === null || (int) $product->store_id !== $storeId) {
            return self::FOREIGN_PRODUCT;
        }

        if ($variantId === self::NO_VARIANT) {
            return ['row' => $product, 'recorded' => (int) $product->product_stock];
        }

        $variant = DB::table('product_variants')
            ->where('id', $variantId)
            ->where('product_id', $productId)
            ->lockForUpdate()
            ->first(['id', 'product_id', 'stock', 'stock_order_status']);

        if ($variant === null) {
            return self::UNKNOWN_VARIANT;
        }

        /*
         * `track_stock` IS CARRIED OVER FROM THE PARENT, because `product_variants` has no such
         * column and `BackorderPolicy::permitsOversell()` reads it: a product that does not count
         * stock at all permits a sale whatever the figure says, and a variant of such a product must
         * answer the same way. Reading the variant row alone would make an untracked product's
         * variant refuse a hold its parent would allow.
         */
        $variant->track_stock = $product->track_stock;

        return ['row' => $variant, 'recorded' => (int) $variant->stock];
    }

    /**
     * A positive integer, or null. `filter_var` and not `is_numeric`: `is_numeric('1e3')` is true and
     * `(int) '1e3'` is 1, so a quantity could arrive a thousand times smaller than it reads.
     */
    private static function id(mixed $value): ?int
    {
        $int = filter_var($value, FILTER_VALIDATE_INT);

        return $int === false || $int < 1 ? null : $int;
    }

    /** The merchant's own words, bounded to the column. Never read by any decision. */
    private static function note(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $note = trim($raw);

        return $note === '' ? null : mb_substr($note, 0, 191);
    }

    /**
     * A usable expiry, or the reason it is not one.
     *
     * Accepts `Y-m-d` (what a date input posts) and a full timestamp. Strict, with the round-trip
     * comparison `BackorderPromises::date()` uses for the same reason: the loose parser accepts
     * `2026-02-31` and silently answers 3 March, so a merchant's typo would become a different
     * expiry than the one they read back.
     *
     * @return \Illuminate\Support\Carbon|string
     */
    private static function expiry(mixed $raw)
    {
        if ($raw === null || $raw === '') {
            return self::NO_EXPIRY;
        }

        if ($raw instanceof \DateTimeInterface) {
            $when = \Illuminate\Support\Carbon::instance(
                \DateTimeImmutable::createFromInterface($raw)
            );
        } elseif (is_string($raw) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);

            if ($parsed === false || $parsed->format('Y-m-d') !== $raw) {
                return self::MALFORMED;
            }

            /* END OF THE DAY THE MERCHANT NAMED. A date input posts a day, and expiring it at
               midnight would end the hold the moment the day began. */
            $when = \Illuminate\Support\Carbon::instance($parsed)->endOfDay();
        } else {
            try {
                $when = \Illuminate\Support\Carbon::parse((string) $raw);
            } catch (\Throwable $itIsNotADate) {
                return self::MALFORMED;
            }
        }

        if ($when->lessThanOrEqualTo(now())) {
            return self::EXPIRY_IN_THE_PAST;
        }

        if ($when->greaterThan(now()->addDays(self::MAX_DAYS))) {
            return self::EXPIRY_TOO_FAR_AHEAD;
        }

        return $when;
    }

    /**
     * Report a ledger write that could not be attributed. Never raises.
     *
     * Kept for the same reason `StockMovement::record()` logs rather than throws: the stock write a
     * hold accompanies may already have happened, and raising here would turn a successful order
     * into an error after money may have been taken.
     */
    public static function reportUnattributed(array $context): void
    {
        Log::warning('stock hold not recorded: no store', ['hold' => $context]);
    }
}
