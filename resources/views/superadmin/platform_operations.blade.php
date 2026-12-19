{{--
    OPS-001 — THE PLATFORM OPERATOR'S DATABASE, QUEUE AND INTEGRATION MEASUREMENTS.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view written in the component
    shape renders perfect chrome, HTTP 200 and an EMPTY content area — measured, in all four
    language/theme combinations. tests/Unit/Ui/SlotLayoutViewsRenderTest fails on that shape
    because the failure is otherwise invisible.

    NOTHING HERE MEASURES, FORMATS, ROUNDS OR JUDGES. Every figure, period, hint, source and
    unavailability sentence comes from `SaasPlatformOperations`. In particular this file must never
    be "improved" with a colour, a badge or a threshold: a red queue-depth figure would be this
    platform stating an operational policy that nobody has set, and OPS-003 — incidents, alerts and
    diagnosis — is where a threshold belongs, with WHAT it is and WHO is notified an owner decision
    that has not been taken. Both halves are pinned: the producer may carry no verdict key, and the
    measurement block below may contain no `text-danger`/`bg-warning`-style judgement.

    NOT TAILWIND. The merchant admin is Blade plus the vendored Bootstrap 5 WorkDo theme plus
    `public/css/store-syria-ds.css`; `@vite` appears in zero views and there is no build, so a
    utility class written here would simply not paint.

    BILINGUAL BY CONSTRUCTION: every string is `__()` and direction comes from the layout's own
    `dir`, which `layouts/app.blade.php` forces to rtl for an `ar` or `he` principal. There is no
    hard-coded direction and no directional margin in this file, so it mirrors with the page.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Platform operations') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Platform operations') }}
    </li>
@endsection

@section('content')
@php
    /*
     * ONE SENTENCE PER FIGURE, assembled in the order a reader needs it: what went wrong (only
     * when something did), what the figure means, and what measured it. The pieces are separate in
     * the producer because the tests assert them separately — a reason must exist for every
     * withheld figure — and are joined here because the stat row has one visible hint slot. The
     * closure is `platform_resources.blade.php`'s, so the two screens read identically.
     */
    $hintOf = function (array $row): string {
        $parts = [];

        if ($row['reason'] !== null) {
            $parts[] = $row['reason'];
        }

        $parts[] = $row['hint'];
        $parts[] = __('Measured with :source.', ['source' => $row['source']]);

        return implode(' ', $parts);
    };
@endphp

<div class="row mb-4">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('What this deployment\'s database, queues and integrations report about themselves, read at the moment this page was built. Nothing here is cached, and nothing here is judged: the figures are stated and no threshold is applied to them.') }}
        </p>

        <p class="ss-muted">
            {{ __('Measured at :time.', ['time' => $measured['context']['measured_at']->toDateTimeString()]) }}
        </p>

        <p class="ss-muted mb-0">
            {{ __('The machine itself — load, memory and disk — is measured on a separate screen.') }}
            <a class="ss-link" href="{{ route('platform.resources') }}">{{ __('Platform resources') }}</a>
        </p>
    </div>
</div>

<div class="ss-operations-measurements">
    @foreach ([
        ['key' => 'database', 'heading' => __('Database'), 'caption' => __('What the database engine reports about itself.')],
        ['key' => 'queue', 'heading' => __('Queues and background work'), 'caption' => __('What is waiting, what a worker is holding, and what failed.')],
        ['key' => 'stores', 'heading' => __('Cache and session stores'), 'caption' => __('Where the cache and signed-in sessions are kept, and how much each holds.')],
        ['key' => 'integrations', 'heading' => __('Integrations'), 'caption' => __('Which integrations are configured and switched on, and the whole of the failure history this product keeps.')],
    ] as $group)
        <div class="row mb-4">
            <div class="col-12">
                <h2 class="h5 mb-3">{{ $group['heading'] }}</h2>

                {{-- `P05-17` -- RESPONSIVE PREMIUM DASHBOARDS. Every figure table on this screen is on the
                     design system's own table vehicle: `.ss-table` for the typography and `.ss-table--stack` so
                     `observeStackedTables()` + `labelTableCells()` turn each row into a labelled card below the
                     breakpoint, instead of a 1,200px grid scrolling sideways inside a 316px wrapper. The wrapper
                     also carries `.ss-table-wrap`, whose `position: relative` is the containing block that
                     `.ss-visually-hidden`'s docblock requires of any new scrolling component holding one (GAP-378;
                     Bootstrap's own `.table-responsive` is deliberately left alone because the 70 vendored
                     modules' action dropdowns rely on escaping it -- there are none on this screen, which is why
                     it is safe here).

                     A LABEL/VALUE TABLE DOES NOT GET `--stack`: `labelTableCells()` reads a cell's label from
                     `thead tr`, and a table whose rows are `<th scope="row">` label + value has no column
                     headings, so stacking it would produce cards of unlabelled values. Pinned in both directions
                     by `tests/Unit/Ui/EveryTableIsOnATableVehicleTest`. --}}
                <div class="table-responsive ss-table-wrap">
                    <table class="table ss-table ss-table--stack">
                        <caption class="ss-visually-hidden">{{ $group['caption'] }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Measurement') }}</th>
                                <th scope="col">{{ __('Figure') }}</th>
                                <th scope="col">{{ __('Period') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($measured[$group['key']] as $row)
                                <tr>
                                    <th scope="row">{{ $row['label'] }}</th>
                                    <td>
                                        @if ($row['value'] === null)
                                            {{ __('Not available') }}
                                        @else
                                            {{ $row['value'] }}
                                        @endif
                                    </td>
                                    <td>{{ $row['period'] }}</td>
                                </tr>
                                <tr>
                                    <td colspan="3" class="ss-stat__hint">{{ $hintOf($row) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endforeach

    {{--
        PAYMENT GATEWAYS, the summary and then the per-gateway table.

        THE SUMMARY COMES FIRST AND CARRIES THE FULL POPULATION, because the table below lists only
        the gateways somebody has actually switched on — all 52 would be rows of zero — and a filter
        with no stated population conceals exactly as much as it clarifies.
    --}}
    <div class="row mb-4">
        <div class="col-12">
            <h2 class="h5 mb-3">{{ __('Payment gateways') }}</h2>

            <div class="table-responsive ss-table-wrap">
                <table class="table ss-table ss-table--stack">
                    <caption class="ss-visually-hidden">
                        {{ __('Payment gateway enablement across every store on the platform. No credential is read or shown; only whether a value is present.') }}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Measurement') }}</th>
                            <th scope="col">{{ __('Figure') }}</th>
                            <th scope="col">{{ __('Period') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($measured['gateways']['rows'] as $row)
                            <tr>
                                <th scope="row">{{ $row['label'] }}</th>
                                <td>
                                    @if ($row['value'] === null)
                                        {{ __('Not available') }}
                                    @else
                                        {{ $row['value'] }}
                                    @endif
                                </td>
                                <td>{{ $row['period'] }}</td>
                            </tr>
                            <tr>
                                <td colspan="3" class="ss-stat__hint">{{ $hintOf($row) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    @if ($measured['gateways']['detail'] !== [])
        <div class="row mb-4">
            <div class="col-12">
                <h3 class="h6 mb-1">{{ __('Gateways switched on somewhere') }}</h3>

                <p class="ss-muted mb-3">
                    {{ __('One row per gateway at least one store has switched on. A gateway nobody has switched on is not listed; the count of all the gateways this product integrates is in the table above.') }}
                </p>

                <div class="table-responsive ss-table-wrap">
                    <table class="table ss-table ss-table--stack">
                        <caption class="ss-visually-hidden">
                            {{ __('Per-gateway enablement. Complete means every field the gateway\'s own registry entry marks required has a value stored for that store.') }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Gateway') }}</th>
                                <th scope="col">{{ __('Stores with it switched on') }}</th>
                                <th scope="col">{{ __('…with every required credential stored') }}</th>
                                <th scope="col">{{ __('…with one missing') }}</th>
                                <th scope="col">{{ __('Required credentials') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($measured['gateways']['detail'] as $gateway)
                                <tr>
                                    <th scope="row">
                                        <code class="ss-code">{{ $gateway['id'] }}</code>
                                        @if ($gateway['retired'])
                                            <span class="ss-field__hint d-block">
                                                {{ __('Withdrawn by the operator: it is overridden where it is read, so nothing is offered to a shopper and these rows survive the withdrawal.') }}
                                            </span>
                                        @endif
                                    </th>
                                    <td>{{ number_format($gateway['enabled_stores']) }}</td>
                                    <td>{{ number_format($gateway['complete_stores']) }}</td>
                                    <td>{{ number_format($gateway['incomplete_stores']) }}</td>
                                    <td>{{ number_format($gateway['required']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif
</div>
<!-- ss-operations-measurements-end -->

{{--
    WHAT THIS SCREEN DOES NOT MEASURE, said on the screen itself rather than only in a document.
    Two of these are decisions nobody has taken and the third needs an outbound connection from a
    web request, which is a decision of its own; an operator who cannot see that stated here would
    reasonably read this page as the whole of platform monitoring.
--}}
<div class="row">
    <div class="col-12">
        {{--
            J42 / OPS-003 -- THE FIVE OPERATIONAL CONTROLS, AND WHICH OF THEM NOBODY HAS ANSWERED.

            The owner ruled that thresholds, recipients, response targets, merchant visibility and
            retention are to be configurable, and declined to invent a value for any of them. This
            card is where an operator learns that -- what the five questions are, which have been
            answered, and what the unanswered ones mean for this platform today.

            EVERY LINE IS A MEASUREMENT AND NOT A MODE. The controller passes the reader's answers;
            nothing here re-derives one, because a second spelling of "is this configured" is how a
            screen and a policy come to disagree.

            IT NEVER SAYS SOMETHING IS SENT. Configuring a recipient is not a transport and there is
            none; `deliveryIsWired` is the reader's own answer and it is false.
        --}}
        <div class="ss-card mb-4">
            <div class="ss-card__body">
                <h2 class="h5 mb-1">{{ __('Operational controls') }}</h2>

                <p class="ss-muted">
                    {{ __('Five decisions about how this platform watches itself. Each can be configured; none has been, so each line below says what that means today.') }}
                </p>

                <div class="table-responsive ss-table-wrap">
                    <table class="table ss-table mb-0 ss-table--stack">
                        <caption class="ss-visually-hidden">{{ __('Operational controls') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Control') }}</th>
                                <th scope="col">{{ __('What it is today') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <th scope="row">{{ __('When a figure becomes an incident') }}</th>
                                <td>
                                    @if ($thresholds === [])
                                        {{ __('Not set. Nothing is judged against a value, because no value has been approved.') }}
                                    @else
                                        @foreach ($thresholds as $figure => $value)
                                            <span class="ss-num">{{ $figure }}: {{ $value }}</span>@if (! $loop->last), @endif
                                        @endforeach
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">{{ __('Who is told, and how') }}</th>
                                <td>
                                    @if ($recipients === [])
                                        {{ __('Nobody. No recipient and no channel are approved, and nothing is built to deliver to one.') }}
                                    @else
                                        {{ implode(', ', $recipients) }}
                                        @if ($deliveryChannel !== null)
                                            ({{ $deliveryChannel }})
                                        @endif
                                        <span class="ss-stat__hint">
                                            @if (! $deliveryIsWired)
                                                {{ __('Nothing is delivered to them: no sender is built, so a crossing is visible here and nobody is told.') }}
                                            @endif
                                        </span>
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">{{ __('What a severity commits the platform to') }}</th>
                                <td>
                                    @if ($responseTargets === [])
                                        {{ __('Nothing. No severity carries a response commitment.') }}
                                    @else
                                        @foreach ($responseTargets as $severity => $minutes)
                                            {{ $severity }}: <span class="ss-num">{{ $minutes }}</span> {{ __('minutes') }}@if (! $loop->last), @endif
                                        @endforeach
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">{{ __('What a merchant sees of a platform incident') }}</th>
                                <td>
                                    @if (! $merchantsMaySee)
                                        {{ __('Nothing. A platform incident is visible to the operator only.') }}
                                    @else
                                        {{ $merchantVisibility }}
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">{{ __('How long an incident and its trail are kept') }}</th>
                                <td>
                                    @if (collect($retention)->filter(fn ($days) => $days !== null)->isEmpty())
                                        {{ __('For ever. Nothing removes an incident or its trail, which is why this is stated rather than left to be discovered.') }}
                                    @else
                                        @foreach ($retention as $subject => $days)
                                            {{ $subject }}:
                                            @if ($days === null)
                                                {{ __('for ever') }}
                                            @else
                                                <span class="ss-num">{{ $days }}</span> {{ __('days') }}
                                            @endif
                                            @if (! $loop->last), @endif
                                        @endforeach
                                        <span class="ss-stat__hint">
                                            {{ __('A period here removes nothing on its own: no sweep acts on it, because deleting an operational history cannot be undone.') }}
                                        </span>
                                    @endif
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <p class="ss-stat__hint">
            {{-- READ FROM `PlatformIncidentPolicy` AND NOT WRITTEN OUT HERE. The sentence is
                 printed on three screens, and this file held its own copy of it until that was
                 noticed -- two copies of one statement about what the platform does not do is
                 exactly how one of them comes to be out of date after alerting is built. The
                 policy class is also where the five decisions behind it are named, so an engineer
                 following the sentence lands on the questions. --}}
            {{ \App\Support\Operations\PlatformIncidentPolicy::noAlertingNotice() }}
        </p>

        <p class="ss-stat__hint">
            {{ __('No integration is contacted to produce this page. Whether a payment gateway, mail host or SMS provider can be reached right now would need an outbound request from this screen, which is a separate decision; what is shown is what this deployment has configured and switched on.') }}
        </p>

        {{-- UPDATED WITH `GAP-368` AND NOT LEFT ALONE. This paragraph used to say that a payment
             gateway "leaves nothing durable behind in this product", which stopped being true the
             moment the payment-start funnel began recording a row. `SaasPlatformOperations`' own
             header gives the rule: a stated gap that has been filled and still says it is a gap is
             worse than no sentence, because an operator reads it and stops looking. What the
             paragraph must keep saying is the part that is STILL true -- the figures are a floor,
             not a complete list -- and it now names which failures are missing instead of claiming
             all of them are. --}}
        <p class="ss-stat__hint mb-0">
            {{ __('Two kinds of failure are recorded: queued background work, and a payment that could not be started at the provider. Everything else still leaves nothing durable behind — mail and SMS record no failure of their own, a provider that fails after the payment started is not here, and two gateways answer a currency failure with their own sentence instead. So the failure figures here are not a complete list of integration failures and must not be read as one.') }}
        </p>
    </div>
</div>
@endsection
