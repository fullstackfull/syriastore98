{{--
    `J62` / `PRD-005` CLAUSE (ii) — EVERY BUNDLE IN THE BASKET, RE-VALIDATED, WITH A WAY OUT.
    =========================================================================================

    The owner directive asks that the selection *"be re-validated on the way to checkout (a
    definition can change after the line was added)"* and that a bundle be *"editable or at least
    removable"*. This is both halves: one block per bundle in the basket, naming its members, with
    a Remove button — and, where the bundle no longer matches the merchant's current definition,
    the refusal's OWN sentence rather than a generic warning.

    Included by the cart page and the checkout summary, which is the whole of "the way to
    checkout" on the web storefront.

    ---------------------------------------------------------------------------------------------
    WHY THIS VIEW ASKS THE SERVICE ITSELF RATHER THAN BEING HANDED A VARIABLE.

    Three surfaces render the basket from three different entry points —
    `HomeController::cart_page()`, `HomeController::checkout()` and
    `CartController::cart_list_sidebar()` — and the signed-in and guest arms are built by two
    different readers. Computing this in each controller would be six edits for one fact, and
    `cart_list_sidebar()` is a JSON-ish responder whose shape other clients read.

    These storefront views already query directly, and that is this project's local convention
    rather than a shortcut taken here: `cart-list.blade.php` itself calls
    `\App\Models\Utility::GetValueByName()` and `\App\Models\TaxOption::where(...)`, and
    `product-detail.blade.php` calls `\App\Support\Commerce\SaleAvailability::forRow()` in a raw-PHP
    block. The cost is bounded and stated: one basket read plus, per bundle, one `settings` read and
    one product lookup — on a page that already issues a query per line.

    THE WORDS "raw-PHP block" ABOVE ARE DELIBERATE, AND THIS PARAGRAPH NAMES NO DIRECTIVE AND NO
    COMMENT DELIMITER ON PURPOSE. Measured here TWICE, as two HTTP 500s whose messages named
    neither a comment nor this file's prose, which is why both halves are recorded:

      1. Writing the raw-PHP directive's NAME in this comment opened a raw block.
         `BladeCompiler::compileString()` runs `storeUncompiledBlocks()` BEFORE `compileComments()`,
         and both are non-greedy over the whole file, so the name inside a comment pairs with the
         real closing directive far below and everything between becomes raw PHP. The error was
         *"syntax error, unexpected token endforeach"* — a token this file's author never wrote
         inside PHP.
      2. Writing the comment's own opening delimiter inside this comment ENDED the comment there,
         so the prose after it became live template and the loop directive quoted in it compiled.
         Same error message, different cause, and the fix for the first looked like the cause of
         the second.

    `CLAUDE.md` records this compiler trap; these are two instances of it, both inside the comment
    that explains why the block below exists. Say what a directive DOES; do not spell it.

    ---------------------------------------------------------------------------------------------
    THE PRINCIPAL, AND WHY `getCurrentStore()` APPEARS NOWHERE.

    `$store` is shared onto every storefront view by `ViewServiceProvider`, from the ROUTE's slug.
    `getCurrentStore()` would read the default `web` guard — null for a shopper, and for a shopper
    who also holds a panel login it answers for *that merchant's* store (`CLAUDE.md` §1; P1-SEC-71
    is the measured instance). The basket is keyed on the PRINCIPAL: the `customers`-guard id, or
    the guest's own `cart` identifier, and `BundleBasket` passes each through `Cart::forCustomer()`
    / `Cart::forGuestCookie()`, which refuse an identifier of the wrong shape by matching NOTHING
    (P1-SEC-23 / P1-SEC-24).

    ---------------------------------------------------------------------------------------------
    A FORM PER BUNDLE, AND THE TOKEN IS NOT AN AUTHORISATION.

    The group token is posted because it is the only thing that names a bundle.
    `BundleBasket::remove()` uses it ONLY to narrow the rows of the basket the principal already
    owns, so a forged or copied token deletes nothing. The handler's docblock carries the argument.

    ---------------------------------------------------------------------------------------------
    IT INFORMS; IT DOES NOT BLOCK. A bundle that no longer qualifies is not a money defect — the
    pricing engine evaluates the basket's contents at read time, so such a basket simply stops
    being discounted and each line is charged its ordinary price. Blocking would mean editing nine
    near-copies of the checkout block to refuse a basket the money path prices correctly.
    `BundleBasket` §4 carries the decision and `PHASE-04-J62-PRODUCT-BUNDLES.md` §8 records the
    residual.

    ---------------------------------------------------------------------------------------------
    COLOURS ARE DESIGN-SYSTEM CLASSES, for the reason `cart-unavailable-notice.blade.php` records
    at length: the Tailwind runtime CDN injects utilities after the theme sheet, and
    `public/css/storefront-appearance.css` re-points only a FIXED set of them for dark mode — so
    `bg-amber-50` would stay light on a dark page while passing every light-mode check. `.ss-alert`
    and `.ss-badge` carry `--ss-*` pairs with explicit values in every theme block. `mb-4`, `mt-2`
    and `gap-2` are block-axis or symmetric spacing: not colours, not direction-sensitive.
--}}
@php
    $ssBundleGroups = (new \App\Services\Commerce\BundleBasket())->groupsFor(
        $store ?? null,
        auth('customers')->id(),
        \App\Support\Commerce\GuestBasketIdentity::forRequest()
    );
@endphp

@if (!empty($ssBundleGroups))
    <div class="mb-4 space-y-3" data-ss-section="cart-bundles">
        @foreach ($ssBundleGroups as $ssGroup)
            <div class="{{ $ssGroup['refusal'] !== '' ? 'ss-alert ss-alert--warning' : 'bg-gray-50 border border-gray-200 rounded-md p-4' }}"
                 data-ss-cart-bundle-group="{{ $ssGroup['group'] }}"
                 @if ($ssGroup['refusal'] !== '') role="status" aria-live="polite" data-ss-cart-bundle-refusal="{{ $ssGroup['refusal'] }}" @endif>
                <div class="{{ $ssGroup['refusal'] !== '' ? 'ss-alert__content' : '' }}">
                    <p class="m-0">
                        <span class="ss-badge ss-badge--info">{{ \App\Support\Commerce\BundleOrderLine::label($ssGroup['kind']) }}</span>
                        <span class="font-medium text-gray-900">{{ $ssGroup['parent']->name ?? __('Bundle') }}</span>
                    </p>

                    {{-- THE MEMBERS AS THEY ARE IN THE BASKET NOW, not as they were chosen. That is
                         what makes this a re-validation rather than a replay of the stored intent:
                         the shopper may have changed a quantity or removed a line with the ordinary
                         basket controls, which this feature deliberately does not change. --}}
                    <ul class="list-none p-0 m-0 mt-2 text-sm text-gray-700">
                        @foreach ($ssGroup['lines'] as $ssGroupLine)
                            <li>{{ __(':count × :name', ['count' => $ssGroupLine['qty'], 'name' => $ssGroupLine['name'] !== '' ? $ssGroupLine['name'] : __('item #:id', ['id' => $ssGroupLine['product_id']])]) }}</li>
                        @endforeach
                    </ul>

                    @if ($ssGroup['message'] !== '')
                        <p class="{{ $ssGroup['refusal'] !== '' ? 'ss-alert__body' : 'text-sm text-gray-700' }} mt-2 mb-0">{{ $ssGroup['message'] }}</p>
                    @endif

                    <form method="POST" action="{{ route('bundle.remove', $store->slug) }}" class="mt-2">
                        @csrf
                        <input type="hidden" name="group" value="{{ $ssGroup['group'] }}">
                        {{-- A REAL BUTTON WITH REAL TEXT, so it has an accessible name without an
                             `aria-label` and works with no script. The bundle is named in the
                             button so a screen-reader user who reaches it out of context is told
                             WHICH bundle they are about to remove -- several of these blocks can be
                             on one page. --}}
                        <button type="submit" class="text-gray-700 hover:text-primary underline">
                            {{ __('Remove :name from my basket', ['name' => $ssGroup['parent']->name ?? __('this bundle')]) }}
                        </button>
                    </form>
                </div>
            </div>
        @endforeach
    </div>
@endif
