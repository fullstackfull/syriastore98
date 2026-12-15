{{-- INV-003 — ONE LINE: its figures, a count form and an adjustment form.

     A PARTIAL BECAUSE A PRODUCT AND ONE OF ITS VARIANTS ARE THE SAME KIND OF LINE. A matrix
     product sells from `product_variants.stock` and its own `products.product_stock` is a different
     figure about a different thing, so a screen that offered the operation on the parent only would
     be unable to correct the number a shopper actually buys against -- which is the gap the
     `INV-003` record found: `product_variants.stock` was written by four doors and recorded by
     none. Two renderings of the same markup would have been two places to get the hidden `shown`
     field wrong, and getting it wrong is silent.

     EVERY INPUT HAS ITS OWN LABEL CARRYING THE LINE'S NAME. Twenty products is forty number boxes,
     and a screen reader announcing "number" forty times names nothing; `$key` is unique per line so
     no `for` attribute collides. --}}
<tr>
    <th scope="row">
        {{ $name }}
        @if ($variantId > 0)
            <span class="ss-stat__hint">{{ __('An option of this product') }}</span>
        @endif
    </th>
    <td><span class="ss-num">{{ $line['recorded'] }}</span></td>
    <td>
        <span class="ss-num">{{ $line['reserved'] + $line['held'] }}</span>
        @if ($line['over_committed'] > 0)
            {{-- `available` CLAMPS AT ZERO AND IS THEREFORE SILENT: "0 free" and "nothing is
                 promised" are one reading, so the figure that explains it ships beside it. --}}
            <span class="ss-stat__hint">{{ __(':count more units are promised than you now have', ['count' => $line['over_committed']]) }}</span>
        @endif
    </td>
    <td><span class="ss-num">{{ $line['available'] }}</span></td>

    <td>
        @if ($mayWrite)
            <form method="POST" action="{{ route('stocktake.count') }}">
                @csrf
                <input type="hidden" name="product_id" value="{{ $productId }}">
                <input type="hidden" name="variant_id" value="{{ $variantId }}">
                {{-- THE FIGURE THIS SCREEN SHOWED, which is the write's predicate and the whole
                     reason a stocktake here cannot resurrect a unit sold while the merchant walked
                     to the shelf. It is not a tenancy or an authorization input: it is compared
                     against the column and can only ever cause a refusal. --}}
                <input type="hidden" name="shown" value="{{ $line['recorded'] }}">

                <label class="ss-visually-hidden" for="counted-{{ $key }}">
                    {{ __('Units counted for :name', ['name' => $name]) }}
                </label>
                <input class="ss-input" id="counted-{{ $key }}" name="counted" type="number" min="0" step="1"
                    inputmode="numeric" required aria-required="true">

                <button class="btn btn-sm btn-primary" type="submit">{{ __('Record count') }}</button>
            </form>
        @endif
    </td>

    <td>
        @if ($mayWrite)
            <form method="POST" action="{{ route('stocktake.adjust') }}">
                @csrf
                <input type="hidden" name="product_id" value="{{ $productId }}">
                <input type="hidden" name="variant_id" value="{{ $variantId }}">

                <label class="ss-visually-hidden" for="delta-{{ $key }}">
                    {{ __('Units to add or remove for :name', ['name' => $name]) }}
                </label>
                {{-- NO `min`, BECAUSE A NEGATIVE NUMBER IS THE POINT. A write-off is `-2`. --}}
                <input class="ss-input" id="delta-{{ $key }}" name="delta" type="number" step="1"
                    inputmode="numeric" required aria-required="true">

                <label class="ss-visually-hidden" for="reason-{{ $key }}">
                    {{ __('Why the figure is changing for :name', ['name' => $name]) }}
                </label>
                <select class="ss-input" id="reason-{{ $key }}" name="reason" required aria-required="true">
                    <option value="">{{ __('Choose a reason') }}</option>
                    @foreach ($adjustmentReasons as $reason)
                        <option value="{{ $reason }}">
                            @switch ($reason)
                                @case (\App\Services\StockCorrections::EVENT_ADJUSTMENT_DAMAGED)
                                    {{ __('Damaged') }}
                                    @break
                                @case (\App\Services\StockCorrections::EVENT_ADJUSTMENT_LOST)
                                    {{ __('Lost or stolen') }}
                                    @break
                                @case (\App\Services\StockCorrections::EVENT_ADJUSTMENT_FOUND)
                                    {{ __('Found more than recorded') }}
                                    @break
                                @case (\App\Services\StockCorrections::EVENT_ADJUSTMENT_RETURNED)
                                    {{ __('Put back on the shelf') }}
                                    @break
                                @default
                                    {{ __('Another reason') }}
                            @endswitch
                        </option>
                    @endforeach
                </select>

                <button class="btn btn-sm btn-secondary" type="submit">{{ __('Adjust') }}</button>
            </form>
        @endif
    </td>
</tr>
