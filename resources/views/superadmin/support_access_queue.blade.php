{{--
    SUPPORT-004 / SUPPORT-005 / P06-03 — THE OPERATOR'S SUPPORT-ACCESS QUEUE.

    The half both requirement rows name and both put on Phase 06 rather than on the owner: the
    operator-facing request and approval UI. The mechanism has been complete and unreachable since
    2026-11-26, and the merchant's own consent screen has had a deliberate hole in it for want of
    this one.

    ENFORCEMENT IS NEITHER READ NOR IMPLIED. J30 (2026-11-30) is "measure first, then enforce". A
    grant created here authorises nothing until the merchant consents or two other operators
    approve, and that is true in both configuration modes. A census over this file's
    comment-stripped source asserts it, which is why the switch is not named anywhere above.

    `@extends` + `@section`, NEVER the component-slot shape. `layouts/app.blade.php` is the vendored
    WorkDo layout and holds zero slot references, so a view in that shape renders perfect chrome,
    HTTP 200 and an EMPTY content area -- measured in all four language/theme combinations.
    `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on it because the failure is otherwise invisible.

    NOT TAILWIND on this side. The merchant and operator admin is Blade plus the vendored Bootstrap
    5 theme plus `public/css/store-syria-ds.css`; there is no build, so a utility class written here
    would simply not paint.

    THE BUTTONS ARE `ss-btn`, NOT THE HOST THEME'S `btn btn-primary`, and that is a measured
    correction inherited from the merchant consent screen rather than a preference: the real
    contrast harness read the host primary control at 2.58:1 against a 4.5 floor in BOTH dark
    combinations, because the design system carries host overrides for info/warning/success/danger/
    secondary and none for primary in dark. `ss-btn--primary` takes the brand tokens the design
    system's own ratchets check in both themes.

    EVERY CONTROL IS DRAWN FROM THE PREDICATE THE DOOR CHECKS -- `SupportAccessQueue::isApprovableBy()`
    and `::isRevocableBy()`, the same calls the handlers make. A view that decided for itself would
    offer a button that errors or withhold one the operator may use, and neither failure is visible
    in the source of either half.

    NO FLASH BLOCK, AND THAT IS NOT AN OMISSION: the layout already renders session success and
    error as toasts, so an inline alert here would show the operator the same sentence twice. The
    toast's own contrast is ratcheted by `tests/Unit/Ui/ToastContrastTest`.

    THE DATA HANDLES are what the door tests key on. A status code photographs the dashboard when a
    module gate redirects, so the assertions name something that is only on THIS page:
    `data-ss-support-access-queue` for the screen and one per grant and per control.

    -----------------------------------------------------------------------------------------------
     P06-06 — RECOMPOSED AS A REGISTER, 2026-12-18, AND NOTHING IS DELETED
    -----------------------------------------------------------------------------------------------

    THIS SCREEN WAS A VERTICAL STACK OF EQUAL-WEIGHT FULL-WIDTH BLOCKS led by its two longest
    paragraphs. `tests/Unit/Ui/OperatorRegisterCompositionTest` now holds it to the same register
    composition as the other operator surfaces: the design-system layer first and the premium
    operator layer second (order decides at equal specificity), a page subtitle, a ruled stats band
    whose tiles each carry an explicit period (`<x-ss.stat>` requires one, and a count with no period
    is the commonest way a screen misleads), a wide work column beside a hairline-ruled margin rail,
    and section captions that sit OUTSIDE the surfaces they introduce. The teaching copy that used to
    be the first and widest thing here is DEMOTED to the rail, not removed -- on an expert surface
    the record outranks the explanation of the record, and deleting the copy is a different change a
    diff cannot tell apart from moving it.

    THE FIGURES IN THE BAND ARE COUNTS OF THE ROWS THE CONTROLLER ALREADY HANDED THIS VIEW --
    `$awaiting`, `$live`, `$ended` -- not measurements and not judged: three counts of grants in the
    three states the queue already groups them into. Nothing here reads a database, rounds or applies
    a threshold.

    THE ONE HAND-WRITTEN `.ss-card` IS GONE. The "ask for access" form was a bare
    `<div class="ss-card">`, which carries no padding of its own (the padding lives on
    `.ss-card__body`, which `<x-ss.card>` supplies and a hand-written div does not), so its heading
    read across its own top border. It is now `<x-ss.card>`; the per-grant cards were already the
    component.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Support access') }}
@endsection

@section('page-subtitle')
    {{ __('Every request to reach a merchant\'s data, and where each one has got to. Asking is not being granted: a request waits for the merchant or for other operators.') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Support access') }}
    </li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')
    @include('layouts.includes.store-syria-premium-operator')

@php
    $scopeLabels = [
        \App\Support\SupportAccess\SupportAccessScope::ORDERS => __('Orders'),
        \App\Support\SupportAccess\SupportAccessScope::CATALOGUE => __('Products'),
        \App\Support\SupportAccess\SupportAccessScope::CUSTOMERS => __('Customers'),
        \App\Support\SupportAccess\SupportAccessScope::SETTINGS => __('Settings'),
        \App\Support\SupportAccess\SupportAccessScope::FULL => __('Everything, including signing in as the merchant'),
    ];

    $kindLabels = [
        \App\Support\SupportAccess\AccessKind::SUPPORT => __('Support request'),
        \App\Support\SupportAccess\AccessKind::EMERGENCY => __('Emergency access'),
    ];

    /* Counts of the rows the controller already handed this view. No query, no rounding, no
       threshold: $awaiting, $live and $ended are the three groups the queue is already split into. */
    $awaitingCount = $awaiting->count();
    $liveCount = $live->count();
    $endedCount = $ended->count();
@endphp

<div class="ss-scope ss-op" data-ss-support-access-queue>

    {{-- THE RULED HEAD. Three counts, no box, the state of the queue before anything is read. --}}
    <x-ss.stats class="ss-op-band" :label="__('Where requests have got to')">
        <x-ss.stat :label="__('Waiting for an answer')" :value="$awaitingCount" :period="__('right now')"
                   :hint="__('Requests that nobody has agreed to or refused yet — waiting for the merchant, or for other operators to approve.')" />
        <x-ss.stat :label="__('Open now')" :value="$liveCount" :period="__('right now')"
                   :hint="__('Grants through which a merchant\'s data can be reached at this moment.')" />
        <x-ss.stat :label="__('Finished')" :value="$endedCount" :period="__('in the history kept')"
                   :hint="__('Requests that have been answered, run out or been ended. Nothing can be reached through them.')" />
    </x-ss.stats>

    <div class="ss-op__split">
        <div class="ss-op__main">

            {{-- ASK FOR ACCESS. The store is named here, which is the operator saying which store they
                 are asking about rather than a tenant predicate built from request input: the writer
                 derives the merchant from the store's own owner and never from a parameter, so naming
                 another store gains nothing but a request that store's merchant must answer. --}}
            <section class="ss-op-section" aria-labelledby="ss-op-support-access-ask">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-support-access-ask">{{ __('Ask for access to a store') }}</h2>
                </div>

                <x-ss.card>
                    <p class="ss-muted">
                        {{ __('This records a request. It allows nothing by itself.') }}
                    </p>

                    {{-- The field ids are prefixed to stay unique on a page that also lists grants, so
                         the summary needs the mapping or its links would point at nothing. The
                         component's own note says the id-matches-bag-key convention is what `$fieldIds`
                         exists to override. --}}
                    <x-ss.error-summary :errors="$errors" :fieldIds="[
                        'store_id' => 'support_access_store',
                        'kind' => 'support_access_kind',
                        'scope' => 'support_access_scope',
                        'duration_minutes' => 'support_access_duration',
                        'reason' => 'support_access_reason',
                    ]" />

                    <form method="POST" action="{{ route('platform.support_access.store') }}" class="row g-3 mt-2">
                        @csrf

                        <div class="col-md-3">
                            <label class="ss-field__label" for="support_access_store">{{ __('Store') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input class="form-control" type="number" min="1" step="1"
                                   id="support_access_store" name="store_id" required
                                   value="{{ old('store_id') }}"
                                   placeholder="{{ __('Store number') }}">
                            <span class="ss-field__hint d-block">
                                {{ __('The store\'s own number, as Store 360 shows it.') }}
                            </span>
                        </div>

                        <div class="col-md-3">
                            <label class="ss-field__label" for="support_access_kind">{{ __('Kind') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <select class="form-control" id="support_access_kind" name="kind" required>
                                @foreach ($kinds as $kind)
                                    <option value="{{ $kind }}" @selected(old('kind') === $kind)>
                                        {{ $kindLabels[$kind] ?? $kind }}
                                    </option>
                                @endforeach
                            </select>
                            <span class="ss-field__hint d-block">
                                {{ __('A support request asks the merchant. Emergency access asks other operators instead, and is for when something cannot wait.') }}
                            </span>
                        </div>

                        <div class="col-md-3">
                            <label class="ss-field__label" for="support_access_scope">{{ __('What it covers') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <select class="form-control" id="support_access_scope" name="scope" required>
                                @foreach ($scopes as $scope)
                                    <option value="{{ $scope }}" @selected(old('scope') === $scope)>
                                        {{ $scopeLabels[$scope] ?? $scope }}
                                    </option>
                                @endforeach
                            </select>
                            <span class="ss-field__hint d-block">
                                {{ __('Only the widest covers signing in as the merchant. Ask for the narrowest that answers the question.') }}
                            </span>
                        </div>

                        <div class="col-md-3">
                            <label class="ss-field__label" for="support_access_duration">{{ __('For how long, in minutes') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input class="form-control" type="number" min="1" step="1"
                                   id="support_access_duration" name="duration_minutes" required
                                   value="{{ old('duration_minutes') }}">
                            <span class="ss-field__hint d-block">
                                {{ __('At most :support minutes for a support request and :emergency for emergency access.', ['support' => $supportCeiling, 'emergency' => $emergencyCeiling]) }}
                            </span>
                        </div>

                        <div class="col-12">
                            <label class="ss-field__label" for="support_access_reason">{{ __('Why') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <textarea class="form-control" id="support_access_reason" name="reason" rows="2"
                                      maxlength="1000" required>{{ old('reason') }}</textarea>
                            <span class="ss-field__hint d-block">
                                {{ __('The merchant reads this before answering, and so does every approver. A request with no reason is not something anyone can agree to.') }}
                            </span>
                        </div>

                        <div class="col-12">
                            <button type="submit" class="ss-btn ss-btn--primary">{{ __('Record the request') }}</button>
                        </div>
                    </form>
                </x-ss.card>
            </section>

            @foreach ([
                ['grants' => $awaiting, 'heading' => __('Waiting for an answer'), 'id' => 'awaiting', 'empty' => __('Nothing is waiting. Every request has been answered, has run out or has been ended.')],
                ['grants' => $live, 'heading' => __('Open now'), 'id' => 'live', 'empty' => __('No access is open. Nobody can reach a merchant\'s data through a grant at this moment.')],
                ['grants' => $ended, 'heading' => __('Finished'), 'id' => 'ended', 'empty' => __('Nothing has finished yet.')],
            ] as $group)
                <section class="ss-op-section" aria-labelledby="ss-op-support-access-{{ $group['id'] }}">
                    <div class="ss-op-section__head">
                        <h2 class="ss-op-section__title" id="ss-op-support-access-{{ $group['id'] }}">{{ $group['heading'] }}</h2>
                        <span class="ss-op-section__count">{{ $group['grants']->count() }}</span>
                    </div>

                    @if ($group['grants']->isEmpty())
                        <x-ss.empty :title="$group['heading']" :body="$group['empty']" icon="shield-off" />
                    @else
                        @foreach ($group['grants'] as $grant)
                            @php
                                $progress = \App\Support\SupportAccess\SupportAccessQueue::approvalProgress($grant);
                                $declined = \App\Support\SupportAccess\SupportAccessQueue::isDeclined($grant);
                                $approvable = \App\Support\SupportAccess\SupportAccessQueue::isApprovableBy($grant, $operator);
                                $revocable = \App\Support\SupportAccess\SupportAccessQueue::isRevocableBy($grant, $operator);

                                if ($grant->isRevoked()) {
                                    $stateTone = 'neutral';
                                    $stateLabel = __('Ended');
                                } elseif ($grant->hasExpired()) {
                                    $stateTone = 'neutral';
                                    $stateLabel = __('Run out');
                                } elseif ($declined) {
                                    $stateTone = 'danger';
                                    $stateLabel = __('Refused by an operator');
                                } elseif (\App\Support\SupportAccess\SupportAccessQueue::isLive($grant)) {
                                    $stateTone = 'success';
                                    $stateLabel = __('Open');
                                } elseif ($grant->isEmergency()) {
                                    $stateTone = 'warning';
                                    $stateLabel = __('Waiting for approvals');
                                } else {
                                    $stateTone = 'info';
                                    $stateLabel = __('Waiting for the merchant');
                                }
                            @endphp

                            <x-ss.card
                                :title="$kindLabels[$grant->kind] ?? $grant->kind"
                                class="mb-4"
                                data-ss-support-access-grant="{{ $grant->id }}">

                                <p>
                                    <x-ss.status-badge :tone="$stateTone" :label="$stateLabel" />
                                </p>

                                <dl class="row">
                                    <dt class="col-sm-4">{{ __('Store') }}</dt>
                                    <dd class="col-sm-8">
                                        {{ $storeNames[$grant->store_id] ?? __('Store :id', ['id' => $grant->store_id]) }}
                                    </dd>

                                    <dt class="col-sm-4">{{ __('Why') }}</dt>
                                    <dd class="col-sm-8">{{ $grant->reason }}</dd>

                                    <dt class="col-sm-4">{{ __('What it covers') }}</dt>
                                    <dd class="col-sm-8">{{ $scopeLabels[$grant->scope] ?? $grant->scope }}</dd>

                                    <dt class="col-sm-4">{{ __('Asked for') }}</dt>
                                    <dd class="col-sm-8">
                                        {{ $grant->requested_at ? $grant->requested_at->toDayDateTimeString() : __('Not recorded') }}
                                    </dd>

                                    <dt class="col-sm-4">{{ __('Runs out') }}</dt>
                                    <dd class="col-sm-8">
                                        {{ $grant->expires_at ? $grant->expires_at->toDayDateTimeString() : __('Not recorded, so it is treated as already run out') }}
                                    </dd>

                                    @if ($grant->isEmergency())
                                        <dt class="col-sm-4">{{ __('Approvals') }}</dt>
                                        <dd class="col-sm-8">
                                            {{ __(':have of :need', ['have' => $progress['have'], 'need' => $progress['need']]) }}
                                            @if ($declined)
                                                &mdash; {{ __('one operator refused, which settles it') }}
                                            @endif
                                        </dd>
                                    @elseif ($grant->isConsented())
                                        <dt class="col-sm-4">{{ __('The merchant agreed') }}</dt>
                                        <dd class="col-sm-8">{{ $grant->consented_at->toDayDateTimeString() }}</dd>
                                    @endif

                                    @if ($grant->isRevoked())
                                        <dt class="col-sm-4">{{ __('Ended') }}</dt>
                                        <dd class="col-sm-8">{{ $grant->revoked_at->toDayDateTimeString() }}</dd>
                                    @endif

                                    <dt class="col-sm-4">{{ __('Times used') }}</dt>
                                    <dd class="col-sm-8">
                                        {{ (int) $grant->uses }}
                                        @if ($grant->last_used_at)
                                            &mdash; {{ __('last on :date', ['date' => $grant->last_used_at->toDayDateTimeString()]) }}
                                        @endif
                                    </dd>
                                </dl>

                                @if ($grant->isEmergency() && (int) $operator->id === (int) $grant->grantee_id && ! $grant->isRevoked())
                                    <x-ss.help>
                                        {{ __('This is your own request, so you cannot approve it. That is what makes an approval mean more than one person.') }}
                                    </x-ss.help>
                                @endif

                                @if ($approvable)
                                    <form method="POST" action="{{ route('platform.support_access.approve', $grant->id) }}" class="d-inline">
                                        @csrf
                                        <button type="submit" class="ss-btn ss-btn--primary"
                                                data-ss-support-access-approve="{{ $grant->id }}">
                                            {{ __('Approve this emergency access') }}
                                        </button>
                                    </form>

                                    <form method="POST" action="{{ route('platform.support_access.decline', $grant->id) }}" class="d-inline">
                                        @csrf
                                        <button type="submit" class="ss-btn ss-btn--secondary"
                                                data-ss-support-access-decline="{{ $grant->id }}">
                                            {{ __('Refuse it') }}
                                        </button>
                                    </form>
                                @endif

                                @if ($revocable)
                                    <form method="POST" action="{{ route('platform.support_access.revoke', $grant->id) }}" class="d-inline">
                                        @csrf
                                        <button type="submit" class="ss-btn ss-btn--secondary"
                                                data-ss-support-access-revoke="{{ $grant->id }}">
                                            {{ __('End this access now') }}
                                        </button>
                                    </form>
                                @endif
                            </x-ss.card>
                        @endforeach
                    @endif
                </section>
            @endforeach

        </div>

        {{-- THE MARGIN RAIL: what this screen is, and the two rules that govern it. Both paragraphs
             were the first and widest thing on the page before this recompose; they are demoted, not
             deleted. The enforcement-neutral wording is unchanged, so the census over this file's
             comment-stripped source that asserts the switch is not named still holds. --}}
        <aside class="ss-op__rail" aria-label="{{ __('About this screen') }}">
            <div>
                <h2 class="ss-op-note__title">{{ __('What this screen is for') }}</h2>

                <p class="ss-op-note__body">
                    {{ __('Every request to reach a merchant\'s data, whoever asked and whatever was answered. Asking is not being granted: a support request waits for that merchant\'s own consent, and emergency access waits for other operators to approve it.') }}
                </p>

                <p class="ss-op-note__body">
                    {{ __('Nobody can approve their own emergency request, one refusal settles it whatever else is recorded, and the merchant can end any access from their own screen at any time.') }}
                </p>
            </div>
        </aside>
    </div>
</div>
@endsection
