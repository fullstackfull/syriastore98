<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\ProductCustomisations;
use App\Support\Catalogue\CustomisationRefusalMessages;
use App\Support\Catalogue\VariantCombination;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PRD-003` — THE SHOPPER'S OWN DOOR FOR A PERSONALISED ITEM, WITHOUT JAVASCRIPT AND WITHOUT A
 * SECOND BASKET WRITER.
 * =================================================================================================
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *
 * `product_customisations` and `product_customisation_values` were built on 2026-12-05 with a
 * merchant screen over them and **no shopper surface at all**: measured before this class,
 * `ProductCustomisations::record()`, `forCart()`, `forOrder()` and `attachCartToOrder()` had ZERO
 * callers in `app/`. A merchant could declare that a mug takes an engraving and no shopper could
 * ever type one — which is exactly what the owner directive's §9 means by *"a controller plus a
 * table is not a finished feature"*.
 *
 * -------------------------------------------------------------------------------------------------
 * THIS CLASS CONTAINS NO BASKET LOGIC AND NO PRICING. IT IS A DOOR.
 * -------------------------------------------------------------------------------------------------
 *
 * It forwards to `CartController::product_cartlist()` — the shop's one add-to-basket writer, which
 * also records the answers — and converts that writer's JSON envelope into a flash and a redirect,
 * exactly as {@see ComplementBasketController::add()} does for the suggestion rail. Everything the
 * writer already owns is left to it: the quantity parser, `P4-F003` (a shopper signed in at store B
 * may not fill a basket in store A), the explicit `products.store_id` predicate, every stock and
 * variant refusal, the guest basket cookie, and `PRD-003`'s own gate.
 *
 * SO WHY DOES THE DOOR JUDGE THE ANSWERS TOO? Because the writer answers ONE `message` and this
 * form has as many fields as the merchant declared. `ProductCustomisations::judge()` is called here
 * for PRESENTATION — to put a sentence beside each refused field and hand the shopper their own
 * text back — and it writes nothing. The writer calls the SAME judgement as its gate, so the rule
 * is not duplicated and the door is not the thing enforcing it: delete this class and a required
 * field is still required.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY IDENTIFIER COMES FROM THE ROUTE OR THE PRINCIPAL. NONE COMES FROM THE BODY.
 * -------------------------------------------------------------------------------------------------
 *
 * `$storeSlug` and `$productId` are METHOD ARGUMENTS, so they are route parameters:
 * `Request::__get` reads `all()` BEFORE route parameters, so `$request->product` would resolve to a
 * posted body key when both exist, and a handler that judges one row while mutating another is not
 * guarded. The product is then re-read with an explicit `products.store_id` predicate, because
 * `Product` is outside `config/tenancy.php`'s `scoped_models` and `Product::find()` adds NO
 * predicate for anybody — the S19 cross-tenant stock drain.
 *
 * AND `product_id` IS OVERWRITTEN ON THE FORWARDED REQUEST, not merely checked. The writer reads
 * `$request->product_id`; if the body could name a different product than the route segment, this
 * method would judge the route's fields and the writer would add the body's product. Merging the
 * route's own id makes the two agree by construction rather than by comparison.
 *
 * `variant_id` IS OVERWRITTEN FOR THE SAME REASON, from the shopper's chosen terms. The page's
 * variant chooser posts `varint[<attribute>]`, which only JavaScript has ever turned into an id
 * (see {@see VariantCombination}); this door resolves it server-side so a no-script shopper buys
 * the variant they chose rather than the page's default. A product with no variants resolves
 * nothing and the key is left exactly as it arrived.
 *
 * -------------------------------------------------------------------------------------------------
 * NOTHING IS WRITTEN WHEN ANYTHING IS REFUSED.
 * -------------------------------------------------------------------------------------------------
 *
 * The judgement runs BEFORE the forward, so a refused personalisation never changes a basket. That
 * ordering is the correction `CartController`'s own activity-log block records making the other
 * way round: a refused add that still left a row is worse than no row at all.
 */
class ProductPersonalisationController extends Controller
{
    /**
     * The most answers carried back into a refused form.
     *
     * The same ceiling and the same reason as `BundleSelectionController::REDISPLAY_MAX_MEMBERS`:
     * the restored bag goes into the SESSION, whose driver here is `database`, so an unbounded
     * one is an unbounded row written by an unauthenticated request. A merchant declaring more
     * than fifty fields on one product is not a case this protects — it is the posted bag, which
     * is whatever the body said, that is bounded.
     */
    public const REDISPLAY_MAX_FIELDS = 50;

    /**
     * Add a personalised item to the basket and come back to the page the shopper was on.
     */
    public function add(Request $request, $storeSlug = null, $productId = null): RedirectResponse
    {
        $slug = is_string($storeSlug) ? $storeSlug : '';
        $store = getStore($slug);

        if (empty($store)) {
            return redirect()->back()->with('error', __('Something went wrong'));
        }

        $key = filter_var($productId, FILTER_VALIDATE_INT);

        $product = $key === false || $key < 1
            ? null
            : Product::where('id', $key)->where('store_id', $store->id)->first();

        if (empty($product)) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        $answers = ProductCustomisations::postedAnswers($request->input('customisation'));
        $refusals = ProductCustomisations::judge($store->id, $product->id, $answers);

        if ($refusals !== []) {
            return $this->refuse($store->id, $product->id, $answers, $refusals, $request);
        }

        /*
         * THE VARIANT, RESOLVED FROM WHAT THE SHOPPER CHOSE.
         *
         * Only when the product is a variant product AND the chooser was answered: an unresolved
         * combination is reported here rather than forwarded, because the writer's own sentence
         * for it ("Please Select a variant in a product") describes a shopper who chose nothing,
         * not one who chose a pair the merchant does not sell.
         *
         * `isOffered()` IS CONSULTED SO BOTH ENDS REFUSE THE SAME SET. The writer refuses a
         * variant whose `variation_option` lacks `enabled` with a sentence about the VARIANT; a
         * shopper who only ever saw a colour and a size has no variant to reason about, so the
         * door refuses the same row first and says what they can act on — choose again. The two
         * refusals are deliberately one sentence here: from the shopper's side "we do not make
         * that pair" and "we have stopped making that pair" are the same fact, and separating them
         * would disclose which combinations the merchant has withdrawn.
         */
        if ((int) $product->variant_product === 1 && $request->has('varint')) {
            $variant = VariantCombination::resolve($product, $request->input('varint'));

            if (! $variant || ! VariantCombination::isOffered($variant)) {
                return $this->again($answers, $request)
                    ->with('error', __('That combination of options is not available. Please choose again.'));
            }

            $request->merge(['variant_id' => (int) $variant->id]);
        }

        $request->merge(['product_id' => (int) $product->id]);

        $outcome = app(CartController::class)->product_cartlist($request, $slug);

        /*
         * The writer returns an array in every branch. A future refactor that made it return a
         * response object would otherwise land here as a silent "nothing happened", so the shape
         * is tested rather than assumed.
         */
        if (! is_array($outcome)) {
            return redirect()->back()->with('error', __('Something went wrong'));
        }

        /*
         * `Utility::success()` and `Utility::error()` both return an ARRAY shaped
         * `['status' => 1|0, 'message' => …, 'data' => ['message' => …]]`, and the sentence a
         * shopper needs is the one inside `data`: the top-level `message` is the literal string
         * `successfull` or `fail`, so reading it would print the word "fail" to a shopper.
         */
        $sentence = $outcome['data']['message'] ?? '';
        $sentence = is_string($sentence) && trim($sentence) !== ''
            ? $sentence
            : __('Something went wrong');

        if ((int) ($outcome['status'] ?? 0) === 1) {
            return redirect()->back()->with('success', $sentence);
        }

        // A refusal from the writer keeps the shopper's own text on the form, for the same reason
        // a refused bundle selection does: retyping an engraving because the item went out of
        // stock is the shopper paying for the shop's answer.
        return $this->again($answers, $request)->with('error', $sentence);
    }

    /**
     * A REFUSED FORM, WITH A SENTENCE BESIDE EVERY FIELD AND THE SHOPPER'S OWN TEXT STILL IN IT.
     *
     * Through `withErrors()` rather than a flash bag of my own: `ViewErrorBag` is already shared
     * with every view by `ShareErrorsFromSession`, so `$errors->first('customisation.<id>')` works
     * in all four copies of `front_end/layouts/app.blade.php` with no layout edit — the same
     * property that makes the flash toast work everywhere.
     *
     * The keys are `customisation.<id>`, which is the posted field's own name, so the association
     * between a message and an input is the input's name rather than a second index to keep in
     * step.
     *
     * @param  array<int|string, string>  $answers
     * @param  array<int, string>  $refusals
     */
    private function refuse($storeId, $productId, array $answers, array $refusals, Request $request): RedirectResponse
    {
        $fields = ProductCustomisations::forProduct($storeId, $productId)->keyBy('id');

        $bag = [];

        foreach ($refusals as $fieldId => $reason) {
            $bag['customisation.' . $fieldId] = CustomisationRefusalMessages::forReason(
                (string) $reason,
                $fields->get((int) $fieldId)
            );
        }

        return $this->again($answers, $request)
            ->withErrors($bag)
            ->with('error', CustomisationRefusalMessages::first($refusals, $fields->values()));
    }

    /**
     * Back to the page with the shopper's answers restored.
     *
     * ONLY SCALAR ANSWERS, AND ONLY UP TO THE CEILING. The bag is request bytes: a nested array or
     * an object would be written into the session as-is, and `BundleSelectionController`'s
     * docblock carries the measurement behind both limits.
     *
     * The quantity and the chosen variant terms ride along, because a refused form that silently
     * resets the quantity to 1 is a shopper buying one of something they asked for three of.
     *
     * @param  array<int|string, string>  $answers
     */
    private function again(array $answers, Request $request): RedirectResponse
    {
        $restored = [];

        foreach ($answers as $fieldId => $value) {
            if (count($restored) >= self::REDISPLAY_MAX_FIELDS) {
                break;
            }

            $restored[$fieldId] = $value;
        }

        $input = ['customisation' => $restored];

        $qty = $request->input('qty');

        if (is_scalar($qty)) {
            $input['qty'] = (string) $qty;
        }

        $chosen = $request->input('varint');

        if (is_array($chosen)) {
            $terms = [];

            foreach ($chosen as $attribute => $term) {
                if (is_scalar($term) && count($terms) < self::REDISPLAY_MAX_FIELDS) {
                    $terms[$attribute] = (string) $term;
                }
            }

            $input['varint'] = $terms;
        }

        return redirect()->back()->withInput($input);
    }
}
