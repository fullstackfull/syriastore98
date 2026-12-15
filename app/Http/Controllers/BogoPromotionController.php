<?php

namespace App\Http\Controllers;

use App\Services\MarketingScreenAccess;
use App\Support\Promotions\BogoRule;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\Request;

/**
 * `MKT-003` — «اشترِ واحصل على هدية». THE MERCHANT'S BUY-X-GET-Y RULE.
 * =================================================================================================
 *
 * {@see BogoRule} owns every rule, every bound and the one-authority boundary against the vendored
 * `ProductPricing` engine; {@see \App\Services\Commerce\BogoBasketAllocator} owns the arithmetic.
 * This handler is the door, the form and the worked example. It computes no money, which is what
 * keeps this screen and the basket from disagreeing about what the rule means.
 *
 * THE DOOR IS `MarketingScreenAccess::refusal()`, operator-first, on a permission of its own
 * (`Manage Promotions`) rather than the section's `Manage Marketing` — the reason is in
 * `LoyaltyProgrammeController`'s docblock and it is the same mistake this lane has now avoided
 * three times: the marketing overview filters its tiles by permission AND is itself gated on
 * `Manage Marketing`, so a tile asking for that name is visible to everyone who can open the page.
 *
 * THE WRITE IS ALL-OR-NOTHING AND BOUNDED, because these four numbers decide what a shopper is
 * charged. `BogoRule` clamps and re-sanitises on READ as well: a `settings` row can be written by a
 * console command or a seeder that never passed through this validator, and the row outlives the
 * code that wrote it.
 */
class BogoPromotionController extends Controller
{
    private const PERMISSION = 'Manage Promotions';

    /** @return int|\Illuminate\Http\RedirectResponse the store, or the refusal */
    private function resolveStore()
    {
        $refusal = MarketingScreenAccess::refusal(auth('web')->user(), self::PERMISSION);

        if ($refusal !== null) {
            return redirect()->route('dashboard')->with('error', $refusal === MarketingScreenAccess::NO_STORE
                ? __('No store is selected.')
                : __('Permission denied.'));
        }

        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        return $storeId;
    }

    public function index()
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        return view('marketing.promotions.index', [
            'storeId' => $resolved,
            'rule' => BogoRule::forStore($resolved),
            /*
             * WHY A FORM MIGHT BE DISABLED, IN WORDS. Where the vendored pricing engine is the
             * authority for this store this rule does not run at all, and a merchant looking at a
             * disabled form needs to be told that rather than left to conclude the feature is
             * broken. The same disclosure the loyalty screen makes about the points add-on.
             */
            'standsDown' => BogoRule::standsDownFor($resolved),
            'scopes' => BogoRule::scopes(),
            'example' => $this->workedExample(BogoRule::forStore($resolved)),
            'maxBuyQty' => BogoRule::MAX_BUY_QTY,
            'maxFreeQty' => BogoRule::MAX_FREE_QTY,
            'maxMaxFreeUnits' => BogoRule::MAX_MAX_FREE_UNITS,
        ]);
    }

    /**
     * WHAT THE RULE MEANS, COMPUTED BY THE ENGINE THAT WILL CHARGE IT.
     *
     * THE PREVIEW IS NOT A SENTENCE ABOUT THE ARITHMETIC, IT IS THE ARITHMETIC. The owner's ruling
     * asks for proof that a shopper is charged the figure the preview showed, and the
     * per-line-versus-preview divergence has already been a real defect on the coupon path this
     * week. The cheapest way to make that true is to have one implementation: this hands a
     * synthetic basket to {@see \App\Services\Commerce\BogoBasketAllocator} -- the same class the
     * two basket readers call -- so a change to the allocation rule changes this example with it,
     * and a merchant cannot be shown a promise the checkout will not keep.
     *
     * THE SYNTHETIC BASKET IS ONE PRODUCT IN THREE VARIANTS at deliberately unequal prices, which
     * is the case the row was about: under the default scope they qualify together and the CHEAPEST
     * is the free one. Quantities are one each so the example reads as units.
     *
     * @return array{lines: list<array{label: string, price: float, free: float}>, free_units: int, total: float}
     */
    private function workedExample(BogoRule $rule): array
    {
        $prices = [120.0, 80.0, 100.0];
        $labels = [__('Large'), __('Medium'), __('Small')];

        $lines = [];

        foreach ($prices as $index => $price) {
            $lines[] = [
                'final_price' => $price,
                'qty' => 1,
                'product_id' => 1,
                'variant_id' => $index + 1,
            ];
        }

        $allocator = \App\Services\Commerce\BogoBasketAllocator::forBasket($rule, $lines);

        $shown = [];

        foreach ($lines as $index => $line) {
            $shown[] = [
                'label' => $labels[$index],
                'price' => (float) $line['final_price'],
                'free' => $allocator->discountForLine($index),
            ];
        }

        return [
            'lines' => $shown,
            'free_units' => $allocator->freeUnits(),
            'total' => $allocator->total(),
        ];
    }

    public function store(Request $request)
    {
        $resolved = $this->resolveStore();

        if (! is_int($resolved)) {
            return $resolved;
        }

        $validator = \Validator::make($request->all(), [
            'enabled' => 'nullable|in:1',
            'buy_qty' => 'required|integer|min:1|max:' . BogoRule::MAX_BUY_QTY,
            'free_qty' => 'required|integer|min:1|max:' . BogoRule::MAX_FREE_QTY,
            'scope' => 'required|in:' . implode(',', array_keys(BogoRule::scopes())),
            'max_free_units' => 'required|integer|min:1|max:' . BogoRule::MAX_MAX_FREE_UNITS,
        ]);

        if ($validator->fails()) {
            return redirect()->route('marketing.promotions.index')
                ->with('error', $validator->errors()->first());
        }

        if ($request->input('enabled') === '1' && BogoRule::standsDownFor($resolved)) {
            /*
             * THE ONE-AUTHORITY BOUNDARY, REFUSED AT THE DOOR AS WELL AS IN THE BASKET. The
             * allocator would stand down anyway, so nothing would be discounted — but a merchant
             * who saved "on" and saw no promotion would have no way to find out why. The refusal is
             * the explanation, and it names the thing to turn off.
             */
            return redirect()->route('marketing.promotions.index')->with('error', __('This store has product pricing rules of its own, and they decide discounts for it. Remove them before using this promotion, so that one set of rules decides what a basket costs.'));
        }

        BogoRule::saveFor(
            $resolved,
            (int) (auth('web')->id() ?? 0),
            $request->input('enabled') === '1',
            (int) $request->input('buy_qty'),
            (int) $request->input('free_qty'),
            (string) $request->input('scope'),
            (int) $request->input('max_free_units'),
        );

        return redirect()->route('marketing.promotions.index')
            ->with('success', __('Your promotion has been saved.'));
    }
}
