{{--
    P05-17 / `P2.5-TBL-RESIDUAL`. THIS SCREEN WAS A TWO-COLUMN TABLE AND IT IS NOW A DEFINITION
    LIST, WHICH IS A FIX RATHER THAN A RESTYLE.

    `BankTransferController::show()` renders this; `plans/action.blade.php` fetches it through
    `data-url="{{ route('plan.order.show', $order->id) }}"` into a MODAL, after page load. It is
    the operator's bank-transfer approval screen for a plan order -- seven labels and their values,
    then Approve / Reject.

    WHAT IT CARRIED, AND WHY NEITHER TABLE VEHICLE COULD FIX IT:

      - `class="table datatable"`, LOWER-CASE `t`. `public/js/custom.js` selects `.dataTable`, and
        no selector anywhere in `public/` matches `.datatable` -- so the class did nothing and the
        table was a bare vendored-Bootstrap grid. It is removed rather than case-corrected:
        correcting the case would hand simple-datatables a LABEL/VALUE table and have it rebuilt
        as a column grid with "Order Id" for a sortable heading.
      - `.ss-table--stack`, the design system's stacking treatment, cannot be used here either.
        `observeStackedTables()` runs once from `init()` on `DOMContentLoaded`, queries
        `.ss-table--stack` at that moment and observes only the subtrees of the tables it finds --
        there is no document-level observer -- so a table injected into a modal afterwards is
        never labelled and never gets its `role` attributes. On an injected table `--stack` is
        WORSE than nothing: `display: block` destroys the implicit table semantics with nothing to
        restore them.

    So `.ss-table` alone was the most a table could have had here, and that is typography on a
    two-column grid that still does not reflow in a 390px modal. `MerchantResidualTablesUseDesign
    SystemTest`'s own exception entry had already written down the answer -- *"a key/value table
    with no thead, so `.ss-deflist` is its shape, not `.ss-table`"* -- and `.ss-deflist` is pure
    CSS, so it works in an injected fragment: a two-column grid that collapses to one column below
    the breakpoint, which is the behaviour the stacking treatment exists to produce. `order/view`
    draws the delivery and billing addresses the same way, on the same screen family.

    `<dl>` is also what this content IS. A `<table>` with no `<thead>` and one value per row is a
    description list wearing table markup, and `<dt>` / `<dd>` give a screen reader the pairing
    that `<th>` without `scope` did not.

    The raw print of the operator's bank details is unchanged, byte for byte, including the absent
    space before `!!}`: it is a keyed entry in `UnescapedOutputCensusTest::INVENTORY` (the
    operator's own rich-text bank instructions, rendered deliberately), and the key is the path
    plus the expression.
--}}
<dl class="ss-deflist">
    <dt class="ss-deflist__key">{{__('Order Id')}}</dt>
    <dd class="ss-deflist__val">{{ $order->order_id }}</dd>

    <dt class="ss-deflist__key">{{__('Plan Name ')}}</dt>
    <dd class="ss-deflist__val">{{$order->plan_name }}</dd>

    <dt class="ss-deflist__key">{{__('Plan Price')}}</dt>
    <dd class="ss-deflist__val">{{$order->price }}</dd>

    <dt class="ss-deflist__key">{{__('Payment Type')}}</dt>
    <dd class="ss-deflist__val">{{ $order->payment_type }}</dd>

    <dt class="ss-deflist__key">{{__('Payment Status')}}</dt>
    <dd class="ss-deflist__val">{{ $order->payment_status }}</dd>

    <dt class="ss-deflist__key">{{__('Bank Details')}}</dt>
    <dd class="ss-deflist__val">{!! $admin_payment_setting['bank_transfer']!!}</dd>

    <dt class="ss-deflist__key">{{__('Payment Receipt')}}</dt>
    <dd class="ss-deflist__val">
        {{-- The link had `title="Download"` as an untranslated literal and no accessible name of
             any kind: its only content was an icon. `aria-label` carries the name through `__()`,
             and the tooltip now says the same thing in the leg's language. --}}
        <a href="{{ asset($order->receipt) }}"
            class="btn btn-sm btn-primary me-2"
            download="" data-bs-toggle="tooltip" aria-label="{{ __('Download') }}" title="{{ __('Download') }}">
        <span class="text-white"><i class="ti ti-download" aria-hidden="true"></i></span>
        </a>
    </dd>
</dl>

<div class="modal-footer pb-0">
    <a href="{{ route('order.approve', [$order->id]) }}" class="btn btn-success">{{ __('Approval') }}</a>
    <a href="{{ route('order.reject', [$order->id]) }}"  class="btn btn-danger" >{{ __('Reject') }}</a>
</div>
