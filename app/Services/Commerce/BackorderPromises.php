<?php

namespace App\Services\Commerce;

use App\Models\Product;
use App\Models\Setting;
use App\Support\Commerce\BackorderPolicy;
use DateTimeImmutable;

/**
 * MASTER PLAN `INV-006` (`GAP-182`) — THE STORE'S DEFAULT BACKORDER CHOICE, AND THE DATE A
 * PERMITTED BACKORDER IS PROMISED FOR.
 * =================================================================================================
 *
 * Plan text: «الطلب المسبق الاختياري والصريح.» — *optional and explicit pre-order*, §04-B, read
 * with its clause-mate `INV-004` «منع البيع فوق المتاح افتراضياً» / *prevent selling above
 * available by default*.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS ALREADY BUILT, BECAUSE THIS CLASS ONLY MAKES SENSE AGAINST IT
 * -------------------------------------------------------------------------------------------------
 *
 * Most of `INV-006` is done and two owner rulings govern it. {@see BackorderPolicy} made every
 * first-party WRITE of `products.stock_order_status` explicit; `J74` inverted the READER's default
 * so that permission must be stated and the absence of a decision refuses; `J58` settled that
 * pre-order (the vendored module) and ordinary backorder (the host column) are INDEPENDENT explicit
 * permissions; and `App\Support\Commerce\SaleAvailability` already tells the shopper on the product
 * page, in the basket, at checkout and on the order record that a line is a backorder.
 *
 * TWO THINGS WERE MISSING AND THIS CLASS IS BOTH.
 *
 *   1. **A STORE-LEVEL DEFAULT.** The choice is per product and nothing above it, so a merchant who
 *      wants their whole shop to accept backorders had to say so on every product — and the clients
 *      that post no choice at all got the hard-coded strict word. That is right as a FLOOR and
 *      wrong as the merchant's only option, which is why the plan's word is «الاختياري»
 *      (*optional*): the strict default is the shipped behaviour and the merchant may raise it
 *      deliberately, once, for their own store. Measured population: the shipped Flutter admin app
 *      writes the column NOWHERE, so every product it creates takes whatever the writer supplies.
 *   2. **A DATE.** The host's own merchant label is *"Allow, But notify customer"* — and until this
 *      slice the product notified them of WHAT, never of WHEN. A backorder with no date is not an
 *      explicit pre-order; it is an unbounded wait presented as a sale.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CLASS DELIBERATELY DOES NOT DO — each one reserved, not forgotten
 * -------------------------------------------------------------------------------------------------
 *
 *   * **IT DOES NOT CHANGE WHETHER A SALE IS PERMITTED.** `BackorderPolicy::permitsOversell()` is
 *     the whole decision and stays the whole decision: `ProductStockService::mustNotOversell()` and
 *     `PaymentController::assertStockAvailable()` are its two readers and neither reads this class.
 *     A date is INFORMATION about a permitted sale, never a permission — a promised date that could
 *     allow a sale would be a second oversell vocabulary, which `ARCH-002` forbids and `J74`'s
 *     *"overselling must require explicit permission"* rules out.
 *   * **IT DOES NOT TOUCH `stock_order_status` ON ANY EXISTING ROW.** The store default applies to
 *     writes from here on, exactly as {@see BackorderPolicy}'s own docblock reserves: reading a
 *     stored NULL differently would be a stock business-rule change on live data, which CLAUDE.md
 *     §2 reserves to the owner and which `J331`/`GAP-500` still hold open.
 *   * **IT DOES NOT TOUCH THE `PreOrder` MODULE.** `J58`: *"Pre-order and ordinary backorder are
 *     independent explicit permissions. Enabling one must not enable the other."* This is the HOST
 *     column's date and nothing here reads or writes `pre_orders`, `pre_order_settings` or
 *     `carts.order_type`.
 *
 * -------------------------------------------------------------------------------------------------
 * STORAGE, TENANCY AND THE THREE REASONS FOR A `settings` ROW
 * -------------------------------------------------------------------------------------------------
 *
 * One JSON document per store under {@see SETTING_NAME} — no migration (reserved to the owner), no
 * file in `app/Models/` (whose census is asserted against `glob()`), and no `DB::table()` (counted
 * by three raw-query censuses over `app/`). The same three reasons
 * {@see ProductBundleDefinitions} records, and the same cost: no index on a promise.
 *
 * `Setting` is NOT in `config/tenancy.php`'s `scoped_models`, so its global scope adds no predicate
 * for anybody; every read and write here names `store_id` explicitly, from the store the CALLER
 * resolved. `Product` is not scoped either, so {@see rememberPromise()} asks about the ROWS — it
 * runs the lookup WITHOUT a store filter and refuses a product that is another store's, which is a
 * different fact from a product that does not exist and the merchant can act on only one of them.
 */
final class BackorderPromises
{
    /** The `settings.name` the per-store JSON document lives under. */
    public const SETTING_NAME = 'backorder_policy';

    /** The document key carrying the store's default choice. */
    public const DEFAULT_KEY = 'default';

    /** The document key carrying `productId => promised date`. */
    public const PROMISED_KEY = 'promised';

    /**
     * The furthest ahead a promise may be made, in days.
     *
     * A bound rather than none, and not an arbitrary one: a date a shopper reads is a commitment,
     * and a typo in a year ("2126") is otherwise stored and shown as a hundred-year wait. Two years
     * is past any legitimate restock and short enough that a mistyped century is refused.
     */
    public const HORIZON_DAYS = 730;

    public const MALFORMED = 'malformed_backorder_policy';

    public const FOREIGN_PRODUCT = 'product_belongs_to_another_store';

    public const UNKNOWN_PRODUCT = 'unknown_product';

    public const IN_THE_PAST = 'promised_date_is_not_in_the_future';

    public const TOO_FAR_AHEAD = 'promised_date_is_too_far_ahead';

    /**
     * THE STORE'S DEFAULT BACKORDER CHOICE, which is the strict word unless the merchant has said
     * otherwise.
     *
     * `BackorderPolicy::NOT_ALLOW` IS THE FALLBACK AND IT IS NOT A PREFERENCE. `INV-004` is
     * *prevent selling above available **by default***, and this method is read at the moment a
     * product is created — so an unreadable store, a missing document, a stale word the vocabulary
     * no longer contains and a document that will not decode all answer with the floor. Raising it
     * takes an explicit act by the merchant, recorded by {@see rememberDefault()}.
     */
    public static function defaultChoiceFor(mixed $storeId): string
    {
        $stored = self::document($storeId)[self::DEFAULT_KEY] ?? null;

        return is_string($stored) && in_array($stored, BackorderPolicy::CHOICES, true)
            ? $stored
            : BackorderPolicy::NOT_ALLOW;
    }

    /** Store the store's default. Returns `''` on success, else a reason. */
    public static function rememberDefault(mixed $storeId, mixed $choice, mixed $createdBy = null): string
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1) {
            return self::MALFORMED;
        }

        if (! is_string($choice) || ! in_array($choice, BackorderPolicy::CHOICES, true)) {
            return self::MALFORMED;
        }

        $document = self::document($store);
        $document[self::DEFAULT_KEY] = $choice;

        self::write($store, $document, $createdBy);

        return '';
    }

    /**
     * Every promise this store holds, as `productId => 'Y-m-d'`.
     *
     * A STALE PROMISE IS DROPPED ON READ rather than on a sweep, which is the same posture
     * `BusinessTypeRegistry::forStore()` takes towards a type the owner has removed: a date that has
     * passed is not a promise about the future and must not be shown to anybody as one. So no
     * migration, no cron and no backfill — the day a promise expires it simply stops being
     * answered, and the merchant sees the product with no date on the stock screen.
     *
     * @return array<int, string>
     */
    public static function promises(mixed $storeId): array
    {
        $stored = self::document($storeId)[self::PROMISED_KEY] ?? null;

        if (! is_array($stored)) {
            return [];
        }

        $today = self::today();
        $out = [];

        foreach ($stored as $productId => $date) {
            $id = filter_var($productId, FILTER_VALIDATE_INT);

            if ($id === false || $id < 1) {
                continue;
            }

            $parsed = self::date($date);

            if ($parsed === null || $parsed < $today) {
                continue;
            }

            $out[$id] = $parsed->format('Y-m-d');
        }

        return $out;
    }

    /**
     * A stored date value as a canonical `Y-m-d` string, or null — SHAPE ONLY, no past/future
     * judgement.
     *
     * The ONE strict parser, exposed so {@see \App\Support\Commerce\SaleAvailability} does not grow
     * a second copy of it — a second brace-walk or a second date parser is the same hazard CLAUDE.md
     * records for a second copy of a figure. {@see promises()} still drops a PASSED date because a
     * forward-looking promise that has lapsed is no promise; this method keeps a past date, because
     * the order record's reader shows what was promised AT THE SALE, which may since have arrived.
     */
    public static function canonicalDate(mixed $raw): ?string
    {
        return self::date($raw)?->format('Y-m-d');
    }

    /** One product's promised date, or null. */
    public static function promisedDateFor(mixed $storeId, mixed $productId): ?string
    {
        $id = filter_var($productId, FILTER_VALIDATE_INT);

        if ($id === false || $id < 1) {
            return null;
        }

        return self::promises($storeId)[$id] ?? null;
    }

    /**
     * Promise a date for one product. Returns `''` on success, else a reason.
     *
     * AN EMPTY DATE REMOVES THE PROMISE rather than being refused: the screen's one control is a
     * date input, and clearing it is how a merchant says "I no longer know when". A separate remove
     * button for a single field would be two ways to express one thing.
     */
    public static function rememberPromise(mixed $storeId, mixed $productId, mixed $date, mixed $createdBy = null): string
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $product = filter_var($productId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1 || $product === false || $product < 1) {
            return self::MALFORMED;
        }

        $reason = self::refusalForOwnership($store, $product);

        if ($reason !== '') {
            return $reason;
        }

        $document = self::document($store);
        $promised = is_array($document[self::PROMISED_KEY] ?? null) ? $document[self::PROMISED_KEY] : [];

        if ($date === null || $date === '') {
            if (! array_key_exists((string) $product, $promised)) {
                /*
                 * NOTHING TO REMOVE MEANS NOTHING IS WRITTEN. The measured shape of the 500 found in
                 * `ProductBundleDefinitions::forget()`: an unconditional write with no resolved
                 * owner against `settings.created_by`, a `$table->string()` with no `nullable()` and
                 * no default, which `SettingOwnership::keep()` cannot rescue for a new row.
                 */
                return '';
            }

            unset($promised[(string) $product]);
            $document[self::PROMISED_KEY] = $promised;

            self::write($store, $document, $createdBy);

            return '';
        }

        $parsed = self::date($date);

        if ($parsed === null) {
            return self::MALFORMED;
        }

        if ($parsed < self::today()) {
            return self::IN_THE_PAST;
        }

        if ($parsed > self::today()->modify('+' . self::HORIZON_DAYS . ' days')) {
            return self::TOO_FAR_AHEAD;
        }

        $promised[(string) $product] = $parsed->format('Y-m-d');
        $document[self::PROMISED_KEY] = $promised;

        self::write($store, $document, $createdBy);

        return '';
    }

    /**
     * ASK ABOUT THE ROW, NOT THE VALUE — the skill's §4 rule.
     *
     * The lookup runs WITHOUT a store filter so that a foreign product is refused AS foreign.
     * `Product` is outside `scoped_models`, so this query reaches every tenant's catalogue by
     * design: that is what makes the refusal possible, and a store-filtered lookup would report
     * another merchant's product as simply missing.
     */
    private static function refusalForOwnership(int $storeId, int $productId): string
    {
        $row = Product::withoutGlobalScopes()
            ->whereKey($productId)
            ->first(['id', 'store_id']);

        if ($row === null) {
            return self::UNKNOWN_PRODUCT;
        }

        return $row->store_id === null || (int) $row->store_id !== $storeId
            ? self::FOREIGN_PRODUCT
            : '';
    }

    /**
     * A strict `Y-m-d`, or null.
     *
     * `createFromFormat` WITH THE ROUND-TRIP COMPARISON, and not `strtotime()`: the loose parser
     * accepts `'2026-02-31'` and silently answers 3 March, so a merchant's typo becomes a different
     * promise than the one they read back. The comparison is what refuses it. A date input posts
     * exactly this format, and `!` resets the time so two dates compare by day rather than by the
     * moment the request happened to arrive.
     */
    private static function date(mixed $raw): ?DateTimeImmutable
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);

        return $parsed !== false && $parsed->format('Y-m-d') === $raw ? $parsed : null;
    }

    /** Today, at midnight, so a promise for today is not already in the past. */
    private static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable(now()->format('Y-m-d') . ' 00:00:00');
    }

    /** @return array<string, mixed> */
    private static function document(mixed $storeId): array
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1) {
            return [];
        }

        $stored = Setting::query()
            ->where('store_id', $store)
            ->where('name', self::SETTING_NAME)
            ->value('value');

        if (! is_string($stored) || $stored === '') {
            return [];
        }

        $decoded = json_decode($stored, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param  array<string, mixed>  $document */
    private static function write(int $storeId, array $document, mixed $createdBy): void
    {
        $setting = Setting::query()
            ->where('store_id', $storeId)
            ->where('name', self::SETTING_NAME)
            ->first() ?? new Setting();

        $setting->name = self::SETTING_NAME;
        $setting->value = (string) json_encode($document);
        $setting->store_id = $storeId;

        $owner = filter_var($createdBy, FILTER_VALIDATE_INT);

        if ($owner === false || $owner < 1) {
            $owner = filter_var(auth()->id(), FILTER_VALIDATE_INT);
        }

        /*
         * `empty()` AHEAD OF THE ASSIGNMENT, so an UPDATE never re-homes a row — the rule
         * `SettingOwnership` exists to enforce — and an owner is stamped on a NEW row or the INSERT
         * fails on a NOT NULL column.
         */
        if ($owner !== false && $owner > 0 && empty($setting->created_by)) {
            $setting->created_by = $owner;
        }

        $setting->save();
    }
}
