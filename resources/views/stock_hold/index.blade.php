{{-- INV-002 — RESERVED STOCK: what is promised, to whom, until when, and whether it stops a sale.

     THE FIRST PARAGRAPH OF THIS FILE SAID THE OPPOSITE UNTIL 2026-12-06 AND IS KEPT BECAUSE IT IS
     WHAT THE SCREEN PROMISED ITS MERCHANT:

         WHAT THIS SCREEN CANNOT DO IS THE FIRST THING IT SAYS. A reservation does not make or break
         a sale: `products.product_stock` is still the only figure the sale gate reads, and the worst
         a mistake here can do is make the shop look more committed than it is -- which the merchant
         fixes by releasing the hold on this same screen.

     The coordinator ruled that day that a hold binds, so a reservation CAN now refuse a checkout and
     this screen is a control over whether the shop sells. Two things follow for the markup, and both
     are the reason the cells below are shaped the way they are: the policy is shown and changed HERE
     rather than in store settings, beside the promises it governs; and PROMISED and ENFORCED are
     printed as different facts, because "0 free" is the same number for an empty shelf, a fully
     promised shelf, and a promised shelf the store has chosen not to enforce.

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
            {{-- THE NOTE FOLLOWS THE POLICY, which is the honest version of a sentence that was
                 flatly wrong the moment holds began to bind. It read *"Reserving units tells you
                 they are promised. It does not change what a shopper may buy."* -- still true, and
                 only for a store on `off`, so it is that store's sentence now rather than
                 everybody's. The old key stays in the language files: it is the `off` wording. --}}
            <x-ss.card :title="__('Reserve units for something')"
                :note="$bindingPolicy === \App\Services\StockHolds::BINDS_NOTHING
                    ? __('Reserving units tells you they are promised. It does not change what a shopper may buy.')
                    : __('Reserved units are kept for whoever they were promised to: a shopper is told they are reserved rather than out of stock.')">
                @permission('Edit Products')
                    <form method="POST" action="{{ route('stock-hold.store') }}">
                        @csrf

                        <div class="ss-field">
                            <label class="ss-label" for="hold-product">{{ __('Product') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <select class="ss-input" id="hold-product" aria-describedby="hold-product-help" name="product_id" required aria-required="true">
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
                            <input type="text" class="ss-input" id="hold-holder-id" aria-describedby="hold-holder-id-help" name="holder_id"
                                maxlength="64" required aria-required="true">
                            <x-ss.field-help for="hold-holder-id">
                                {{ __('The order number, or whatever you will recognise it by. Reserving against the same reference twice replaces the first.') }}
                            </x-ss.field-help>
                        </div>

                        <div class="ss-field">
                            <label class="ss-label" for="hold-expires">{{ __('Keep it until') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input type="date" class="ss-input" id="hold-expires" aria-describedby="hold-expires-help" name="expires_at"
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

            {{-- `INV-002`, 2026-12-06 — WHAT A RESERVATION DOES TO A SALE.

                 THE OPTIONS ARE THE SERVICE'S OWN VOCABULARY, iterated rather than written out, so
                 a fifth policy cannot exist in the service and be unreachable on the screen -- the
                 shape `StockHolds::BINDING_POLICIES` exists for. The wording of each option is here
                 because only the screen knows how to say it to a merchant.

                 WHY A MERCHANT WOULD CHOOSE EITHER, said on the screen rather than left to a guide:
                 a shop with scarce handmade stock wants a promise to hold a unit; a high-turnover
                 grocer does not want an abandoned basket freezing a shelf. The default is the strict
                 reading because every hold this product can place today represents a real
                 commitment -- see `StockHolds::COMMITMENT_HOLDER_TYPES`. --}}
            <x-ss.card :title="__('What a reservation does to a sale')"
                :note="__('Reservations always show here. This decides whether they also stop a shopper from buying the same units.')">
                @permission('Edit Products')
                    <form method="POST" action="{{ route('stock-hold.binding-policy') }}">
                        @csrf

                        <div class="ss-field">
                            <label class="ss-label" for="hold-binding-policy">{{ __('When units are reserved') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            {{-- `aria-required`, not `required` alone: the marker above is
                                 `aria-hidden`, so a screen reader is told by this attribute or not
                                 at all. `RequiredFieldMarkerTest` asserts the pair. --}}
                            <select class="ss-select" id="hold-binding-policy" name="binding_policy"
                                    required aria-required="true">
                                @foreach ($bindingPolicies as $ssPolicy)
                                    <option value="{{ $ssPolicy }}" @selected($bindingPolicy === $ssPolicy)>
                                        @switch($ssPolicy)
                                            @case(\App\Services\StockHolds::BINDS_COMMITMENTS)
                                                {{ __('Keep them for the order that claimed them (recommended)') }}
                                                @break
                                            @case(\App\Services\StockHolds::BINDS_ALL)
                                                {{ __('Keep them for anything that reserved them, baskets included') }}
                                                @break
                                            @default
                                                {{ __('Do not stop any sale; only record what is promised') }}
                                        @endswitch
                                    </option>
                                @endforeach
                            </select>
                            <p class="ss-field__hint">
                                {{ __('A reservation that has passed its date never stops a sale, whichever you choose.') }}
                            </p>
                        </div>

                        <div class="ss-actionbar mt-3">
                            <button type="submit" class="ss-btn ss-btn--secondary">
                                <i class="ti ti-shield-check" aria-hidden="true"></i>
                                <span>{{ __('Save') }}</span>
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
                                                        {{-- NOT `__('Release')`: THAT KEY IS SHARED WITH THE PLATFORM
                                                             RELEASE-NOTES TABLE, where its Arabic is "الإصدار" -- a software
                                                             VERSION. On this button, which FREES reserved units, an
                                                             Arabic-reading merchant was shown the word for "the version".
                                                             Measured: `__('Release')` occurs exactly twice in this
                                                             repository, here and at `platform/release_notes.blade.php`,
                                                             with two different meanings, so one key cannot be right for
                                                             both. The admin app prints the same phrase from its own
                                                             `release_reservation` key so the phone and the browser agree
                                                             in both languages. --}}
                                                        <span>{{ __('Release the units') }}</span>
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

                                            {{-- `INV-002`, 2026-12-06 -- NOTHING ON THE SHELF IS NOT
                                                 THE SAME AS EVERYTHING PROMISED, and the figure 0
                                                 is the same answer for both. The coordinator's
                                                 condition for the binding ruling says so in terms:
                                                 *"a merchant looking at the screen must be able to
                                                 tell the difference"*. So the two cases get
                                                 different sentences, and the binding one says what
                                                 the shop will now DO rather than only what the
                                                 figure is -- a reservation that refuses a shopper
                                                 is a different thing from a note. --}}
                                            @php
                                                $ssLineHeld = (int) ($held[\App\Services\StockHolds::lineKey($product->id)] ?? 0);
                                                $ssLineBinding = (int) ($bindingHeld[\App\Services\StockHolds::lineKey($product->id)] ?? 0);
                                            @endphp

                                            @if ($ssLineHeld > 0 && (int) $product->product_stock <= 0)
                                                <span class="ss-stat__hint"
                                                      data-ss-shelf-empty="{{ $product->id }}">{{ __('Nothing is on the shelf. These units are promised and not yet received.') }}</span>
                                            @elseif ($ssLineBinding > 0)
                                                <span class="ss-stat__hint"
                                                      data-ss-binding="{{ $product->id }}">{{ __('All of it is promised, so a shopper is told these units are reserved rather than out of stock.') }}</span>
                                            @elseif ($ssLineHeld > 0)
                                                <span class="ss-stat__hint"
                                                      data-ss-promise-only="{{ $product->id }}">{{ __('Promised, but not enforced: a shopper can still buy these units.') }}</span>
                                            @endif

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
@endsection
