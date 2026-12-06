<?php

namespace App\Services;

use App\Models\Setting;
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
 * **IT IS NOT A SECOND STOCK TOTAL.** `products.product_stock` / `product_variants.stock` remain
 * the single authoritative sellable figures and the four mutation methods of `ProductStockService`
 * remain their only writers. No figure here is a stock total, so no figure here can disagree with
 * the column.
 *
 * **IT IS NOW IN THE SALE GATE, AND IT WAS NOT UNTIL 2026-12-06.** This paragraph said *"it is not
 * in the sale gate"* and that was true of the ledger as first built, deliberately: making a hold
 * refuse a sale is a change to stock business rules, which `CLAUDE.md` §2 reserves to the owner,
 * so the ledger shipped recording reservations and preventing nothing. **The coordinator ruled on
 * 2026-12-06 that a hold binds**, in those words, with the reason: *"a ledger that records
 * reservations and never prevents a second sale of the same unit is a reporting feature wearing a
 * reservation's name"*. So {@see applyBindingTo()} adds a predicate to the gate's own conditional
 * `UPDATE`, under a per-store policy whose default is decided by holder type
 * ({@see COMMITMENT_HOLDER_TYPES}).
 *
 * THE OLD SENTENCE IS QUOTED RATHER THAN DELETED because its safety argument still holds in the
 * part that matters: the gate is still ONE atomic statement, still the only thing that decides
 * whether a sale proceeds, and the ledger is still not a second total. What changed is the
 * statement's predicate, not the architecture.
 *
 * What a hold changes for a READER is what is available, and what the NEXT hold may claim:
 *
 *     available = max(0, recorded − held)
 *
 * computed in exactly one place — {@see \App\Support\Commerce\InventoryQuantities::availableUnits()}
 * — which every reader calls. **With no holds that is `max(0, recorded)`, byte-identical to the
 * behaviour before this ledger existed** — and the same is true of the gate: the binding predicate
 * is added only where the ledger exists and a matching row could be found, and in production the
 * table does not exist at all, so {@see available()} is false and the `UPDATE` is the statement it
 * has always been. That property is the coordinator's own stop-condition for this ruling and it is
 * asserted positively by `StockHoldLedgerTest` and `StockHoldBindsTheSaleTest` rather than left as prose.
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
     * THE HOLDER TYPES THAT REPRESENT A REAL CUSTOMER COMMITMENT, AND THEREFORE BIND A SALE BY
     * DEFAULT — the coordinator's ruling of 2026-12-06.
     *
     * The principle is theirs, verbatim: *"a hold that represents a real customer commitment binds
     * by default... a speculative hold does not"*. One line each for why every type sits where it
     * does, which is what they asked for:
     *
     *   * `order_fulfilment` — **BINDS.** An order the shop has accepted and not yet dispatched; the
     *     customer is named, has a number, and in the COD case will be handed these exact units.
     *   * `unpaid_order` — **BINDS.** The shopper has committed and the shop is waiting for money,
     *     not for a decision; selling the units to somebody else turns their order into an apology.
     *   * `merchant_commitment` — **BINDS.** The screen's own words for it are *"a promise I have
     *     made to a customer"*, so a named person is already expecting them. A merchant who only
     *     wants a note rather than a reservation has {@see BINDS_NOTHING}.
     *   * `cart_line` — **DOES NOT BIND.** Nobody has committed to anything: it is a basket, and
     *     `INV-005` decrements stock at order confirmation, so an abandoned one would otherwise
     *     freeze inventory for the ninety days {@see MAX_DAYS} allows. The merchant who genuinely
     *     wants a basket to hold a unit — the coordinator's scarce-handmade-stock shop — says so
     *     with {@see BINDS_ALL}.
     *
     * **SO EVERY HOLD THAT ANY DOOR IN THIS REPOSITORY CAN PLACE TODAY BINDS**, and saying that
     * plainly is the honest version of this list: `cart_line` is declared in the vocabulary and no
     * code places one ({@see HOLDER_CART_LINE} records that), so the speculative class is empty in
     * practice and binding-by-default is the whole of today's behaviour. The class exists because
     * the cart-side producer is the obvious next one to be written, and the day it is, it must not
     * silently acquire the power to stop sales.
     *
     * @var list<string>
     */
    public const COMMITMENT_HOLDER_TYPES = [
        self::HOLDER_MERCHANT_COMMITMENT,
        self::HOLDER_ORDER_FULFILMENT,
        self::HOLDER_UNPAID_ORDER,
    ];

    /** @var list<string> the rest: held, reported, and not allowed to refuse a sale. */
    public const SPECULATIVE_HOLDER_TYPES = [
        self::HOLDER_CART_LINE,
    ];

    /**
     * The per-store policy, as a `settings` row. `BackorderPromises::SETTING_NAME` is the precedent
     * in every respect: a store-scoped row, read on demand, with the strict reading as the fallback.
     */
    public const BINDING_POLICY_SETTING = 'stock_hold_binding';

    /** The default: a commitment stops a sale, a basket does not. */
    public const BINDS_COMMITMENTS = 'commitments';

    /** Every active hold stops a sale, baskets included — the scarce-stock shop. */
    public const BINDS_ALL = 'all';

    /** Nothing stops a sale: the ledger reports and never refuses — the high-turnover shop. */
    public const BINDS_NOTHING = 'off';

    /** @var list<string> */
    public const BINDING_POLICIES = [
        self::BINDS_COMMITMENTS,
        self::BINDS_ALL,
        self::BINDS_NOTHING,
    ];

    /**
     * THE SALE-GATE PREDICATE, AS ONE CONSTANT STRING PER COLUMN.
     *
     * **IT IS A PREDICATE INSIDE THE WRITE, NOT A READ BEFORE IT, AND THAT IS THE WHOLE
     * CONCURRENCY ARGUMENT.** A guard shaped *"read the held figure, then UPDATE with it as a
     * constant"* is wrong in a way that a lock makes WORSE rather than better, measured on this
     * project's own MariaDB 10.11.14 by the channels lane on a coupon cap of exactly this shape:
     * unguarded gave 5 redemptions of a configured 1, **the version that took `lockForUpdate()` and
     * then counted with a plain `SELECT` gave 8**, and no transaction at all gave 3. InnoDB's
     * default REPEATABLE READ answers a plain read from the snapshot pinned by the transaction's
     * FIRST consistent read, so every process queued on the lock woke holding a pre-queue snapshot
     * and counted the world as it was before anyone queued — the lock turned an intermittent fault
     * into a certain one. And the snapshot is pinned by whatever the CALLER read first: in this
     * codebase `PaymentController` and `ProductStockService`'s own callers resolve the product rows
     * before the gate runs, so a guard here that read the ledger would already be in the losing
     * configuration whatever it locked.
     *
     * A subquery inside the `UPDATE` cannot be stale: a DML statement's reads are CURRENT reads,
     * not snapshot reads, under every isolation level InnoDB offers. So this guard takes no lock,
     * starts no transaction, and adds no `lockForUpdate()` — and
     * `verify-inv002-stock-holds-on-mysql.php` keeps the half-locked version as a PERMANENT control
     * beside it so that nobody can quietly reintroduce the shape that measured worse than nothing.
     *
     * TWO CONSTANTS BUILT FROM ONE TAIL, so the SQL exists once and the raw-query censuses still
     * read it as STATIC: `tests/Feature/Tenancy/BuilderRawQueryVisibilityTest` whitelists a constant
     * string joined only by `.`, and a `sprintf()` or an interpolated column name would be dynamic
     * raw SQL by that census's own definition.
     *
     * THE HOLDER-TYPE LIST IS A FIXED FOUR PLACEHOLDERS whatever the policy, filled with `''` where
     * a type does not bind. `holder_type` is validated against {@see HOLDER_TYPES} before any row is
     * written, so it is never the empty string and an empty slot matches nothing — which keeps the
     * statement's SHAPE constant instead of concatenating an `IN` list of policy-dependent length.
     *
     * @var array<string, string>
     */
    private const BINDING_TAIL =
        ' - COALESCE((SELECT SUM(h.quantity) FROM product_stock_holds h'
        . ' WHERE h.store_id = ? AND h.line_key = ?'
        . ' AND h.released_at IS NULL'
        . ' AND h.expires_at IS NOT NULL AND h.expires_at > ?'
        . ' AND h.holder_type IN (?, ?, ?, ?)'
        . ' AND NOT (h.holder_type = ? AND h.holder_id = ?)), 0) >= ?';

    private const BINDING_SQL = [
        'product_stock' => 'product_stock' . self::BINDING_TAIL,
        'stock' => 'stock' . self::BINDING_TAIL,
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

    /**
     * THE STORE A PRODUCT BELONGS TO, read from the product row and from nothing else.
     *
     * **THE ONE PLACE THIS CLASS'S RULE ABOUT A VARIANT'S STORE IS IMPLEMENTED.**
     * `product_variants.store_id` is `->nullable()` and rows written by other paths leave it NULL,
     * so reading it as a tenant predicate is the `null_tenant => 'open'` leak in a different
     * costume -- and reading it as a FIGURE's key is worse, because it answers 0 for a real
     * variant with real stock. A variant's store is its product's store, always.
     *
     * ASK ABOUT THE ROW, NOT THE VALUE: no store filter, so the caller can tell "another store's
     * product" from "no such product" and refuse on the right one. The only thing this can produce
     * is an integer the caller then compares.
     */
    public static function storeForProduct(mixed $productId): ?int
    {
        $product = self::id($productId);

        if ($product === null) {
            return null;
        }

        return self::id(DB::table('products')->where('id', $product)->value('store_id'));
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
     * THE STORE'S HOLD-BINDING POLICY. The coordinator's ruling of 2026-12-06: a hold binds, as a
     * per-store policy, and the default is decided by holder type.
     *
     * {@see BINDS_COMMITMENTS} IS THE FALLBACK AND IT IS NOT A PREFERENCE. `INV-004` is *prevent
     * selling above available by default*, so an absent row, an unreadable store and a stale word
     * the vocabulary no longer contains all answer with the strict reading. Loosening it takes an
     * explicit act by the merchant, recorded by {@see rememberBindingPolicy()}.
     *
     * This changes NOTHING for a store with no holds, in any policy: the predicate is only added
     * when the ledger holds a matching row, and in production the table does not exist at all, so
     * {@see available()} is false and the sale gate is the statement it has always been. That
     * property is the coordinator's own stop-condition, asserted on the arithmetic by
     * `StockHoldLedgerTest::test_with_no_holds_available_is_exactly_what_it_was_before()` and at the
     * checkout by `StockHoldBindsTheSaleTest::test_a_store_with_no_holds_is_refused_exactly_what_it_was_before()`.
     */
    public static function bindingPolicyFor(mixed $storeId): string
    {
        $store = self::id($storeId);

        if ($store === null) {
            return self::BINDS_COMMITMENTS;
        }

        $stored = Setting::query()
            ->where('store_id', $store)
            ->where('name', self::BINDING_POLICY_SETTING)
            ->value('value');

        return is_string($stored) && in_array($stored, self::BINDING_POLICIES, true)
            ? $stored
            : self::BINDS_COMMITMENTS;
    }

    /** Store the policy. Returns `''` on success, else a reason. */
    public static function rememberBindingPolicy(mixed $storeId, mixed $policy, mixed $createdBy = null): string
    {
        $store = self::id($storeId);

        if ($store === null || ! is_string($policy) || ! in_array($policy, self::BINDING_POLICIES, true)) {
            return self::MALFORMED;
        }

        $setting = Setting::query()
            ->where('store_id', $store)
            ->where('name', self::BINDING_POLICY_SETTING)
            ->first() ?? new Setting();

        $setting->name = self::BINDING_POLICY_SETTING;
        $setting->value = $policy;
        $setting->store_id = $store;

        $owner = self::id($createdBy) ?? self::id(auth()->id());

        /* `empty()` AHEAD OF THE ASSIGNMENT, so an UPDATE never re-homes a row -- the rule
           `SettingOwnership` enforces -- and an owner is stamped on a NEW row or the INSERT fails
           on a NOT NULL column. `BackorderPromises::write()` is the precedent, verbatim. */
        if ($owner !== null && empty($setting->created_by)) {
            $setting->created_by = $owner;
        }

        $setting->save();

        return '';
    }

    /**
     * WHICH HOLDER TYPES STOP A SALE IN THIS STORE.
     *
     * @return list<string>
     */
    public static function bindingHolderTypesFor(mixed $storeId): array
    {
        return match (self::bindingPolicyFor($storeId)) {
            self::BINDS_ALL => self::HOLDER_TYPES,
            self::BINDS_NOTHING => [],
            default => self::COMMITMENT_HOLDER_TYPES,
        };
    }

    /**
     * UNITS ON ONE LINE THAT WOULD STOP A SALE IN THIS STORE — the figure the shopper-facing state
     * and the refusal sentence are derived from.
     *
     * NOT THE SAME QUESTION AS {@see heldFor()} AND THE DIFFERENCE IS THE POLICY. `heldFor()`
     * answers *what is promised*, which is what the merchant's «المحجوزة» means and what
     * `InventoryQuantities` composes; this answers *what the gate will refuse over*, which is a
     * subset. Keeping them apart is why the merchant screen can say "4 promised" while the shop
     * still sells: a store on {@see BINDS_NOTHING} promises units and refuses nothing.
     */
    public static function bindingHeldFor(mixed $storeId, mixed $productId, mixed $variantId = self::NO_VARIANT): int
    {
        $store = self::id($storeId);
        $product = self::id($productId);
        $types = $store === null ? [] : self::bindingHolderTypesFor($store);

        if ($store === null || $product === null || $types === [] || ! self::available()) {
            return 0;
        }

        return (int) self::activeFor($store)
            ->where('line_key', self::lineKey($product, self::id($variantId) ?? self::NO_VARIANT))
            ->whereIn('holder_type', $types)
            ->sum('quantity');
    }

    /**
     * EVERY BINDING FIGURE IN ONE STORE, IN ONE PASS, keyed by {@see lineKey()}.
     *
     * The shape the basket builders need: `Cart::cart_list_cookie()` and
     * `Api\ApiController::cart_list()` already read the store's stock setting ONCE outside their
     * line loop for exactly this reason, and asking the ledger per line would be a query per basket
     * row on the hottest storefront path there is.
     *
     * @return array<string, int>
     */
    public static function bindingHeldAcross(mixed $storeId): array
    {
        $store = self::id($storeId);
        $types = $store === null ? [] : self::bindingHolderTypesFor($store);

        if ($store === null || $types === [] || ! self::available()) {
            return [];
        }

        $out = [];

        foreach (
            self::activeFor($store)
                ->whereIn('holder_type', $types)
                ->select('line_key', DB::raw('SUM(quantity) as units'))
                ->groupBy('line_key')
                ->get() as $row
        ) {
            $out[(string) $row->line_key] = (int) $row->units;
        }

        return $out;
    }

    /**
     * BIND THE SALE GATE'S OWN CONDITIONAL `UPDATE` TO THE LEDGER. Returns whether a predicate was
     * added, so the caller can say WHY a refusal happened without asking twice.
     *
     * **THE PREDICATE GOES INSIDE THE WRITE.** See {@see BINDING_SQL} for the measurement that
     * decides this — a read-then-compare guard is wrong under InnoDB's REPEATABLE READ and a
     * `lockForUpdate()` in front of it measured WORSE than no guard at all. Nothing here opens a
     * transaction or takes a lock; the statement the service already ran is simply harder to
     * satisfy.
     *
     * THE SALE THAT FULFILS A HOLD IS NOT BLOCKED BY ITS OWN HOLD. `$exemptType`/`$exemptId` are
     * the same `hold_holder_type`/`hold_holder_id` evidence keys {@see releaseConsumed()} reads, so
     * the hold a sale consumes and the hold a sale ignores are named by one vocabulary rather than
     * two. Without this, an order whose units were reserved FOR it could never be fulfilled — the
     * reservation would refuse the only sale it exists to protect.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query
     * @param  string  $column  `product_stock` or `stock`; a constant at every call site
     */
    public static function applyBindingTo(
        $query,
        string $column,
        mixed $storeId,
        mixed $productId,
        int $quantity,
        mixed $variantId = self::NO_VARIANT,
        mixed $exemptType = null,
        mixed $exemptId = null
    ): bool {
        $store = self::id($storeId);
        $product = self::id($productId);

        if ($store === null || $product === null || $quantity < 1) {
            return false;
        }

        if (! isset(self::BINDING_SQL[$column]) || ! self::available()) {
            return false;
        }

        $types = self::bindingHolderTypesFor($store);

        if ($types === []) {
            return false;
        }

        /* ONE SLOT PER HOLDER TYPE IN THE VOCABULARY, padded with a value `holder_type` can never
           hold. `StockHoldLedgerTest::test_the_binding_predicate_has_one_slot_for_every_holder_type()`
           reddens if a fifth type is declared, because a silently dropped slot would be a hold that
           should bind and does not -- a wrong answer in the direction that sells somebody else's
           units. */
        $slots = array_pad(array_values($types), count(self::HOLDER_TYPES), '');

        $query->whereRaw(self::BINDING_SQL[$column], array_merge(
            [$store, self::lineKey($product, self::id($variantId) ?? self::NO_VARIANT), now()->toDateTimeString()],
            $slots,
            [
                is_string($exemptType) ? $exemptType : '',
                $exemptId === null ? '' : (string) $exemptId,
                $quantity,
            ]
        ));

        return true;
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
