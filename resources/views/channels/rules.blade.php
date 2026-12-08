@extends('layouts.app')

@section('page-title')
    {{ __('Channel rules') }}
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item">
        <a class="ss-breadcrumb__link" href="{{ route('merchant.channels') }}">{{ __('Sales channels') }}</a>
    </li>
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Channel rules') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        P04-CH-01 OBLIGATION 1 -- «كتالوج مركزي مع قواعد ظهور ونشر وتسعير حسب القناة».

        THE THREE RULES ARE THREE SEPARATE COLUMNS AND ARE KEPT SEPARATE HERE, because the plan
        names three things: «ظهور» (may the channel show it at all), «نشر» (is it published) and
        «تسعير» (at what price). Folding visibility into publication would silently answer a
        question the plan asks twice.

        THE GOVERNANCE DIRECTION IS WHAT THE WORD «مركزي» (CENTRAL) MEANS, and it is stated on the
        page rather than only in the engine: a channel rule may WITHHOLD a product the central
        catalogue publishes, and may NOT publish one the catalogue does not sell. ARCH-002 and
        EX-002 forbid a second catalogue, so the merchant is told that their own product screen
        remains the authority -- otherwise they would reasonably expect this screen to be able to
        put a draft product on a channel.

        THE PRICE COLUMN SHOWS BOTH FIGURES ON PURPOSE. A merchant setting a channel price needs to
        see the catalogue price it replaces -- the override REPLACES the base rather than adjusting
        it, and a screen that showed only one number would leave that ambiguous.

        AN EMPTY PRICE BOX CLEARS THE OVERRIDE and the field help says so. A ZERO is refused, which
        is owner decision J17's rule: a stored zero in a price column is the ambiguity that decision
        settled, and the failure direction is goods leaving at nothing.

        NO DIRECTION IS PINNED and every sentence this view says itself is `__()`. The product name
        is the merchant's own text, printed through Blade `{{ }}`.
    --}}

    @php
        $publicationLabels = [
            'published' => __('Published'),
            'withheld' => __('Withheld'),
        ];
    @endphp

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h2 class="h5 mb-1">{{ $channel['name'] }}</h2>

                <p class="ss-muted mb-2">{{ $channel['code'] }}</p>

                <div class="mb-2">
                    <x-ss.status-badge :tone="$channel['is_enabled'] ? 'success' : 'neutral'"
                                       :label="$channel['is_enabled'] ? __('Enabled') : __('Disabled')" />
                    <x-ss.status-badge :tone="$channel['is_ready'] ? 'success' : 'warning'"
                                       :label="$channel['is_ready'] ? __('Ready') : __('Not ready')" />
                </div>

                @unless ($channel['is_enabled'] && $channel['is_ready'])
                    <div class="ss-alert ss-alert--warning mb-2" role="status">
                        {{ __('This channel publishes nothing while it is disabled or not ready. The rules you set here are kept and take effect when you turn it on.') }}
                    </div>
                @endunless

                <p class="ss-muted mb-0">
                    {{ __('Your product screen stays the authority. A channel rule can hold a product back from this channel, but it cannot put a product on sale that your catalogue does not sell.') }}
                </p>
            </x-ss.card>
        </div>
    </div>

    @if (session('error'))
        <div class="row">
            <div class="col-12">
                <div class="ss-alert ss-alert--danger mb-3" role="alert">{{ session('error') }}</div>
            </div>
        </div>
    @endif

    @if (session('success'))
        <div class="row">
            <div class="col-12">
                <div class="ss-alert ss-alert--success mb-3" role="status">{{ session('success') }}</div>
            </div>
        </div>
    @endif

    {{--
        TWO MORE FLASH KEYS, AND THEY ARE NOT DECORATION.

        `warning` IS "THE CHANNEL WAS REACHED AND DID NOT ACCEPT IT" -- nothing on the merchant's
        side is wrong and pressing again is reasonable. `error` is "it never left, change something
        first". Rendering both as the same red alert would teach a merchant to retry a refusal that
        will never move, which is worse than either message on its own; the distinction lives in
        ChannelSyncReason::isWorthRetrying() and this is where a reader sees it.

        `role="status"` ON BOTH, not `alert`: these follow a button the merchant just pressed, so
        they are the result of an action rather than an interruption, and an assertive live region
        on an expected answer is noise for a screen-reader user. The DANGER alert above keeps
        `role="alert"` because it reports a refusal the merchant did not ask for.
    --}}
    @if (session('warning'))
        <div class="row">
            <div class="col-12">
                <div class="ss-alert ss-alert--warning mb-3" role="status">{{ session('warning') }}</div>
            </div>
        </div>
    @endif

    @if (session('info'))
        <div class="row">
            <div class="col-12">
                <div class="ss-alert ss-alert--info mb-3" role="status">{{ session('info') }}</div>
            </div>
        </div>
    @endif

    {{--
        P04-CH-01 OBLIGATION 2 -- «مزامنة ثنائية محكومة». THE MERCHANT'S OWN SEND BUTTON.

        J292's decision, made reachable: the merchant triggers a push, there is no scheduler and no
        queue job. ChannelSyncRunner's header carries the argument -- an unattended job that rewrites
        a third party's catalogue on its own timetable is a change a merchant cannot explain
        afterwards.

        THE CAP IS STATED ON THE SCREEN, not hidden in the engine. A run sends at most
        ChannelSyncRunner::MAX_PER_RUN products because each one is a synchronous call to the
        provider, and the flash afterwards says how many are left. A merchant who is told "50 at a
        time, press again for the rest" understands a second press; one who is not told reads the
        remainder as lost work.

        TWO BUTTONS AND NOT ONE. The default skips products already in step, so repeated presses walk
        forward through a catalogue. "Send everything again" is the bulk-price-change case and is
        separated because it is the expensive one -- the same amount of outbound writing, every time,
        whether or not anything changed.

        BOTH ARE POST FORMS. A push writes into a third party's catalogue, so a link would be a
        state-changing GET reachable by a prefetch or an `<img>`.
    --}}
    @if ($syncAvailable)
        <div class="row">
            <div class="col-12">
                <x-ss.card>
                    <h3 class="h6 mb-2">{{ __('Send your catalogue to this channel') }}</h3>

                    <p class="ss-muted">
                        {{ __('Nothing is sent automatically. A send goes out when you ask for it, one attempt each time, and the result is recorded against every product below with the reason it did not go.') }}
                    </p>

                    <p class="ss-muted">
                        {{ __('A send covers up to :count products at a time. If more are waiting, you will be told how many and can send again.', ['count' => $syncBatchSize]) }}
                    </p>

                    <div class="d-flex flex-wrap gap-2">
                        <form method="POST" action="{{ route('merchant.channels.sync', $channel['id']) }}">
                            @csrf
                            <button type="submit" class="btn btn-primary">
                                {{ __('Send what has changed') }}
                            </button>
                        </form>

                        <form method="POST" action="{{ route('merchant.channels.sync', $channel['id']) }}">
                            @csrf
                            <input type="hidden" name="resync" value="1">
                            <button type="submit" class="btn btn-outline-primary">
                                {{ __('Send everything again') }}
                            </button>
                        </form>
                    </div>
                </x-ss.card>
            </div>
        </div>
    @endif

    <div class="row">
        <div class="col-12">
            <x-ss.card>
                <h3 class="h6 mb-2">{{ __('Your catalogue on this channel') }}</h3>

                @if (empty($products))
                    <x-ss.empty :title="__('No products yet')"
                                :body="__('Add a product to your catalogue first. A channel can only show products your store already sells.')" />
                @else
                    @foreach ($products as $product)
                        {{--
                        THE CARD'S OWN CLASS, AND THIS WAS `ss-panel` UNTIL 2026-12-06 -- A REAL
                        LAYOUT DEFECT, NOT A COSMETIC ONE.

                        `.ss-panel` IS THE DESIGN SYSTEM'S SLIDE-OVER DRAWER: `position: fixed`,
                        `inset-block: 0`, `inset-inline-end: 0`, `width: min(480px, 100%)`
                        (`public/css/store-syria-ds.css`, beside `.ss-panel-backdrop` and
                        `.ss-panel__header`). So every one of these blocks was a full-height fixed
                        drawer pinned to the inline-end edge, and they stacked on top of each other
                        over the viewport instead of flowing down the page.

                        MEASURED, NOT INFERRED: `grep -rn 'class="ss-panel' resources/views` returns
                        the drawer component itself and these channel views, and NOTHING ELSE in the
                        whole tree uses it as a plain block -- every other surface in the admin is an
                        `x-ss.card` or `.ss-card`. A one-word name collision with a real component.

                        `.ss-card` with Bootstrap's own padding utility, because `.ss-card`'s padding
                        lives on `.ss-card__body` and this block has no header or footer to justify
                        the full component. No new CSS: the fix must not add a rule to a shared
                        stylesheet that three contrast harnesses measure.
                    --}}
                    <div class="ss-card p-3 mb-3">
                            <div class="mb-2">
                                <span class="fw-semibold">{{ $product['name'] }}</span>

                                @if ((int) $product['status'] !== 1)
                                    <x-ss.status-badge tone="warning"
                                                       :label="__('Not sold by your catalogue')" />
                                @endif
                            </div>

                            <p class="ss-muted mb-2">
                                {{ __('Your catalogue price: :price', ['price' => $product['central_price'] ?? __('not for sale')]) }}
                                &middot;
                                {{ __('This channel charges: :price', ['price' => $product['channel_price'] ?? __('nothing — it is not published here')]) }}
                            </p>

                            <form method="POST"
                                  action="{{ route('merchant.channels.rules.save', $channel['id']) }}"
                                  class="row g-2">
                                @csrf
                                <input type="hidden" name="product_id" value="{{ $product['id'] }}">

                                <div class="col-md-4">
                                    <label class="form-label" for="ss-pub-{{ $product['id'] }}">
                                        {{ __('Publication on this channel') }}
                                    </label>
                                    <select class="form-control" id="ss-pub-{{ $product['id'] }}"
                                            name="publication_state">
                                        @foreach ($publicationStates as $state)
                                            <option value="{{ $state }}"
                                                @selected(($product['rule']['publication_state'] ?? 'withheld') === $state)>
                                                {{ $publicationLabels[$state] ?? $state }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>

                                <div class="col-md-4">
                                    <label class="form-label" for="ss-price-{{ $product['id'] }}">
                                        {{ __('Price on this channel') }}
                                    </label>
                                    <input class="form-control" id="ss-price-{{ $product['id'] }}"
                                           name="price_override" inputmode="decimal"
                                           value="{{ $product['rule']['price_override'] ?? '' }}"
                                           aria-describedby="ss-price-{{ $product['id'] }}-help">
                                    <x-ss.field-help for="ss-price-{{ $product['id'] }}">
                                        {{ __('Leave empty to charge your catalogue price. A channel price must be greater than zero.') }}
                                    </x-ss.field-help>
                                </div>

                                <div class="col-md-4 d-flex flex-column justify-content-end">
                                    {{-- The hidden zero: an unchecked box submits nothing, and the
                                         pair makes "not visible" an explicit value. --}}
                                    <input type="hidden" name="is_visible" value="0">
                                    <div class="form-check mb-2">
                                        <input class="form-check-input" type="checkbox" value="1" name="is_visible"
                                               id="ss-visible-{{ $product['id'] }}"
                                               @checked(($product['rule']['is_visible'] ?? 1))>
                                        <label class="form-check-label" for="ss-visible-{{ $product['id'] }}">
                                            {{ __('Visible on this channel') }}
                                        </label>
                                    </div>

                                    <button type="submit" class="btn btn-primary">{{ __('Save rule') }}</button>
                                </div>
                            </form>

                            {{--
                                P04-CH-01 OBLIGATION 2 -- THIS PRODUCT'S OWN SYNC STATE AND REASON.

                                NULL IS "NEVER SENT" AND IS RENDERED AS A SENTENCE, not as a state
                                badge. ChannelSyncLedger stores no value for that -- the absence of a
                                row IS the state, the same rule Order::SOURCES gives for a NULL
                                source: giving an absence a storable name lets it be compared and
                                filtered as though somebody had established it.

                                THE REASON IS DERIVED HERE AND NOT STORED. The row keeps the engine's
                                outcome constant; ChannelSyncReason::sentenceFor() turns it into the
                                merchant's sentence AT RENDER TIME, so an outcome recorded during an
                                English session reads in Arabic on the Arabic screen. A stored
                                sentence would be stuck in the writer's language for ever.

                                THE OPERATOR'S `detail` IS NOT PRINTED. It names the exact missing
                                setting in the engine's own English -- precise, and in the vocabulary
                                of somebody who reads this repository rather than of a merchant. It
                                is kept on the row for support; the merchant gets their own sentence.

                                `last_success_at` IS SHOWN EVEN WHEN THE CURRENT STATE IS A FAILURE,
                                because "it last reached the channel on Tuesday and has failed since"
                                is the sentence a merchant needs, and the column is deliberately not
                                reset by a later failure.
                            --}}
                            <div class="ss-card p-3">
                                @if (! $syncAvailable)
                                    <p class="ss-muted mb-0">
                                        {{ __('Sending to channels is not available in this environment.') }}
                                    </p>
                                @else
                                    <div class="mb-2">
                                        @if ($product['sync'] === null)
                                            <x-ss.status-badge tone="neutral" :label="__('Never sent')" />
                                        @elseif ($product['sync']['state'] === 'synced')
                                            <x-ss.status-badge tone="success" :label="__('In step with the channel')" />
                                        @elseif ($product['sync']['state'] === 'failed')
                                            <x-ss.status-badge tone="danger" :label="__('Last send failed')" />
                                        @else
                                            <x-ss.status-badge tone="warning" :label="__('Held back')" />
                                        @endif
                                    </div>

                                    @if ($product['sync'] !== null)
                                        <p class="mb-1">
                                            {{ \App\Support\Channels\ChannelSyncReason::sentenceFor($product['sync']['outcome']) }}
                                        </p>

                                        <p class="ss-muted mb-2">
                                            {{ __('Last tried: :when', ['when' => $product['sync']['last_attempt_at'] ?? __('never')]) }}
                                            &middot;
                                            {{ __('Last reached the channel: :when', ['when' => $product['sync']['last_success_at'] ?? __('never')]) }}
                                            &middot;
                                            {{ __('Attempts: :count', ['count' => $product['sync']['attempts']]) }}
                                        </p>
                                    @else
                                        <p class="ss-muted mb-2">
                                            {{ __('This product has not been sent to this channel. Publish it above, then send it.') }}
                                        </p>
                                    @endif

                                    <form method="POST"
                                          action="{{ route('merchant.channels.sync.product', $channel['id']) }}">
                                        @csrf
                                        <input type="hidden" name="product_id" value="{{ $product['id'] }}">
                                        <button type="submit" class="btn btn-outline-primary btn-sm">
                                            {{ __('Send this product now') }}
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </div>
                    @endforeach
                @endif

                <span class="d-none" data-ss-marker="ss-channel-rules-end">ss-channel-rules-end</span>
            </x-ss.card>
        </div>
    </div>
@endsection
