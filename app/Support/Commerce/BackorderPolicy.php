<?php

namespace App\Support\Commerce;

/**
 * MASTER PLAN `INV-006` (GAP-182) — A BACKORDER / PRE-ORDER PERMISSION IS A CHOICE A MERCHANT MAKES,
 * NOT SOMETHING THAT HAPPENS WHEN NOBODY SENDS A FIELD.
 * ==================================================================================================
 *
 * Plan text: `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md:270`, section
 * 04-B (المخزون والمستودعات) — «الطلب المسبق الاختياري والصريح.» / *optional and explicit pre-order*
 * — read with its clause-mate at :268, `INV-004` «منع البيع فوق المتاح افتراضياً.» / *prevent selling
 * above available by default*. Together they say: ordering beyond available stock is permitted only
 * when the merchant has said so, and refused otherwise.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A VALUE CLASS AND NOT A VALIDATION RULE.
 *
 * The column is written from **six** sites across two controllers, three of which take their key
 * from an UNBOUNDED family — `stock_order_status_<combination>`, where the suffix is
 * `str_replace('.', '_', $variant)`, arbitrary merchant text such as `stock_order_status_S-Red`. A
 * validator cannot enumerate that family (the same argument `ShippingClassOwnership` records for
 * `shipping_id_*`), so the question is asked where the value is read, once, here:
 *
 *     ProductController::store()         parent limb, variant limb
 *     ProductController::update()        parent limb, variant limb
 *     Api\DashboardController::AddProduct()       — wrote the column NOWHERE before this
 *     Api\DashboardController::UpdateProduct()    — likewise
 *
 * -------------------------------------------------------------------------------------------------
 * THE READER THIS EXISTS FOR, QUOTED, BECAUSE IT IS WHY AN UNRECOGNISED VALUE IS NOT HARMLESS.
 *
 * `App\Services\ProductStockService::mustNotOversell()`:
 *
 *     return ($model->stock_order_status ?? null) === 'not_allow';
 *
 * One exact word refuses. **Everything else permits** — NULL, `''`, the integer `0` the variant
 * writers used to default to, a typo, a word from a future release. So a product nobody made a
 * decision about oversells silently, which is INV-004's default inverted and INV-006's "explicit"
 * absent. `App\Models\Cart` and `Api\ApiController` compare against the same literal at 27 further
 * sites.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STRICT CHOICE IS NOT INVENTED HERE. IT IS THE SHIPPED FORM'S OWN DEFAULT.
 *
 * `resources/views/product/create.blade.php` renders the "Allow BackOrders:" group with
 * `value="not_allow" … checked="checked"`, so a product created by clicking already lands
 * `not_allow`. This class makes the other writers agree with the screen rather than deciding
 * anything new, and `BackorderChoiceIsExplicitTest::test_the_web_create_form_default_is_still_what_lands`
 * fails if that default ever moves, so the alignment cannot drift silently.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CLASS DELIBERATELY DOES NOT DO — each one reserved to the owner, not an oversight.
 *
 *   1. **It does not touch rows that already exist.** Reading a stored NULL as "refuse" would change
 *      the behaviour of every product the Flutter admin app has ever created, on live data. That is
 *      a stock business-rule change on real stock, which CLAUDE.md §2 reserves to the owner. The
 *      reader is untouched; only writes from here on are made explicit.
 *   2. **It does not change the untracked limb.** `track_stock == 0` stores the literal `''` and the
 *      cart branches on `stock_status == 'out_of_stock'` instead; {@see untracked()} keeps that
 *      exact literal.
 *   3. **It does not remove the permissive answers.** `notify_customer` and `allow` are preserved
 *      verbatim. INV-006 asks for the pre-order to be OPTIONAL as well as explicit, and
 *      `ProductStockService`'s docblock warns that tightening it away "would silently remove the
 *      backorder feature, which is a merchant-facing behaviour".
 */
final class BackorderPolicy
{
    /** Refuse an order beyond available stock. The strict choice, and the create form's default. */
    public const NOT_ALLOW = 'not_allow';

    /** Permit it, and tell the shopper. */
    public const NOTIFY_CUSTOMER = 'notify_customer';

    /** Permit it silently. */
    public const ALLOW = 'allow';

    /**
     * The complete set of words a stock-tracked product's column may hold.
     *
     * These are the three radio values in `resources/views/product/create.blade.php`,
     * `edit.blade.php` and both `attribute_combinations*.blade.php` views. The order is the form's.
     *
     * @var list<string>
     */
    public const CHOICES = [self::NOT_ALLOW, self::NOTIFY_CUSTOMER, self::ALLOW];

    /**
     * The literal a product that does not track stock has always carried.
     *
     * NOT `not_allow`: that limb is governed by `stock_status`, and `ProductController` has written
     * the empty string there since the column existed. Changing it would move a surface INV-006 does
     * not speak about.
     */
    public const UNTRACKED = '';

    /**
     * What to store for a stock-TRACKED product, given whatever the request offered.
     *
     * A recognised word is kept exactly. Anything else — an absent key, `null`, `''`, the integer
     * `0`, an array, a typo — becomes the strict choice, because "nobody chose" must not read as
     * "oversell permitted".
     *
     * @param  mixed  $posted  the raw request value, un-normalised
     */
    public static function forCreate(mixed $posted): string
    {
        return self::recognised($posted) ?? self::NOT_ALLOW;
    }

    /**
     * What to store on an UPDATE, given the request and the value already on the row.
     *
     * The difference from {@see forCreate()} is the absent-key case, and it matters: a PUT that says
     * nothing about backorders must KEEP the merchant's stored decision, not replace it with a
     * default. `ProductController::update()` assigned the request value unconditionally, so an
     * omitted key wrote NULL over an explicit `not_allow` and demoted the product to oversellable —
     * a stored choice lost, which is a different defect from a missing default.
     *
     * A stored value that is itself unrecognised (a legacy NULL, or the `0` the variant writers
     * wrote) falls to the strict choice, because this is a WRITE the merchant asked for: the row is
     * being rewritten either way, so leaving it in the ambiguous state would carry the defect
     * forward. Rows nobody updates are not touched — see the class docblock, point 1.
     *
     * @param  mixed  $posted   the raw request value, un-normalised
     * @param  mixed  $current  the value currently on the row
     */
    public static function forUpdate(mixed $posted, mixed $current): string
    {
        return self::recognised($posted)
            ?? self::recognised($current)
            ?? self::NOT_ALLOW;
    }

    /**
     * WHAT TO STORE ON A CREATE WHEN THE STORE HAS A DEFAULT OF ITS OWN.
     *
     * `INV-006`'s «الاختياري» — *optional* — is the half {@see forCreate()} cannot express. That
     * method's fallback is the strict word, which is right as a FLOOR and is the whole of
     * `INV-004`; but it left the merchant no way to say *"my shop accepts backorders"* except to
     * repeat it on every product, and it left the clients that post no choice at all — the shipped
     * Flutter admin app writes this column NOWHERE — with a decision the merchant never made in
     * either direction.
     *
     * THREE READINGS IN ORDER, AND THE ORDER IS THE WHOLE METHOD:
     *
     *   1. a recognised POSTED word wins. A merchant choosing on the form or in the app is the most
     *      specific statement there is, and a store default must never overrule it.
     *   2. otherwise the STORE's recognised default, which is an explicit act recorded by
     *      `BackorderPromises::rememberDefault()` on a screen that says what it does.
     *   3. otherwise {@see NOT_ALLOW}. Not a preference: *«منع البيع فوق المتاح افتراضياً»*.
     *
     * {@see forCreate()} IS LEFT BYTE-IDENTICAL AND IS STILL THE METHOD WITH NO STORE. It is what
     * `BackorderChoiceIsExplicitTest` pins, it is the right answer for any caller that has no store
     * to ask about, and a store-aware fallback bolted into it would have changed the meaning of a
     * method eight call sites and a suite already depend on. Two methods, two questions.
     *
     * NO I/O HERE. The caller resolves its own store's default and hands the word over, for the
     * reason this whole class exists: the question is asked where the value is READ, and a value
     * class that queried a table could not be driven under a bare `TestCase`.
     *
     * @param  mixed  $posted        the raw request value, un-normalised
     * @param  mixed  $storeDefault  the store's own default, from `BackorderPromises::defaultChoiceFor()`
     */
    public static function forCreateInStore(mixed $posted, mixed $storeDefault): string
    {
        return self::recognised($posted)
            ?? self::recognised($storeDefault)
            ?? self::NOT_ALLOW;
    }

    /** The literal for a product that does not track stock. */
    public static function untracked(): string
    {
        return self::UNTRACKED;
    }

    /**
     * MAY THIS ROW BE SOLD BEYOND ITS RECORDED STOCK? The reader-side half of `INV-004`, authorised
     * by the owner's `J74` of 2026-12-02 for **development and test only**.
     * =============================================================================================
     *
     * The ruling, verbatim: *"Authorize the reader-side inventory guard in development and test.
     * Overselling must require explicit permission. Measure legacy NULL behaviour and prepare a safe
     * migration or compatibility policy. Do not silently reinterpret existing production records."*
     *
     * ---------------------------------------------------------------------------------------------
     * WHAT CHANGED, AND IT IS ONE CLAUSE
     * ---------------------------------------------------------------------------------------------
     *
     * `ProductStockService::mustNotOversell()` was
     *
     *     return (string) ($model->stock_order_status ?? null) === the refusal word;
     *
     * so **one exact word refused and everything else permitted** — NULL, the integer `0` the
     * variant writers used to default to, a typo, a word from a future release. That is `INV-004`'s
     * default inverted: *«منع البيع فوق المتاح افتراضياً»* is *prevent selling above available **by
     * default***, and a product nobody made a decision about oversold silently. This method inverts
     * the default: permission must be EXPLICIT, and the absence of a decision refuses.
     *
     * **IT IS THE READER AND NOT THE WRITERS BECAUSE OF CODE THAT MAY NOT BE EDITED.**
     * {@see forCreate()} and {@see forUpdate()} already make every first-party write explicit, and
     * eight call sites use them. They cannot reach `packages/workdo/`'s `AuctionProductController`,
     * which writes this column straight from the request at three sites (NULL when the key is
     * absent) and as `?: 0` at two more — on the very rows `ProductStockService` decrements. No
     * write-side policy can ever cover those five. One reader can.
     *
     * ---------------------------------------------------------------------------------------------
     * FOUR ANSWERS, NOT TWO, AND THE THIRD IS THE WHOLE COMPATIBILITY ARGUMENT
     * ---------------------------------------------------------------------------------------------
     *
     *   explicit refusal     `not_allow`                       refuse  (unchanged)
     *   explicit permission  `notify_customer` / `allow`        permit  (unchanged)
     *   not counted at all   `track_stock` present and 0        permit  (unchanged — see below)
     *   nobody chose         NULL, `0`, `''` on a tracked row   REFUSE  (**the change**)
     *
     * **THE UNTRACKED CLAUSE EXISTS BECAUSE THE OBVIOUS FIX REMOVES SHIPPED FUNCTIONALITY.**
     * `products.track_stock = 0` means the merchant told the system not to count this product's
     * units; {@see UNTRACKED} is the literal `''` those rows carry, and their availability is decided
     * by `stock_status == 'out_of_stock'` — `Cart`'s two cart builders, six sites in
     * `Api\ApiController` and `StorefrontSeo::availabilityFor()` all read that pair and never
     * `product_stock` for such a row. A guard that read `''` as *"nobody chose, so refuse"* would
     * start applying `WHERE product_stock >= ?` to a column those rows do not maintain, and
     * **every sale of every untracked product would stop**. That is the ruling's last sentence as a
     * mechanism rather than a caution.
     *
     * **THE ORDER OF THE FIRST TWO CLAUSES IS LOAD-BEARING.** The refusal word is tested before the
     * untracked clause, so a legacy untracked row that does carry `not_allow` keeps refusing. The
     * other order would LOOSEN a row that is explicit today, which is the opposite of the ruling.
     *
     * **`is_numeric()` AND NOT `== 0`, because `product_variants` HAS NO `track_stock` COLUMN.**
     * Measured in `2024_01_01_104858_create_product_variants_table.php`: it declares `stock` and
     * `stock_order_status` and no `track_stock`. An Eloquent model answers `null` for an absent
     * attribute and `(int) null === 0`, so a `== 0` test would read EVERY variant in the platform as
     * untracked, permit an oversell on all of them, and read as though it refused.
     * `J74ReaderSideOversellGuardTest::test_a_variant_shaped_row_is_not_mistaken_for_an_untracked_product`
     * is the case that fails if this is relaxed.
     *
     * **WHAT THIS DOES NOT DO: IT DOES NOT REWRITE A ROW.** No stored value is changed by this
     * method, and the legacy population is measured rather than migrated —
     * `tests/Feature/Commerce/J74LegacyBackorderNullMeasurementTest` records the before/after
     * behaviour of each stored shape, and `database/migrations/_j74_pending/README.md` carries the
     * prepared-not-applied migration the ruling asks for. Reading an existing row more strictly is
     * the authorised change; rewriting one is not.
     *
     * @param  mixed  $model  a Product, a ProductVariant, or anything carrying the two attributes.
     *                        `null` refuses, because the callers reach this with whatever they hold.
     */
    public static function permitsOversell(mixed $model): bool
    {
        $word = self::recognised(is_object($model) || is_array($model)
            ? (is_array($model) ? ($model['stock_order_status'] ?? null) : ($model->stock_order_status ?? null))
            : null);

        /* Explicit refusal, whatever else the row says. FIRST, so this cannot loosen a row that
           refuses today -- see the ordering note in the docblock. */
        if ($word === self::NOT_ALLOW) {
            return false;
        }

        /* Explicit permission. `INV-006` asks for the pre-order to be OPTIONAL as well as explicit,
           and `ProductStockService`'s own docblock warns that tightening this away "would silently
           remove the backorder feature, which is a merchant-facing behaviour". */
        if ($word !== null) {
            return true;
        }

        return self::doesNotCountStock($model);
    }

    /**
     * Has the merchant told the system not to count this row's units at all?
     *
     * TRUE only when the column is PRESENT and reads as 0. See the `is_numeric()` note on
     * {@see permitsOversell()}: an absent `track_stock` is a variant, not an untracked product, and
     * `(int) null === 0` would conflate them.
     */
    private static function doesNotCountStock(mixed $model): bool
    {
        $raw = is_object($model)
            ? ($model->track_stock ?? null)
            : (is_array($model) ? ($model['track_stock'] ?? null) : null);

        return is_numeric($raw) && (int) $raw === 0;
    }

    /**
     * The posted value if it is one of the three words, else null.
     *
     * Compared with `in_array(..., true)` against a cast string, so `0`, `false`, `[]` and an object
     * can never match: a loose comparison against a non-empty string list is exactly how an
     * unexpected type slips through.
     */
    private static function recognised(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $value = trim((string) $value);

        return in_array($value, self::CHOICES, true) ? $value : null;
    }
}
