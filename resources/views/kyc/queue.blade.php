{{--
    GAP-194 / KYC-002 — THE PLATFORM OPERATOR'S REVIEW QUEUE.

    OPERATOR ONLY, AT THE ROUTE AND AGAIN IN THE HANDLER. A merchant must never approve their own
    identity papers; that is a safety invariant, not a product preference, and it is the reason this
    screen is not reachable with a permission name — a merchant creates their own roles, so a
    permission is substantially self-assignable while `users.type` is not.

    ONE ROW PER (STORE, AUTHORITY), NEVER ONE PER STORE. KYC-003 asks that the three kinds of
    verification stay separate, so a queue that showed "store X: verify" with one button would be
    the conflation the requirement forbids.

    THE DECISION FORM NAMES NO STORE. There is no hidden `store_id` on this page: the handler takes
    the store from the ROW it loaded, because a tenant predicate built from caller-supplied input is
    not a tenant check — it only compares the caller's own two values.

    `@extends` + `@section`, never the `<x-*-layout>` slot shape; see `kyc/index.blade.php`.
    Not Tailwind. Every string `__()`; no hard-coded direction.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Verification queue') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Verification queue') }}
    </li>
@endsection

@section('content')
@php
    $authorityLabels = [
        \App\Services\Kyc\KycAuthority::STORE_SYRIA => __('Store Syria verification'),
        \App\Services\Kyc\KycAuthority::PAYMENT_PROVIDER => __('Payment provider verification'),
        \App\Services\Kyc\KycAuthority::GOVERNMENT_LICENCE => __('Government licence'),
    ];
@endphp

<div class="row mb-4">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('Records a merchant has submitted for review. Each row is one kind of verification for one store; approving one does not approve another.') }}
        </p>
        <p class="ss-muted">
            {{ __('Opening a document is recorded in that document\'s access log, together with who opened it and when.') }}
        </p>
        <p class="ss-muted">
            {{ __('Everything already verified is listed further down this page, together with what has lapsed and what lapses soon.') }}
        </p>
    </div>
</div>

@if ($roster['sweep_is_behind'] > 0 || $roster['lapsing']->isNotEmpty())
    <div class="row mb-4">
        <div class="col-12">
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
        </div>
    </div>
@endif

<div class="row mb-4">
    <div class="col-12">
        <form method="GET" action="{{ route('kyc.queue') }}">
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
    </div>
</div>

@if ($records->isEmpty())
    <x-ss.empty
        :title="__('Nothing is waiting for review')"
        :body="__('A record appears here once a merchant submits it.')"
        icon="inbox" />
@else
    @foreach ($records as $record)
        <div class="row mb-4">
            <div class="col-12">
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
            </div>
        </div>
    @endforeach
@endif
<section class="row mb-4" id="kyc-roster" aria-labelledby="kyc-roster-title">
    <div class="col-12">
        <h2 class="h5 mb-3" id="kyc-roster-title">{{ __('Verification across the platform') }}</h2>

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

        {{-- D-29, ruled 2026-12-06. This paragraph said "nothing happens to a store when its
             verification lapses", which was TRUE and is now false. A stated gap that has been
             filled and still says it is a gap is worse than no sentence, so it moved with the
             ruling rather than being left to be discovered. --}}
        <p class="ss-muted">
            {{ __('When a verification lapses, withdrawals from that store\'s balance are paused until a current document is approved. The store keeps selling, its orders are unaffected, and payments into its balance carry on. Nothing else changes: no suspension, and no change to its plan.') }}
        </p>

        @if ($roster['lapsed_documents'] > 0)
            <p class="ss-muted">
                {{ __(':count approved documents are also past their own expiry date.', ['count' => $roster['lapsed_documents']]) }}
            </p>
        @endif
    </div>
</section>

@foreach ([
    ['key' => 'current', 'title' => __('Verified now'), 'blurb' => __('These stores are verified today. A blank expiry date means the verification was approved without one and does not lapse.')],
    ['key' => 'lapsed', 'title' => __('Past their expiry'), 'blurb' => __('These stores are no longer verified. The expiry date passed and nobody has been told.')],
    ['key' => 'lapsing', 'title' => __('Expiring soon'), 'blurb' => __('Still verified today. A renewed document has to be reviewed before the date below.')],
] as $group)
    @if ($roster[$group['key']]->isNotEmpty())
        <section class="row mb-4" aria-labelledby="kyc-roster-{{ $group['key'] }}-title">
            <div class="col-12">
                <h3 class="h6 mb-1" id="kyc-roster-{{ $group['key'] }}-title">{{ $group['title'] }}</h3>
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
            </div>
        </section>
    @endif
@endforeach
@endsection
