@extends('layouts.app')

{{--
    THE CATALOGUE TILE — `P2.5-F-02`, the second premium pass.
    =============================================================================================

    NOTHING IN THIS COMMENT SPELLS A BLADE DIRECTIVE, and that is not style. `compileStatements()`
    runs BEFORE `compileComments()`, so a directive NAME written inside a Blade comment is compiled
    where it stands (and a comment DELIMITER written inside one closes it early, which is how the
    second draft of this header shipped its own prose to the page as live markup --- two of the
    four doors CLAUDE.md records, both opened by one paragraph trying to describe them): the first draft of this header described the missing else-branch by writing
    the pair out, and the view died with "syntax error, unexpected token endforeach" — a message
    that names a line two hundred below and never mentions a comment. CLAUDE.md records the same
    trap arriving through four different doors; this is a fifth. Directives are named in prose
    below ("the conditional", "the loop") for that reason alone.

    The owner's bar: "Premium is not a contrast ratio... Layout, information hierarchy,
    iconography, spacing and responsiveness are the work... When a layout is weak, redesign its
    composition instead of applying another minor patch." This screen was the weakest card grid in
    the merchant admin and every item below is a measured before, not a preference.

     1. NO PICTURE. The thumbnail was rendered inside a conditional on `cover_image_path` with NO
        alternative branch, so a product with no cover had no media slot at all and its name began
        58px to the side of its neighbour's. MEASURED on the dev fixture: 0 of 11 cards carried an
        image and every row of the grid was ragged. A catalogue is the one screen where the picture
        IS the identity. There is a frame on every card now, with a placeholder when there is
        nothing to show.

     2. A TABLE CELL INSIDE A DIV. The image sat in a `<td>` in a card. The HTML parser drops it,
        so it never did anything, and it is gone rather than corrected.

     3. THE NAME WAS A DEAD LINK: `<a title="..." class="">` around the product name, with no
        `href`. It looked like a link, was not focusable, was not announced as one, and went
        nowhere; the only way into a product was the kebab. It is now a real anchor to
        `product.edit`, which is the SAME route the kebab's Edit already pointed at, so the door
        and the gate it sits behind are unchanged.

     4. FORTY-FOUR HEADINGS THAT WERE NOT HEADINGS. Each card used `<h6>` four times as a VALUE
        holder — "no variant", "24", a status badge, "$39.00" — under a page whose only other
        heading is the layout's `<h1 class="h3">`. Eleven products produced a heading outline of
        forty-four level-six entries describing nothing. The facts are a `.ss-deflist` now, the
        design system's own key/value grid, and the card has exactly ONE heading: the product.

     5. THE LABEL CAME AFTER THE VALUE, in `text-muted text-sm`, so a merchant scanning for price
        read the number first and the word that says what it is second. The design system's grammar
        is key then value, and every other first-party surface follows it.

     6. THREE NESTED `.card` SHELLS PER PRODUCT. 33 host cards for 11 products: a card, holding a
        card, holding a card. Measured in the running admin. One card now, with space and one
        hairline doing what two extra shells were doing.

     7. THE ADD TILE'S COLUMN DID NOT MATCH THE PRODUCTS'. Products were
        `col-sm-6 col-xl-4 col-xxl-3 col-12`; the tile was `col-md-6 col-xl-4 col-xxl-3` — no
        `col-12`, and `md` where the products said `sm`. So across the whole `sm` range the tile
        was full width beside half-width cards. The grid is `.ssp-tiles` now, one CSS grid whose
        column count comes from the available width, so a tile and a card cannot disagree.

     8. AN EMPTY CATALOGUE RENDERED NOTHING — the loop ran zero times and the page was the Add
        tile alone, with no sentence anywhere saying the catalogue was empty. There is an empty
        state now.

     9. TWO DEAD ASSIGNMENTS (`$logo`, `$admin`) computed on every request and read by nothing.
        `getAdminAllSetting()` is a settings query, so this was a query per page view for a
        variable no line used. Same defect the staff roster and `support/edit` carried.

    AUTHORISATION IS UNCHANGED AND IS ASSERTED AS UNCHANGED. The exact multiset of permission-gate
    names this file carries is pinned by `ProductCatalogueTileCompositionTest`, because a
    composition change is precisely where a gate moves without anybody noticing.

    NO FIGURE AND NO PREDICATE MOVES. The money expression, the out-of-stock threshold comparison
    and the variant branch are byte-identical to what they were; only the type and the order
    around them changed.

    WHAT HAS NOT HAPPENED: no native Arabic reader has seen the two strings added for this screen
    ("Set per variant" and the empty state's body), and the capture pair for this surface is held
    with the rest of the second pass rather than promoted to a status.
--}}

@section('page-title')
{{ __('Product') }}
@endsection

@section('breadcrumb')
<li aria-current="page" class="ss-breadcrumb__item">{{ __('Product') }}</li>
@endsection

@push('css')
@include('layouts.includes.store-syria-premium')
@endpush

@section('action-button')
@permission('Create Product')
<div class="text-end gap-1 d-flex all-button-box justify-content-md-end justify-content-center">
    @if (module_is_active('ImportExport'))
    @permission('product import')
    @include('import-export::import.button', ['module' => 'product'])
    @endpermission
    @permission('product export')
    @include('import-export::export.button', ['module' => 'product'])
    @endpermission
    @endif
    <a href="{{ route('product.index') }}" data-bs-toggle="tooltip" data-bs-original-title="{{ __('List View') }}" class="btn btn-sm btn-primary btn-icon " aria-label="{{ __('List View') }}">
        <i class="ti ti-list"></i>
    </a>
    <a href="{{ route('product.create') }}" class="btn btn-sm btn-primary" data-title="{{ __('Create New Product') }}"
        data-bs-toggle="tooltip" title="{{ __('Add New Product') }}" aria-label="{{ __('Create New Product') }}">
        <i class="ti ti-plus"></i>
    </a>
</div>
@endpermission
@endsection

@section('content')
<div class="ss-scope">
    @if (isset($products) && $products->isEmpty())
        <x-ss.empty
            icon="package"
            :title="__('No products yet')"
            :body="__('Products you add appear here, ready to sell.')" />
    @endif

    <div class="ssp-tiles">
        @isset($products)
        @foreach ($products as $product)
        @php
            /* READ ONCE, NAMED, AND READ DEFENSIVELY WHERE THE COLUMN IS OPTIONAL.
               `cover_image_path` is nullable on every store and `ProductData` is a relation that
               can resolve to null for a product whose category was deleted — the view used to
               dereference `$product->ProductData->name` behind an `!empty()` on the RELATION,
               which is a second query per card either way. The branch is the same; it is just
               stated once instead of inline three times. */
            $ssCover = $product->cover_image_path ?? null;
            $ssCategory = optional($product->ProductData)->name;
            $ssHasVariants = (int) $product->variant_product === 1;
        @endphp
        <article class="ss-card ssp-tile">
            <div class="ss-card__header">
                <div class="ssp-tile__ident">
                    {{-- THE FRAME IS ALWAYS HERE. `alt=""` on both arms: the product's name is the
                         next thing in the reading order and is the card's heading, so a second
                         announcement of it is noise. The old markup wrapped the image in a link to
                         the raw upload with no `alt` at all — an unnamed link per card, the exact
                         defect `/deliveryboy` closed in the first surface of this pass. --}}
                    @if (filled($ssCover))
                        <span class="ssp-media">
                            <img class="ssp-media__img" src="{{ get_file($ssCover) }}" alt="" loading="lazy" decoding="async">
                        </span>
                    @else
                        <span class="ssp-media ssp-media--empty" aria-hidden="true">
                            <i class="ti ti-photo"></i>
                        </span>
                    @endif

                    <div class="ssp-tile__text">
                        <h2 class="ss-card__title h6 mb-0 ssp-tile__name">
                            <a class="ssp-tile__link" href="{{ route('product.edit', $product->id) }}">
                                <bdi>{{ $product->name }}</bdi>
                            </a>
                        </h2>
                        <div class="ssp-tile__meta">
                            @if (filled($ssCategory))
                                <x-ss.chip :interactive="false" :label="$ssCategory" />
                            @endif
                            {{-- THE STOCK STATE MOVES UP BESIDE THE IDENTITY, because it is the one
                                 fact that changes what a merchant does next. The branch below is
                                 byte-identical to the one that was in the third nested card:
                                 same columns, same threshold comparison, same three tones.

                                 AND THE THRESHOLD EXPRESSION STAYS WRITTEN OUT IN FULL, which
                                 looks like something to tidy and is not. The shipped Flutter
                                 app's stock_state.dart implements the same rule CITING THIS
                                 EXACT LINE, and its own parity test pins it in ten cases;
                                 ProductGridBadgeContrastTest asserts the line byte-identically
                                 for that reason. This redesign did lift it into a named
                                 variable, which reads better and broke the cross-repository
                                 citation, and it was put back. A composition change does not get
                                 to edit a contract with a shipped client. --}}
                            @if ($product->track_stock == 0)
                                @if ($product->stock_status == 'out_of_stock')
                                    <x-ss.status-badge tone="danger" :label="__('Out of stock')" />
                                @elseif($product->stock_status == 'on_backorder')
                                    <x-ss.status-badge tone="warning" :label="__('On Backorder')" />
                                @else
                                    <x-ss.status-badge tone="success" :label="__('In stock')" />
                                @endif
                            @else
                                @if ($product->product_stock <= (isset($settings['out_of_stock_threshold']) ? $settings['out_of_stock_threshold'] : 0))
                                    <x-ss.status-badge tone="danger" :label="__('Out of stock')" />
                                @else
                                    <x-ss.status-badge tone="success" :label="__('In stock')" />
                                @endif
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            <div class="ss-card__body">
                <dl class="ss-deflist">
                    <dt class="ss-deflist__key">{{ __('Price') }}</dt>
                    <dd class="ss-deflist__val">
                        @if ($ssHasVariants)
                            <span class="ss-muted">{{ __('Set per variant') }}</span>
                        @else
                            <span class="ss-money">{{ currency_format_with_sym($product->price, getCurrentStore()) ?? SetNumberFormat($product->price) }}</span>
                        @endif
                    </dd>

                    <dt class="ss-deflist__key">{{ __('Stock Quantity') }}</dt>
                    <dd class="ss-deflist__val">
                        @if ($ssHasVariants)
                            <span class="ss-muted">{{ __('Set per variant') }}</span>
                        @else
                            <span class="ss-num">{{ $product->product_stock > 0 ? $product->product_stock : '-' }}</span>
                        @endif
                    </dd>

                    <dt class="ss-deflist__key">{{ __('Variants') }}</dt>
                    <dd class="ss-deflist__val">
                        {{ $ssHasVariants ? __('has variant') : __('no variant') }}
                    </dd>
                </dl>
            </div>

            <div class="ss-card__footer ss-card__footer--between">
                {{-- THE ACTION A MERCHANT TAKES MOST IS VISIBLE, and the destructive one stays
                     behind the menu. Same decision, same reasoning and the same route as the
                     driver roster's footer: nothing here is gated differently from the dropdown
                     item it was lifted out of. --}}
                <a href="{{ route('product.edit', $product->id) }}" class="ss-btn ss-btn--secondary ss-btn--sm">
                    <i class="ti ti-edit" aria-hidden="true"></i>
                    <span>{{ __('Edit') }}</span>
                </a>
                <div class="btn-group card-option ssp-tile__menu">
                    <button type="button" class="btn dropdown-toggle" data-bs-toggle="dropdown"
                        aria-haspopup="true" aria-expanded="false"
                        aria-label="{{ __('More actions') }}: {{ $product->name }}">
                        <i class="ti ti-dots-vertical" aria-hidden="true"></i>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end">
                        <form id="delete-form-{{ $product->id }}"
                            action="{{ route('product.destroy', $product->id) }}"
                            method="POST">
                            @csrf
                            <a class="dropdown-item text-danger delete-popup bs-pass-para show_confirm"
                                data-confirm="{{ __('Are You Sure?') }}"
                                data-text="{{ __('This action can not be undone. Do you want to continue?') }}"
                                data-confirm-yes="delete-form-{{ $product->id }}">
                                <i class="ti ti-trash me-1"></i><span>{{ __('Delete') }}</span>
                            </a>
                            @method('DELETE')
                        </form>
                    </div>
                </div>
            </div>
        </article>
        @endforeach
        @endisset

        @permission('Create Product')
        <a class="ssp-new" href="{{ route('product.create') }}">
            <span class="ssp-new__mark" aria-hidden="true"><i class="ti ti-plus"></i></span>
            <span class="ssp-new__title">{{ __('Add Product') }}</span>
            <span class="ssp-new__body">{{ __('Click here to add New Product') }}</span>
        </a>
        @endpermission
    </div>
</div>

{!! $products->links('layouts.global-pagination') !!}
@endsection
@push('custom-script')
<script>
    $(document).ready(function() {
        var successMsg = localStorage.getItem('success_msg');
        if (successMsg) {
            show_toastr('Success', successMsg, 'success');
            localStorage.removeItem('success_msg');
        }
    });
</script>
@endpush
