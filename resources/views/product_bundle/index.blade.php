{{-- PRD-005 / OWNER DECISION `J62` — the merchant's composer for a FIXED or FLEXIBLE bundle.

     WHAT THIS SCREEN REPLACES, and the honest answer is "nothing a merchant could reach". `J62`
     landed the definition layer, the selection limits, the refusal vocabulary and the pricing
     integration, all mutation-proved, and declared no route for any of it. The vendored
     `packages/workdo/BundleProduct` owns the only existing bundle screens, its storage cannot
     express "two of this and one of that", and it must not be edited.

     NO PRICE IS RENDERED ANYWHERE ON THIS SCREEN, DELIBERATELY. The ruling's words are "Do not
     create a second pricing engine", so the merchant chooses WHICH of their existing pricing rules
     applies to the bundle and the engine says what it comes to. That is also why the rule chooser
     shows `pricing_method` and `rule_status` and never `field_json`: the moment a screen prints a
     figure out of a rule it has started being the second engine.

     TWO FORMS AND NOT ONE, each carrying its own `kind`. The two kinds take different fields -- a
     fixed member has one quantity, an eligible product has a range -- and one form holding both
     would post a stale `members` array when the merchant switched. The handler reads only the
     fields of the kind it was given, which is the same guarantee from the other side.

     THE CHECKBOX CARRIES THE `product_id` AND THAT IS LOAD-BEARING. An unchecked checkbox posts
     NOTHING, so an untouched row arrives with no `product_id` and is dropped; a checked one arrives
     with its product and whatever bounds the merchant typed. A row whose bound is left BLANK is
     kept and refused -- `ProductBundle::fromArray()` returns null for an implicit bound on purpose,
     because the ruling's word is explicit and a default would make "choose three" mean whatever the
     default happened to be. Nothing on this screen or in its handler fills a bound in.

     `@extends('layouts.app')`, not the `<x-app-layout>` slot shape: the WorkDo layouts contain
     zero `$slot` references, so the slot shape renders empty chrome at HTTP 200
     (`tests/Unit/Ui/SlotLayoutViewsRenderTest`). --}}
@extends('layouts.app')

@section('page-title', __('Bundle'))

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('product.index') }}">{{ __('Product') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ $product->name }}</li>
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-4">
            <x-ss.card :title="__('This product\'s bundle')"
                :note="__('What a shopper gets, or chooses from, when they buy this product.')">
                @if ($bundle === null)
                    <x-ss.empty icon="stack-2" :title="__('No bundle yet')"
                        :body="__('This product is sold on its own. Compose a fixed or a flexible bundle beside this.')" />
                @else
                    <dl class="ss-deflist mb-0">
                        <dt>{{ __('Kind') }}</dt>
                        <dd>
                            @if ($bundle->isFixed())
                                <span class="ss-badge ss-badge--info">{{ __('Fixed bundle') }}</span>
                            @else
                                <span class="ss-badge ss-badge--info">{{ __('Flexible bundle') }}</span>
                            @endif
                        </dd>

                        @if ($bundle->isFlexible())
                            <dt>{{ __('How many may be chosen') }}</dt>
                            <dd>
                                {{ __('From :min to :max', [
                                    'min' => $bundle->selectMinimum(),
                                    'max' => $bundle->selectMaximum(),
                                ]) }}
                            </dd>
                        @endif

                        <dt>{{ $bundle->isFixed() ? __('Members') : __('Eligible products') }}</dt>
                        <dd>
                            <ul class="list-unstyled mb-0">
                                {{-- A MEMBER WHOSE PRODUCT NO LONGER RESOLVES IS SHOWN, NOT HIDDEN.
                                     `$candidates` is this store's live catalogue, so a member that
                                     has since been deleted -- or one stored before a product moved
                                     -- is absent from it and arrives here with no name. Hiding it
                                     would leave a definition the merchant cannot see and so cannot
                                     correct. The name is never guessed. --}}
                                @foreach ($bundle->productIds() as $memberId)
                                    @php($named = $candidates->firstWhere('id', $memberId))
                                    <li>
                                        @if ($named === null)
                                            <span class="ss-muted">{{ __('A product that is no longer available') }}</span>
                                        @else
                                            {{ $named->name }}
                                        @endif
                                        @if ($bundle->isFixed())
                                            <span class="ss-muted">
                                                &times; {{ $bundle->requiredQuantityOf($memberId) }}
                                            </span>
                                        @else
                                            @php($range = $bundle->allowedRangeOf($memberId))
                                            <span class="ss-muted">
                                                {{ __(':min to :max', ['min' => $range['min'], 'max' => $range['max']]) }}
                                            </span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </dd>

                        <dt>{{ __('Priced by') }}</dt>
                        <dd>
                            @if ($bundle->pricingRuleId() === null)
                                <span class="ss-muted">{{ __('No pricing rule — each member is priced as usual') }}</span>
                            @else
                                {{ __('Pricing rule #:id', ['id' => $bundle->pricingRuleId()]) }}
                            @endif
                        </dd>
                    </dl>

                    @permission('Edit Products')
                        {{-- DELETE, never GET: a GET that writes is flipped by an `<img src>` on any
                             page a signed-in merchant visits. Four handlers on these very product
                             pages were once that shape. --}}
                        <form method="POST" action="{{ route('product-bundle.destroy', $product->id) }}" class="mt-3">
                            @csrf
                            @method('DELETE')
                            <button type="submit"
                                class="ss-btn ss-btn--danger-quiet ss-btn--sm show_confirm"
                                data-confirm-tone="danger"
                                data-confirm="{{ __('Remove this bundle?') }}"
                                data-text="{{ __('The products themselves are not changed. Only the bundle is removed.') }}"
                                data-text-yes="{{ __('Remove') }}"
                                data-text-no="{{ __('Cancel') }}"
                                aria-label="{{ __('Remove the bundle on :name', ['name' => $product->name]) }}">
                                <i class="ti ti-trash" aria-hidden="true"></i>
                                <span>{{ __('Remove bundle') }}</span>
                            </button>
                        </form>
                    @endpermission
                @endif
            </x-ss.card>
        </div>

        <div class="col-xl-8">
            @permission('Edit Products')
                @if ($candidates->isEmpty())
                    <x-ss.card :title="__('Compose a bundle')">
                        <x-ss.empty icon="package" :title="__('Nothing to bundle with')"
                            :body="__('A bundle needs at least one other product in your store.')" />
                    </x-ss.card>
                @else
                    {{-- ───────────────────────────────────────────────────────── THE FIXED BUNDLE --}}
                    <x-ss.card :title="__('Fixed bundle')"
                        :note="__('The shopper gets every member, in the quantities you state. Saving replaces any bundle already on this product.')">
                        <form method="POST" action="{{ route('product-bundle.store', $product->id) }}">
                            @csrf
                            <input type="hidden" name="kind" value="fixed">

                            <div class="ss-table-wrap">
                                <table class="table ss-table mb-0">
                                    <caption class="visually-hidden">
                                        {{ __('Every product in your store, whether it is a member of this fixed bundle, and how many of it the bundle contains') }}
                                    </caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('In the bundle') }}</th>
                                            <th scope="col">{{ __('Product') }}</th>
                                            <th scope="col">{{ __('How many') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($candidates as $candidate)
                                            @php($member = $bundle !== null && $bundle->isFixed()
                                                && in_array($candidate->id, $bundle->productIds(), true))
                                            <tr>
                                                <td>
                                                    {{-- THE CHECKBOX IS THE `product_id`. Unchecked, it
                                                         posts nothing and the row is dropped. --}}
                                                    <input type="checkbox" class="form-check-input"
                                                        id="fixed-member-{{ $candidate->id }}"
                                                        name="members[{{ $candidate->id }}][product_id]"
                                                        value="{{ $candidate->id }}"
                                                        @checked($member)>
                                                </td>
                                                <th scope="row">
                                                    <label for="fixed-member-{{ $candidate->id }}">{{ $candidate->name }}</label>
                                                </th>
                                                <td>
                                                    <label class="visually-hidden" for="fixed-quantity-{{ $candidate->id }}">
                                                        {{ __('How many of :name the bundle contains', ['name' => $candidate->name]) }}
                                                    </label>
                                                    <input type="number" class="ss-input"
                                                        id="fixed-quantity-{{ $candidate->id }}"
                                                        name="members[{{ $candidate->id }}][quantity]"
                                                        value="{{ $member ? $bundle->requiredQuantityOf($candidate->id) : '' }}"
                                                        min="1" max="65535" step="1">
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>

                            @include('product_bundle.pricing_rule', ['rules' => $rules, 'bundle' => $bundle, 'kind' => 'fixed'])

                            <div class="ss-actionbar mt-3">
                                <button type="submit" class="ss-btn ss-btn--primary">
                                    <i class="ti ti-device-floppy" aria-hidden="true"></i>
                                    <span>{{ __('Save fixed bundle') }}</span>
                                </button>
                            </div>
                        </form>
                    </x-ss.card>

                    {{-- ────────────────────────────────────────────────────── THE FLEXIBLE BUNDLE --}}
                    <x-ss.card :title="__('Flexible bundle')" class="mt-4"
                        :note="__('The shopper chooses from the products you mark eligible. State every limit — a limit you leave blank is refused rather than guessed.')">
                        <form method="POST" action="{{ route('product-bundle.store', $product->id) }}">
                            @csrf
                            <input type="hidden" name="kind" value="flexible">

                            <div class="row">
                                <div class="col-md-6 ss-field">
                                    <label class="ss-label" for="select_min">{{ __('Fewest that may be chosen') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                    <input type="number" class="ss-input" id="select_min" name="select_min"
                                        value="{{ $bundle !== null && $bundle->isFlexible() ? $bundle->selectMinimum() : '' }}"
                                        min="1" max="65535" step="1" aria-describedby="select_min-help">
                                    <x-ss.field-help for="select_min">
                                        {{ __('At least one. A shopper who chooses fewer cannot add the bundle.') }}
                                    </x-ss.field-help>
                                </div>
                                <div class="col-md-6 ss-field">
                                    <label class="ss-label" for="select_max">{{ __('Most that may be chosen') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                    <input type="number" class="ss-input" id="select_max" name="select_max"
                                        value="{{ $bundle !== null && $bundle->isFlexible() ? $bundle->selectMaximum() : '' }}"
                                        min="1" max="65535" step="1" aria-describedby="select_max-help">
                                    <x-ss.field-help for="select_max">
                                        {{ __('No more than the number of eligible products below.') }}
                                    </x-ss.field-help>
                                </div>
                            </div>

                            <div class="ss-table-wrap">
                                <table class="table ss-table mb-0">
                                    <caption class="visually-hidden">
                                        {{ __('Every product in your store, whether a shopper may choose it for this bundle, and the fewest and most of it they may take') }}
                                    </caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('Eligible') }}</th>
                                            <th scope="col">{{ __('Product') }}</th>
                                            <th scope="col">{{ __('Fewest') }}</th>
                                            <th scope="col">{{ __('Most') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($candidates as $candidate)
                                            @php($eligible = $bundle !== null && $bundle->isFlexible()
                                                && in_array($candidate->id, $bundle->productIds(), true))
                                            @php($range = $eligible ? $bundle->allowedRangeOf($candidate->id) : ['min' => '', 'max' => ''])
                                            <tr>
                                                <td>
                                                    <input type="checkbox" class="form-check-input"
                                                        id="eligible-{{ $candidate->id }}"
                                                        name="eligible[{{ $candidate->id }}][product_id]"
                                                        value="{{ $candidate->id }}"
                                                        @checked($eligible)>
                                                </td>
                                                <th scope="row">
                                                    <label for="eligible-{{ $candidate->id }}">{{ $candidate->name }}</label>
                                                </th>
                                                <td>
                                                    <label class="visually-hidden" for="eligible-min-{{ $candidate->id }}">
                                                        {{ __('Fewest of :name a shopper may take', ['name' => $candidate->name]) }}
                                                    </label>
                                                    {{-- `min="0"` AND THAT IS NOT A TYPO. An eligible
                                                         product's real minimum is zero -- "you may take
                                                         none of this one" -- and `fromArray()` accepts an
                                                         explicit 0 while refusing an absent one. --}}
                                                    <input type="number" class="ss-input"
                                                        id="eligible-min-{{ $candidate->id }}"
                                                        name="eligible[{{ $candidate->id }}][min]"
                                                        value="{{ $range['min'] }}"
                                                        min="0" max="65535" step="1">
                                                </td>
                                                <td>
                                                    <label class="visually-hidden" for="eligible-max-{{ $candidate->id }}">
                                                        {{ __('Most of :name a shopper may take', ['name' => $candidate->name]) }}
                                                    </label>
                                                    <input type="number" class="ss-input"
                                                        id="eligible-max-{{ $candidate->id }}"
                                                        name="eligible[{{ $candidate->id }}][max]"
                                                        value="{{ $range['max'] }}"
                                                        min="1" max="65535" step="1">
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>

                            @include('product_bundle.pricing_rule', ['rules' => $rules, 'bundle' => $bundle, 'kind' => 'flexible'])

                            <div class="ss-actionbar mt-3">
                                <button type="submit" class="ss-btn ss-btn--primary">
                                    <i class="ti ti-device-floppy" aria-hidden="true"></i>
                                    <span>{{ __('Save flexible bundle') }}</span>
                                </button>
                            </div>
                        </form>
                    </x-ss.card>
                @endif
            @endpermission
        </div>
    </div>
@endsection
