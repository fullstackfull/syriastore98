{{--
    `INV-003` — MOVE UNITS BETWEEN TWO OF THIS STORE'S WAREHOUSES.

    One partial, included once per simple product and once per variant, because the only difference
    between the two cases is which dimension the hidden `variant_id` names. A second copy of this
    markup is how the allocation box and the variant allocation box came to carry two spellings of
    the same control, and the test seams below are what a Feature test keys on.

    EVERY WAREHOUSE IS OFFERED ON BOTH SIDES, THE DEFAULT INCLUDED, and that is the one way this
    form differs from the allocation box above it. The allocation box offers `$allocatable` — the
    list with the default removed — because a stored figure for the default would sit inside the sum
    that derives it. A MOVE needs no row for the default at all: taking units out of it means the
    explicit side grows and the derived remainder shrinks, which is arithmetic rather than a write.
    Leaving the default out would make the commonest real move — "I have put some of this on the
    shelf at the second shop" — unexpressible.

    Expected: $product (the model), $transferWarehouses (every warehouse of this store),
              $transferVariantId (0 for the product itself), $transferMax (the authoritative total),
              $transferKey (a unique suffix for the ids, so two forms on one page keep their labels).
--}}
@if (count($transferWarehouses) > 1)
    <form method="POST" action="{{ route('warehouses.transfer', $product->id) }}"
          class="d-flex gap-1 align-items-end flex-wrap mt-1"
          data-ss-warehouse-transfer="{{ $transferKey }}">
        @csrf

        @if ($transferVariantId > 0)
            <input type="hidden" name="variant_id" value="{{ $transferVariantId }}">
        @endif

        <div>
            <label class="form-label ss-visually-hidden"
                   for="transfer-from-{{ $transferKey }}">{{ __('Move from') }}</label>
            <select class="form-select form-select-sm"
                    id="transfer-from-{{ $transferKey }}"
                    name="from_warehouse_id">
                @foreach ($transferWarehouses as $warehouse)
                    <option value="{{ $warehouse['id'] }}">{{ $warehouse['name'] }}</option>
                @endforeach
            </select>
        </div>

        {{-- A word rather than an arrow glyph: the admin is read right-to-left in Arabic, where a
             `→` points the wrong way, and CLAUDE.md records that physical-direction markup is the
             recurring RTL defect on these screens. --}}
        <span class="ss-muted align-self-center">{{ __('to') }}</span>

        <div>
            <label class="form-label ss-visually-hidden"
                   for="transfer-to-{{ $transferKey }}">{{ __('Move to') }}</label>
            <select class="form-select form-select-sm"
                    id="transfer-to-{{ $transferKey }}"
                    name="to_warehouse_id">
                @foreach ($transferWarehouses as $warehouse)
                    <option value="{{ $warehouse['id'] }}">{{ $warehouse['name'] }}</option>
                @endforeach
            </select>
        </div>

        <div>
            <label class="form-label ss-visually-hidden"
                   for="transfer-quantity-{{ $transferKey }}">{{ __('Units to move') }}</label>
            {{-- `min="1"`, because zero is not a move and the service refuses it. `max` is the
                 product's own total and NOT what the chosen source holds: the browser cannot know
                 which option is selected when the page renders, and a `max` that guessed would
                 either block a legitimate move out of the default or imply a wrong source is fine.
                 The authoritative answer is `REFUSED_BEYOND_HELD`, which names the depot. --}}
            <input class="form-control form-control-sm ss-num" type="number"
                   id="transfer-quantity-{{ $transferKey }}"
                   name="quantity" value="1" min="1"
                   max="{{ $transferMax }}" step="1">
        </div>

        <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">{{ __('Move') }}</button>
    </form>
@endif
