{{--
    THE OPERATOR'S TWO DECISIONS ON A PLAN REQUEST, AND ONLY ONE OF THEM TAKES WORDS.

    `SAAS-002`, 2026-12-06. A refusal deletes the request and the merchant is TOLD, with the
    operator's own sentence, so the reason is collected here rather than left to be reconstructed
    afterwards -- `PlanRequestController::acceptRequest()` refuses a blank one and says why.

    A `GET` FORM AND NOT A `POST`, WHICH NEEDS SAYING BECAUSE IT LOOKS LIKE AN OVERSIGHT.
    `request-response/{id}/{response}` is a state-changing GET, declared as such and owner-decided
    (`StateChangingGetInventoryTest` names it). Turning it into a POST here would be a route change
    smuggled into a UI slice, and the inventory that declares the exception is not in this diff. So
    the reason rides as a query parameter on the route that already exists, and the handler reads
    `request('reason')`.

    NO DIRECTION IS PINNED and no colour is written here: `.ss-` classes plus the vendored
    Bootstrap 5 layout utilities, which mirror with the layout's `dir="rtl"` for an Arabic operator.
--}}
<span class="d-flex gap-1 justify-content-end align-items-center">
    <div class="d-flex gap-1 align-items-center">
        <a aria-label="{{ __('Accept :thing', ['thing' => __('Plan Request')]) }}" href="{{route('response.request',[$prequest->id,1])}}" class="ss-btn ss-btn--sm ss-btn--icon ss-btn--ghost" data-bs-toggle="tooltip"
        title="{{ __('Accept') }}">
            <i class="ti ti-check" aria-hidden="true"></i>
        </a>

        <form method="GET" action="{{ route('response.request', [$prequest->id, 0]) }}"
              class="d-flex gap-1 align-items-center">
            {{-- LABELLED FOR A SCREEN READER WITHOUT A VISIBLE LABEL: the column is one cell wide
                 and the placeholder is not a label. `required` is the browser's half; the handler
                 refuses a blank or whitespace-only reason regardless, because a form attribute is
                 not a control. --}}
            <label class="visually-hidden" for="reject-reason-{{ $prequest->id }}">
                {{ __('Reason, shown to the merchant') }}
            </label>
            <input class="ss-input" id="reject-reason-{{ $prequest->id }}" type="text"
                   name="reason" maxlength="500" required
                   placeholder="{{ __('Reason, shown to the merchant') }}">

            <button type="submit" aria-label="{{ __('Reject :thing', ['thing' => __('Plan Request')]) }}"
                    class="ss-btn ss-btn--sm ss-btn--icon ss-btn--danger-quiet" data-bs-toggle="tooltip"
                    title="{{ __('Reject') }}">
                <i class="ti ti-x" aria-hidden="true"></i>
            </button>
        </form>
    </div>
</span>
