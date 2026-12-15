{{-- SAAS-001 / SAAS-002 — THE MERCHANT'S OWN SUBSCRIPTION AND BILLING SCREEN.

     WHAT A MERCHANT COULD SEE ABOUT THEIR OWN SUBSCRIPTION BEFORE THIS SCREEN: the plan catalogue
     (`plan.index`), a name and a date on the dashboard, and one bank-transfer payment's modal
     behind `PlatformOperatorOnly`. No surface answered "what am I on, until when, what am I using
     of it, and what have I paid" — see `SubscriptionController`'s docblock for the measurement.

     NOTHING HERE COMPUTES A SUBSCRIPTION FACT. The state is `SubscriptionLifecycle::stateFor()`,
     the quotas are `PlanEntitlements::rows()`, the grace length is `graceDays()`, and each
     invoice's period came from `PaidPeriod` at issue. `GAP-353` records six surfaces each doing
     their own expiry arithmetic and three of them cutting a merchant off on a day they had paid
     for; a seventh spelling on the billing screen is the one thing this file must not contain.

     A LIMIT OF NULL IS RENDERED AS "not recorded" AND NEVER AS ZERO. `<x-ss.stat>`'s docblock
     states the rule — "`value` of null means the system cannot produce this figure, which must not
     look like a zero" — and it matters most here: `plans.max_users` is a string column, so an
     imported plan can hold a value that is not a number, and showing it as `0 of 0` would tell a
     merchant their plan includes nothing.

     THE PROGRESS BAR IS NEVER THE ONLY CARRIER. `<x-ss.progress>` prints its own percentage and
     every row restates "x of y" in text, because colour and a bar length alone fail WCAG 1.4.1 —
     and an unlimited quota gets no bar at all rather than a full one, which would read as
     exhausted.

     `@extends('layouts.app')`, not the `<x-app-layout>` slot shape: the WorkDo layouts contain
     zero `$slot` references, so the slot shape renders empty chrome at HTTP 200
     (`tests/Unit/Ui/SlotLayoutViewsRenderTest`).

     EVERY STRING GOES THROUGH `__()` and has a key in BOTH `resources/lang/en.json` and
     `resources/lang/ar.json`; `SubscriptionScreenLanguageKeyTest` asserts both files in both
     directions, because a missing Arabic key renders the English source silently. --}}
@extends('layouts.app')

@section('page-title', __('Subscription'))

{{-- THE LAYOUT'S HEADER, NOT `<x-ss.page-header>`, AND THE REASON IS MEASURED RATHER THAN
     STYLISTIC. A view that sets `@section('page-title')` AND renders the component prints the
     title TWICE — two h1 elements, which `MerchantPageHeadingOutlineTest` forbids repo-wide and
     caught here. The section cannot simply be dropped instead: the layout feeds
     `@yield('page-title')` into `<title>`. So the subtitle and the action move onto the layout's
     own header, which renders the same `.ss-page-header__subtitle` class and an action area. --}}
@section('page-subtitle', __('Your plan, what you are using of it, and what you have paid.'))

@section('action-button')
    <a class="btn btn-primary" href="{{ route('plan.index') }}">{{ __('Change plan') }}</a>
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Subscription') }}</li>
@endsection

@php
    use App\Support\Saas\PlanEntitlements;
    use App\Support\Saas\SubscriptionLifecycle;
    use App\Support\Saas\SubscriptionStateText;

    /* THE STATE VOCABULARY IS `SubscriptionLifecycle`'s OWN, put into words by
       `SubscriptionStateText` and by nothing else. IT LIVED IN THIS FILE AS TWO `match`
       EXPRESSIONS UNTIL 2026-12-06, when the operator's Store 360 needed the same words: two
       glossaries for one set of constants is how a merchant reads "in the grace period" while the
       operator looking at the same row reads something else. */
    $stateTone = SubscriptionStateText::tone($state);
    $stateLabel = SubscriptionStateText::label($state);

    /* WHICH OF THE TWO SUPPLIED DATES GOVERNS. A merchant inside a trial holds two end dates:
       `trial_expire_date`, written from the plan's `trial_days`, and `plan_expire_date`, written by
       `assignPlan()` from the plan's `duration`. The trial's is the one that governs -- four
       first-party sites, `SetLocate::handle()` among them, call `assignPlan(1)` once it has passed
       -- so a fourteen-day trial of a Year plan was reading "Paid up to 2027-12-13, 365 days left"
       on a year the merchant does not have.

       THIS CHOOSES BETWEEN TWO VALUES AND COMPUTES NEITHER. Both arrive from the controller through
       `SubscriptionLifecycle`, which is this screen's standing rule: `GAP-353` records six surfaces
       each doing their own expiry arithmetic, three of them cutting a merchant off on a day they had
       paid for. */
    $onTrial = $state === SubscriptionLifecycle::TRIALLING && $trialExpiry !== null;
    $activeUntil = $onTrial ? $trialExpiry->format('Y-m-d') : $effectiveAt;
@endphp

@section('content')

    @if ($isOperator)
        {{-- THE OPERATOR IS TOLD WHOSE SUBSCRIPTION THEY ARE LOOKING AT, which is their OWN row.
             `creatorId()` answers `$this->id` for a `super admin`, so this screen can never show a
             merchant's subscription to an operator — and an operator who assumed otherwise would
             read their own empty state as a merchant's. Both write doors refuse them outright. --}}
        <x-ss.attention :title="__('This is your own account, not a merchant\'s')" severity="warning" class="mb-3">
            <x-ss.attention-item :count="1"
                :text="__('A merchant\'s subscription is read from their own account. Open the store in Store 360.')" />
        </x-ss.attention>
    @endif

    <div class="row">
        {{-- ------------------------------------------------------------------ the plan itself --}}
        <div class="col-xl-5">
            <x-ss.card :title="__('Your plan')">
                @if ($plan === null)
                    <x-ss.empty icon="inbox" :title="__('No subscription')"
                        :body="__('This account holds no plan, so nothing new can be created. Choose a plan to continue.')" />
                    <a class="btn btn-primary mt-3" href="{{ route('plan.index') }}">{{ __('Choose a plan') }}</a>
                @else
                    <dl class="ss-deflist mb-0">
                        <dt class="ss-deflist__key">{{ __('Plan') }}</dt>
                        <dd class="ss-deflist__val">{{ $plan->name }}</dd>

                        <dt class="ss-deflist__key">{{ __('Status') }}</dt>
                        <dd class="ss-deflist__val">
                            <x-ss.status-badge :tone="$stateTone" :label="$stateLabel" />
                        </dd>

                        <dt class="ss-deflist__key">{{ __('Term') }}</dt>
                        <dd class="ss-deflist__val">
                            @switch($plan->duration)
                                @case('Month') {{ __('One month') }} @break
                                @case('Year') {{ __('One year') }} @break
                                @case('Unlimited') {{ __('No fixed term') }} @break
                                @default {{ $plan->duration }}
                            @endswitch
                        </dd>

                        @if ($onTrial)
                            {{-- "PAID UP TO" IS FALSE ON A TRIAL IN BOTH HALVES: nothing has been
                                 paid, and the date it named was the plan period's rather than the
                                 trial's. The consequence is spelled out because it cannot be
                                 inferred from a date -- the account is moved to the free plan, not
                                 merely left unpaid, and nothing is deleted. --}}
                            <dt class="ss-deflist__key">{{ __('Trial ends') }}</dt>
                            <dd class="ss-deflist__val">
                                <span class="ss-num">{{ $trialExpiry->format('Y-m-d') }}</span>
                                @if ($trialDaysRemaining !== null)
                                    <span class="ss-page-header__subtitle d-block">
                                        {{ trans_choice('{0}today is the last day of the trial|{1}:count day of the trial left, today included|[2,*]:count days of the trial left, today included', $trialDaysRemaining, ['count' => $trialDaysRemaining]) }}
                                    </span>
                                @endif
                                <span class="ss-page-header__subtitle d-block">
                                    {{ __('On that day this account moves to the free plan. Nothing is deleted, and you can choose a paid plan before or after it.') }}
                                </span>
                            </dd>
                        @else
                            <dt class="ss-deflist__key">{{ __('Paid up to') }}</dt>
                            <dd class="ss-deflist__val">
                                @if ($expiry === null)
                                    {{ __('No end date') }}
                                @else
                                    <span class="ss-num">{{ $expiry->format('Y-m-d') }}</span>
                                    @if ($daysRemaining !== null)
                                        <span class="ss-page-header__subtitle d-block">
                                            {{ trans_choice('{0}today is the last day|{1}:count day left, today included|[2,*]:count days left, today included', $daysRemaining, ['count' => $daysRemaining]) }}
                                        </span>
                                    @endif
                                @endif
                            </dd>
                        @endif

                        @if ($graceDays !== null)
                            <dt class="ss-deflist__key">{{ __('Grace period') }}</dt>
                            <dd class="ss-deflist__val">
                                {{ trans_choice('{1}:count day after the end date|[2,*]:count days after the end date', $graceDays, ['count' => $graceDays]) }}
                                <span class="ss-page-header__subtitle d-block">
                                    {{ __('Your shop keeps selling during it. After it, new selling stops and nothing is deleted.') }}
                                </span>
                            </dd>
                        @endif
                    </dl>
                @endif

                <x-slot:footer>
                    {{--
                        MEASURED 2026-12-06, AND THIS ONE FAILS IN **LIGHT** MODE TOO, which is why it
                        is worse than the operator-side instance of the same utility:

                            light  4.08:1  rgb(108,117,125) on rgb(238,239,241)   (the card footer)
                            dark   3.36:1  rgb(108,117,125) on rgb(31,35,42)

                        both labels, both languages, 8 of 8 below the 4.5 floor. These are the two
                        controls a merchant uses to act on their own billing.

                        IT WAS INVISIBLE FOR A REASON WORTH KEEPING: this screen needs `Manage Plan`,
                        the dev fixture merchant did not have it, and `SubscriptionController::gate()`
                        answers a REDIRECT -- so anything pointed at `/subscription` silently measured
                        `/dashboard` and reported it clean. The probe that found this printed the final
                        URL, which is the only reason the substitution was noticed.

                        `.ss-btn--secondary` takes `var(--ss-fg)`: measured 16.88:1 light and 11.81:1
                        dark on this same chrome. `btn` and `btn-sm` are kept; only the pure colour
                        utility is replaced.
                    --}}
                    <a class="btn btn-sm ss-btn ss-btn--secondary ss-btn--sm" href="{{ route('plan.index') }}">{{ __('Change plan') }}</a>
                    <a class="btn btn-sm ss-btn ss-btn--secondary ss-btn--sm" href="{{ route('plan-request.index') }}">{{ __('Ask for a custom plan') }}</a>
                </x-slot:footer>
            </x-ss.card>

            {{-- ------------------------------------------------------- features the plan includes --}}
            <x-ss.card :title="__('Features your plan includes')"
                :note="__('A feature your plan does not include is not available on your account.')"
                class="mt-3">
                @if ($features === [])
                    <x-ss.empty icon="inbox" :title="__('No extra features')"
                        :body="__('This plan includes no optional features. The core shop, products, orders and customers are always available.')" />
                @else
                    <ul class="list-unstyled mb-0 d-flex flex-wrap gap-2">
                        @foreach ($features as $feature)
                            <li><x-ss.chip :label="$feature" /></li>
                        @endforeach
                    </ul>
                @endif
            </x-ss.card>
        </div>

        {{-- -------------------------------------------------------------------- usage vs limits --}}
        <div class="col-xl-7">
            <x-ss.card :title="__('What you are using')"
                :note="__('These are the same counts the platform checks when you add something.')">
                <div class="ss-table-wrap">
                    <table class="table ss-table ss-table--stack mb-0">
                        <caption class="visually-hidden">
                            {{ __('Each of your plan limits, what you are using of it, and whether it is full') }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Limit') }}</th>
                                <th scope="col">{{ __('Using') }}</th>
                                <th scope="col">{{ __('Included') }}</th>
                                <th scope="col">{{ __('State') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($quotaRows as $row)
                                @php
                                    $usedText = $row['used'] === null
                                        ? __('Not available')
                                        : rtrim(rtrim(number_format($row['used'], 2, '.', ''), '0'), '.');
                                    $limitText = $row['unlimited']
                                        ? __('Unlimited')
                                        : ($row['limit'] === null
                                            ? __('Not recorded')
                                            : rtrim(rtrim(number_format($row['limit'], 2, '.', ''), '0'), '.'));
                                @endphp
                                <tr>
                                    <th scope="row" data-label="{{ __('Limit') }}">
                                        {{ $row['label'] }}
                                        @if ($row['unit'])
                                            <span class="ss-page-header__subtitle d-block">{{ $row['unit'] }}</span>
                                        @endif
                                        @if (! empty($row['basis']))
                                            {{-- D-30. The basis is stated beside the number it
                                                 qualifies, because a merchant who reads "50" and
                                                 then meets the door in their second storefront has
                                                 been told nothing. Null for every quota with only
                                                 one possible basis; see PlanEntitlements::rows(). --}}
                                            <span class="ss-page-header__subtitle d-block">{{ $row['basis'] }}</span>
                                        @endif
                                    </th>
                                    <td data-label="{{ __('Using') }}"><span class="ss-num">{{ $usedText }}</span></td>
                                    <td data-label="{{ __('Included') }}"><span class="ss-num">{{ $limitText }}</span></td>
                                    <td data-label="{{ __('State') }}">
                                        @if ($row['limit'] === null)
                                            <x-ss.status-badge tone="neutral" :label="__('Not recorded')" />
                                        @elseif ($row['unlimited'])
                                            {{-- NO BAR FOR AN UNLIMITED QUOTA: a full bar would read as exhausted. --}}
                                            <x-ss.status-badge tone="success" :label="__('Unlimited')" />
                                        @elseif ($row['exhausted'])
                                            <x-ss.status-badge tone="danger" :label="__('Full')" />
                                        @else
                                            <x-ss.status-badge tone="success" :label="__('Room left')" />
                                        @endif

                                        @if (! $row['unlimited'] && $row['limit'] !== null && $row['limit'] > 0 && $row['used'] !== null)
                                            <x-ss.progress :value="$row['used']" :max="$row['limit']"
                                                :tone="$row['exhausted'] ? 'danger' : null"
                                                :label="$row['label'] . ': ' . $usedText . ' / ' . $limitText" />
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <p class="ss-page-header__subtitle mt-3 mb-0">
                    {{ __('Reaching a limit refuses the next one you add. Nothing already there is removed or hidden.') }}
                    {{-- A PLAIN LINK AND NOT `<x-ss.contextual-help-link>`: that component renders
                         an `<li class="dash-h-item">` for the header bar, so nesting it in a
                         paragraph would put a list item where no list is. Same destination, same
                         surface key. --}}
                    <a href="{{ route('merchant.help', ['surface' => 'subscription']) }}">{{ __('Read more about your subscription') }}</a>
                </p>
            </x-ss.card>

            {{-- --------------------------------------------------------------------- stopping --}}
            <x-ss.card :title="__('Stopping your subscription')" class="mt-3">
                @if ($cancellation !== null)
                    <x-ss.attention :title="__('This subscription is marked not to renew')" severity="warning">
                        <x-ss.attention-item :count="1"
                            :text="$cancellation['effective_at']
                                ? __('It stays active until :date. Nothing is deleted on that day.', ['date' => $cancellation['effective_at']])
                                : __('Your plan has no end date, so nothing changes until you choose a different plan.')" />
                    </x-ss.attention>

                    <form method="POST" action="{{ route('subscription.resume') }}" class="mt-3">
                        @csrf
                        <button type="submit" class="btn btn-primary">{{ __('Keep my subscription') }}</button>
                    </form>
                @else
                    <p class="mb-2">
                        {{ __('There is no automatic charge on this platform, so stopping is a statement that you will not renew.') }}
                    </p>
                    <p class="mb-3">
                        {{-- THE SAME DATE, AND THE SECOND PLACE THE SCREEN NAMED THE WRONG ONE. A
                             merchant inside a trial read "would stay active until" the plan
                             period's end here while the trial row above said the trial ends first,
                             so the screen contradicted itself. `SubscriptionCancellations::
                             effectiveAt()` is deliberately NOT changed: its value is PERSISTED on a
                             cancellation record, and what a stored `effective_at` means for a
                             trialling merchant is the owner's to settle, not a rendering choice. --}}
                        @if ($activeUntil === null)
                            {{ __('Your plan has no end date, so nothing would change until you choose a different plan.') }}
                        @else
                            {{ __('Your subscription would stay active until :date and nothing would be deleted.', ['date' => $activeUntil]) }}
                        @endif
                    </p>

                    {{-- WHAT CHANGES IS STATED IN THE FREE PLAN'S OWN FIGURES, not in prose, and
                         when there is no free plan row the screen says it cannot tell rather than
                         inventing an allowance. --}}
                    @if ($fallbackEntitlements !== null)
                        <p class="ss-page-header__subtitle mb-2">
                            {{ __('After that your account moves to :plan. Anything beyond its limits is switched off, not deleted:', ['plan' => $fallbackPlan->name]) }}
                        </p>
                        <ul class="mb-3">
                            @foreach ($fallbackEntitlements as $quota => $limit)
                                <li>
                                    {{ PlanEntitlements::label($quota) }}:
                                    <span class="ss-num">{{ $limit === null ? __('Not recorded') : ($limit == -1 ? __('Unlimited') : rtrim(rtrim(number_format($limit, 2, '.', ''), '0'), '.')) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="ss-page-header__subtitle mb-3">
                            {{ __('We cannot show what changes afterwards, because this platform records no free plan.') }}
                        </p>
                    @endif

                    <form method="POST" action="{{ route('subscription.cancel') }}">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label" for="ss-cancel-reason">{{ __('Why are you stopping? (optional)') }}</label>
                            <input class="form-control" id="ss-cancel-reason" name="reason" type="text" maxlength="500">
                        </div>
                        <button type="submit" class="btn btn-outline-danger">{{ __('Do not renew') }}</button>
                    </form>
                @endif
            </x-ss.card>
        </div>
    </div>

    {{-- --------------------------------------------------------------------------- invoices --}}
    <div class="row mt-3">
        <div class="col-12">
            <x-ss.card :title="__('Invoices')"
                :note="__('One invoice for each plan payment the platform has settled.')">
                @if ($invoices === [])
                    <x-ss.empty icon="inbox" :title="__('No invoices yet')"
                        :body="__('An invoice appears here for each plan payment once the platform has settled it. A bank transfer awaiting approval does not have one yet.')" />
                @else
                    <div class="ss-table-wrap">
                        <table class="table ss-table ss-table--stack mb-0">
                            <caption class="visually-hidden">
                                {{ __('Your plan invoices, with the plan, the period paid for and the total') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Invoice') }}</th>
                                    <th scope="col">{{ __('Issued') }}</th>
                                    <th scope="col">{{ __('Plan') }}</th>
                                    <th scope="col">{{ __('Period paid for') }}</th>
                                    <th scope="col">{{ __('Total') }}</th>
                                    <th scope="col">{{ __('Action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($invoices as $invoice)
                                    <tr>
                                        <th scope="row" data-label="{{ __('Invoice') }}">
                                            <span class="ss-num">{{ $invoice['number'] }}</span>
                                        </th>
                                        <td data-label="{{ __('Issued') }}">
                                            <span class="ss-num">{{ \Illuminate\Support\Str::before((string) $invoice['issued_at'], ' ') }}</span>
                                        </td>
                                        <td data-label="{{ __('Plan') }}">{{ $invoice['plan_name'] }}</td>
                                        <td data-label="{{ __('Period paid for') }}">
                                            @if ($invoice['period_start'] && $invoice['period_end'])
                                                <span class="ss-num">{{ $invoice['period_start'] }} — {{ $invoice['period_end'] }}</span>
                                            @elseif ($invoice['period_start'])
                                                <span class="ss-num">{{ $invoice['period_start'] }}</span>
                                                <span class="ss-page-header__subtitle d-block">{{ __('No fixed term') }}</span>
                                            @else
                                                {{ __('Not available') }}
                                            @endif
                                        </td>
                                        <td data-label="{{ __('Total') }}">
                                            {{-- THE CURRENCY IS PRINTED BESIDE EVERY FIGURE AND NO TWO
                                                 ARE ADDED. `SAAS-007` records the platform revenue
                                                 screen's rule: receipts are never summed across
                                                 currencies, because the schema records no rate per
                                                 payment date. A total column with no code would be
                                                 that defect on a merchant's own screen. --}}
                                            <span class="ss-num">{{ number_format((float) $invoice['net_amount'], 2) }}</span>
                                            <span>{{ $invoice['currency_code'] }}</span>
                                        </td>
                                        <td data-label="{{ __('Action') }}">
                                            <a href="{{ route('subscription.invoice', ['number' => $invoice['number']]) }}">
                                                {{ __('Open invoice') }}
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ss.card>
        </div>
    </div>
@endsection
