<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\Commerce\BundleBasket;
use App\Support\Commerce\BundleRefusalMessages;
use App\Support\Commerce\CartBundleSelection;
use App\Support\Commerce\GuestBasketIdentity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;

/**
 * OWNER DIRECTIVE `J62` / `PRD-005` CLAUSE (ii) — THE TWO STOREFRONT DOORS A SHOPPER USES: ADD A
 * BUNDLE, AND REMOVE ONE.
 * =================================================================================================
 *
 * The directive, verbatim: *"Immediately complete the remaining PRD-005 functionality, including
 * the shopper-facing flexible selector and its actual checkout integration. Use the existing
 * ProductBundle architecture and refusalForSelection contract, including storefront themes, cart
 * behaviour, pricing, inventory and order integration."*
 *
 * -------------------------------------------------------------------------------------------------
 * A FORM POST AND A REDIRECT, NOT AN AJAX ENDPOINT. THREE REASONS, ALL OF THEM MEASURED.
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **IT WORKS WITH NO JAVASCRIPT.** A selector is a set of real `<input>`s inside a real
 *      `<form>`, so it is operable by keyboard, announced by a screen reader and submittable
 *      before any script has run. `public/assets/js/front-theme.js` drives the loose add-to-cart
 *      button by reading HTML ATTRIBUTES off it (`product_id`, `variant_id`, and a `qty` it finds
 *      with `$(this).closest('div').find(...)`) — a shape that cannot carry a per-member quantity
 *      map at all without a new script, and `P03-A-03` records what the attribute-driven stepper
 *      cost in accessibility terms before it was given real labels.
 *   2. **THE REFUSAL REACHES THE SHOPPER THROUGH A CHANNEL ALL FOUR THEMES ALREADY HAVE.** Every
 *      one of the four `front_end/layouts/app.blade.php` copies — the three themes' plus the
 *      `resources/views` fallback, and `CLAUDE.md` is explicit that a layout-level change must be
 *      made four times — renders `Session::get('success')` and `Session::get('error')` as a toast.
 *      Measured: one occurrence of each in each of the four. So a flash is delivered on every
 *      theme a shopper can land on with **no layout edit at all**, which is the lowest-risk way to
 *      satisfy the directive's "storefront themes" clause.
 *   3. **A REDIRECT RE-RENDERS THE BASKET BADGE SERVER-SIDE.** The AJAX add has to patch
 *      `#cart-count` itself (and `front-theme.js` dereferences `response.data.count` on the FIRST
 *      line of its success handler, before it looks at `status` — which is how an envelope with no
 *      `data` key once produced a dead button with no explanation). A full response has no such
 *      coupling.
 *
 * -------------------------------------------------------------------------------------------------
 * WHICH REQUEST KEY EACH HANDLER READS, STATED RATHER THAN IMPLIED
 * -------------------------------------------------------------------------------------------------
 *
 * `Request::__get` reads `all()` BEFORE route parameters, so `$request->product` would resolve to a
 * POSTED BODY KEY when both exist — and a guard that authorises one row while the handler mutates
 * another is not a guard. So:
 *
 *   * the STORE is `getStore($storeSlug)`, from the route segment, taken as a method argument;
 *   * the PARENT PRODUCT is `$productId`, a method argument, which is the route parameter and which
 *     no body key can change;
 *   * the only things read from the body are the `selection` map and the `group` token, and neither
 *     is ever used as a tenant predicate. The selection's product ids are resolved against the
 *     store's own rows by `BundleBasket::memberRows()`; the group token narrows a set that is
 *     already the principal's own basket and can never widen it.
 *
 * NEVER `getCurrentStore()`. It reads the DEFAULT guard (`web`): null for a shopper, and for a
 * shopper who also holds a panel login it answers for *that merchant's* store — `CLAUDE.md` §1, and
 * P1-SEC-71 is the measured instance (ticket edits stored in a folder no store's id is part of).
 *
 * -------------------------------------------------------------------------------------------------
 * THE PRINCIPAL, AND THE ONE CHECK A STOREFRONT WRITER CANNOT SKIP
 * -------------------------------------------------------------------------------------------------
 *
 * `auth('customers')->user()` is the shopper, or null for a guest. {@see basketOwner()} then makes
 * the SAME comparison `CartController::product_cartlist()` makes as `P4-F003`: a shopper signed in
 * at store B posting to store A's slug is refused, because this handler takes its tenant from the
 * URL and its principal from a session and the two were never compared. The global scope does not
 * help — a shopper authenticates on the `customers` guard, which leaves the DEFAULT guard empty, so
 * `StoreScope::resolveTenant()` resolves nothing and `null_tenant => 'open'` adds NO predicate. And
 * the slug is caller input, so comparing a row's `store_id` to it would compare the caller's own two
 * values; what makes this a tenant check is that one side is the PRINCIPAL.
 *
 * A NULL `customers.store_id` is TOLERATED, for the sibling's stated reason:
 * `ApiController::resolveStoreCustomer()`'s docblock records the legacy-row count as a measurement
 * still owed rather than a closed question, so narrowing it here would be a different decision
 * taken quietly.
 *
 * -------------------------------------------------------------------------------------------------
 * THERE IS NO PERMISSION CHECK, AND THAT IS CORRECT RATHER THAN MISSING
 * -------------------------------------------------------------------------------------------------
 *
 * These are STOREFRONT doors. A guest may fill a basket — that is what the storefront is — so there
 * is no `isAbleTo()` here and no `auth` middleware, exactly like `product_cart`, `cart-remove` and
 * `cart-clear` beside them in `routes/customer.php`. What bounds them is the basket identity: a
 * signed-in shopper's own `customers` id, or a guest's own `cart` cookie, both of which
 * `Cart::forCustomer()` / `Cart::forGuestCookie()` refuse to interpret loosely (P1-SEC-23 /
 * P1-SEC-24). `.claude/skills/store-syria-laravel-tenancy` §1's operator-first ordering has nothing
 * to apply to: no permission is enforced, so there is no limb a `super admin` could be refused by.
 */
class BundleSelectionController extends Controller
{
    /**
     * HOW MANY MEMBER QUANTITIES ARE FLASHED BACK AFTER A REFUSAL.
     *
     * A bundle definition's member list is written by a merchant and the largest this project has
     * ever rendered is a handful; this is a ceiling on a caller-supplied map, not a product rule,
     * and `selectionForRedisplay()` says why it exists. The refusal itself is NOT bounded by this
     * -- `ProductBundle::refusalForSelection()` sees every posted key -- so a payload above the
     * ceiling is still refused for its real reason and merely comes back with fewer boxes filled.
     */
    public const REDISPLAY_MAX_MEMBERS = 50;

    public function __construct(private ?BundleBasket $basket = null)
    {
        $this->basket = $basket ?: new BundleBasket();
    }

    /**
     * ADD A BUNDLE TO THE BASKET.
     *
     * `$storeSlug` and `$productId` are method arguments — the route's own segments. See the
     * docblock on which key each handler reads.
     */
    public function add(Request $request, $storeSlug, $productId): RedirectResponse
    {
        $store = getStore($storeSlug ?: '');

        if (empty($store)) {
            /*
             * P4-F007's shape: an unknown slug must not reach the rest of the handler, every
             * statement of which assumes a store. `back()` and not a 404, because this door is
             * only ever reached from a form on a page that HAS a store — a 404 here would be a
             * second answer to a question the product page already answered.
             */
            return redirect()->back()->with('error', __('Something went wrong'));
        }

        [$owner, $ownerRefusal] = $this->basketOwner($store);

        if ($ownerRefusal !== '') {
            return $this->refuse($ownerRefusal);
        }

        $product = $this->product($productId, (int) $store->id);

        if (! $product) {
            return $this->refuse(BundleRefusalMessages::PARENT_GONE);
        }

        /*
         * THE SELECTION, AS POSTED. `input('selection')` and not `$request->selection`: the latter
         * goes through `__get`, and while both resolve the body here the explicit call is the one
         * that cannot be confused with a route parameter by a later reader.
         *
         * A non-array is normalised to an empty array rather than refused separately, so the
         * refusal the shopper gets is `EMPTY_SELECTION` -- "choose something" -- which is both true
         * and actionable. A dedicated "malformed request" sentence would be a second way of saying
         * the same thing to somebody who posted nothing.
         */
        $selection = $request->input('selection');
        $selection = is_array($selection) ? $selection : [];

        [$refusal, $bundle, $names] = $this->basket->refusalForAdd($store, $product, $selection);

        if ($refusal !== '') {
            return $this->refuse($refusal, $bundle, $selection, $names);
        }

        $group = $this->basket->add(
            $store,
            $product,
            $bundle,
            $selection,
            $owner['customer_id'],
            $owner['guest_cookie']
        );

        if ($group === '') {
            /*
             * `refusalForAdd()` said yes and the write produced nothing. Nothing in the current
             * code reaches this -- the three conditions `add()` returns `''` for are all covered by
             * the refusal above -- so it is LOGGED rather than silently redirected: a success flash
             * for a basket that did not change is the one outcome a shopper cannot detect.
             */
            Log::warning('bundle add: validated selection produced no cart lines', [
                'store_id' => $store->id,
                'product_id' => $product->id,
                'customer_id' => $owner['customer_id'],
            ]);

            return $this->refuse(BundleRefusalMessages::NO_BASKET);
        }

        if ($owner['customer_id'] === null) {
            /*
             * THE GUEST'S BASKET IDENTIFIER IS RE-QUEUED, exactly as `product_cartlist()` does.
             * `GuestBasketIdentity::forRequest()` returns the request's own cookie when it has a
             * usable one and the session id otherwise -- so on a first-time visitor's first add
             * this is what makes the identifier the rows were written under survive the response.
             * Without it the lines exist and no later request can name them.
             */
            Cookie::queue(GuestBasketIdentity::COOKIE, $owner['guest_cookie'], 1440);
        }

        return redirect()->back()->with('success', __('The bundle was added to your basket.'));
    }

    /**
     * REMOVE A BUNDLE FROM THE BASKET — every line of one group, in one action.
     *
     * The group token comes from the body, and it is the only thing that can name a bundle. It is
     * used ONLY to narrow the rows of the basket this principal already owns
     * (`BundleBasket::remove()`), so a forged or borrowed token matches nothing. The refusal and
     * the success are different sentences, because "that bundle is no longer in your basket" and
     * "removed" are different facts and a shopper who clicks twice should be told which happened.
     */
    public function remove(Request $request, $storeSlug): RedirectResponse
    {
        $store = getStore($storeSlug ?: '');

        if (empty($store)) {
            return redirect()->back()->with('error', __('Something went wrong'));
        }

        [$owner, $ownerRefusal] = $this->basketOwner($store);

        if ($ownerRefusal !== '') {
            return $this->refuse($ownerRefusal);
        }

        $group = $request->input('group');

        if (! CartBundleSelection::isGroup($group)) {
            return redirect()->back()->with('error', __('That bundle is no longer in your basket.'));
        }

        $removed = $this->basket->remove($store, $owner['customer_id'], $owner['guest_cookie'], $group);

        return $removed > 0
            ? redirect()->back()->with('success', __('The bundle was removed from your basket.'))
            : redirect()->back()->with('error', __('That bundle is no longer in your basket.'));
    }

    /**
     * WHOSE BASKET THIS REQUEST IS ABOUT — and the `P4-F003` comparison, in one place.
     *
     * Returns `[['customer_id' => ?int, 'guest_cookie' => ?string], $refusalReason]`. Exactly one of
     * the two identifiers is non-null, which is what `BundleBasket` branches on.
     *
     * @return array{0: array{customer_id: ?int, guest_cookie: ?string}, 1: string}
     */
    private function basketOwner(mixed $store): array
    {
        $customer = auth('customers')->user();

        if ($customer) {
            /*
             * P4-F003 — A SIGNED-IN SHOPPER MAY ONLY FILL A BASKET IN THEIR OWN STORE.
             *
             * The same comparison `CartController::product_cartlist()` carries as a measured
             * security fix: without it a shopper signed in at store B could post to store A's slug
             * and persist a row in store A carrying store B's `customer_id`, which
             * `PaymentController::processOrder()` then carries onto an order in store A —
             * cross-tenant ATTRIBUTION, an order from a customer who does not exist in that store.
             *
             * A NULL `customers.store_id` is tolerated; see the class docblock.
             */
            if ($customer->store_id !== null && (int) $customer->store_id !== (int) $store->id) {
                return [['customer_id' => null, 'guest_cookie' => null], BundleRefusalMessages::NO_BASKET];
            }

            return [['customer_id' => (int) $customer->id, 'guest_cookie' => null], ''];
        }

        $cookie = GuestBasketIdentity::forRequest();

        if (! GuestBasketIdentity::isUsable($cookie)) {
            /*
             * Neither a shopper nor a usable guest identifier. `forRequest()` falls back to the
             * session id, which always satisfies the shape, so nothing shipped reaches this —
             * it is here because a basket written under an identifier no later request can name
             * is worse than a refusal, and that is exactly what `P4-F004` measured.
             */
            return [['customer_id' => null, 'guest_cookie' => null], BundleRefusalMessages::NO_BASKET];
        }

        return [['customer_id' => null, 'guest_cookie' => $cookie], ''];
    }

    /**
     * This store's product with this id, or null.
     *
     * NOT route-model binding and NOT `Product::find()`. Both answer with another tenant's product:
     * `Product` registers `StoreScope` and is **not** in `config/tenancy.php`'s `scoped_models`, so
     * `StoreScope::isActiveFor()` short-circuits and the scope adds NO predicate for ANY principal
     * — the S19 stock drain.
     */
    private function product($id, int $storeId): ?Product
    {
        $key = filter_var($id, FILTER_VALIDATE_INT);

        if ($key === false || $key <= 0) {
            return null;
        }

        return Product::query()
            ->where('products.store_id', $storeId)
            ->where('products.id', $key)
            ->first();
    }

    /**
     * ONE SENTENCE PER REASON, never a generic "invalid".
     *
     * The directive requires it and `ProductBundle::refusalForSelection()`'s own docblock gives the
     * engineering reason: a refusal without a reason is indistinguishable from a crash, from an
     * earlier rule and from a rule that never ran — and a mutant that changes WHICH rule refuses
     * rather than whether is invisible to a test that asks only "whether". `BundleRefusalMessages`
     * owns the mapping and this method owns nothing but the redirect.
     *
     * @param  array<int|string, int|string>  $selection
     * @param  array<int, string>  $names
     */
    private function refuse(
        string $reason,
        $bundle = null,
        array $selection = [],
        array $names = []
    ): RedirectResponse {
        return redirect()->back()
            ->withInput(['selection' => $this->selectionForRedisplay($selection)])
            ->with('error', BundleRefusalMessages::forReason($reason, $bundle, $selection, $names));
    }

    /**
     * THE SHOPPER'S OWN QUANTITIES, FLASHED BACK SO A REFUSAL DOES NOT ERASE THEM.
     *
     * MEASURED BEFORE THIS CHANGE: `refuse()` carried no input, so a shopper who filled two of the
     * three items a flexible bundle asks for, was refused by
     * `ProductBundle::refusalForSelection()`, and landed back on the product page saw every
     * quantity at its `min` again -- usually zero -- and the server-rendered "Items chosen" readout
     * back at zero with it. The sentence said what was wrong and the form said nothing had been
     * typed, which is the same defect shape as a filter panel that applies a filter and then
     * renders its own boxes unticked: the shopper cannot tell what the refusal was ABOUT.
     *
     * WHY THE WHOLE INPUT IS NOT FLASHED. `withInput()` with no argument flashes the entire body,
     * and nothing on this path needs any key but `selection`. So the one key is named, which also
     * means a future field cannot start being re-displayed by accident.
     *
     * The map is normalised rather than echoed verbatim: keys to positive ints, values to ints,
     * anything else dropped, and the whole thing capped. MEASURED rather than assumed, because the
     * first draft of this paragraph said "cookie-backed": `config/session.php` defaults to
     * `database` and `.env.example` sets `database`, so a flashed map is a row write on every
     * refusal rather than a response header. That is a smaller cost than a cookie, and the bound
     * still belongs here -- a posted `selection` is caller-supplied and unbounded in both key count
     * and value length, and this is a door no authentication stands in front of. A quantity ABOVE the member's `max` is deliberately kept -- the refusal the
     * shopper just read is about that number, so showing it is the point -- and
     * `bundle-selector.blade.php` only ever reads back the ids of members it rendered itself.
     *
     * @param  array<int|string, mixed>  $selection
     * @return array<int, int>
     */
    private function selectionForRedisplay(array $selection): array
    {
        $clean = [];

        foreach ($selection as $productId => $quantity) {
            if (count($clean) >= self::REDISPLAY_MAX_MEMBERS) {
                break;
            }

            if (! is_scalar($quantity) || ! is_numeric($quantity)) {
                continue;
            }

            $id = (int) $productId;

            if ((string) $id !== trim((string) $productId) || $id <= 0) {
                continue;
            }

            $clean[$id] = (int) $quantity;
        }

        return $clean;
    }
}
