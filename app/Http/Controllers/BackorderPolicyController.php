<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\Commerce\BackorderPromises;
use App\Support\Commerce\BackorderPolicy;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * MASTER PLAN `INV-006` (`GAP-182`) — THE MERCHANT'S SCREEN FOR THE BACKORDER POLICY: ONE DEFAULT
 * FOR THE SHOP, AND A DATE PER PRODUCT.
 * =================================================================================================
 *
 * «الطلب المسبق الاختياري والصريح.» — *optional and explicit pre-order*, §04-B, with `INV-004`
 * «منع البيع فوق المتاح افتراضياً» / *prevent selling above available by default* beside it.
 *
 * {@see BackorderPromises} records what was already built — two owner rulings and four shopper
 * surfaces — and the two things that were not: a default above the per-product choice, and a date.
 * This is the door onto both.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS SCREEN CANNOT DO, AND IT IS THE FIRST THING TO SAY ABOUT IT
 * -------------------------------------------------------------------------------------------------
 *
 * **IT DOES NOT CHANGE A SINGLE PRODUCT'S PERMISSION, AND IT CANNOT.** The default applies to
 * products created from here on; the date is information about an already-permitted sale. The two
 * readers that decide whether a sale happens — `ProductStockService::mustNotOversell()` and
 * `PaymentController::assertStockAvailable()`, both through
 * `BackorderPolicy::permitsOversell()` — do not read this class, this controller or the document it
 * writes. A screen that could retroactively permit overselling across a catalogue would be a stock
 * business-rule change on live data, which `CLAUDE.md` §2 reserves to the owner and `J74`'s
 * *"overselling must require explicit permission"* rules out in the same words.
 *
 * That is also why {@see index()} lists ONLY the products whose own choice already permits a
 * backorder. A date on a product that refuses one would be a promise about a sale that will not
 * happen, and offering the field would imply the date grants something. The screen says so rather
 * than leaving the merchant to infer it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHICH REQUEST KEY EACH HANDLER READS
 * -------------------------------------------------------------------------------------------------
 *
 * `Request::__get` reads `all()` BEFORE route parameters, so `$request->product` would resolve to a
 * POSTED BODY KEY when both exist — and a guard that authorises one row while the handler mutates
 * another is not a guard. {@see promise()} takes the product as a METHOD ARGUMENT, which is the
 * route parameter and which no body key can change. The date is the only thing read from the body,
 * and `BackorderPromises::rememberPromise()` re-checks the product's store before storing it.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY AND THE GATE
 * -------------------------------------------------------------------------------------------------
 *
 * `Manage Products` (read) and `Edit Products` (write) — EXISTING seeded names from
 * `Utility::addNewData()`. Laratrust runs with `permissions_as_gates => false`, so `@can()` is
 * ALWAYS false here and the check is `isAbleTo()`; a permission no row exists for can be held by no
 * role, so gating on a new name would be a permanent 403.
 *
 * `Product` registers `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the
 * scope adds NO predicate for ANY principal: the list's `products.store_id` predicate is the whole
 * tenancy control, and route-model binding on `{product}` is deliberately not used.
 *
 * THERE IS NO OPERATOR LIMB, for the reason `ProductBundleDefinitionController` records:
 * `getCurrentStore()` answers a literal `1` for a `super admin` with no `current_store`, and store 1
 * is a real merchant's store — so an operator limb on a WRITE door would be a door into one
 * tenant's catalogue rather than a bypass of a permission. An operator who HAS switched
 * `users.current_store` into a merchant's store and also holds `Edit Products` is the same recorded
 * residual the bundle composer and the complements screen carry, and the operator holds neither
 * product permission by default.
 */
class BackorderPolicyController extends Controller
{
    /** One screenful of products. The same figure the stock screen beside it uses. */
    private const PER_PAGE = 25;

    /** @return array{0: ?RedirectResponse, 1: ?int} */
    private function gate(string $permission): array
    {
        $user = auth()->user();

        if (! $user || ! $user->isAbleTo($permission)) {
            return [redirect()->back()->with('error', __('Permission denied.')), null];
        }

        if (OperatorStoreSelection::unchosen()) {
            OperatorStoreSelection::logRefusal('BackorderPolicyController::' . $permission);

            return [redirect()->back()->with('error', __('Select a store before editing the backorder policy.')), null];
        }

        $id = getCurrentStore();

        return [null, $id === null || $id === '' ? null : (int) $id];
    }

    public function index()
    {
        [$refusal, $storeId] = $this->gate('Manage Products');

        if ($refusal) {
            return $refusal;
        }

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        /*
         * ONLY THE PRODUCTS THAT ALREADY PERMIT A BACKORDER — see the class docblock. The predicate
         * names the two permissive words from `BackorderPolicy::CHOICES` rather than negating the
         * strict one, because a NULL or a stale value is not a permission either: `J74` inverted
         * exactly that default, and `whereNot('stock_order_status', 'not_allow')` would list every
         * legacy NULL row as though it were an explicit permission.
         */
        $products = Product::query()
            ->where('products.store_id', $storeId)
            ->whereIn('products.stock_order_status', [BackorderPolicy::NOTIFY_CUSTOMER, BackorderPolicy::ALLOW])
            ->orderBy('products.name')
            ->paginate(self::PER_PAGE);

        return view('backorder_policy.index', [
            'products' => $products,
            'promises' => BackorderPromises::promises($storeId),
            'storeDefault' => BackorderPromises::defaultChoiceFor($storeId),
            'choices' => BackorderPolicy::CHOICES,
        ]);
    }

    /**
     * The store's default for products created from here on.
     *
     * NOT APPLIED TO EXISTING ROWS, and the success message says so in the merchant's own language
     * rather than leaving them to discover it. A sweep over `products.stock_order_status` would be
     * the live stock-rule change this whole slice is written to avoid.
     */
    public function storeDefault(Request $request): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        $outcome = BackorderPromises::rememberDefault($storeId, $request->input('choice'), auth()->id());

        return $outcome === ''
            ? redirect()->back()->with('success', __('Saved. New products will start with this choice; the products you already have are unchanged.'))
            : redirect()->back()->with('error', __('Choose one of the three backorder options.'));
    }

    /**
     * Promise a date for one product, or clear it.
     *
     * `$productId` IS THE ROUTE PARAMETER — see the class docblock.
     */
    public function promise(Request $request, $productId): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        $date = $request->input('available_from');

        $outcome = BackorderPromises::rememberPromise($storeId, $productId, $date, auth()->id());

        /*
         * ONE SENTENCE PER REASON, because the reasons are different facts and a merchant can act
         * on only one of them. `CLAUDE.md` §1: a refusal must be keyed on the REASON — every door
         * here answers 302, so "that product is not yours" and "that date has passed" are the same
         * status and opposite facts.
         */
        return match ($outcome) {
            '' => redirect()->back()->with('success', $date === null || $date === ''
                ? __('Date removed.')
                : __('Date saved.')),
            BackorderPromises::IN_THE_PAST => redirect()->back()
                ->with('error', __('Choose a date that has not already passed.')),
            BackorderPromises::TOO_FAR_AHEAD => redirect()->back()
                ->with('error', __('That date is too far ahead to promise a shopper.')),
            BackorderPromises::FOREIGN_PRODUCT => redirect()->back()
                ->with('error', __('That product is not in your store.')),
            BackorderPromises::UNKNOWN_PRODUCT => redirect()->back()
                ->with('error', __('That product no longer exists.')),
            default => redirect()->back()->with('error', __('Give a date as a real calendar day.')),
        };
    }
}
