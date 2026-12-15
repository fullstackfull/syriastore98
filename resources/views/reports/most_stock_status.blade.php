{{--
    P2-05-3 — the most-stocked report's status badge.

    It previously rendered the same `stock_order_status` gate as the low-stock tab, so its status
    column was EMPTY for every row in the dev fixture -- measured: ten rows, no badge. A
    most-stocked product is normally `in`, but not always: this report ranks by quantity and a
    store whose largest holding is still below its own threshold would legitimately show `low`
    here. Deriving the badge rather than asserting "In stock" is what makes that readable.

    It now renders the state the SHARED RULE reached — `ProductDataTable::trackedStockState()`, the
    same function the product list's badge and the list's own filter use — passed in as
    `stock_state` by `ReportController::withStockState()`. The three tabs therefore cannot disagree
    with the catalogue, which is this slice's acceptance.

    `DsBadge` rather than a raw Bootstrap pill: the tones are theme-aware tokens, so the badge is
    AA in light and dark without a per-theme override, and it is the same component the order and
    product lists use.

    THE FALLBACK ARM IS NOT DEAD CODE. A row reaching this view with no `stock_state` would be a
    row the controller built without the decorator, which is a bug rather than a state — so it
    renders a neutral badge saying the level is unknown instead of silently showing nothing, which
    is precisely how the previous version hid its own failure.
--}}
@php
    /*
        `ANA-003`(c). THE WORDS MOVED TO `App\Support\Reports\StockLevelWords`, AND THAT IS THE
        ONLY CHANGE HERE: the four arms, their tones and their sentences are byte-identical to the
        ones this file held, so nothing a merchant sees moves.

        WHY. This file and its two siblings -- `out_stock_status.blade.php` and
        `most_stock_status.blade.php` -- held BYTE-IDENTICAL bodies from `@php` to end of file,
        measured with `diff`, which reported no difference at all for either pair. Three copies of
        one rule; and `ANA-003`(c)'s server-side export is a FOURTH reader of it. A file whose
        badge wording drifts from the screen's states a different verdict about the same row, which
        is the defect the whole of Phase 05's export rule exists to prevent.

        The docblock above is this partial's own measured history and stays where it is. The
        extraction's reasoning, and why the default arm is not dead code, are in that class.
    */
    $ssLevel = \App\Support\Reports\StockLevelWords::describe(
        $product['stock_state'] ?? null,
        $product['stock'] ?? null,
        $product['stock_effective_low'] ?? null,
    );
@endphp
{!! \App\Support\DsBadge::render($ssLevel['tone'], $ssLevel['label'], $ssLevel['detail']) !!}
