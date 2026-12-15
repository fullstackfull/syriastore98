{{--
    GAP-194 / KYC-001 … KYC-003 — THE MERCHANT'S OWN VERIFICATION SCREEN.

    ONE CARD PER AUTHORITY, WHICH IS KYC-003 ON SCREEN. The approved sentence asks that Store
    Syria's own verification be SEPARATE from payment-provider and government-licence verification,
    so there is no single "verified" badge anywhere on this page: three cards, three statuses, three
    document lists. A combined badge is the conflation the requirement forbids, and it would be the
    first thing a well-meaning redesign added.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view in the component shape
    renders perfect chrome, HTTP 200 and an EMPTY content area — measured, in all four
    language/theme combinations. `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on that shape
    because the failure is otherwise invisible.

    NOT TAILWIND. The merchant admin is Blade plus the vendored Bootstrap 5 WorkDo theme plus
    `public/css/store-syria-ds.css`; `@vite` appears in zero views and there is no build, so a
    utility class written here would simply not paint.

    BILINGUAL BY CONSTRUCTION: every string is `__()` and direction comes from the layout's own
    `dir`. No hard-coded direction and no directional margin, so the page mirrors with the locale.

    THE STORAGE NAME IS NEVER PRINTED. It is 64 hex characters of entropy and it is the only thing
    standing between a stranger and the document on this host, where the document root is the
    repository root and the deny rules are not active. Nothing here renders `$document->storage_name`
    and `KycPrivateStorageTest` censuses this directory for any code that could reach the disk.

    AND NO DOCUMENT LIST IS INVENTED. Which papers are required is an owner decision (`D-P6-46` /
    `J31`), ANSWERED HALFWAY ON 2026-11-30 -- *"Store Syria cells only, for now."* Two of the six
    subject x authority cells of `config('kyc.document_kinds')` carry the owner's nine kinds and the
    four `payment_provider` / `government_licence` cells are deliberately `[]`, so those cards offer
    no upload form and say so plainly instead of guessing at a contractual or a legal fact. (This
    docblock said the config *"ships EMPTY"* until 2026-12-06, which the traceability row had
    already recorded as a self-certifying stale claim; it is corrected here rather than re-asserted
    because an empty cell and an empty FILE are opposite facts to a reader.)
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Verification') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Verification') }}
    </li>
@endsection

@section('content')
@php
    /*
        NO TONE MAP KEYED ON THE STORED STATUS, AND THE REMOVAL IS THE FIX.
        ------------------------------------------------------------------
        This page used to paint `$record->status`: a green **Approved** badge, with
        *"Valid until <a date in the past>"* in muted grey underneath it, on a record
        `KycVerification::isCurrent()` already treated as lapsed. `status` is written by
        `KycRenewal`'s daily sweep and `expires_on` is read live by every gate, so the two
        disagree between a lapse and the next sweep -- and the merchant was told they were
        verified when they were not.

        `App\Services\Kyc\KycStanding` is now the one place that turns those two columns into
        a verdict, and it reaches it by asking `isCurrent()`, so the screen cannot drift from the
        gate. A date comparison written back into this view would be the shape CLAUDE.md records
        as two guards making each other untestable, so
        `LapsedVerificationNeverReadsAsApprovedTest::test_the_screen_asks_the_standing_rather_than_comparing_dates`
        forbids one here rather than trusting a convention.
    */

    $authorityLabels = [
        \App\Services\Kyc\KycAuthority::STORE_SYRIA => __('Store Syria verification'),
        \App\Services\Kyc\KycAuthority::PAYMENT_PROVIDER => __('Payment provider verification'),
        \App\Services\Kyc\KycAuthority::GOVERNMENT_LICENCE => __('Government licence'),
    ];

    /*
        The two subjects of KYC-001, for the grouped document-kind list below. The same two words
        the subject-type select above offers, so a merchant reads one vocabulary on one form.
    */
    $subjectTypeLabels = [
        \App\Models\KycVerification::INDIVIDUAL => __('An individual'),
        \App\Models\KycVerification::COMPANY => __('A company'),
    ];

    $statusLabels = [
        \App\Models\KycVerification::UNSUBMITTED => __('Not submitted'),
        \App\Models\KycVerification::SUBMITTED => __('Submitted'),
        \App\Models\KycVerification::IN_REVIEW => __('In review'),
        \App\Models\KycVerification::APPROVED => __('Approved'),
        \App\Models\KycVerification::REJECTED => __('Rejected'),
        \App\Models\KycVerification::EXPIRED => __('Expired'),
    ];

    $documentStatusLabels = [
        \App\Models\KycDocument::PENDING => __('Awaiting review'),
        \App\Models\KycDocument::APPROVED => __('Approved'),
        \App\Models\KycDocument::REJECTED => __('Rejected'),
        \App\Models\KycDocument::SUPERSEDED => __('Replaced'),
        \App\Models\KycDocument::EXPIRED => __('Expired'),
    ];
@endphp

<div class="row mb-4">
    <div class="col-12">
        <p class="ss-muted">
            {{ __('Each kind of verification is kept separately. Store Syria\'s own check, a payment provider\'s check and a government licence are three different records, and approving one does not approve another.') }}
        </p>
        <p class="ss-muted">
            {{ __('Documents you upload here are private. They are never published at a web address, and every time anyone opens one it is recorded in that document\'s access log.') }}
        </p>
        {{-- `J32`, 2026-12-06. WHAT HAPPENS TO THE BYTES, stated plainly and differently per state,
             because the one thing a merchant must never read is a claim of encryption on an
             installation that is not encrypting. `KycDocumentCipher::storageState()` is the single
             reading; this view picks the merchant's words for it and the operator's queue picks its
             own, so neither audience gets the other's sentence. --}}
        <p class="ss-muted" data-ss-kyc-storage="{{ \App\Services\Kyc\KycDocumentCipher::storageState() }}">
            @if (\App\Services\Kyc\KycDocumentCipher::storageState() === 'sealed')
                {{ __('Your documents are also encrypted while they are stored, under a key the platform holds separately. Somebody who obtained the files alone could not read them.') }}
            @elseif (\App\Services\Kyc\KycDocumentCipher::storageState() === 'closed')
                {{ __('New documents cannot be accepted at the moment. The platform operator has to configure the document key before any verification paper can be uploaded.') }}
            @else
                {{ __('On this installation documents are stored WITHOUT encryption. Do not upload a real identity document here.') }}
            @endif
        </p>
        {{-- D-29, ruled 2026-12-06. What a lapse costs, stated BEFORE it happens and in full: the
             restriction and its two limits. Saying only what stops working invites the fear that
             the balance itself is at risk, which is the misreading a money message has to close. --}}
        <p class="ss-muted">
            {{ __('If a verification expires, withdrawals from your balance are paused until a current document is approved. Your store keeps selling, your orders are unaffected, and payments into your balance carry on as normal.') }}
        </p>
    </div>
</div>

{{-- D-29. The merchant's own copy of the refusal, so the reason is on the screen that can fix it
     and not only on the money screen that refused. The sentence comes from the service for the
     reason its docblock gives. --}}
@if ($kycWithdrawalsBlocked ?? false)
    <div class="row mb-4">
        <div class="col-12">
            <x-ss.card :title="__('Withdrawals are paused')">
                <p class="mb-0">{{ $kycWithdrawalRefusal }}</p>
            </x-ss.card>
        </div>
    </div>
@endif

@if ($dueForRenewal->isNotEmpty())
    <div class="row mb-4">
        <div class="col-12">
            <x-ss.card :title="__('Due for renewal')">
                <ul class="list-unstyled">
                    @foreach ($dueForRenewal as $document)
                        <li>
                            {{ $authorityLabels[$document->authority] ?? $document->authority }}
                            &mdash;
                            {{ \App\Services\Kyc\KycAuthority::kindLabel($document->document_kind) }}
                            &mdash;
                            {{ __('expires :date', ['date' => optional($document->expires_on)->toDateString()]) }}
                        </li>
                    @endforeach
                </ul>
            </x-ss.card>
        </div>
    </div>
@endif

<div class="row">
    @foreach ($authorities as $authority)
        @php
            $record = $records[$authority] ?? null;
            $ownDocuments = $documents[$authority] ?? collect();
            $status = $record ? (string) $record->status : \App\Models\KycVerification::UNSUBMITTED;

            /*
                The verdict. `$statusLabels` still supplies the wording for every state the status
                column can express -- Submitted and In review are different things to a merchant
                waiting -- and the standing OVERRIDES it only for `lapsed`, which is the one state
                no column holds: the status says approved and the date says otherwise.
            */
            $standing = \App\Services\Kyc\KycStanding::of($record);
            $standingLabel = $standing === \App\Services\Kyc\KycStanding::LAPSED
                ? __('Renewal needed')
                : ($statusLabels[$status] ?? $status);
        @endphp

        <div class="col-xl-4 col-lg-6 col-12 mb-4">
            <x-ss.card :title="$authorityLabels[$authority] ?? $authority">
                <p>
                    <x-ss.status-badge
                        :tone="\App\Services\Kyc\KycStanding::tone($standing)"
                        :label="$standingLabel" />
                </p>

                @if ($record && $record->expires_on)
                    <p class="ss-muted">
                        @if (\App\Services\Kyc\KycStanding::hasRunOut($standing))
                            {{ __('Expired on :date', ['date' => $record->expires_on->toDateString()]) }}
                        @else
                            {{ __('Valid until :date', ['date' => $record->expires_on->toDateString()]) }}
                        @endif
                    </p>
                @endif

                {{-- `J31`'s validity period, stated on the screen the merchant plans from. The
                     sentence comes from `KycValidity::noticeFor()` rather than being written here,
                     because the operator's approve form prints the SAME sentence and two copies
                     would be two things to keep in step with one config value. It is shown whether
                     or not a record exists: "how long will this last" is a question asked BEFORE
                     uploading anything, and an authority with no platform period says so in words
                     rather than by printing nothing -- a merchant who cannot tell a policy from an
                     omission cannot plan. --}}
                <p class="ss-muted" data-ss-kyc-validity="{{ $authority }}">
                    {{ \App\Services\Kyc\KycValidity::noticeFor($authority) }}
                </p>

                @if ($record && $record->review_note)
                    <p class="ss-muted">{{ $record->review_note }}</p>
                @endif

                @if ($ownDocuments->isEmpty())
                    <x-ss.empty
                        :title="__('No documents yet')"
                        :body="__('Nothing has been supplied for this kind of verification.')"
                        icon="file-off" />
                @else
                    <ul class="list-unstyled">
                        @foreach ($ownDocuments as $document)
                            <li>
                                <span>{{ \App\Services\Kyc\KycAuthority::kindLabel($document->document_kind) }}</span>
                                <x-ss.status-badge
                                    :tone="$document->status === \App\Models\KycDocument::APPROVED ? 'success' : ($document->status === \App\Models\KycDocument::REJECTED ? 'danger' : 'neutral')"
                                    :label="$documentStatusLabels[$document->status] ?? $document->status" />
                                <a href="{{ route('kyc.documents.download', $document->id) }}">{{ __('Open') }}</a>
                                <a href="{{ route('kyc.documents.access-log', $document->id) }}">{{ __('Access log') }}</a>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($record && $status !== \App\Models\KycVerification::APPROVED && $ownDocuments->isNotEmpty())
                    <form method="POST" action="{{ route('kyc.submit', $record->id) }}">
                        @csrf
                        <button type="submit" class="btn btn-primary">{{ __('Submit for review') }}</button>
                    </form>
                @endif
            </x-ss.card>
        </div>
    @endforeach
</div>

<div class="row">
    <div class="col-12">
        <x-ss.card :title="__('Add a document')">
            @php
                $configured = [];

                foreach ($subjectTypes as $subjectType) {
                    foreach ($authorities as $authority) {
                        foreach (\App\Services\Kyc\KycAuthority::documentKinds($subjectType, $authority) as $kind) {
                            $configured[$subjectType][$authority][] = $kind;
                        }
                    }
                }
            @endphp

            @if ($configured === [])
                <x-ss.empty
                    :title="__('No document types are configured yet')"
                    :body="__('Store Syria has not yet published the list of documents it collects, so nothing can be uploaded here. Nothing is missing from your account.')"
                    icon="file-off" />
            @else
                <form method="POST" action="{{ route('kyc.documents.store') }}" enctype="multipart/form-data">
                    @csrf

                    <div class="mb-3">
                        <label class="form-label" for="kyc-subject-type">{{ __('You are verifying') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <select class="form-select" id="kyc-subject-type" name="subject_type" required>
                            <option value="individual">{{ __('An individual') }}</option>
                            <option value="company">{{ __('A company') }}</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="kyc-authority">{{ __('Kind of verification') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <select class="form-select" id="kyc-authority" name="authority" required>
                            @foreach ($authorities as $authority)
                                <option value="{{ $authority }}">{{ $authorityLabels[$authority] ?? $authority }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="kyc-kind">{{ __('Document type') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        {{--
                            GROUPED BY SUBJECT TYPE AND AUTHORITY, and that is a correction `J31`
                            forced rather than a flourish. While every cell of
                            `config('kyc.document_kinds')` was empty this select rendered nothing
                            and its shape could not be wrong. With the owner's two lists in force,
                            ONE FLAT LIST renders nine options with `Proof of address` TWICE -- that
                            kind is in both `store_syria` cells -- and gives the merchant no way to
                            tell which of two identical labels goes with the subject type they
                            picked above. It also invites combinations the server refuses:
                            `national_id` is an `individual` kind, so choosing it beside "A company"
                            earns an `unknown_kind` refusal the form offered.

                            The group label names both halves, so the duplicate becomes informative
                            instead of confusing, and no JavaScript is needed -- which matters,
                            because this form is Blade and Bootstrap with no build step.
                            `KycScreensRenderBilinguallyTest::test_the_upload_form_groups_each_kind_under_its_subject_type_and_authority`
                            reads the real DOM and asserts no kind is repeated inside one group and
                            no option is loose outside every group.
                        --}}
                        <select class="form-select" id="kyc-kind" name="document_kind" required>
                            @foreach ($configured as $subjectType => $byAuthority)
                                @foreach ($byAuthority as $authority => $kinds)
                                    <optgroup label="{{ ($subjectTypeLabels[$subjectType] ?? $subjectType) . ' — ' . ($authorityLabels[$authority] ?? $authority) }}">
                                        @foreach (array_unique($kinds) as $kind)
                                            <option value="{{ $kind }}">{{ \App\Services\Kyc\KycAuthority::kindLabel($kind) }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            @endforeach
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="kyc-file">{{ __('Document file') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="form-control" type="file" id="kyc-file" name="document"
                               aria-describedby="kyc-file-help" required>
                        <x-ss.field-help for="kyc-file">
                            {{ __('Accepted: :types. Up to :size KB.', [
                                'types' => implode(', ', (array) config('kyc.accepted_extensions', [])),
                                'size' => (int) config('kyc.max_kilobytes', 8192),
                            ]) }}
                        </x-ss.field-help>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="kyc-issued">{{ __('Issued on') }}</label>
                        <input class="form-control" type="date" id="kyc-issued" name="issued_on">
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="kyc-expires">{{ __('Expires on') }}</label>
                        <input class="form-control" type="date" id="kyc-expires" name="expires_on">
                    </div>

                    <button type="submit" class="btn btn-primary">{{ __('Upload document') }}</button>
                </form>
            @endif
        </x-ss.card>
    </div>
</div>
@endsection
