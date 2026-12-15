{{--
    P04-RET-03 -- THE SHOPPER'S RETURNS AND EXCHANGES LIST, PORTED TO THE STOREFRONT.

    THIS FRAGMENT WAS WRITTEN FOR A PARENT THAT DOES NOT EXIST ON THE STOREFRONT. Measured, and
    recorded here because every item is a separate defect that a status-code assertion reads
    straight through:

      1. `get_order(url)`, called by the old pagination buttons, is defined NOWHERE in the
         repository -- `resources/`, `themes/`, `public/` and `app/` hold only the two call sites,
         one here and one in `front_end/sections/reward_list.blade.php`. Clicking either control
         raised a ReferenceError.
      2. The previous-page URL was computed under `currentPage() < 1`, which is never true, so Back
         was dead by arithmetic as well. See
         `front_end/pages/partials/account-pagination.blade.php`, which now carries both.
      3. `order-history-tbl`, `right-result-tbl`, `form-container`, `d-flex`,
         `align-items-center`, `justify-content-end`, `btn`, `btn-sm`, `btn-primary`, `me-2`,
         `btn-secondary` and `continue-btn` are all defined in `public/css/custom.css` /
         `rtl-custom.css`, which `resources/views/layouts/app.blade.php` and `layouts/guest.blade.php`
         -- the MERCHANT ADMIN layouts -- load and no storefront layout does. The table and both
         buttons were styled by nothing here.
      4. THE ROW'S ONLY CONTROL HAD NO VISIBLE CONTENT AND NO ACCESSIBLE NAME. It was
         `<i class="ti ti-eye text-white">` inside a button with no text: `ti` is the Tabler icon
         font, which the admin loads and no storefront theme does, so the glyph never arrived --
         and `text-white` left what did arrive white on a near-white panel. A shopper saw a blank
         button; a screen reader announced "button". It now carries a real label.
      5. `text-right` on the old summary line IS a Tailwind utility and the storefront loads the
         runtime JIT build, which picks up classes on nodes inserted after load -- so that one
         class DID apply, and applied the wrong side on every Arabic page.

    The table now follows the account screens that DO render -- `front_end/pages/account.blade.php`'s
    recent-orders table: an `overflow-x-auto` frame with a `min-w-[...]` table so a narrow phone
    scrolls the table instead of breaking the panel, `ltr:text-left rtl:text-right` on the head so
    the heading row follows the document direction rather than a hardcoded side, and `divide-y`
    rows. Those utilities are in the fixed set `public/css/storefront-appearance.css` re-points to
    design-system tokens under `[data-ss-theme="dark"]`, so dark mode is inherited and that file --
    whose header records that no rule in it touches light mode -- needs nothing added.

    THE EXCHANGE CELL IS NOT TOUCHED. Its `shopper-exchange-*` elements and every string in them
    belong to `RET-003`/`J330`/`J332` and are asserted by `ShopperSeesTheirExchangeTest` and
    `J330ExchangeCollectionDoorTest`; this change is presentation and reachability only, and
    re-wording a settlement sentence inside it would be a money-path edit wearing a layout costume.
--}}
<div class="overflow-x-auto">
    <table class="order-history-tbl md:w-full min-w-[720px]">
        <caption class="sr-only">{{ __('Returns and exchanges') }}</caption>
    <thead class="ltr:text-left rtl:text-right bg-primary/10 border border-b">
        <tr>
            <th scope="col" class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Order ID') }}</th>
            <th scope="col" class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Order Date') }}</th>
            <th scope="col" class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Product') }}</th>
            <th scope="col" class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Refund Status') }}</th>
            <th scope="col" class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Refund Reason') }}</th>
            <th scope="col" class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Exchange') }}</th>
            <th scope="col" class="py-3 px-4 text-sm font-semibold text-gray-700">{{ __('Action') }}</th>
        </tr>
    </thead>
    <tbody class="divide-y">
        @if (count($order_refunds))
            @foreach ($order_refunds as $key => $order_refund)
                @php
                    $order_data = \App\Models\Order::find($order_refund->order_id);
                    $product_refund_ids = json_decode($order_refund->product_refund_id, true);
                @endphp
                <tr>
                    <td class="py-3 px-4 text-sm align-top">{{ $order_data->product_order_id }}</td>
                    <td class="py-3 px-4 text-sm align-top">{{ $order_data->delivery_date }}</td>
                    <td class="py-3 px-4 text-sm align-top">
                        @foreach ($product_refund_ids as $product_refund_id)
                            @php
                                $product = json_decode($order_data->product_json, true);
                                $matching_product = null;
                                foreach ($product as $item) {
                                    if ($item['product_id'] == $product_refund_id['product_refund_id']) {
                                        $matching_product = $item;
                                        break;
                                    }
                                }
                            @endphp
                            @if ($matching_product)
                                {{ $matching_product['name'] }}<br>
                            @endif
                        @endforeach
                    </td>
                    <td class="py-3 px-4 text-sm align-top">{{ $order_refund->refund_status }}</td>
                    @if($order_refund->refund_reason != 'Other')
                        <td class="py-3 px-4 text-sm align-top">{{ $order_refund->refund_reason }}</td>
                    @else
                        <td class="py-3 px-4 text-sm align-top">{{ $order_refund->custom_refund_reason }}</td>
                    @endif
                    {{--
                        RET-003 / RET-004 / RET-007 -- WHAT HAPPENED TO THE GOODS, IN THE SHOPPER'S
                        OWN WORDS, AND WHETHER ANY MONEY IS STILL MOVING.

                        Read from `order_exchanges` by `AccountProfileController::order_return_list()`
                        under that handler's existing store and customer predicates; this file
                        decides nothing and offers no control. The original order is untouched by an
                        exchange by design -- owner ruling J41 -- which is exactly why a shopper
                        could not otherwise tell that their returned item had been swapped.

                        NO RAW PHP AND NO UTILITY CLASSES. This file already carries raw-PHP
                        blocks in the PAIRED form, and Blade's `storePhpBlocks()` ignores which form
                        opened a block, so a one-line raw-PHP directive here would pair with the
                        closing directive of a block far above and swallow the markup between --
                        measured twice on the merchant side of this same feature, both times as an
                        HTTP 500 whose message named neither a comment nor a directive. Note that
                        the directive NAMES are deliberately not spelled with their sigil anywhere
                        in this comment: `storeUncompiledBlocks()` runs BEFORE `compileComments()`,
                        so a raw-PHP directive name inside a comment opens a real block. That is the
                        same defect one step removed, and it was measured here too. Everything below
                        is a plain read of a controller-supplied array. Physical-direction utilities
                        are left out as well, because this surface renders under both an LTR and an
                        RTL layout.
                    --}}
                    <td class="py-3 px-4 text-sm align-top">
                        @forelse ($exchangesByOrder[$order_refund->order_id] ?? [] as $exchange)
                            <div class="shopper-exchange">
                                <div class="shopper-exchange-item">
                                    {{ $exchangeProductNames[(int) ($exchange->replacement_product_id ?? 0)] ?? __('Replacement item') }}
                                </div>
                                <div class="shopper-exchange-units">
                                    {{ __('Units') }}: {{ (int) ($exchange->units ?? 1) }}
                                </div>
                                {{--
                                    number_format with an explicit decimal point and no thousands
                                    separator: the column is `decimal(15,2)`, which MySQL hands back
                                    as the string "70.00" and SQLite's type affinity as the number
                                    70, so a bare echo prints two shapes for one figure depending on
                                    the engine. `OrderController::order_exchange()` records the same
                                    reason for the merchant side.
                                --}}
                                {{--
                                    `J332`, 2026-12-03: «Keep these components separate: Original
                                    merchandise credit. Original shipping refund entitlement.
                                    Replacement merchandise price. Replacement shipping charge.»

                                    The shopper saw only the netted difference, so the one number
                                    they are asked to pay (or are owed) could not be checked against
                                    anything. Each component is now shown beside it. The delivery
                                    lines appear only when they carry a figure: a shopper who was
                                    charged no redelivery fee, and whose order was only partly
                                    returned, should not be shown two zeroes to puzzle over -- and a
                                    0.00 "delivery refunded" on the SECOND exchange of one order
                                    would be read as a refusal when the truth is that the first
                                    exchange already carries the charge, which is what the ruling's
                                    "do not count the original delivery charge twice" produces.
                                --}}
                                <div class="shopper-exchange-credit">
                                    {{ __('Credit for the returned item') }}:
                                    {{ number_format((float) ($exchange->original_refundable ?? 0), 2, '.', '') }}
                                </div>
                                @if (round((float) ($exchange->original_shipping_refundable ?? 0), 2) > 0)
                                    <div class="shopper-exchange-original-shipping">
                                        {{ __('Original delivery charge refunded') }}:
                                        {{ number_format((float) ($exchange->original_shipping_refundable ?? 0), 2, '.', '') }}
                                    </div>
                                @endif
                                <div class="shopper-exchange-replacement-price">
                                    {{ __('Replacement price') }}:
                                    {{ number_format((float) ($exchange->replacement_price ?? 0), 2, '.', '') }}
                                </div>
                                @if (round((float) ($exchange->replacement_shipping_charge ?? 0), 2) > 0)
                                    <div class="shopper-exchange-replacement-shipping">
                                        {{ __('Replacement delivery charge') }}:
                                        {{ number_format((float) ($exchange->replacement_shipping_charge ?? 0), 2, '.', '') }}
                                    </div>
                                @endif
                                <div class="shopper-exchange-difference">
                                    {{ __('Difference') }}:
                                    {{ number_format((float) ($exchange->difference ?? 0), 2, '.', '') }}
                                </div>
                                <div class="shopper-exchange-direction">
                                    @switch((string) ($exchange->direction ?? ''))
                                        @case('even')
                                            {{ __('An even swap: nothing to pay or receive.') }}
                                            @break
                                        @case('collect_from_customer')
                                            {{ __('You owe the difference.') }}
                                            @break
                                        @case('refund_to_customer')
                                            {{ __('The difference is owed back to you.') }}
                                            @break
                                    @endswitch
                                </div>
                                {{--
                                    AN UNCONFIRMED MOVEMENT IS NEVER SHOWN AS SETTLED. Only the
                                    stored state `settled` prints "Settled."; every other state,
                                    including one this view does not know, prints that it is not
                                    settled yet. The project's standing rule is that an unconfirmed
                                    collection may remain pending but must never be represented as
                                    settled, and a shopper is the reader for whom that matters most.
                                --}}
                                <div class="shopper-exchange-settlement">
                                    @switch((string) ($exchange->settlement_state ?? ''))
                                        @case('not_required')
                                            {{ __('Nothing to settle.') }}
                                            @break
                                        @case('settled')
                                            {{ __('Settled.') }}
                                            @break
                                        @default
                                            {{ __('Not settled yet.') }}
                                    @endswitch
                                </div>

                                {{--
                                    J330 -- THE NEXT STEP, WHICH THIS SCREEN DID NOT HAVE.

                                    Owner ruling of 2026-12-05: «Build the actual collection rail
                                    for legitimate exchanges where the customer owes a difference
                                    ... Provide an explicit payment request and customer acceptance
                                    flow ... Until the difference is genuinely settled, display an
                                    honest pending-payment state.»

                                    The direction sentence above -- "You owe the difference." -- is
                                    TRUE and is kept. What was missing was anything the shopper
                                    could do about it: the obligation was displayed with a figure
                                    and no payment request, no acceptance step and nothing that
                                    could mark it settled, which is the finding the ruling answers.
                                    So the figure now sits beside the state of a real request.

                                    EVERY VALUE IS READ FROM THE STORED ROW, supplied by
                                    `AccountProfileController::order_return_list()` under that
                                    handler's existing store AND customer predicates -- the
                                    customer one being the fix `P1-ORD-07` made to this very
                                    handler. This file decides nothing.

                                    NO RAW PHP AND NO DIRECTIVE NAME SPELLED WITH ITS SIGIL IN THIS
                                    COMMENT, for the two measured reasons the comment above gives:
                                    `storeUncompiledBlocks()` runs before `compileComments()`, and
                                    `storePhpBlocks()` ignores which form opened a block. Both
                                    traps were met on this feature, both as HTTP 500s naming
                                    neither a comment nor a directive.

                                    NO PHYSICAL-DIRECTION UTILITIES: this renders under an LTR and
                                    an RTL layout.
                                --}}
                                @if ((string) ($exchange->direction ?? '') === 'collect_from_customer'
                                    && isset($exchangeRequests[(int) ($exchange->id ?? 0)]))
                                    <div class="shopper-exchange-payment">
                                        @switch((string) ($exchangeRequests[(int) $exchange->id]->state ?? ''))
                                            @case('requested')
                                                <div class="shopper-exchange-payment-state">
                                                    {{ __('The store has asked you to pay this difference.') }}
                                                </div>
                                                <form method="POST"
                                                      action="{{ route('exchange.payment.response', [$store->slug]) }}"
                                                      class="shopper-exchange-accept">
                                                    @csrf
                                                    <input type="hidden" name="request_id"
                                                           value="{{ $exchangeRequests[(int) $exchange->id]->id ?? '' }}">
                                                    <input type="hidden" name="action" value="accept">
                                                    <button type="submit" class="btn btn-sm btn-primary">
                                                        {{ __('I will pay the difference') }}
                                                    </button>
                                                </form>
                                                <form method="POST"
                                                      action="{{ route('exchange.payment.response', [$store->slug]) }}"
                                                      class="shopper-exchange-decline">
                                                    @csrf
                                                    <input type="hidden" name="request_id"
                                                           value="{{ $exchangeRequests[(int) $exchange->id]->id ?? '' }}">
                                                    <input type="hidden" name="action" value="decline">
                                                    <button type="submit" class="btn btn-sm btn-secondary">
                                                        {{ __('I do not want to pay it') }}
                                                    </button>
                                                </form>
                                                @break
                                            @case('accepted')
                                                {{-- AGREED TO PAY IS NOT PAID, AND THIS SENTENCE IS
                                                     THE RULING'S "honest pending-payment state".
                                                     It deliberately does not contain the word the
                                                     settled arm above prints. --}}
                                                <div class="shopper-exchange-payment-state">
                                                    {{ __('Awaiting your payment. The store will send you payment instructions.') }}
                                                </div>
                                                <form method="POST"
                                                      action="{{ route('exchange.payment.response', [$store->slug]) }}"
                                                      class="shopper-exchange-decline">
                                                    @csrf
                                                    <input type="hidden" name="request_id"
                                                           value="{{ $exchangeRequests[(int) $exchange->id]->id ?? '' }}">
                                                    <input type="hidden" name="action" value="decline">
                                                    <button type="submit" class="btn btn-sm btn-secondary">
                                                        {{ __('I do not want to pay it') }}
                                                    </button>
                                                </form>
                                                @break
                                            @case('settled')
                                                <div class="shopper-exchange-payment-state">
                                                    {{ __('You have paid the difference. Thank you.') }}
                                                </div>
                                                @break
                                            @default
                                                <div class="shopper-exchange-payment-state">
                                                    {{ __('Nothing is outstanding on this exchange.') }}
                                                </div>
                                        @endswitch
                                    </div>
                                @elseif ((string) ($exchange->direction ?? '') === 'collect_from_customer')
                                    {{-- THE DIFFERENCE IS OWED AND THE STORE HAS NOT ASKED FOR IT.
                                         Said plainly rather than left blank, because "You owe the
                                         difference." with nothing after it is the sentence the
                                         ruling was about. --}}
                                    <div class="shopper-exchange-payment">
                                        <div class="shopper-exchange-payment-state">
                                            {{ __('The store has not asked you to pay it yet.') }}
                                        </div>
                                    </div>
                                @endif
                            </div>
                        @empty
                            <span class="shopper-exchange-none">&mdash;</span>
                        @endforelse
                    </td>
                    <td class="py-3 px-4 text-sm align-top">
                        <button type="button"
                                class="inline-flex items-center gap-1 justify-center bg-white border border-gray-300 text-gray-700 hover:bg-gray-50 py-2 px-4 rounded-md transition-all duration-300 text-sm font-medium"
                                data-url="{{ route('order.refund', [$store->slug, $order_refund->id]) }}"
                                data-size="lg"
                                data-ajax-popup="true"
                                data-title="{{ __('Order Refund') }}">
                            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"
                                fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                                stroke-linejoin="round" class="h-4 w-4" aria-hidden="true" focusable="false">
                                <path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z" />
                                <circle cx="12" cy="12" r="3" />
                            </svg>
                            {{ __('View Details') }}
                        </button>
                    </td>
                </tr>
            @endforeach
        @else
            <tr>
                <td colspan="7" class="py-6 px-4 text-center text-gray-500">{{ __('No records found') }}</td>
            </tr>
        @endif

    </tbody>
    </table>
</div>
@include('front_end.pages.partials.account-pagination', ['paginator' => $order_refunds ?? null])
