<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductCustomisation;
use App\Services\ProductCustomisations;
use App\Support\Catalogue\CustomisationFieldType;
use App\Support\Catalogue\CustomisationSurcharge;
use App\Support\Database\ProductCustomisationSchema;
use Illuminate\Http\Request;

/**
 * PRD-003 — PER-PRODUCT CUSTOMISATIONS: TEXT, FILE, COLOUR, AND A CHOSEN OPTION.
 * =================================================================================================
 *
 * The decision text is `docs/development/master-plan/DECISION-ID-REGISTER.md`:
 *
 *     PRD-003  «متغيرات وخيارات وتخصيصات نصية وملفات وألوان.»
 *              Variants, options, and text / file / colour customisations.
 *
 * WHAT WAS WRONG BEFORE THIS CONTROLLER EXISTED, measured:
 *
 *   - COLOUR was in neither field-type vocabulary. `AdditionalField::$type` offers
 *     text/password/email/number/select/textarea, and `AdditionalCustomFields`'s three hand-copied
 *     `$types` arrays offer the same set and disagree with each other. A merchant could not ask
 *     "which colour would you like this engraved in".
 *   - TEXT and FILE customisations were ORDER-LEVEL, not product-level:
 *     `checkout_additional_fields` is keyed on `order_id`, and `checkout_attachments` holds ONE
 *     row per order. Two personalised products in one basket shared a single answer and a single
 *     file, and a shopper buying two engraved items could name only one of them.
 *
 * Both are now product-level: a field belongs to a `product_id`, and an answer belongs to a cart
 * line, so two lines in one basket each carry their own. `ProductCustomisationAnswerTest` asserts
 * the two-in-one-basket case, and also that the old order-level tables are untouched — they still
 * carry whatever an existing order wrote, and this change reads none of it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PRD-004 PRICE IS DELIBERATELY ABSENT, AND HERE IS WHERE IT GOES
 * -------------------------------------------------------------------------------------------------
 *
 * PRD-004 («حفظ خيارات التخصيص والسعر في سجل الطلب.» — store the customisation choice AND ITS
 * PRICE in the order record) WAS a separate requirement and `PRICE-003` built it on 2026-12-15, in
 * the two places this docblock predicted and with one correction to the name it predicted:
 *
 *   1. `product_customisations` — the merchant's PRICE LIST: what this field, or each of its
 *      options, costs. A per-field amount is one nullable decimal column on this table (`surcharge`);
 *      a per-option amount is a **`surcharge`** key inside each entry of the existing `options` JSON,
 *      which `CustomisationFieldType::cleanOptions()` now normalises and OMITS when it is zero.
 *   2. `product_customisation_values` — the CHARGED amount, snapshotted on the answer, beside the
 *      `label_snapshot` and `type_snapshot` columns that are there for the same reason. PRD-004's
 *      text says the ORDER RECORD, and this row is the order record for a customisation. A
 *      price read live off the field at invoice time would re-price a historical order whenever
 *      the merchant edited their list, which is the defect the two snapshot columns already exist
 *      to prevent — and `PersonalisedPurchaseJourneyTest::test_the_basket_charges_what_was_quoted_and_not_what_the_merchant_later_asks`
 *      is what holds that, by changing the offer between the answer and the checkout.
 *
 * **THIS DOCBLOCK SAID `price` AND THE CREATE MIGRATION'S HEADER SAID `surcharge`; THE MIGRATION'S
 * WORD WON.** Both documents prescribed the same structure in the same week and disagreed on one
 * key's name, which is the kind of divergence that surfaces as a reader "fixing" working code.
 * `surcharge` is used everywhere — the two columns, the JSON key, the recorded snapshot, the Flutter
 * reader — because `price` is what a line COSTS and this is what is ADDED to it, and the one thing
 * this feature must never become is a second answer to "what does this line cost".
 *
 * Nothing about PRD-003 needed the price: a field's vocabulary, its options, its answer and its
 * file are all well defined without one. So PRD-003 was built rather than blocked, and the amount
 * arrived on top of it without reshaping anything it had built.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY AND THE GATE — the same two rules as `ProductCollectionController`
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` is registered with `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`,
 * so the scope adds no predicate for any principal: route-model binding on `{product}` would hand
 * over any tenant's product. Every handler here resolves the product with an explicit
 * `products.store_id` predicate taken from `getCurrentStore()` — the authenticated principal —
 * and never from request input. There is no operator limb, for the reason recorded in
 * `ProductCollectionController`: `getCurrentStore()` answers a literal `1` for a `super admin`
 * with no `current_store`, and store 1 is a real merchant's store.
 */
class ProductCustomisationController extends Controller
{
    private function refuseUnless(string $permission): ?\Illuminate\Http\RedirectResponse
    {
        $user = auth()->user();

        if (! $user || ! $user->isAbleTo($permission)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        if (! ProductCustomisations::available()) {
            return redirect()->back()->with('error', __('Product customisations are not available yet.'));
        }

        return null;
    }

    /**
     * A vocabulary's labels, through the translator.
     *
     * THE VOCABULARY CLASSES RETURN RAW ENGLISH ON PURPOSE. `CollectionKind::labels()` and its
     * three siblings are plain static maps with no container behind them, so
     * `tests/Unit/Catalogue/*` can assert them under a bare `PHPUnit\Framework\TestCase`; a
     * `__()` inside them would need a booted application and those tests would die on the first
     * call. The translator is therefore applied HERE, at the edge, which is also where the rest of
     * this codebase applies it.
     *
     * Each English string is itself the key — `resources/lang/en.json` maps every key to the same
     * English text — so this adds a translation without adding a second vocabulary to keep in step.
     *
     * @param  array<string, string>  $labels
     * @return array<string, string>
     */
    private function translated(array $labels): array
    {
        return array_map(static fn (string $label): string => __($label), $labels);
    }

    /** The caller's store, from the caller. */
    private function storeId(): ?int
    {
        $id = getCurrentStore();

        return $id === null || $id === '' ? null : (int) $id;
    }

    /**
     * This store's product with this id, or null.
     *
     * NOT route-model binding, and not `Product::find()`. Both would answer with another tenant's
     * product, because `Product` is outside `scoped_models` — the S19 stock drain.
     */
    private function product($id): ?Product
    {
        $key = filter_var($id, FILTER_VALIDATE_INT);
        $storeId = $this->storeId();

        if ($key === false || $key <= 0 || $storeId === null) {
            return null;
        }

        return Product::query()
            ->where('products.store_id', $storeId)
            ->where('products.id', $key)
            ->first();
    }

    public function index($productId)
    {
        if ($refusal = $this->refuseUnless('Manage Products')) {
            return $refusal;
        }

        $product = $this->product($productId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        return view('product_customisation.index', [
            'product' => $product,
            'fields' => ProductCustomisations::allForProduct($this->storeId(), $product->id),
            'types' => $this->translated(CustomisationFieldType::labels()),
            'needsOptions' => array_values(array_filter(
                CustomisationFieldType::all(),
                static fn (string $t): bool => CustomisationFieldType::needsOptions($t)
            )),
        ]);
    }

    public function store(Request $request, $productId)
    {
        if ($refusal = $this->refuseUnless('Edit Products')) {
            return $refusal;
        }

        $product = $this->product($productId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        $label = trim((string) $request->input('label'));
        $type = CustomisationFieldType::normalise($request->input('type'));

        if ($label === '') {
            return redirect()->back()->with('error', __('A customisation needs a label.'));
        }

        if ($type === null) {
            return redirect()->back()->with('error', __('That customisation type is not offered.'));
        }

        $options = CustomisationFieldType::cleanOptions($type, $request->input('options'));

        if (CustomisationFieldType::needsOptions($type) && $options === []) {
            return redirect()->back()->with('error', __('This customisation type needs at least one option.'));
        }

        $surcharge = $this->surcharge($request);

        if ($surcharge === false) {
            return redirect()->back()->with('error', __('A customisation charge must be a positive amount, or empty for no charge.'));
        }

        /* The per-OPTION amounts, by the same rule. A DISTINCT message, so a test can key on which
           box was refused rather than on a shared 302 -- the two doors are one rule but not one
           field, and the merchant has to be told which one to fix. */
        if ($this->optionAmountIsRefused($request)) {
            return redirect()->back()->with('error', __('An option charge must be a positive amount, or empty for no charge.'));
        }

        $row = [
            'store_id' => (int) $product->store_id,
            'product_id' => (int) $product->id,
            'type' => $type,
            'label' => $label,
            'help_text' => trim((string) $request->input('help_text')) ?: null,
            'required' => $request->input('required') ? 1 : 0,
            'position' => $this->nextPosition($product),
            'status' => $request->input('status') === null ? 1 : ($request->input('status') ? 1 : 0),
            'max_length' => $this->maxLength($request->input('max_length')),
            'options' => $options,
        ];

        if (ProductCustomisationSchema::surchargeColumnExists()) {
            $row['surcharge'] = $surcharge;
        }

        ProductCustomisation::create($row);

        ProductCustomisations::forget();

        return redirect()->back()->with('success', __('Customisation added.'));
    }

    public function update(Request $request, $productId, $id)
    {
        if ($refusal = $this->refuseUnless('Edit Products')) {
            return $refusal;
        }

        $product = $this->product($productId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        $field = $this->field($product, $id);

        if (! $field) {
            return redirect()->back()->with('error', __('Customisation not found.'));
        }

        $label = trim((string) $request->input('label'));
        $type = CustomisationFieldType::normalise($request->input('type'));

        if ($label === '') {
            return redirect()->back()->with('error', __('A customisation needs a label.'));
        }

        if ($type === null) {
            return redirect()->back()->with('error', __('That customisation type is not offered.'));
        }

        $options = CustomisationFieldType::cleanOptions($type, $request->input('options'));

        if (CustomisationFieldType::needsOptions($type) && $options === []) {
            return redirect()->back()->with('error', __('This customisation type needs at least one option.'));
        }

        $surcharge = $this->surcharge($request);

        if ($surcharge === false) {
            return redirect()->back()->with('error', __('A customisation charge must be a positive amount, or empty for no charge.'));
        }

        /* The per-OPTION amounts, by the same rule. A DISTINCT message, so a test can key on which
           box was refused rather than on a shared 302 -- the two doors are one rule but not one
           field, and the merchant has to be told which one to fix. */
        if ($this->optionAmountIsRefused($request)) {
            return redirect()->back()->with('error', __('An option charge must be a positive amount, or empty for no charge.'));
        }

        $field->type = $type;
        $field->label = $label;
        $field->help_text = trim((string) $request->input('help_text')) ?: null;
        $field->required = $request->input('required') ? 1 : 0;
        $field->status = $request->input('status') ? 1 : 0;
        $field->max_length = $this->maxLength($request->input('max_length'));
        $field->options = $options;

        if (ProductCustomisationSchema::surchargeColumnExists()) {
            $field->surcharge = $surcharge;
        }

        $field->save();

        ProductCustomisations::forget();

        return redirect()->back()->with('success', __('Customisation updated.'));
    }

    public function destroy($productId, $id)
    {
        if ($refusal = $this->refuseUnless('Edit Products')) {
            return $refusal;
        }

        $product = $this->product($productId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        $field = $this->field($product, $id);

        if (! $field) {
            return redirect()->back()->with('error', __('Customisation not found.'));
        }

        /*
         * THE ANSWERS ALREADY GIVEN ARE NOT DELETED WITH THE FIELD, and that is the point of the
         * two snapshot columns. A merchant retiring "engraving text" must not erase what past
         * shoppers asked to have engraved — the order record has to keep saying it. The answers
         * read their own `label_snapshot` and `type_snapshot`, so they remain legible with no
         * field row to join to. Only the CART-stage answers go, because an unfinished basket has
         * no order record to protect and would otherwise offer a field the product no longer has.
         */
        $field->values()->whereNull('order_id')->whereNotNull('cart_id')->delete();
        $field->delete();

        ProductCustomisations::forget();

        return redirect()->back()->with('success', __('Customisation deleted.'));
    }

    // ---------------------------------------------------------------------------------------------

    /** This product's field with this id, or null. The store predicate is on both. */
    private function field(Product $product, $id): ?ProductCustomisation
    {
        $key = filter_var($id, FILTER_VALIDATE_INT);

        if ($key === false || $key <= 0) {
            return null;
        }

        return ProductCustomisation::query()
            ->where('product_customisations.store_id', (int) $product->store_id)
            ->where('product_customisations.product_id', (int) $product->id)
            ->where('product_customisations.id', $key)
            ->first();
    }

    /**
     * `PRICE-003` — THE FLAT PER-FIELD CHARGE, OR `false` WHEN THE MERCHANT TYPED SOMETHING THAT IS
     * NOT A CHARGE.
     *
     * Three answers, not two, and the third is the one that matters. `null` means *no charge* --
     * the field is free, which is what an empty box and an absent key both mean. A 2-dp string
     * means *charge this much per unit*. `false` means the merchant typed something that cannot be
     * a charge (a negative, a word, a figure past the column) and is REFUSED rather than silently
     * dropped to `null`: a merchant who meant to charge 20 and mistyped must not be told
     * "Customisation added." and then sell it free. The same shape as the market sentinel on the
     * price-list screen, and for the same reason.
     *
     * **`has()` AND NOT `isset()`.** `ConvertEmptyStringsToNull` turns an empty box into `null`, so
     * `isset()` cannot tell *cleared* from *not mentioned* -- the defect an independent review found
     * on `PriceListController::update()`, where it let a regional rate fall to the store-wide rank
     * and charge every shopper the wrong price. Here BOTH of those mean "no charge", so the
     * distinction does not change the answer; the method is written this way so that a later field
     * added to this form inherits the right habit rather than the one that has already bitten.
     *
     * @return string|null|false
     */
    private function surcharge(Request $request)
    {
        if (! $request->has('surcharge')) {
            return null;
        }

        $raw = $request->input('surcharge');

        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        $clean = CustomisationSurcharge::cleanAmount($raw);

        /* `cleanAmount()` answers null for a zero as well as for a refusal. A merchant who types 0
           means "free", which is the same as empty, so that is accepted rather than refused. */
        if ($clean === null && ! self::readsAsZero($raw)) {
            return false;
        }

        return $clean;
    }

    /**
     * Whether any posted OPTION carries an amount that would be silently dropped.
     *
     * THE SAME RULE AS THE PER-FIELD BOX, AT THE OTHER PLACE THIS SCREEN TAKES AN AMOUNT -- and it
     * was missing there until the independent review of this slice found it, 2026-12-16.
     * `CustomisationFieldType::cleanOptions()` calls `CustomisationSurcharge::cleanAmount()` and,
     * on a refusal, simply OMITS the key and keeps the option: a merchant who mistypes `-1` (or
     * `12,00`, or `$12`) in a priced option's charge box was told *"Customisation updated."* while
     * that option quietly became free. No message, no trace, and `cleanAmount()`'s own docblock
     * says why that is not acceptable -- *"NEGATIVE IS REFUSED RATHER THAN CLAMPED. A clamp would
     * store the merchant's `-5` as `0.00` and tell them it saved."*
     *
     * IT FAILS SAFE FOR THE SHOPPER EITHER WAY -- `forEntries()` skips an entry whose amount does
     * not clean, so nothing negative can ever be charged -- so this is a merchant-facing silent
     * money LOSS rather than a hole, and the refusal is the fix rather than a clamp.
     *
     * THREE-WAY LIKE ITS SIBLING: absent and empty are "no charge", a numeric zero is "free", and
     * anything else is a refusal. An ARRAY is refused outright: `cleanAmount()` answers null for
     * one, and `trim((string) [])` is a PHP error rather than a comparison.
     */
    private function optionAmountIsRefused(Request $request): bool
    {
        $options = $request->input('options');

        if (! is_array($options)) {
            return false;
        }

        foreach ($options as $option) {
            if (! is_array($option) || ! array_key_exists(CustomisationSurcharge::KEY, $option)) {
                continue;
            }

            $raw = $option[CustomisationSurcharge::KEY];

            if (is_array($raw)) {
                return true;
            }

            if ($raw === null || trim((string) $raw) === '') {
                continue;
            }

            if (CustomisationSurcharge::cleanAmount($raw) === null && ! self::readsAsZero($raw)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a merchant's own typing means "no charge" rather than "that is not a number". */
    private static function readsAsZero($raw): bool
    {
        return is_numeric(trim((string) $raw)) && (float) trim((string) $raw) === 0.0;
    }

    private function nextPosition(Product $product): int
    {
        return 1 + (int) ProductCustomisation::query()
            ->where('product_customisations.store_id', (int) $product->store_id)
            ->where('product_customisations.product_id', (int) $product->id)
            ->max('position');
    }

    /**
     * The ceiling, or null for none.
     *
     * COUNTED IN CHARACTERS, not bytes, and the service enforces it with `mb_strlen` — an Arabic
     * label of four letters is eight bytes in UTF-8, so a byte ceiling would refuse half of what
     * a bilingual product is for. The column is unsigned, so a negative is "no ceiling" rather
     * than a write that fails on MySQL and silently wraps on SQLite.
     */
    private function maxLength($value): ?int
    {
        $n = filter_var($value, FILTER_VALIDATE_INT);

        return $n === false || $n <= 0 ? null : min($n, 65535);
    }
}
