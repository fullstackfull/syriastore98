{{--
    PHASE 06 CTRL-003 / OWNER RULING J46 -- THE OPERATOR WRITES A MERCHANT-READABLE RELEASE NOTE.

    > J46 -- Preserve an operator audit-oriented change record and provide a separate
    > merchant-readable release-notes surface where required by the original plan.

    THE SECOND OF J46's TWO SURFACES, WRITE SIDE. The first is the "Change history" card at the
    bottom of this screen and of `platform/maintenance` and `platform/feature-control`, which reads
    `platform_control_changes` -- the operator's audit record, which no merchant ever sees a row of.
    Both appear on this one page, which is deliberate: an operator publishing a release note should
    be able to see the audit entry it just wrote, and seeing them together is what makes the
    division obvious rather than something a reader has to be told.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view written in the component
    shape renders perfect chrome, HTTP 200 and an EMPTY content area -- measured in all four
    language/theme combinations. tests/Unit/Ui/SlotLayoutViewsRenderTest fails on that shape.

    NOT TAILWIND: `.ss-` classes plus the vendored Bootstrap 5 layout utilities, nothing else.

    BOTH LANGUAGES SIDE BY SIDE, UNRESOLVED, and that is the one thing this screen does that the
    merchant's does not. `ReleaseNotes::published()` falls back from the reader's language to the
    other one, so a merchant never reads an empty note -- which means the operator cannot tell from
    the merchant's screen that one half is missing. This is where they can, so it prints `title_en`
    and `title_ar` as stored and leaves the blank one blank.

    THERE IS NO DELETE, DELIBERATELY. Withdrawing unpublishes and keeps the wording and the date,
    because what the platform told its merchants about a release and when is the record somebody
    asks for afterwards. That is CTRL-004's shape applied to this surface, and ReleaseNotesSurfaceTest
    asserts the absence rather than leaving it to be noticed.

    TWO STATES AND NOT FOUR. An announcement has four (draft, scheduled, live, ended) because
    `is_published` and the window are different questions. A release note has NO window -- a change
    to the product does not stop having happened -- so `released_at` is a DATE THE MERCHANT READS
    rather than a bound on visibility, and the only question is published or not. Stating that here
    because the asymmetry with the neighbouring screen is otherwise a thing somebody will "fix".

    BILINGUAL BY CONSTRUCTION: every string this screen says ITSELF is `__()` and declared in both
    `en.json` and `ar.json`; direction comes from the layout's own `dir`. There is no hard-coded
    direction and no directional margin here.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Release notes') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">{{ __('Release notes') }}</li>
@endsection

@section('content')
@php
    $stateLabels = [
        'draft' => __('Draft — no merchant reads it'),
        'published' => __('Published — every merchant can read it'),
    ];

    $stateTones = ['draft' => 'neutral', 'published' => 'success'];

    $actionLabels = [
        'defined' => __('Written or edited'),
        'published' => __('Published'),
        'withdrawn' => __('Withdrawn'),
    ];

    /* `datetime-local` wants `Y-m-d\TH:i`; the stored value is a Carbon or null. */
    $forInput = fn ($at) => $at === null ? '' : $at->format('Y-m-d\TH:i');
@endphp

<div class="ss-release-notes-admin">

<div class="row">
    <div class="col-12">
        <x-ss.card :title="__('Release notes')"
                   :note="__('What changed in the product, written for merchants to read. Every merchant reads every published note: a release note describes the product, not one account.')">
            <p class="ss-muted">
                {{ __('A note is written first and published second, so a half-written note cannot reach anybody. The release date is the date merchants read; it is not a window, because a change to the product does not stop having happened.') }}
            </p>

            <p class="ss-muted mb-0">
                {{ __('This is not the change history below it. These notes are editorial copy for merchants; the change history is the platform\'s own record of what an operator did, and no merchant reads a line of it.') }}
            </p>
        </x-ss.card>
    </div>
</div>

{{-- ================================ what exists ================================ --}}
<div class="row">
    <div class="col-12">
        <x-ss.card :title="__('Notes')">
            @if ($notes === [])
                <p class="ss-muted">{{ __('No release note has been written yet.') }}</p>
            @else
                <div class="ss-table-wrap">
                    <table class="ss-table">
                        <caption class="ss-visually-hidden">
                            {{ __('Every release note, in both languages as stored, with whether merchants can read it.') }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('English') }}</th>
                                <th scope="col">{{ __('Arabic') }}</th>
                                <th scope="col">{{ __('Release') }}</th>
                                <th scope="col">{{ __('Who can read it') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($notes as $note)
                                <tr>
                                    <th scope="row" lang="en">
                                        @if ($note['title_en'] === '')
                                            <span class="ss-muted">{{ __('Not written in English') }}</span>
                                        @else
                                            {{ $note['title_en'] }}
                                        @endif
                                        @if ($note['body_en'] !== '')
                                            <p class="ss-field__hint ss-announcement__body">{{ $note['body_en'] }}</p>
                                        @endif
                                    </th>
                                    <td lang="ar">
                                        @if ($note['title_ar'] === '')
                                            <span class="ss-muted">{{ __('Not written in Arabic') }}</span>
                                        @else
                                            {{ $note['title_ar'] }}
                                        @endif
                                        @if ($note['body_ar'] !== '')
                                            <p class="ss-field__hint ss-announcement__body">{{ $note['body_ar'] }}</p>
                                        @endif
                                    </td>
                                    <td>
                                        @if ($note['version_label'] !== '')
                                            <code class="ss-code">{{ $note['version_label'] }}</code>
                                        @else
                                            <span class="ss-muted">{{ __('No version named') }}</span>
                                        @endif

                                        <p class="ss-field__hint mb-0">
                                            @if ($note['released_at'] !== null)
                                                {{ $note['released_at']->toDateString() }}
                                            @else
                                                {{ __('No release date given.') }}
                                            @endif
                                        </p>
                                    </td>
                                    <td>
                                        <x-ss.status-badge :tone="$stateTones[$note['state']] ?? 'neutral'"
                                                           :label="$stateLabels[$note['state']] ?? $note['state']" />
                                    </td>
                                </tr>
                                <tr>
                                    <td colspan="4">
                                        {{-- EACH NOTE'S OWN EDIT FORM, PREFILLED, rather than a
                                             separate edit page: four fields and a date do not need
                                             a round trip, and an operator should not lose the list
                                             they were reading. --}}
                                        <form method="POST" action="{{ route('platform.release_notes.apply') }}">
                                            @csrf
                                            <input type="hidden" name="action" value="save">
                                            <input type="hidden" name="id" value="{{ $note['id'] }}">

                                            <div class="d-flex flex-wrap gap-3 align-items-end mb-3">
                                                <div class="ss-field">
                                                    <label class="ss-label" for="rn-t-en-{{ $note['id'] }}" lang="en">
                                                        {{ __('Title in English') }}
                                                    </label>
                                                    <input class="ss-input" id="rn-t-en-{{ $note['id'] }}" type="text"
                                                           name="title_en" maxlength="160" lang="en"
                                                           value="{{ $note['title_en'] }}">
                                                </div>

                                                <div class="ss-field">
                                                    <label class="ss-label" for="rn-t-ar-{{ $note['id'] }}" lang="ar">
                                                        {{ __('Title in Arabic') }}
                                                    </label>
                                                    <input class="ss-input" id="rn-t-ar-{{ $note['id'] }}" type="text"
                                                           name="title_ar" maxlength="160" lang="ar"
                                                           value="{{ $note['title_ar'] }}">
                                                </div>

                                                <div class="ss-field">
                                                    <label class="ss-label" for="rn-v-{{ $note['id'] }}">
                                                        {{ __('Release name') }}
                                                    </label>
                                                    <input class="ss-input" id="rn-v-{{ $note['id'] }}" type="text"
                                                           name="version_label" maxlength="40"
                                                           aria-describedby="rn-v-{{ $note['id'] }}-help"
                                                           value="{{ $note['version_label'] }}">
                                                    <x-ss.field-help :for="'rn-v-' . $note['id']">
                                                        {{ __('Optional. Store Syria does not number its releases, so leave this empty unless this change has a name merchants will recognise.') }}
                                                    </x-ss.field-help>
                                                </div>

                                                <div class="ss-field">
                                                    <label class="ss-label" for="rn-d-{{ $note['id'] }}">
                                                        {{ __('Release date') }}
                                                    </label>
                                                    <input class="ss-input" id="rn-d-{{ $note['id'] }}"
                                                           type="datetime-local" name="released_at"
                                                           value="{{ $forInput($note['released_at']) }}">
                                                </div>
                                            </div>

                                            <div class="ss-field mb-3">
                                                <label class="ss-label" for="rn-b-en-{{ $note['id'] }}" lang="en">
                                                    {{ __('Wording in English') }}
                                                </label>
                                                <textarea class="ss-textarea" id="rn-b-en-{{ $note['id'] }}"
                                                          name="body_en" rows="3" maxlength="20000"
                                                          lang="en">{{ $note['body_en'] }}</textarea>
                                            </div>

                                            <div class="ss-field mb-3">
                                                <label class="ss-label" for="rn-b-ar-{{ $note['id'] }}" lang="ar">
                                                    {{ __('Wording in Arabic') }}
                                                </label>
                                                <textarea class="ss-textarea" id="rn-b-ar-{{ $note['id'] }}"
                                                          name="body_ar" rows="3" maxlength="20000"
                                                          lang="ar">{{ $note['body_ar'] }}</textarea>
                                            </div>

                                            <button type="submit" class="ss-btn ss-btn--secondary ss-btn--sm">
                                                {{ __('Save this note') }}
                                            </button>
                                        </form>

                                        {{-- PUBLISH AND WITHDRAW ARE THEIR OWN FORMS, so neither
                                             carries the edit fields. A single form with three
                                             submit buttons would publish whatever was in the boxes
                                             at the time, which is not what "publish" says. --}}
                                        <div class="d-flex flex-wrap gap-3 align-items-end">
                                            @if ($note['is_published'])
                                                <form method="POST" action="{{ route('platform.release_notes.apply') }}">
                                                    @csrf
                                                    <input type="hidden" name="action" value="withdraw">
                                                    <input type="hidden" name="id" value="{{ $note['id'] }}">
                                                    <button type="submit" class="ss-btn ss-btn--danger-quiet ss-btn--sm">
                                                        {{ __('Withdraw') }}
                                                    </button>
                                                </form>
                                            @else
                                                <form method="POST" action="{{ route('platform.release_notes.apply') }}">
                                                    @csrf
                                                    <input type="hidden" name="action" value="publish">
                                                    <input type="hidden" name="id" value="{{ $note['id'] }}">
                                                    <button type="submit" class="ss-btn ss-btn--primary ss-btn--sm">
                                                        {{ __('Publish') }}
                                                    </button>
                                                </form>
                                            @endif
                                        </div>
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
<!-- ss-release-notes-admin-list-end -->

{{-- ================================ write a new one ================================ --}}
<div class="row">
    <div class="col-12">
        <x-ss.card :title="__('Write a release note')"
                   :note="__('A new note is saved as a draft. No merchant reads it until it is published.')">
            <form method="POST" action="{{ route('platform.release_notes.apply') }}">
                @csrf
                <input type="hidden" name="action" value="save">

                <div class="d-flex flex-wrap gap-3 align-items-end mb-3">
                    <div class="ss-field">
                        <label class="ss-label" for="rn-new-title-en" lang="en">{{ __('Title in English') }}</label>
                        <input class="ss-input" id="rn-new-title-en" type="text" name="title_en" maxlength="160" lang="en">
                    </div>

                    <div class="ss-field">
                        <label class="ss-label" for="rn-new-title-ar" lang="ar">{{ __('Title in Arabic') }}</label>
                        <input class="ss-input" id="rn-new-title-ar" type="text" name="title_ar" maxlength="160" lang="ar">
                    </div>

                    <div class="ss-field">
                        <label class="ss-label" for="rn-new-version">{{ __('Release name') }}</label>
                        <input class="ss-input" id="rn-new-version" type="text" name="version_label" maxlength="40"
                               aria-describedby="rn-new-version-help">
                        <x-ss.field-help for="rn-new-version">
                            {{ __('Optional. Store Syria does not number its releases, so leave this empty unless this change has a name merchants will recognise.') }}
                        </x-ss.field-help>
                    </div>

                    <div class="ss-field">
                        <label class="ss-label" for="rn-new-date">{{ __('Release date') }}</label>
                        <input class="ss-input" id="rn-new-date" type="datetime-local" name="released_at">
                    </div>
                </div>

                <div class="ss-field mb-3">
                    <label class="ss-label" for="rn-new-body-en" lang="en">{{ __('Wording in English') }}</label>
                    <textarea class="ss-textarea" id="rn-new-body-en" name="body_en" rows="3" maxlength="20000" lang="en"></textarea>
                </div>

                <div class="ss-field mb-3">
                    <label class="ss-label" for="rn-new-body-ar" lang="ar">{{ __('Wording in Arabic') }}</label>
                    <textarea class="ss-textarea" id="rn-new-body-ar" name="body_ar" rows="3" maxlength="20000" lang="ar"></textarea>
                </div>

                <p class="ss-field__hint">
                    {{ __('A title in one language is enough: a merchant whose language is missing reads the other one rather than nothing.') }}
                </p>

                <button type="submit" class="ss-btn ss-btn--primary">{{ __('Save as a draft') }}</button>
            </form>
        </x-ss.card>
    </div>
</div>

{{-- ================================ the change log, this subject only ================================ --}}
<div class="row">
    <div class="col-12">
        <x-ss.card :title="__('Change history')"
                   :note="__('What was written, published and withdrawn, and by whom. The platform only ever adds entries here: no screen edits or deletes one. That is a record the platform keeps, not a guarantee the database itself enforces.')">
            @if ($changes->isEmpty())
                <p class="ss-muted">{{ __('Nothing has been changed yet.') }}</p>
            @else
                <div class="ss-table-wrap">
                    <table class="ss-table">
                        <caption class="ss-visually-hidden">
                            {{ __('Every change made to the platform\'s release notes, newest first.') }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('When') }}</th>
                                <th scope="col">{{ __('What') }}</th>
                                <th scope="col">{{ __('By whom') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($changes as $change)
                                <tr>
                                    <td>{{ $change->created_at === null ? '—' : $change->created_at->toDateTimeString() }}</td>
                                    <td>
                                        {{ $actionLabels[$change->action] ?? $change->action }}
                                        <br>
                                        <code class="ss-code">{{ $change->subject_key }}</code>
                                    </td>
                                    <td>
                                        @if ($change->actor_name === null)
                                            <span class="ss-muted">{{ __('Not a signed-in operator') }}</span>
                                        @else
                                            {{ $change->actor_name }}
                                        @endif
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

</div>
<!-- ss-release-notes-admin-end -->
@endsection
