{{--
    GAP-194 / KYC-002 — THE PLATFORM OPERATOR'S REVIEW QUEUE.

    THE OPERATOR AND A DELEGATED REVIEWER, AT THE ROUTE AND AGAIN IN EVERY HANDLER. A merchant must
    never approve their own identity papers; that is a safety invariant, not a product preference,
    and it is the reason this screen is not reachable with a permission name ALONE — a merchant
    creates their own roles, so a permission is substantially self-assignable while `users.type` is
    not, and an unrevoked `kyc_reviewers` row is not either.

    `J31`'s APPROVER SET, AND WHAT EACH HALF OF THIS SCREEN IS FOR. A delegate holding
    `Review Store Verification` AND a live row gets THE WORK: the queue, scoped to the authorities
    their rows name. The operator gets the work AND THE PICTURE — the platform-wide roster and the
    delegation section below it. So `$roster`, `$reviewers` and `$isOperator` are **null or false
    for a delegate rather than empty**, and every block that reads them branches on that: an empty
    roster and "this is not yours to see" render the same zero rows, and a reviewer reading "no
    verification has lapsed" on a platform where eleven have would be a screen that misreports a
    control. This paragraph replaced one reading "OPERATOR ONLY", which was true until the approver
    limb shipped; a stated invariant that has been widened and still says it is narrow sends the
    next reader to build on a premise the code no longer holds.

    ONE ROW PER (STORE, AUTHORITY), NEVER ONE PER STORE. KYC-003 asks that the three kinds of
    verification stay separate, so a queue that showed "store X: verify" with one button would be
    the conflation the requirement forbids.

    THE DECISION FORM NAMES NO STORE. There is no hidden `store_id` on this page: the handler takes
    the store from the ROW it loaded, because a tenant predicate built from caller-supplied input is
    not a tenant check — it only compares the caller's own two values.

    -----------------------------------------------------------------------------------------------
     P06-06 — RECOMPOSED AS A REGISTER, 2026-12-17, AND NOTHING IS DELETED
    -----------------------------------------------------------------------------------------------

    THIS SCREEN WAS A VERTICAL STACK OF EQUAL-WEIGHT FULL-WIDTH BOXES led by its longest paragraph.
    `tests/Unit/Ui/OperatorRegisterCompositionTest` now holds it to the same register composition as
    the other operator surfaces: the design-system layer first and the premium operator layer second
    (order decides at equal specificity), a page subtitle, a ruled stats band whose tiles each carry
    an explicit period (`<x-ss.stat>` requires one and a count with no period is the commonest way a
    screen misleads), a wide entries column beside a hairline-ruled margin rail, and section captions
    that sit OUTSIDE the surfaces they introduce. The teaching copy that used to be the first and
    widest thing here is DEMOTED to the rail, not removed — on an expert surface the record outranks
    the explanation of the record, and deleting the copy is a different change a diff cannot tell
    apart from moving it.

    THE FIGURES IN THE BAND ARE COUNTS OF ROWS THE CONTROLLER ALREADY HANDED THIS VIEW, not
    measurements, and every one is valid for a delegate as well as the operator: `$records` is the
    authority-scoped work queue, and `$lapsing` is `collect()` for a delegate, so the band never
    reads `$roster`, which is null for them.

    THE CARDS THAT REMAIN ARE THE THINGS YOU ACT ON — the per-record decision forms and the
    delegation form — which is right: a bounded, padded surface suits a thing you fill in. `.ss-card`
    carries no padding of its own (it lives on `.ss-card__body`, which `<x-ss.card>` supplies and a
    hand-written `<div class="ss-card">` does not), so every card here is a component, never a bare
    div, and the warning and session surfaces use `.ss-alert`/`<x-ss.attention>`, padded in their
    own right.

    `@extends` + `@section`, never the `<x-*-layout>` slot shape: `layouts/app.blade.php` is the
    vendored WorkDo layout and has zero `$slot` references, so the component shape renders perfect
    chrome, HTTP 200 and an EMPTY content area — `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on
    it because the failure is otherwise invisible. Not Tailwind. Every string `__()`; no hard-coded
    direction.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Verification queue') }}
@endsection

@section('page-subtitle')
    {{ __('Records a merchant has submitted for review. Each row is one kind of verification for one store; approving one does not approve another.') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Verification queue') }}
    </li>
@endsection

@section('content')
    @include('layouts.includes.store-syria-ds')
    @include('layouts.includes.store-syria-premium-operator')

@php
    $authorityLabels = [
        \App\Services\Kyc\KycAuthority::STORE_SYRIA => __('Store Syria verification'),
        \App\Services\Kyc\KycAuthority::PAYMENT_PROVIDER => __('Payment provider verification'),
        \App\Services\Kyc\KycAuthority::GOVERNMENT_LICENCE => __('Government licence'),
    ];

    /* Counts of the rows the controller already handed this view. No query, no rounding, no
       threshold, and nothing that reads `$roster`: `$records` is the authority-scoped work queue
       for whoever is looking, and `$lapsing` is an empty collection for a delegate. */
    $recordsWaiting = $records->count();
    $storesWaiting = $records->pluck('store_id')->unique()->count();
    $renewalsDue = $lapsing->count();
@endphp

<div class="ss-scope ss-op">

    {{-- `<x-ss.attention>`, NOT a bare `<div class="ss-card">`: the attention surface is padded and
         tinted in its own right. OPERATOR ONLY, because `$roster` is null for a delegate and the
         sweep figures are a platform-wide read. --}}
    @if ($roster !== null && ($roster['sweep_is_behind'] > 0 || $roster['lapsing']->isNotEmpty()))
        <x-ss.attention :title="__('Verification needs attention')" severity="warning">
            @if ($roster['sweep_is_behind'] > 0)
                <x-ss.attention-item
                    :count="$roster['sweep_is_behind']"
                    :text="__('verifications are past their expiry date. They are no longer treated as valid, whatever the stored status says.')"
                    href="#kyc-roster"
                    :action="__('See them')" />
            @endif
            @if ($roster['lapsing']->isNotEmpty())
                <x-ss.attention-item
                    :count="$roster['lapsing']->count()"
                    :text="__('verifications expire within :days days.', ['days' => $roster['notice_days']])"
                    href="#kyc-roster"
                    :action="__('See them')" />
            @endif
        </x-ss.attention>
    @endif

    {{-- THE RULED HEAD. Three figures, no box, the state of the queue before anything is read. --}}
    <x-ss.stats class="ss-op-band" :label="__('What this queue holds')">
        <x-ss.stat :label="__('Waiting for review')" :value="$recordsWaiting" :period="__('right now')"
                   :hint="__('Records a merchant has submitted that nobody has decided yet. Scoped to the kinds of verification you may review.')" />
        <x-ss.stat :label="__('Stores waiting')" :value="$storesWaiting" :period="__('right now')"
                   :hint="__('One store may have more than one kind of verification waiting, so this is never more than the rows above.')" />
        <x-ss.stat :label="__('Renewals due')" :value="$renewalsDue" :period="__('within the notice period')"
                   :hint="__('Approved verifications that have run out or will soon. Shown to the platform operator only; a delegate reviews, and does not manage renewal.')" />
    </x-ss.stats>

    <div class="ss-op__split">
        <div class="ss-op__main">

            {{-- SECTION — THE WORK QUEUE. `submitted` + `in_review`, scoped to the reviewer's own
                 authorities in the handler. One row per (store, authority). --}}
            <section class="ss-op-section" aria-labelledby="ss-op-kyc-queue">
                <div class="ss-op-section__head">
                    <h2 class="ss-op-section__title" id="ss-op-kyc-queue">{{ __('Waiting for review') }}</h2>
                    <span class="ss-op-section__count">{{ $records->count() }}</span>
                </div>

                <form method="GET" action="{{ route('kyc.queue') }}" class="mb-4">
                    <label class="form-label" for="kyc-queue-authority">{{ __('Kind of verification') }}</label>
                    <select class="form-select" id="kyc-queue-authority" name="authority" onchange="this.form.submit()">
                        <option value="">{{ __('All kinds') }}</option>
                        @foreach ($authorities as $authority)
                            <option value="{{ $authority }}" @selected($selectedAuthority === $authority)>
                                {{ $authorityLabels[$authority] ?? $authority }}
                            </option>
                        @endforeach
                    </select>
                    <noscript><button type="submit" class="btn btn-secondary">{{ __('Filter') }}</button></noscript>
                </form>

                @if ($records->isEmpty())
                    <x-ss.empty
                        :title="__('Nothing is waiting for review')"
                        :body="__('A record appears here once a merchant submits it.')"
                        icon="inbox" />
                @else
                    @foreach ($records as $record)
                        <x-ss.card :title="($stores[$record->store_id] ?? __('Store :id', ['id' => $record->store_id])) . ' — ' . ($authorityLabels[$record->authority] ?? $record->authority)">
                            <p class="ss-muted">
                                {{ $record->subject_type === \App\Models\KycVerification::COMPANY ? __('A company') : __('An individual') }}
                                @if ($record->submitted_at)
                                    &mdash; {{ __('submitted :when', ['when' => $record->submitted_at->toDateTimeString()]) }}
                                @endif
                            </p>

                            @php $outstanding = \App\Services\Kyc\KycReview::missingKinds($record); @endphp

                            @if ($outstanding !== [])
                                <p class="ss-muted">
                                    {{ __('Outstanding: :kinds', ['kinds' => implode(', ', array_map(fn ($k) => \App\Services\Kyc\KycAuthority::kindLabel($k), $outstanding))]) }}
                                </p>
                            @endif

                            <ul class="list-unstyled">
                                @foreach ($documents[$record->id] ?? [] as $document)
                                    <li>
                                        <span>{{ \App\Services\Kyc\KycAuthority::kindLabel($document->document_kind) }}</span>
                                        <x-ss.status-badge
                                            :tone="$document->status === \App\Models\KycDocument::APPROVED ? 'success' : ($document->status === \App\Models\KycDocument::REJECTED || $document->status === \App\Models\KycDocument::EXPIRED ? 'danger' : 'neutral')"
                                            :label="\App\Services\Kyc\KycRoster::statusLabel($document->status)" />
                                        <a href="{{ route('kyc.documents.download', $document->id) }}">{{ __('Open') }}</a>
                                        <a href="{{ route('kyc.documents.access-log', $document->id) }}">{{ __('Access log') }}</a>

                                        <form method="POST" action="{{ route('kyc.documents.decide', $document->id) }}">
                                            @csrf
                                            <label class="form-label" for="kyc-doc-expires-{{ $document->id }}">{{ __('Expires on') }}</label>
                                            <input class="form-control" type="date" id="kyc-doc-expires-{{ $document->id }}" name="expires_on"
                                                   value="{{ optional($document->expires_on)->toDateString() }}">

                                            <label class="form-label" for="kyc-doc-note-{{ $document->id }}">{{ __('Note') }}</label>
                                            <input class="form-control" type="text" id="kyc-doc-note-{{ $document->id }}" name="note" maxlength="1000">

                                            <button type="submit" name="decision" value="approve" class="btn btn-primary">{{ __('Approve document') }}</button>
                                            <button type="submit" name="decision" value="reject" class="btn btn-secondary">{{ __('Reject document') }}</button>
                                        </form>
                                    </li>
                                @endforeach
                            </ul>

                            <form method="POST" action="{{ route('kyc.records.decide', $record->id) }}">
                                @csrf
                                <label class="form-label" for="kyc-record-expires-{{ $record->id }}">{{ __('Verification valid until') }}</label>
                                <input class="form-control" type="date" id="kyc-record-expires-{{ $record->id }}" name="expires_on"
                                       value="{{ optional($record->expires_on)->toDateString() }}"
                                       aria-describedby="kyc-record-expires-help-{{ $record->id }}">

                                {{-- `J31`. WHAT LEAVING THIS BLANK DOES, said on the form rather than left
                                     to be discovered. It used to mean "never expires", which is why the
                                     period exists; now it means this authority's own period, or nothing for
                                     an authority the platform only RECORDS. A reviewer who types a date
                                     still wins -- they are holding the document. --}}
                                <p class="ss-muted" id="kyc-record-expires-help-{{ $record->id }}"
                                   data-ss-kyc-validity="{{ $record->authority }}">
                                    @if (\App\Services\Kyc\KycValidity::hasPeriod((string) $record->authority))
                                        {{ __('Leave blank to apply the standard period.') }}
                                        {{ \App\Services\Kyc\KycValidity::noticeFor((string) $record->authority) }}
                                    @else
                                        {{ \App\Services\Kyc\KycValidity::noticeFor((string) $record->authority) }}
                                        {{ __('Leave blank only if this verification does not expire.') }}
                                    @endif
                                </p>

                                <label class="form-label" for="kyc-record-note-{{ $record->id }}">{{ __('Note to the merchant') }}</label>
                                <input class="form-control" type="text" id="kyc-record-note-{{ $record->id }}" name="note" maxlength="1000">

                                <button type="submit" name="decision" value="approve" class="btn btn-primary">{{ __('Approve verification') }}</button>
                                <button type="submit" name="decision" value="reject" class="btn btn-secondary">{{ __('Reject verification') }}</button>
                            </form>
                        </x-ss.card>
                    @endforeach
                @endif
            </section>

            {{--
                RENEWALS - KYC-002's «التجديد» CLAUSE, ON THE OPERATOR'S SIDE.

                The work queue above is `submitted` + `in_review`, which is correct for REVIEWING and
                meant that a verification which LAPSED appeared on nobody's screen: the merchant's own
                page painted the stored `approved` status green, and this page never loaded the record
                at all. An operator who cannot see what is expiring cannot manage renewal.

                THE STANDING, NOT THE STATUS. Each row is classified by `KycStanding::of()` -- the same
                single decision point the merchant's page uses -- so the two sides of a renewal
                conversation never disagree about whether a verification is still good.

                `KycRenewal::lapsingForPlatform()` TAKES NO STORE, and `$lapsing` is a collection only
                for the operator; a reader with no store parameter cannot be handed one from the
                request.
            --}}
            @if ($lapsing->isNotEmpty())
                <section class="ss-op-section" aria-labelledby="ss-op-kyc-renewals">
                    <div class="ss-op-section__head">
                        <h2 class="ss-op-section__title" id="ss-op-kyc-renewals">{{ __('Renewals') }}</h2>
                        <span class="ss-op-section__count">{{ $lapsing->count() }}</span>
                    </div>

                    <p class="ss-muted">
                        {{ __('Approved verifications that have run out, or will within the notice period. The longest overdue is first.') }}
                    </p>

                    <div class="ss-table-wrap">
                        <table class="ss-table">
                            <caption class="ss-visually-hidden">{{ __('Renewals') }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Store') }}</th>
                                    <th scope="col">{{ __('Kind of verification') }}</th>
                                    <th scope="col">{{ __('State') }}</th>
                                    <th scope="col">{{ __('Expires on') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($lapsing as $row)
                                    @php
                                        $rowStanding = \App\Services\Kyc\KycStanding::of($row);
                                    @endphp
                                    <tr>
                                        <th scope="row">
                                            {{ $lapsingStores[$row->store_id] ?? __('Store :id', ['id' => $row->store_id]) }}
                                        </th>
                                        <td>{{ $authorityLabels[$row->authority] ?? $row->authority }}</td>
                                        <td>
                                            <x-ss.status-badge
                                                :tone="\App\Services\Kyc\KycStanding::tone($rowStanding)"
                                                :label="\App\Services\Kyc\KycStanding::hasRunOut($rowStanding) ? __('Renewal needed') : __('Approved')" />
                                        </td>
                                        <td>{{ optional($row->expires_on)->toDateString() }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif

            {{-- THE PLATFORM-WIDE PICTURE IS THE OPERATOR'S. `$roster` is null for a delegate, and
                 every read below it is inside this one guard rather than guarded individually --
                 twelve separate `@if`s would each be a chance to miss one, and a missed one is not a
                 wrong figure but a fatal "Trying to access array offset on null" on the reviewer's
                 only screen. --}}
            @if ($roster !== null)
                <section class="ss-op-section" id="kyc-roster" aria-labelledby="ss-op-kyc-roster">
                    <div class="ss-op-section__head">
                        <h2 class="ss-op-section__title" id="ss-op-kyc-roster">{{ __('Verification across the platform') }}</h2>
                        <span class="ss-op-section__count">{{ count($roster['per_authority']) }}</span>
                    </div>

                    <p class="ss-muted">
                        {{ __('One row per kind of verification. Approving one kind never approves another, so there is deliberately no single :verified figure.', ['verified' => __('verified stores')]) }}
                    </p>
                    <p class="ss-muted">
                        {{ __(':label counts records whose expiry date has not passed, not records the table still calls approved — a record that expired an hour ago is already treated as not verified, whether or not the nightly check has run yet.', ['label' => __('Verified now')]) }}
                    </p>

                    <div class="ss-table-wrap">
                        <table class="ss-table">
                            <caption class="ss-visually-hidden">
                                {{ __('Every kind of verification, with how many stores are verified now, waiting, lapsed, expired or refused.') }}
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Kind of verification') }}</th>
                                    <th scope="col">{{ __('Verified now') }}</th>
                                    <th scope="col">{{ __('Waiting for review') }}</th>
                                    <th scope="col">{{ __('Past their expiry') }}</th>
                                    <th scope="col">{{ __('Marked expired') }}</th>
                                    <th scope="col">{{ __('Refused') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($roster['per_authority'] as $authorityName => $figures)
                                    <tr>
                                        <th scope="row">{{ $authorityLabels[$authorityName] ?? $authorityName }}</th>
                                        <td class="ss-num">{{ $figures['current'] }}</td>
                                        <td class="ss-num">{{ $figures['awaiting'] }}</td>
                                        <td class="ss-num">{{ $figures['lapsed'] }}</td>
                                        <td class="ss-num">{{ $figures['expired'] }}</td>
                                        <td class="ss-num">{{ $figures['rejected'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    {{-- D-29, ruled 2026-12-06. This paragraph said "nothing happens to a store when
                         its verification lapses", which was TRUE and is now false. A stated gap that
                         has been filled and still says it is a gap is worse than no sentence, so it
                         moved with the ruling rather than being left to be discovered. --}}
                    <p class="ss-muted">
                        {{ __('When a verification lapses, withdrawals from that store\'s balance are paused until a current document is approved. The store keeps selling, its orders are unaffected, and payments into its balance carry on. Nothing else changes: no suspension, and no change to its plan.') }}
                    </p>

                    @if ($roster['lapsed_documents'] > 0)
                        <p class="ss-muted">
                            {{ __(':count approved documents are also past their own expiry date.', ['count' => $roster['lapsed_documents']]) }}
                        </p>
                    @endif
                </section>

                @foreach ([
                    ['key' => 'current', 'title' => __('Verified now'), 'blurb' => __('These stores are verified today. A blank expiry date means the verification was approved without one and does not lapse.')],
                    ['key' => 'lapsed', 'title' => __('Past their expiry'), 'blurb' => __('These stores are no longer verified. The expiry date passed and nobody has been told.')],
                    ['key' => 'lapsing', 'title' => __('Expiring soon'), 'blurb' => __('Still verified today. A renewed document has to be reviewed before the date below.')],
                ] as $group)
                    @if ($roster[$group['key']]->isNotEmpty())
                        <section class="ss-op-section" aria-labelledby="ss-op-kyc-roster-{{ $group['key'] }}">
                            <div class="ss-op-section__head">
                                <h2 class="ss-op-section__title" id="ss-op-kyc-roster-{{ $group['key'] }}">{{ $group['title'] }}</h2>
                                <span class="ss-op-section__count">{{ $roster[$group['key']]->count() }}</span>
                            </div>
                            <p class="ss-muted">{{ $group['blurb'] }}</p>

                            <div class="ss-table-wrap">
                                <table class="ss-table">
                                    <caption class="ss-visually-hidden">{{ $group['blurb'] }}</caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('Store') }}</th>
                                            <th scope="col">{{ __('Kind of verification') }}</th>
                                            <th scope="col">{{ __('Subject') }}</th>
                                            <th scope="col">{{ __('Expires on') }}</th>
                                            <th scope="col">{{ __('Status now') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($roster[$group['key']] as $record)
                                            <tr>
                                                <th scope="row">{{ $stores[$record->store_id] ?? __('Store :id', ['id' => $record->store_id]) }}</th>
                                                <td>{{ $authorityLabels[$record->authority] ?? $record->authority }}</td>
                                                <td>{{ $record->subject_type === \App\Models\KycVerification::COMPANY ? __('A company') : __('An individual') }}</td>
                                                <td>{{ optional($record->expires_on)->toDateString() }}</td>
                                                <td>
                                                    <x-ss.status-badge
                                                        :tone="$record->isCurrent($roster['as_of']) ? 'success' : 'danger'"
                                                        :label="$record->isCurrent($roster['as_of'])
                                                            ? \App\Services\Kyc\KycRoster::statusLabel(\App\Models\KycVerification::APPROVED)
                                                            : __('No longer valid')" />
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    @endif
                @endforeach
            @endif

            {{-- =============================================================================
                 `J31`'s APPROVER SET, AS A SURFACE RATHER THAN A TABLE. OPERATOR ONLY.

                 THE CONJUNCTION IS SHOWN, NOT JUST THE ROW. A delegation grants nothing until the
                 person also holds the reviewer permission, so each row says whether they currently
                 do. Showing only the row would make a half-made delegation look complete, and the
                 operator would conclude the feature is broken rather than that one half is missing.

                 ENDED DELEGATIONS STAY ON THE SCREEN, below the live ones. They are the only account
                 of who could read a merchant's identity papers and when, and a history that deletes
                 its own entries is not one.

                 NO USER DROPDOWN, DELIBERATELY: see `KycVerificationController::delegateReviewer()`.
                 The only honest population of a `<select>` here is every user on the platform, which
                 would make this screen an enumeration of every tenant's staff.
                 ============================================================================= --}}
            @if ($isOperator)
                <section class="ss-op-section" id="kyc-reviewers" aria-labelledby="ss-op-kyc-reviewers">
                    <div class="ss-op-section__head">
                        <h2 class="ss-op-section__title" id="ss-op-kyc-reviewers">{{ __('Who may review verifications') }}</h2>
                        <span class="ss-op-section__count">{{ $reviewers === [] ? 0 : count($reviewers) }}</span>
                    </div>

                    <x-ss.card>
                        <p class="ss-muted">
                            {{ __('You may review every kind of verification. You can also let somebody else review one kind, or all three.') }}
                        </p>
                        <p class="ss-muted">
                            {{ __('Two things are needed together: the reviewer permission on their role, and a delegation here. Neither one alone grants anything, and you can end a delegation at any time.') }}
                        </p>
                        <p class="ss-muted">
                            {{ __('Nobody may review a verification belonging to a store they own, whatever they have been given here.') }}
                        </p>

                        <form method="POST" action="{{ route('kyc.reviewers.delegate') }}" data-ss-kyc-delegate-form>
                            @csrf

                            <div class="row">
                                <div class="col-md-5 mb-3">
                                    <label class="form-label" for="kyc-reviewer-email">{{ __('Their email address') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                    <input class="form-control" type="email" id="kyc-reviewer-email" name="email" required
                                           maxlength="255" autocomplete="off"
                                           aria-describedby="kyc-reviewer-email-help">
                                    <p class="ss-muted" id="kyc-reviewer-email-help">
                                        {{ __('The address they sign in with. They must already have an account on this platform.') }}
                                    </p>
                                </div>

                                <div class="col-md-4 mb-3">
                                    <label class="form-label" for="kyc-reviewer-authority">{{ __('What they may review') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                    <select class="form-control" id="kyc-reviewer-authority" name="authority" required>
                                        <option value="{{ \App\Services\Kyc\KycReviewers::AUTHORITY_ANY }}">{{ __('Every kind of verification') }}</option>
                                        @foreach ($authorities as $authorityOption)
                                            <option value="{{ $authorityOption }}">{{ $authorityLabels[$authorityOption] ?? $authorityOption }}</option>
                                        @endforeach
                                    </select>
                                </div>

                                <div class="col-md-3 mb-3">
                                    <label class="form-label" for="kyc-reviewer-note">{{ __('Note') }}</label>
                                    <input class="form-control" type="text" id="kyc-reviewer-note" name="note" maxlength="255">
                                </div>
                            </div>

                            <button type="submit" class="btn btn-primary">{{ __('Delegate review') }}</button>
                        </form>

                        @if ($reviewers === [])
                            <x-ss.empty
                                :title="__('Nobody else reviews verifications')"
                                :body="__('You are the only reviewer. Everything a merchant submits waits for you.')" />
                        @else
                            <div class="ss-table-wrap">
                                <table class="ss-table" data-ss-kyc-reviewers>
                                    <caption class="ss-visually-hidden">
                                        {{ __('Everybody who has been delegated review of a verification, live delegations first, then the ones that have ended.') }}
                                    </caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('Reviewer') }}</th>
                                            <th scope="col">{{ __('What they may review') }}</th>
                                            <th scope="col">{{ __('State') }}</th>
                                            <th scope="col">{{ __('Delegated by') }}</th>
                                            <th scope="col">{{ __('Action') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($reviewers as $delegation)
                                            <tr data-ss-kyc-reviewer-row="{{ $delegation->id }}">
                                                <th scope="row">
                                                    {{ $delegation->reviewer_name ?? __('User :id', ['id' => $delegation->reviewer_id]) }}
                                                    @if ($delegation->note !== null)
                                                        <span class="ss-muted d-block">{{ $delegation->note }}</span>
                                                    @endif
                                                </th>
                                                <td>{{ \App\Services\Kyc\KycReviewers::authorityLabel($delegation->authority) }}</td>
                                                <td>
                                                    @if ($delegation->revoked_at !== null)
                                                        <x-ss.status-badge tone="neutral" :label="__('Ended')" />
                                                        <span class="ss-muted d-block">
                                                            {{ __('Ended :when by :who', [
                                                                'when' => $delegation->revoked_at->toDateString(),
                                                                'who' => $delegation->revoked_by_name ?? __('the platform'),
                                                            ]) }}
                                                        </span>
                                                    @elseif ($delegation->holds_permission)
                                                        <x-ss.status-badge tone="success" :label="__('Reviewing')" />
                                                    @else
                                                        {{-- NOT "ended", and not "reviewing" either. The row is live and
                                                             grants nothing, because the permission half is missing. Saying
                                                             so is the whole reason this column reads the user and not just
                                                             the table. --}}
                                                        <x-ss.status-badge tone="warning" :label="__('Waiting for the permission')" />
                                                        <span class="ss-muted d-block">
                                                            {{ __('This delegation grants nothing until their role carries the reviewer permission.') }}
                                                        </span>
                                                    @endif
                                                </td>
                                                <td>
                                                    {{ $delegation->granted_by_name ?? __('the platform') }}
                                                    @if ($delegation->granted_at !== null)
                                                        <span class="ss-muted d-block">{{ $delegation->granted_at->toDateString() }}</span>
                                                    @endif
                                                </td>
                                                <td>
                                                    @if ($delegation->revoked_at === null)
                                                        <form method="POST" action="{{ route('kyc.reviewers.revoke', $delegation->id) }}">
                                                            @csrf
                                                            <button type="submit" class="btn btn-secondary">{{ __('End this delegation') }}</button>
                                                        </form>
                                                    @else
                                                        <span class="ss-muted">{{ __('Nothing to do') }}</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </x-ss.card>
                </section>
            @endif

        </div>

        {{-- THE MARGIN RAIL. Every sentence here was on the screen before, at the top, in front of
             the queue. Reference material beside the record, not ahead of it. --}}
        <aside class="ss-op__rail" aria-label="{{ __('About this screen') }}">
            <div>
                <h2 class="ss-op-note__title">{{ __('What this screen is for') }}</h2>

                <p class="ss-op-note__body">
                    {{ __('Records a merchant has submitted for review. Each row is one kind of verification for one store; approving one does not approve another.') }}
                </p>
                <p class="ss-op-note__body">
                    {{ __('Everything already verified is listed further down this page, together with what has lapsed and what lapses soon.') }}
                </p>
            </div>

            <div>
                <h2 class="ss-op-note__title">{{ __('Opening a document is on the record') }}</h2>

                <p class="ss-op-note__body">
                    {{ __('Opening a document is recorded in that document\'s access log, together with who opened it and when.') }}
                </p>
            </div>

            {{-- `J32`, 2026-12-06. THE REVIEWER'S OWN WORDS FOR THE SAME STATE. A reviewer needs to
                 know whether the store they are reading from is encrypted at rest, because it changes
                 what a lost backup costs and whether a document that will not open is a key problem or
                 a missing file. Same single reading, different audience. The `data-ss-kyc-storage`
                 attribute is read by `DocumentsAreEncryptedAtRestTest` on this screen. --}}
            <div>
                <h2 class="ss-op-note__title">{{ __('How documents are stored') }}</h2>

                <p class="ss-op-note__body" data-ss-kyc-storage="{{ \App\Services\Kyc\KycDocumentCipher::storageState() }}">
                    @if (\App\Services\Kyc\KycDocumentCipher::storageState() === 'sealed')
                        {{ __('Stored documents are encrypted at rest under a key separate from the application key. A document that will not open is a key problem, not a missing file.') }}
                    @elseif (\App\Services\Kyc\KycDocumentCipher::storageState() === 'closed')
                        {{ __('No new document can be uploaded by any merchant until the document key is configured. Records already submitted can still be reviewed.') }}
                    @else
                        {{ __('Stored documents on this installation are NOT encrypted at rest. This is a development or test installation; merchants are told the same thing on their own screen.') }}
                    @endif
                </p>
            </div>
        </aside>
    </div>
</div>
@endsection
