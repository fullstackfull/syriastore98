<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductCustomisation;
use App\Services\ProductCustomisations;
use App\Support\Catalogue\CustomisationFieldType;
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
 * PRICE in the order record) is a separate requirement, owned by another lane as `PRICE-003`. No
 * price column is added here and no existing one is touched. When that lane adds it, it belongs in
 * exactly two places and the schema was shaped for both:
 *
 *   1. `product_customisations` — the merchant's PRICE LIST: what this field, or each of its
 *      options, costs. A per-field surcharge is one nullable decimal column on this table; a
 *      per-option surcharge is a `price` key inside each entry of the existing `options` JSON,
 *      which `CustomisationFieldType::cleanOptions()` already passes through structurally.
 *   2. `product_customisation_values` — the CHARGED amount, snapshotted on the answer, beside the
 *      `label_snapshot` and `type_snapshot` columns that are there for the same reason. PRD-004's
 *      text says the ORDER RECORD, and this row is the order record for a customisation. A
 *      price read live off the field at invoice time would re-price a historical order whenever
 *      the merchant edited their list, which is the defect the two snapshot columns already exist
 *      to prevent.
 *
 * Nothing about PRD-003 needs the price: a field's vocabulary, its options, its answer and its
 * file are all well defined without one. So this was built rather than blocked.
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

        ProductCustomisation::create([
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
        ]);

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

        $field->type = $type;
        $field->label = $label;
        $field->help_text = trim((string) $request->input('help_text')) ?: null;
        $field->required = $request->input('required') ? 1 : 0;
        $field->status = $request->input('status') ? 1 : 0;
        $field->max_length = $this->maxLength($request->input('max_length'));
        $field->options = $options;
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
