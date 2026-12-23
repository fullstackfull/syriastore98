@extends('layouts.app')

@section('page-title')
    {{ __('Recovery Queue') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Recovery Queue') }}</li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')

    {{--
        MKT-007 -- WHETHER ANYTHING IS SENT, AND IF NOT, WHY NOT.

        THE FIRST CARD IS THE HONEST ONE AND IT IS FIRST ON PURPOSE. It used to say "Nothing is sent
        automatically" unconditionally, which was true of the whole product then and is now true only
        of a store that has not switched the feature on -- so it is a measurement rather than a
        sentence. A screen that listed recoverable baskets while implying they had been chased would
        be the worst of both: a merchant who believed it would stop chasing them by hand.

        THE STATE IT REPORTS IS THE STORE'S OWN RULES PLUS THE PLATFORM FLOOR THEY SIT UNDER, both
        read from the same objects the sweep reads rather than restated, so the screen and the sweep
        cannot drift apart. Class names are deliberately NOT spelled in this comment:
        `ConsentLedgerCensusTest` holds that naming the consent gate outside a declared seam is a
        finding, and a Blade comment is not stripped by its scanner (`token_get_all` on a file with
        no `<?php` yields one `T_INLINE_HTML` token), so prose about the gate would have read as
        wiring it.
    --}}
    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">
                        @if ($automation->releasesAnything())
                            {{ __('Automatic follow-up is on') }}
                        @else
                            {{ __('Nothing is sent automatically') }}
                        @endif
                    </h2>

                    <p class="ss-muted">
                        @if ($automation->releasesAnything())
                            {{ __('This screen finds baskets and unpaid orders worth following up, and your store now messages the shoppers who agreed to hear from you. Everyone else is listed with the reason nothing was sent.') }}
                        @else
                            {{ __('This screen finds baskets and unpaid orders worth following up. It messages nobody until you switch automatic follow-up on below.') }}
                        @endif
                    </p>

                    <p class="ss-stat__hint">
                        @if (! $automation->releasesAnything())
                            {{ __('Automatic follow-up is switched off for this store, so nothing below is messaged. You can still follow up on any basket yourself.') }}
                        @else
                            {{ __('A shopper is messaged only if there is a current, explicit agreement on file for their address in this store. Nobody else is messaged, whatever the settings say.') }}
                            @if ($platformCadenceHours !== null && $effectiveCadenceHours > $automation->minIntervalHours)
                                {{ __('Your limit of :mine hours is raised to :used hours by a platform-wide minimum.', ['mine' => number_format($automation->minIntervalHours), 'used' => number_format($effectiveCadenceHours)]) }}
                            @endif
                        @endif
                    </p>

                    {{--
                        D1 / GAP-226 -- THE ACTIVATION POINT, STATED EITHER WAY.

                        Two sentences, and which one shows is a measurement rather than a mode. The
                        owner's ruling releases only candidates detected AFTER an approved activation
                        point and forbids retrospective bulk sending, so a merchant has to be able to
                        learn (a) whether such a point has been approved and (b) how many of the rows
                        below it permanently excludes. Neither is inferable from the list.

                        THE COUNT COMES FROM THE CONTROLLER AND NOT FROM THIS PAGE's ROWS. The list is
                        paginated, so counting here would answer "of the fifty shown".
                    --}}
                    <p class="ss-stat__hint">
                        @if ($activationPoint === null)
                            {{ __('Automatic follow-up has no start date yet, so nothing below can be sent. It starts from the moment you switch it on, and never reaches back before then.') }}
                        @else
                            {{ __('Automatic follow-up applies only to items first seen after :date.', ['date' => $activationPoint->toDayDateTimeString()]) }}
                            @if ($permanentlyIneligible > 0)
                                {{ __('Of the items below, :count were first seen before then and will never be followed up automatically. You can still follow them up yourself.', ['count' => number_format($permanentlyIneligible)]) }}
                            @endif
                        @endif
                    </p>

                    <p class="ss-stat__hint">
                        {{ __('You can still follow up on a basket yourself from the abandoned baskets screen, one at a time, exactly as before.') }}
                        {{ __('A basket you have already followed up by hand is never messaged again automatically.') }}
                    </p>
                </div>
            </div>
        </div>
    </div>

    {{--
        THE AGES. No default and no suggested number: how long before a basket counts as abandoned is
        a marketing judgement, and this project does not invent those. A store that sets nothing
        detects nothing, and that is the shipped state.
    --}}
    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">{{ __('When to start following up') }}</h2>

                    <p class="ss-muted">
                        {{ __('Set how old something has to be before it appears below. Leave a field blank and that kind is not looked for at all.') }}
                    </p>

                    <form method="POST" action="{{ route('recovery-queue.ages') }}" class="row g-2 align-items-end mt-2">
                        @csrf

                        @foreach ($kinds as $kindKey => $kindSpec)
                            <div class="col-sm-4">
                                <label class="ss-field__label" for="age_{{ $kindKey }}">
                                    {{ __($kindSpec['label']) }} ({{ __('hours') }})
                                </label>
                                <input class="form-control ss-num" type="number" min="1" max="8760" step="1"
                                       id="age_{{ $kindKey }}" name="{{ $kindKey }}"
                                       value="{{ $ages[$kindKey] ?? '' }}"
                                       placeholder="{{ __('Not looked for') }}">
                            </div>
                        @endforeach

                        <div class="col-sm-4">
                            <button type="submit" class="ss-btn ss-btn--secondary w-100">{{ __('Save') }}</button>
                        </div>
                    </form>

                    <p class="ss-stat__hint mt-2">
                        {{ __('A basket is only listed if the shopper has not ordered since leaving it, so somebody who came back and bought is never followed up.') }}
                    </p>

                    <p class="ss-stat__hint">
                        {{ __('An order counts as not paid only while your financial record says nothing has arrived. A part-paid order is a different conversation and is not listed here.') }}
                    </p>

                    <p class="ss-stat__hint">
                        {{ __('The check runs on the server. If this list stays empty while you expect entries, the server\'s scheduler may not be running — ask whoever administers it.') }}
                    </p>
                </div>
            </div>
        </div>
    </div>

    {{--
        MKT-007 RELEASE -- THE MERCHANT'S OWN RULES. The whole of "marketing automation" a merchant
        can actually touch: which kinds go out, how often one shopper may be messaged, when the shop
        is quiet, and how many messages a day.

        EVERY FIELD HAS A STARTING VALUE AND NONE OF THEM IS A NUMBER NOBODY CHOSE. They apply only
        once a merchant ticks a box -- with nothing ticked, nothing is read and nothing is sent -- so
        they are the starting position of a form somebody is looking at rather than a default that
        switches a feature on. Each is more conservative than sending with no rule at all.
    --}}
    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">{{ __('Automatic follow-up') }}</h2>

                    <p class="ss-muted">
                        {{ __('Choose what your store follows up on its own, and the limits it must stay inside.') }}
                    </p>

                    <form method="POST" action="{{ route('recovery-queue.automation') }}" class="mt-2">
                        @csrf

                        <fieldset class="mb-3">
                            <legend class="ss-field__label">{{ __('What to follow up automatically') }}</legend>

                            @foreach ($kinds as $kindKey => $kindSpec)
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" value="1"
                                           id="release_{{ $kindKey }}" name="release_{{ $kindKey }}"
                                           @checked($automation->isEnabledFor($kindKey))>
                                    <label class="form-check-label" for="release_{{ $kindKey }}">
                                        {{ __($kindSpec['label']) }}
                                    </label>
                                </div>
                            @endforeach

                            <p class="ss-stat__hint mt-1">
                                {{ __('Leave both unticked to send nothing. A kind you have not set an age for above is never looked for either.') }}
                            </p>
                        </fieldset>

                        <div class="row g-2 align-items-end">
                            <div class="col-sm-3">
                                <label class="ss-field__label" for="min_interval_hours">
                                    {{ __('Wait at least') }} ({{ __('hours') }})
                                </label><span class="ss-label__required" aria-hidden="true">*</span>
                                <input class="form-control ss-num" type="number" min="1"
                                       max="{{ $automationMaxHours }}" step="1"
                                       id="min_interval_hours" aria-describedby="min_interval_hours-help" name="min_interval_hours"
                                       value="{{ $automation->minIntervalHours }}" required>
                                <p class="ss-stat__hint" id="min_interval_hours-help">{ __('Between two messages to the same shopper.') }}</p>
                            </div>

                            <div class="col-sm-3">
                                <label class="ss-field__label" for="daily_cap">{{ __('At most per day') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                <input class="form-control ss-num" type="number" min="1"
                                       max="{{ $automationMaxCap }}" step="1"
                                       id="daily_cap" aria-describedby="daily_cap-help" name="daily_cap"
                                       value="{{ $automation->dailyCap }}" required>
                                <p class="ss-stat__hint" id="daily_cap-help">{ __('Follow-up messages from this store, in total.') }}</p>
                            </div>

                            <div class="col-sm-3">
                                <label class="ss-field__label" for="quiet_from">{{ __('Quiet from') }}</label>
                                <select class="form-select" id="quiet_from" name="quiet_from">
                                    <option value="">{{ __('No quiet hours') }}</option>
                                    @for ($hour = 0; $hour < 24; $hour++)
                                        <option value="{{ $hour }}" @selected($automation->quietFromHour === $hour)>
                                            {{ sprintf('%02d:00', $hour) }}
                                        </option>
                                    @endfor
                                </select>
                            </div>

                            <div class="col-sm-3">
                                <label class="ss-field__label" for="quiet_until">{{ __('Quiet until') }}</label>
                                <select class="form-select" id="quiet_until" name="quiet_until">
                                    <option value="">{{ __('No quiet hours') }}</option>
                                    @for ($hour = 0; $hour < 24; $hour++)
                                        <option value="{{ $hour }}" @selected($automation->quietUntilHour === $hour)>
                                            {{ sprintf('%02d:00', $hour) }}
                                        </option>
                                    @endfor
                                </select>
                            </div>

                            <div class="col-sm-4">
                                <button type="submit" class="ss-btn ss-btn--primary w-100">
                                    {{ __('Save follow-up rules') }}
                                </button>
                            </div>
                        </div>
                    </form>

                    <p class="ss-stat__hint mt-2">
                        {{ __('Switching this on starts from now. Items already waiting below are never messaged, however the rules change later.') }}
                    </p>

                    <p class="ss-stat__hint">
                        {{ __('Every message carries a link to stop receiving them, and a shopper who uses it is excluded from then on.') }}
                    </p>

                    <p class="ss-stat__hint">
                        {{ __('Quiet hours hold messages back; they are not sent in a batch afterwards. The next check after the quiet hours end picks them up one at a time.') }}
                    </p>
                </div>
            </div>
        </div>
    </div>

    <div class="row mb-4">
        <div class="col-12">
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h5 mb-1">
                        {{ __('Waiting for follow-up') }}
                        (<span class="ss-num">{{ number_format($candidates->total()) }}</span>)
                    </h2>

                    @if ($candidates->total() > 0)
                        <div class="table-responsive">
                            <table class="table ss-table">
                                <caption class="ss-visually-hidden">{{ __('Waiting for follow-up') }}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('Kind') }}</th>
                                        <th scope="col">{{ __('Reference') }}</th>
                                        <th scope="col">{{ __('First seen') }}</th>
                                        <th scope="col">{{ __('Status') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($candidates as $candidate)
                                        <tr>
                                            <th scope="row">
                                                {{ __($kinds[$candidate->kind]['label'] ?? $candidate->kind) }}
                                            </th>
                                            <td>
                                                {{-- The subject's type and id, which is what a merchant
                                                     needs to find it. A link would need a per-type route
                                                     and a per-type permission check, and getting that
                                                     wrong is how a list becomes a door. --}}
                                                {{ $candidate->subject_type }}
                                                <span class="ss-num">#{{ $candidate->subject_id }}</span>
                                            </td>
                                            <td>
                                                {{ $candidate->detected_at?->toDayDateTimeString() ?? __('Unknown') }}
                                            </td>
                                            <td>
                                                @if ($candidate->isHeld())
                                                    {{ __('Not sent') }}
                                                    <span class="ss-stat__hint">
                                                        {{--
                                                            MKT-007 RELEASE -- THE REASON, IN WORDS, FOR
                                                            EVERY VALUE THE PIPELINE CAN WRITE. A row
                                                            reading "not sent" with no reason is what
                                                            makes a merchant think the feature is broken,
                                                            and the releaser writes one on every refusing
                                                            branch for exactly this column. The final
                                                            `@else` is the honest catch-all rather than a
                                                            guess at which reason it was.
                                                        --}}
                                                        @if ($candidate->held_reason === \App\Models\MarketingRecoveryCandidate::HELD_CONSENT_OFF)
                                                            {{ __('Consent enforcement is off') }}
                                                        @elseif ($candidate->held_reason === \App\Models\MarketingRecoveryCandidate::HELD_NO_CADENCE)
                                                            {{ __('No approved sending limit') }}
                                                        @elseif ($candidate->held_reason === \App\Support\Marketing\RecoveryRelease::VERDICT_KIND_NOT_ENABLED)
                                                            {{ __('This kind of follow-up is switched off') }}
                                                        @elseif ($candidate->held_reason === \App\Support\Marketing\RecoveryRelease::VERDICT_NO_ACTIVATION_POINT)
                                                            {{ __('Automatic follow-up is not switched on') }}
                                                        @elseif ($candidate->held_reason === \App\Support\Marketing\RecoveryRelease::VERDICT_BEFORE_ACTIVATION)
                                                            {{ __('First seen before automatic follow-up started, so it is never sent') }}
                                                        @elseif ($candidate->held_reason === \App\Support\Marketing\RecoveryRelease::VERDICT_NO_CONSENT)
                                                            {{ __('No current agreement on file for this shopper') }}
                                                        @elseif ($candidate->held_reason === \App\Support\Marketing\RecoveryRelease::VERDICT_NO_ADDRESS
                                                            || $candidate->held_reason === \App\Services\Marketing\RecoveryNudgeReleaser::HELD_NO_ADDRESS)
                                                            {{ __('No e-mail address for this shopper') }}
                                                        @elseif ($candidate->held_reason === \App\Support\Marketing\RecoveryRelease::VERDICT_CHANNEL_NOT_VERIFIABLE)
                                                            {{ __('This channel cannot be checked for agreement') }}
                                                        @elseif ($candidate->held_reason === \App\Services\Marketing\RecoveryNudgeReleaser::HELD_THROTTLED)
                                                            {{ __('This shopper was messaged recently') }}
                                                        @elseif ($candidate->held_reason === \App\Services\Marketing\RecoveryNudgeReleaser::HELD_TRANSPORT_FAILED)
                                                            {{ __('The message could not be sent; it will be tried again') }}
                                                        @elseif ($candidate->held_reason === 'duplicate')
                                                            {{ __('Already followed up for this item') }}
                                                        @else
                                                            {{ __('Sending is not switched on') }}
                                                        @endif
                                                    </span>
                                                @else
                                                    {{ __('Released') }}
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        {{-- `->links()` WITH NO VIEW NAME RENDERS LARAVEL'S TAILWIND PAGINATOR, AND THIS ADMIN HAS NO
                         TAILWIND. Measured 2026-12-01 on /warehouses/stock in dark mode: 1.21:1 and 3.07:1,
                         because Bootstrap shares `bg-white` and `border` with Tailwind so the paginator paints
                         a WHITE background in both themes while its text colour comes from the dark cascade.
                         `layouts.global-pagination` is the paginator five other admin screens already name.
                         `MerchantAdminPaginatorViewTest` is the census. --}}
                    {{ $candidates->links('layouts.global-pagination') }}
                    @else
                        <p>{{ __('Nothing is waiting for follow-up.') }}</p>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
