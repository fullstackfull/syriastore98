{{--
    `MKT-007` — THE AUTOMATED RECOVERY MESSAGE.

    PLAIN AND SHORT ON PURPOSE. A shopper who left a basket is being written to without having asked
    for this particular message, so the mail says who it is from, what is waiting and how to stop
    hearing from the store, and nothing else. Everything is escaped by Blade; there is no merchant
    free text on this path at all, so there is no markup route from the panel into a mail client.
--}}
<div style="font-family: Arial, Helvetica, sans-serif; font-size: 15px; line-height: 1.6; color: #1f2937;">
    <p style="margin: 0 0 16px;">{{ __('Hello,') }}</p>

    @if ($kind === \App\Support\Marketing\RecoveryCandidates::KIND_PAYMENT)
        <p style="margin: 0 0 16px;">
            {{ __('Your order at :store has not been paid yet, so we have not started preparing it.', ['store' => $storeName]) }}
        </p>
        <p style="margin: 0 0 16px;">
            {{ __('If you still want it, you can complete the payment from your orders page.') }}
        </p>
    @else
        <p style="margin: 0 0 16px;">
            {{ __('You left some items in your basket at :store, and they are still there.', ['store' => $storeName]) }}
        </p>
        <p style="margin: 0 0 16px;">
            {{ __('If you still want them, you can finish your order whenever suits you.') }}
        </p>
    @endif

    @if (! empty($shopUrl))
        <p style="margin: 0 0 24px;">
            <a href="{{ $shopUrl }}" style="color: #1d4ed8;">{{ __('Go to :store', ['store' => $storeName]) }}</a>
        </p>
    @endif

    <p style="margin: 0 0 4px;">{{ $storeName }}</p>

    @if (! empty($unsubscribeUrl))
        <hr style="border: 0; border-top: 1px solid #e5e7eb; margin: 24px 0 12px;">
        <p style="margin: 0; font-size: 12px; color: #6b7280;">
            {{ __('You are receiving this because you agreed to hear from this store.') }}
            <a href="{{ $unsubscribeUrl }}" style="color: #6b7280;">{{ __('Stop receiving these messages') }}</a>
        </p>
    @endif
</div>
