{{-- INV-002 — RESERVED STOCK: what is promised, to whom, and until when.

     WHAT THIS SCREEN CANNOT DO IS THE FIRST THING IT SAYS. A reservation does not make or break a
     sale: `products.product_stock` is still the only figure the sale gate reads, and the worst a
     mistake here can do is make the shop look more committed than it is -- which the merchant fixes
     by releasing the hold on this same screen.

     EVERY HOLD NAMES WHAT IT IS FOR AND WHEN IT ENDS, because the failure mode of a reservation
     ledger is not a wrong number but a hold nobody can account for: once a row exists that no event
     will ever end, nobody dares release it and the shop stops selling goods it physically has.

     `@extends('layouts.app')`, not the `<x-app-layout>` slot shape: the WorkDo layouts contain zero
     slot references, so the slot shape renders empty chrome at HTTP 200. --}}
@extends('layouts.app')

@section('page-title', __('Reserved stock'))

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('inventory.index') }}">{{ __('Stock levels') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Reserved stock') }}</li>
@endsection

@section('content')
    @unless ($ledgerInstalled)
        {{-- SAID, NOT IMPLIED. The ledger's table is development-and-test only, so on an
             installation without it every figure below is zero -- and "nothing is held" is a
             different fact from "this installation cannot hold anything". --}}
        <div class="alert alert-info" role="status">
            <strong>{{ __('Reservations are not available on this installation') }}</strong>
            <div>{{ __('Nothing can be reserved here yet, so every figure below reads zero. Your stock levels are unaffected.') }}</div>
        </div>
    @endunless

    <div class="row">
        <div class="col-xl-5">
            {{-- THE NOTE NOW DEPENDS ON THE STORE'S OWN SETTING, and that is `D-05`'s whole visible
                 consequence. It read "It does not change what a shopper may buy." unconditionally,
                 which was true while the sale gate ignored the ledger and is FALSE for a store
                 whose reservations bind. A note that is wrong about whether a reservation stops a
                 sale is worse than no note: a merchant reserves units believing they are safe, or
                 believing they are not. The condition is "does ANY holder type bind", because that
                 is the question this sentence answers. --}}
            @php
                $ssAnyBinding = in_array(
                    \App\Support\Commerce\HoldBindingPolicy::BINDS,
                    array_values($binding),
                    true
                );
            @endphp
            <x-ss.card :title="__('Reserve units for something')"
                :note="$ssAnyBinding
                    ? __('Reserving units sets them aside. Shoppers cannot buy units you have reserved.')
                    : __('Reserving units tells you they are promised. It does not change what a shopper may buy.')">
                @permission('Edit Products')
                    <form method="POST" action="{{ route('stock-hold.store') }}">
                        @csrf

                        <div class="ss-field">
                            <label class="ss-label" for="hold-product">{{ __('Product') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <select class="ss-input" id="hold-product" name="product_id" required aria-required="true">
                                <option value="">{{ __('Choose a product') }}</option>
                                @foreach ($products as $product)
                                    <option value="{{ $product->id }}">{{ $product->name }}</option>
                                @endforeach
                            </select>
                            <x-ss.field-help for="hold-product">
                                {{ __('Only products in your own store are listed.') }}
                            </x-ss.field-help>
                        </div>

                        <div class="ss-field">
                            <label class="ss-label" for="hold-quantity">{{ __('How many units') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input type="number" class="ss-input" id="hold-quantity" name="quantity"
                                min="1" step="1" required aria-required="true">
                        </div>

                        <div class="ss-field">
                            <label class="ss-label" for="hold-holder-type">{{ __('What they are held for') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            {{-- THE VOCABULARY COMES FROM `StockHolds::MERCHANT_HOLDER_TYPES` and is
                                 not re-spelled here. The ledger knows two more kinds for a
                                 shopper-side producer that does not exist yet, and offering those
                                 here would let a merchant mint a hold a cart event would later
                                 release out from under them. --}}
                            <select class="ss-input" id="hold-holder-type" name="holder_type" required aria-required="true">
                                @foreach ($holderTypes as $type)
                                    <option value="{{ $type }}">
                                        {{ __(\App\Services\StockHolds::holderPhrase($type)) }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="ss-field">
                            <label class="ss-label" for="hold-holder-id">{{ __('Reference') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input type="text" class="ss-input" id="hold-holder-id" name="holder_id"
                                maxlength="64" required aria-required="true">
                            <x-ss.field-help for="hold-holder-id">
                                {{ __('The order number, or whatever you will recognise it by. Reserving against the same reference twice replaces the first.') }}
                            </x-ss.field-help>
                        </div>

                        <div class="ss-field">
                            <label class="ss-label" for="hold-expires">{{ __('Keep it until') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input type="date" class="ss-input" id="hold-expires" name="expires_at"
                                min="{{ now()->addDay()->format('Y-m-d') }}"
                                max="{{ now()->addDays($maxDays)->format('Y-m-d') }}" required aria-required="true">
                            <x-ss.field-help for="hold-expires">
                                {{ __('After this date the units go back to being free, on their own. Nothing has to run.') }}
                            </x-ss.field-help>
                        </div>

                        <div class="ss-field">
                            <label class="ss-label" for="hold-note">{{ __('Note (optional)') }}</label>
                            <input type="text" class="ss-input" id="hold-note" name="note" maxlength="191">
                        </div>

                        <div class="ss-actionbar mt-3">
                            <button type="submit" class="ss-btn ss-btn--primary">
                                <i class="ti ti-lock" aria-hidden="true"></i>
                                <span>{{ __('Reserve') }}</span>
                            </button>
                        </div>
                    </form>
                @else
                    <p class="ss-muted mb-0">
                        {{ __('You can see what is reserved, but not change it.') }}
                    </p>
                @endpermission
            </x-ss.card>
        </div>

        <div class="col-xl-7">
            <x-ss.card :title="__('What is reserved right now')"
                :note="__('A reservation that has passed its date stops counting on its own, and disappears from here.')">
                @if ($holds->isEmpty())
                    <x-ss.empty icon="lock-open" :title="__('Nothing is reserved')"
                        :body="__('Everything you have is free to sell. Reserve units when you have promised them to somebody.')" />
                @else
                    <div class="ss-table-wrap">
                        <table class="table ss-table mb-0">
                            <caption class="visually-hidden">
                                {{ __('Every live reservation in your store, soonest to end first') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Product') }}</th>
                                    <th scope="col">{{ __('Units') }}</th>
                                    <th scope="col">{{ __('What they are held for') }}</th>
                                    <th scope="col">{{ __('Until') }}</th>
                                    @permission('Edit Products')
                                        <th scope="col">{{ __('Action') }}</th>
                                    @endpermission
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($holds as $hold)
                                    <tr data-ss-hold="{{ $hold->id }}">
                                        {{-- THE LINE KEY IS THE FALLBACK, not a blank: the ledger
                                             joins nothing, so a hold whose product was deleted keeps
                                             its row and the merchant must still be able to see and
                                             release it. --}}
                                        <th scope="row">
                                            {{ $names[$hold->product_id] ?? $hold->line_key }}
                                            @if ($hold->variant_id)
                                                <span class="ss-muted">#{{ $hold->variant_id }}</span>
                                            @endif
                                        </th>
                                        <td>{{ $hold->quantity }}</td>
                                        <td>
                                            {{-- ONE VOCABULARY, NOT A CHAIN PER SURFACE. These four
                                                 phrases were spelled out here, and the admin API
                                                 door (`Api\StockHoldApiController`) would have been
                                                 a second copy -- which is how a merchant's phone and
                                                 their browser come to describe one hold differently.
                                                 `StockHolds::holderPhrase()` returns the KEY, so the
                                                 web door still translates with `__()` inside
                                                 `SetLocate` and the API, which never runs it,
                                                 translates with the merchant's own locale. --}}
                                            {{ __(\App\Services\StockHolds::holderPhrase($hold->holder_type)) }}
                                            <span class="ss-muted">{{ $hold->holder_id }}</span>
                                            @if ($hold->note)
                                                <div class="ss-muted">{{ $hold->note }}</div>
                                            @endif
                                        </td>
                                        <td>{{ \Illuminate\Support\Carbon::parse($hold->expires_at)->format('Y-m-d') }}</td>
                                        @permission('Edit Products')
                                            <td>
                                                <form method="POST"
                                                    action="{{ route('stock-hold.release', ['hold' => $hold->id]) }}">
                                                    @csrf
                                                    <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">
                                                        <i class="ti ti-lock-open" aria-hidden="true"></i>
                                                        <span>{{ __('Release') }}</span>
                                                    </button>
                                                </form>
                                            </td>
                                        @endpermission
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ss.card>

            <x-ss.card :title="__('Free to reserve')"
                :note="__('What is left after everything already promised. This is the figure the form above checks against.')">
                @if ($products->total() === 0)
                    <x-ss.empty icon="package" :title="__('No products yet')"
                        :body="__('Add a product and it will appear here.')" />
                @else
                    <div class="ss-table-wrap">
                        <table class="table ss-table mb-0">
                            <caption class="visually-hidden">
                                {{ __('Each product, how many units are reserved, and how many are free to reserve') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Product') }}</th>
                                    <th scope="col">{{ __('Reserved') }}</th>
                                    <th scope="col">{{ __('Free to reserve') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($products as $product)
                                    <tr>
                                        <th scope="row">{{ $product->name }}</th>
                                        <td data-ss-held="{{ $product->id }}">
                                            {{ $held[\App\Services\StockHolds::lineKey($product->id)] ?? 0 }}
                                        </td>
                                        {{-- ONE PLACE COMPUTES `available`, and this cell asks it
                                             rather than subtracting here. A second subtraction in a
                                             view is how a reservation ledger double-counts. --}}
                                        <td data-ss-free="{{ $product->id }}">
                                            {{ \App\Http\Controllers\StockHoldController::freeToCommit(getCurrentStore(), $product->id, $held) }}

                                            {{-- THE OVER-COMMITMENT SENTENCE. A catalogue edit or a
                                                 channel import sets the stock figure absolutely and
                                                 leaves the promises alone -- deliberately, because a
                                                 promise to a named person is not something a
                                                 stocktake should delete. `available` then clamps to
                                                 zero, and "0 free" reads exactly like "nothing is
                                                 promised". This is the difference, in words. --}}
                                            @php
                                                $ssOver = \App\Http\Controllers\StockHoldController::overCommitted(getCurrentStore(), $product->id, $held);
                                            @endphp

                                            @if ($ssOver > 0)
                                                <span class="ss-stat__hint text-danger"
                                                      data-ss-over-committed="{{ $product->id }}">{{ __(':count more units are promised than you now have. Release a reservation or receive more stock.', ['count' => $ssOver]) }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-3">
                        {{ $products->withQueryString()->links('layouts.global-pagination') }}
                    </div>
                @endif
            </x-ss.card>
        </div>
    </div>

    {{-- ─────────────────────────────────────────────────────────────────────────────────────────
         `D-05` — DO THIS STORE'S RESERVATIONS STOP A SALE?

         A per-store policy and not a platform one, because merchants legitimately differ and the
         difference is concrete: a made-to-order workshop reserving units it has not built wants
         its holds to be bookkeeping, and a stockist promising units off a shelf wants them to be
         a guarantee. One answer would be wrong for one of them, and the one it was wrong for
         would find out through a customer complaint.

         ONE ROW PER HOLDER TYPE RATHER THAN A SINGLE SWITCH. "An order waiting to be fulfilled"
         and "a promise I have made to a customer" are different commitments and a merchant may
         reasonably treat them differently; collapsing them would be a decision taken on the
         merchant's behalf by a form.

         `@permission('Edit Products')` MATCHES THIS CONTROLLER'S OWN GATE, which asks
         `isAbleTo()` alone -- so the screen and the handler refuse the same principals and a
         merchant is never shown a control that will refuse them. That gate's posture towards the
         platform operator is this controller's and is deliberately not changed here; the
         stocktake screen's `$mayWrite` records why the other shape exists.
         ───────────────────────────────────────────────────────────────────────────────────── --}}
    <div class="row">
        <div class="col-xl-7">
            <x-ss.card :title="__('Do reservations stop a sale?')"
                :note="__('Choose whether a shopper can still buy units you have reserved. This applies to every product in your store.')">
                @permission('Edit Products')
                    <form method="POST" action="{{ route('stock-hold.binding') }}">
                        @csrf

                        @foreach ($bindingDefaults as $ssType => $ssDefault)
                            <fieldset class="ss-field">
                                <legend class="ss-label">{{ __(\App\Services\StockHolds::holderPhrase($ssType)) }}</legend>

                                @foreach ($bindingChoices as $ssChoice)
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio"
                                            id="binding-{{ $ssType }}-{{ $ssChoice }}"
                                            name="binding[{{ $ssType }}]"
                                            value="{{ $ssChoice }}"
                                            @checked(($binding[$ssType] ?? $ssDefault) === $ssChoice)>
                                        <label class="form-check-label" for="binding-{{ $ssType }}-{{ $ssChoice }}">
                                            {{ __(\App\Support\Commerce\HoldBindingPolicy::phrase($ssChoice)) }}
                                        </label>
                                    </div>
                                @endforeach

                                {{-- A SETTING TOLD APART FROM A POLICY. A merchant reading
                                     "binding" with nothing to say they never chose it cannot tell
                                     their own decision from the default they inherited. --}}
                                <span class="ss-stat__hint">{{ __('Default: :choice', ['choice' => __(\App\Support\Commerce\HoldBindingPolicy::phrase($ssDefault))]) }}</span>
                            </fieldset>
                        @endforeach

                        <button class="btn btn-primary" type="submit">{{ __('Save reservation setting') }}</button>
                    </form>
                @else
                    {{-- THE FIGURES ARE A READ AND THE SETTING IS A WRITE, so a merchant with
                         `Manage Products` alone is told what their store does rather than shown a
                         control that will refuse them. --}}
                    <p class="ss-stat__hint">{{ __('You can see this setting but not change it.') }}</p>

                    @foreach ($bindingDefaults as $ssType => $ssDefault)
                        <p><strong>{{ __(\App\Services\StockHolds::holderPhrase($ssType)) }}</strong>
                            — {{ __(\App\Support\Commerce\HoldBindingPolicy::phrase($binding[$ssType] ?? $ssDefault)) }}</p>
                    @endforeach
                @endpermission
            </x-ss.card>
        </div>
    </div>
@endsection
