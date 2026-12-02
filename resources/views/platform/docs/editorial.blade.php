{{--
    GAP-107 (P03-D-04) — WHERE EVERY DOCUMENTATION ARTICLE IS IN THE PIPELINE.

    `@extends` + `@section`, NEVER the `<x-*-layout>` slot shape. `layouts/app.blade.php` is the
    vendored WorkDo layout and contains zero `$slot` references, so a view written in the component
    shape renders perfect chrome, HTTP 200 and an EMPTY content area — measured, in all four
    language/theme combinations. tests/Unit/Ui/SlotLayoutViewsRenderTest fails on that shape because
    the failure is otherwise invisible.

    ONE ROW PER ARTICLE, NOT PER FILE, with a column per language. The question this screen answers
    is "is this article live, and is its Arabic as far along as its English" — a row per file would
    list every article twice and leave the reader to pair them up.

    THE SCREEN IS READ-ONLY AND THAT IS THE DESIGN, NOT A MISSING FEATURE. An article changes state
    when somebody edits the `status` line in `resources/docs/<locale>/...` and that change is
    reviewed and deployed. A button here would rewrite a container filesystem the next deploy
    replaces. `DocumentationStatus` and PHASE-03-DOCS-EDITORIAL-WORKFLOW.md both say so at length,
    and the note under the heading says it to the person looking at the screen.

    BILINGUAL BY CONSTRUCTION: every string is `__()` and direction comes from the layout's own
    `dir`, so there is no hard-coded ltr/rtl and no directional margin in this file. The one
    exception is the per-language cell, which carries `lang` and `dir` for its OWN language because
    an Arabic title inside an English page (and the reverse) is exactly what this screen shows.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Documentation editorial') }}
@endsection

@section('breadcrumb')
    <li aria-current="page" class="ss-breadcrumb__item">
        {{ __('Documentation editorial') }}
    </li>
@endsection

@section('content')
<div class="row">
    <div class="col-12">
        {{-- ONE NOTE AND NOT TWO. It has to carry both facts a reader of this screen needs -- that
             only published articles are public, and that the screen reports the state rather than
             changing it -- and every sentence here is a string somebody has to translate. --}}
        <x-ss.card :title="__('Documentation editorial')"
                   :note="__('Every help article and the state it is in. Only published articles are visible to readers; an article changes state when that change is reviewed and deployed.')">

            <p class="ss-muted">
                @foreach ($states as $state)
                    <span class="ss-badge {{ \App\Support\Docs\DocumentationStatus::badgeModifier($state) }}">
                        {{ __(\App\Support\Docs\DocumentationStatus::label($state)) }}
                    </span>
                    <span class="ss-num">{{ $counts[$state] ?? 0 }}</span>
                @endforeach
            </p>

            @if (count($rows) === 0)
                {{-- `Nothing published yet` rather than a new string: it already exists in both
                     language files, and this branch is unreachable while the corpus has articles
                     (`DocumentationLibraryTest` asserts it has at least 40 files). A defensive
                     branch is not worth a translation nobody will ever read. --}}
                <x-ss.empty :title="__('Nothing published yet')" />
            @else
                <div class="ss-table-wrap">
                    <table class="ss-table">
                        <caption class="ss-visually-hidden">
                            {{ __('Every documentation article, with its editorial state in each language.') }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Category') }}</th>
                                <th scope="col">{{ __('Title') }}</th>
                                {{-- A LANGUAGE IS NAMED IN ITS OWN LANGUAGE, which is both the
                                     better convention and two translation keys nobody has to
                                     write. The site chrome's own language switch does the same
                                     (`platform/layout.blade.php`), so the two agree. --}}
                                @foreach (\App\Support\Docs\DocumentationLibrary::LOCALES as $locale)
                                    <th scope="col" lang="{{ $locale }}">
                                        {{ $locale === 'ar' ? 'العربية' : 'English' }}
                                    </th>
                                @endforeach
                                {{-- I19. THE REVIEW STATE, WHICH IS NOT THE PUBLICATION STATE.
                                     The two language columns above say what the FILE declares;
                                     this says whether a reviewer has signed off the wording that
                                     is there now. An approval recorded against a revision that has
                                     since changed reads as out of date rather than as an approval,
                                     which is the whole reason the record stores a content hash. --}}
                                <th scope="col">{{ __('Reviewed') }}</th>
                                <th scope="col">{{ __('Last Updated') }}</th>
                                <th scope="col">{{ __('Version') }}</th>
                                <th scope="col">{{ __('Preview') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <td>{{ $row['categoryTitle'] }}</td>

                                    {{-- `<th scope="row">` because the title is what identifies the
                                         row; a screen reader then announces it with every cell. --}}
                                    <th scope="row">
                                        {{ $row['title'] }}
                                        <span class="d-block ss-muted"><bdi dir="ltr">{{ $row['id'] }}</bdi></span>
                                    </th>

                                    @foreach (\App\Support\Docs\DocumentationLibrary::LOCALES as $locale)
                                        @php($article = $row['locales'][$locale] ?? null)
                                        <td lang="{{ $locale }}" dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}">
                                            @if ($article === null)
                                                {{-- A translation that does not exist yet. The reader
                                                     of that language is served the English text with
                                                     a notice, so this is a gap and not a failure. --}}
                                                <span class="ss-badge ss-badge--danger">{{ __('Not translated') }}</span>
                                            @else
                                                <span class="ss-badge {{ \App\Support\Docs\DocumentationStatus::badgeModifier($article['status']) }}">
                                                    {{ __(\App\Support\Docs\DocumentationStatus::label($article['status'])) }}
                                                </span>
                                            @endif
                                        </td>
                                    @endforeach

                                    <td>
                                        {{-- THREE STATES PER LANGUAGE AND A WORD FOR EACH, because
                                             a boolean would make "nobody has looked at this" and
                                             "a reviewer asked for changes" the same cell -- which
                                             is the distinction a person about to publish most
                                             needs. Colour carries nothing alone: each badge has its
                                             own text. --}}
                                        @foreach ($reviewLocales as $locale)
                                            @php($state = $row['reviewed'][$locale] ?? null)
                                            @if ($row['locales'][$locale] !== null)
                                                <span class="d-block" lang="{{ $locale }}">
                                                    @if ($state === true)
                                                        <span class="ss-badge ss-badge--success">{{ __('Approved as it stands') }}</span>
                                                    @elseif ($state === false)
                                                        <span class="ss-badge ss-badge--warning">{{ __('Not approved as it stands') }}</span>
                                                    @else
                                                        <span class="ss-badge ss-badge--info">{{ __('No review recorded') }}</span>
                                                    @endif
                                                </span>
                                            @endif
                                        @endforeach
                                    </td>

                                    @php($primary = $row['locales'][\App\Support\Docs\DocumentationLibrary::LOCALES[0]] ?? null)

                                    <td>
                                        @if ($primary && $primary['updated'] !== '')
                                            <time datetime="{{ $primary['updated'] }}"><bdi>{{ \App\Support\TimelineMoment::formatDate($primary['updated']) ?: $primary['updated'] }}</bdi></time>
                                        @else
                                            <span class="ss-muted">{{ __('Not set') }}</span>
                                        @endif
                                    </td>

                                    <td>
                                        @if ($primary && $primary['version'] !== '')
                                            <span dir="ltr">{{ $primary['version'] }}</span>
                                        @else
                                            <span class="ss-muted">{{ __('Not set') }}</span>
                                        @endif
                                    </td>

                                    <td>
                                        {{-- The link text names the article, so a screen-reader user
                                             moving between links does not hear "Preview" nine times
                                             with no way to tell them apart. --}}
                                        <a href="{{ route('platform.documentation.preview', [$row['category'], $row['slug']]) }}">
                                            {{ __('Preview') }}
                                            <span class="ss-visually-hidden">{{ $row['title'] }}</span>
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
<!-- ss-docs-editorial-list-end -->

{{-- ====================== I19: DELEGATION, OPERATOR ONLY ======================

     A DELEGATE SEES NEITHER THE LIST NOR THE FORM, and `canDelegate` is false for them. Who else
     may read the platform's unreleased content is the operator's business: a reviewer who could
     read this list would learn the names of their colleagues on the platform's side, which is
     J47's posture about internal facts applied one surface over. The controller passes an empty
     `delegations` array for a delegate as well, so the absence does not rest on the view alone.

     NO NAME IS SUGGESTED ANYWHERE IN THIS FORM. The ruling says "The owner will assign actual
     people later. Do not invent named personnel", so the field takes a user id the operator looks
     up and the note is their own words. There is no placeholder name, no example and no default.
--}}
@if ($canDelegate)
<div class="row">
    <div class="col-12">
        <x-ss.card :title="__('Who may read unpublished articles')"
                   :note="__('The platform operator always can. Anybody else needs a delegation here AND the Review Documentation permission on one of their roles: a delegation on its own grants nothing, and neither does the permission.')">
            @if ($delegations === [])
                <p class="ss-muted">{{ __('Nobody has been delegated. Only the platform operator can read unpublished articles.') }}</p>
            @else
                <div class="ss-table-wrap">
                    <table class="ss-table">
                        <caption class="ss-visually-hidden">
                            {{ __('Every documentation delegation, live and revoked, newest first.') }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('Reviewer') }}</th>
                                <th scope="col">{{ __('Language') }}</th>
                                <th scope="col">{{ __('State') }}</th>
                                <th scope="col">{{ __('Note') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($delegations as $delegation)
                                <tr>
                                    <th scope="row">
                                        @if ($delegation['reviewer_name'] === '')
                                            <span class="ss-muted">{{ __('That account no longer exists') }}</span>
                                        @else
                                            {{ $delegation['reviewer_name'] }}
                                        @endif
                                        {{-- `<bdi>` WITH NO `dir`, UNLIKE THE ARTICLE ID ABOVE IT,
                                             AND THE DIFFERENCE IS THE CONTENT. That one is an ASCII
                                             PATH (`category/slug`) whose slashes and letters have a
                                             fixed direction; this is a bare integer, which `<bdi>`
                                             already isolates from the Arabic around it. A fourth
                                             hard-coded direction would also have moved
                                             DocumentationEditorialScreenContractTest's limit for no
                                             reason its own docblock could give. --}}
                                        <span class="d-block ss-muted"><bdi>{{ $delegation['reviewer_id'] }}</bdi></span>
                                    </th>
                                    <td>
                                        @if ($delegation['locale'] === '*')
                                            {{ __('Both languages') }}
                                        @elseif ($delegation['locale'] === 'ar')
                                            <span lang="ar">العربية</span>
                                        @else
                                            <span lang="en">English</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if ($delegation['is_live'])
                                            <x-ss.status-badge tone="success" :label="__('Can read unpublished articles')" />
                                            <form method="POST" action="{{ route('platform.documentation.delegate') }}" class="mt-2">
                                                @csrf
                                                <input type="hidden" name="action" value="revoke">
                                                <input type="hidden" name="delegation_id" value="{{ $delegation['id'] }}">
                                                <button type="submit" class="ss-btn ss-btn--danger-quiet ss-btn--sm">
                                                    {{ __('Revoke') }}
                                                </button>
                                            </form>
                                        @else
                                            {{-- REVOKED ROWS ARE KEPT AND SHOWN. A screen that
                                                 listed only live grants would answer "nobody" after
                                                 a revocation, which is the same answer as "nobody
                                                 was ever delegated" and a different fact. --}}
                                            <x-ss.status-badge tone="neutral" :label="__('Revoked')" />
                                        @endif
                                    </td>
                                    <td>{{ $delegation['note'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <form method="POST" action="{{ route('platform.documentation.delegate') }}" class="mt-3">
                @csrf
                <input type="hidden" name="action" value="grant">

                <div class="d-flex flex-wrap gap-3 align-items-end">
                    <div class="ss-field">
                        <label class="ss-label" for="deleg-user">{{ __('User number') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                        <input class="ss-input" id="deleg-user" type="number" name="reviewer_id" min="1"
                               aria-describedby="deleg-user-help" required>
                        <x-ss.field-help for="deleg-user">
                            {{ __('The number of an existing user account. Store Syria does not choose who reviews documentation; that is for you to decide.') }}
                        </x-ss.field-help>
                    </div>

                    <div class="ss-field">
                        <label class="ss-label" for="deleg-locale">{{ __('Language they review') }}</label>
                        <select class="ss-select" id="deleg-locale" name="locale"
                                aria-describedby="deleg-locale-help">
                            @foreach ($delegationLocales as $locale)
                                <option value="{{ $locale }}">
                                    @if ($locale === '*')
                                        {{ __('Both languages') }}
                                    @elseif ($locale === 'ar')
                                        {{ __('Arabic only') }}
                                    @else
                                        {{ __('English only') }}
                                    @endif
                                </option>
                            @endforeach
                        </select>
                        <x-ss.field-help for="deleg-locale">
                            {{ __('A reviewer delegated for one language cannot open the other language\'s drafts.') }}
                        </x-ss.field-help>
                    </div>

                    <div class="ss-field">
                        <label class="ss-label" for="deleg-note">{{ __('Note') }}</label>
                        <input class="ss-input" id="deleg-note" type="text" name="note" maxlength="255">
                    </div>

                    <button type="submit" class="ss-btn ss-btn--primary">{{ __('Delegate review') }}</button>
                </div>
            </form>
        </x-ss.card>
    </div>
</div>
@endif
<!-- ss-docs-editorial-end -->
@endsection
