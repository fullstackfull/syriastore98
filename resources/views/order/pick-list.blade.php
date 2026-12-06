<!DOCTYPE html>
{{--
    ORD-008 (GAP-185) — THE WAVE PICK LIST. The fourth sibling of shippinglabel, receipt and
    packing-list, and the only one that is not about a single order.

    Plan text: section 04-C, "Picking وPacking والباركود والملصقات والفواتير". The three siblings
    each describe ONE order; a warehouse picks a wave, so this prints one row per SKU with the total
    units across every order in it, and names the orders each SKU is for.

    P1-SEC-11 criteria 1 and 4, inherited from the siblings: the logo and the direction come from the
    STORE, resolved by the handler through DocumentDirection and never read here. A read here would
    resolve getCurrentStore() -- the VIEWER's store -- so a platform operator printing a merchant's
    wave got the operator's logo and a hardcoded lang="en" with no dir.

    NO MONEY. App\Support\Orders\PickList carries no price, tax, discount or total, by the same
    definition as PackingSlip: the priced document for an order is the receipt. So no figure here can
    disagree with the order's own totals, which is the only way a second document can be wrong about
    money.

    NO RAW PRINT. The barcode is a base64 PNG in an `<img src>` through an ESCAPED print, not inline
    SVG through an unescaped one -- see App\Support\Orders\BarcodeImage for why that choice was made
    rather than an entry in UnescapedOutputCensusTest's inventory.

    AND THIS PARAGRAPH DELIBERATELY DOES NOT SPELL THE UNESCAPED DIRECTIVE OUT, which is worth the
    awkward wording. It did, in its first draft, and that alone moved
    UnescapedOutputCensusTest's `scannableFiles` pre-filter from 503 to 504: the pre-filter reads
    RAW source, so prose explaining that this file has no raw print was itself counted as one. That
    is CLAUDE.md's census-reads-comments trap arriving inside the comment that was warning about it,
    for the ninth recorded time. The real census strips comments and saw nothing either way, so the
    `sites`, `unsafe` and `safe by shape` figures never moved -- but the pre-filter count is a
    SHARED figure in a shared test, and spending it on a sentence would have been a worse trade than
    rewording.

    THE ORDERING IS A DOCUMENTED PROXY AND THE DOCUMENT SAYS SO IN WORDS. Nothing in this schema
    records a bin, shelf or aisle, so no walking route can be computed; the rows are ordered by code
    then name. Telling a picker the walk was optimised when it was not is the one thing this
    document must not do.
--}}
<html lang="{{ $documentLocale ?? app()->getLocale() }}" dir="{{ ($documentRtl ?? false) ? 'rtl' : 'ltr' }}">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <title>{{ __('Wave pick list') }} — {{ config('platform.brand_name') }}</title>
    <style>
        /* Ink on paper: black on white whatever the panel theme is, and no dependence on the admin
           stylesheet, which this document does not load. */
        body {
            margin: 0;
            padding: 24px;
            background: #fff;
            color: #000;
            font-family: 'Trebuchet MS', Arial, sans-serif;
            font-size: 14px;
        }

        .ss-doc__head {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            border-bottom: 1px solid #000;
            padding-bottom: 12px;
            margin-bottom: 16px;
        }

        .ss-doc__title { font-size: 18px; font-weight: 700; margin: 0 0 4px; }
        .ss-doc__meta { margin: 0 0 4px; }
        .ss-doc__logo { max-width: 120px; height: auto; }
        .ss-doc__note { margin: 0 0 16px; }

        table { width: 100%; border-collapse: collapse; }
        caption { text-align: start; }
        th, td { border-bottom: 1px solid #000; padding: 8px 6px; text-align: start; vertical-align: top; }
        tfoot th, tfoot td { border-bottom: 0; border-top: 2px solid #000; font-weight: 700; }

        /* LOGICAL, not `right`: this document renders right-to-left for an Arabic store. */
        .ss-doc__qty { text-align: end; white-space: nowrap; }
        .ss-doc__code { white-space: nowrap; }
        .ss-doc__tick { width: 40px; }
        .ss-doc__barcode { display: block; height: 28px; width: auto; }

        .ss-doc__box {
            display: inline-block;
            width: 16px;
            height: 16px;
            border: 1px solid #000;
        }

        .ss-doc__flag { font-weight: 700; }
        .ss-doc__empty { margin: 0; }
        .ss-doc__for { margin: 4px 0 0; }

        .visually-hidden {
            position: absolute;
            width: 1px;
            height: 1px;
            overflow: hidden;
            clip: rect(0 0 0 0);
            white-space: nowrap;
        }

        @media print {
            body { padding: 0; }
        }
    </style>
</head>

<body>
<div class="ss-doc__head" data-pick-list>
    <div>
        <p class="ss-doc__title">{{ __('Wave pick list') }}</p>
        <p class="ss-doc__meta" data-pick-list-orders>
            {{ __('Orders in this wave:') }}
            {{ implode(', ', array_map(fn ($ssOrder) => $ssOrder['reference'], $wave['orders'])) }}
        </p>
        @if (($wave['refused'] ?? 0) > 0)
            {{-- A COUNT AND NOT THE IDS. Echoing back an id that belongs to another tenant
                 confirms its existence, and the merchant can neither act on nor verify a number
                 they do not own. The count is here because a picker handed a list silently missing
                 two orders packs the wave short and finds out at dispatch. --}}
            <p class="ss-doc__meta ss-doc__flag" data-pick-list-refused>
                {{ trans_choice('{1} :count order you asked for is not in this store and was left out.|[2,*] :count orders you asked for are not in this store and were left out.', $wave['refused'], ['count' => $wave['refused']]) }}
            </p>
        @endif
    </div>
    @if (!empty($invoice_logo))
        <img class="ss-doc__logo" src="{{ $invoice_logo }}" alt="" width="120">
    @endif
</div>

<p class="ss-doc__note">{{ __('Items are listed by code, then by name. This store records no shelf locations, so this is not a walking route.') }}</p>

@if ($wave['distinct'] === 0)
    <p class="ss-doc__empty" data-pick-list-empty>{{ __('These orders have nothing left to pick.') }}</p>
@else
    <table>
        <caption class="visually-hidden">
            {{ __('Items to pick across every order in this wave, with total quantities. No prices.') }}
        </caption>
        <thead>
            <tr>
                <th scope="col" class="ss-doc__tick">{{ __('Picked') }}</th>
                <th scope="col">{{ __('Item') }}</th>
                <th scope="col">{{ __('Code') }}</th>
                <th scope="col" class="ss-doc__qty">{{ __('Quantity') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($wave['skus'] as $ssSku)
                @php($ssBarcode = \App\Support\Orders\BarcodeImage::base64For($ssSku['code']))
                <tr data-pick-list-sku>
                    {{-- A printed box, not a checkbox input: the picker ticks it with a pen, and a
                         real input on a printed document is a control that posts nowhere. --}}
                    <td class="ss-doc__tick" aria-hidden="true"><span class="ss-doc__box"></span></td>
                    <th scope="row">
                        {{ $ssSku['name'] }}
                        @if ($ssSku['variant_name'])
                            <br>{{ $ssSku['variant_name'] }}
                        @endif
                        @if ($ssSku['backorder'])
                            {{-- `SaleAvailability` OWNS THE WORD, the same call the per-order
                                 packing slip makes. A literal here would be a second vocabulary
                                 for the column that decides whether a shop may oversell, and the
                                 two documents would eventually disagree about the same line. --}}
                            <br><span class="ss-doc__flag" data-pick-list-sku-backorder="1">{{ \App\Support\Commerce\SaleAvailability::backorderLineLabel() }}</span>
                        @endif
                        <p class="ss-doc__for" data-pick-list-sku-orders>
                            {{ __('For') }} {{ implode(', ', $ssSku['orders']) }}
                        </p>
                    </th>
                    <td class="ss-doc__code">
                        @if ($ssBarcode)
                            {{-- ESCAPED. A base64 PNG data URI, so this document holds no raw
                                 print; see App\Support\Orders\BarcodeImage. The code is printed
                                 underneath as well, because a smudged or unscannable label must
                                 still be readable by eye. --}}
                            <img class="ss-doc__barcode" src="data:image/png;base64,{{ $ssBarcode }}" alt="">
                        @endif
                        {{ $ssSku['code'] ?: '—' }}
                    </td>
                    <td class="ss-doc__qty" data-pick-list-sku-quantity>{{ $ssSku['quantity'] }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td class="ss-doc__tick" aria-hidden="true"></td>
                <th scope="row" colspan="2">{{ __('Total units to pick') }}</th>
                <td class="ss-doc__qty" data-pick-list-units>{{ $wave['units'] }}</td>
            </tr>
        </tfoot>
    </table>
@endif
</body>

</html>
