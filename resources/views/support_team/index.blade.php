{{--
    SUPPORT-001 — SUPPORT TEAMS: a grouping, a membership, and which queue each team answers.

    Recovered decision text (plan section 06-F): «نظام تذاكر، وفرق الدعم وSLA» — a ticket system,
    support teams and an SLA. The assignee and SLA halves landed on 2026-12-05; this is the third.

    WHAT THIS SCREEN SAYS, AND WHY IT SAYS IT IN THAT ORDER. A merchant arrives wanting to know who
    answers what, so the queues come FIRST on every team card and the member list second: the
    routing rule is the decision with consequences tomorrow morning, and the membership is how it
    gets carried out. The team's name is third, because renaming is the one thing nobody needs on
    the way in.

    THERE IS NO TICKET CATEGORY COLUMN, and the screen says so rather than implying a richer rule
    than exists. `App\Support\SupportDesk\SupportSubjectKinds` derives three queues from the two
    columns `support_tickets` actually carries, and each queue's own sentence names the fact that
    puts a ticket there. A merchant who expects to route by topic should read that and know why they
    cannot, instead of hunting for a setting.

    `@extends` + `@section`, NEVER the component-slot shape. `layouts/app.blade.php` is the vendored
    WorkDo layout and holds zero slot references, so a view in that shape renders perfect chrome,
    HTTP 200 and an EMPTY content area — measured in all four language/theme combinations.
    `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on it because the failure is otherwise invisible.

    NOT TAILWIND. The merchant admin is Blade plus the vendored Bootstrap 5 theme plus
    `public/css/store-syria-ds.css`; there is no build, so a utility class written here would not
    paint. Buttons are `ss-btn`, not the host's `btn btn-primary`, which the real contrast harness
    read at 2.58:1 against a 4.5 floor in both dark combinations.

    LOGICAL SPACING ONLY — `ms-`/`me-`, never `ml-`/`mr-`. This screen is read right-to-left by half
    its audience and a physical margin mirrors the wrong way.

    NO INLINE SCRIPT AT ALL, deliberately. Every control here is a form the server validates, so
    there is nothing for JavaScript to do — and the sibling operator screen records what the one
    comment in its script cost: a JavaScript comment that SPELLED OUT an empty Blade echo while
    explaining the rule about Blade inside script compiled to a bare `e()` call and the whole page
    answered HTTP 500, on a message naming neither Blade nor a comment.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Support Teams') }}
@endsection

@section('breadcrumb')
    {{-- No Home item here: the breadcrumb component supplies it, so it cannot drift per screen. --}}
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('support_ticket.index') }}">{{ __('Support Ticket') }}</a></li>
    <li class="ss-breadcrumb__item ss-breadcrumb__item--current" aria-current="page">{{ __('Support Teams') }}</li>
@endsection

@section('content')
<div class="row" data-ss-support-teams>
    <div class="col-12">

        {{-- NO HELP COMPONENT HERE, AND THAT IS NOT AN OMISSION. `x-ss.contextual-help-link` sits in
             `partision/header.blade.php` for every panel screen and resolves its surface SERVER-SIDE
             from the route name, so this screen gained contextual help by one line in
             `ContextualHelp::routeSegments()` and this view is untouched. Putting a second help
             affordance in the body would be a second surface showing the same articles, with its own
             RTL placement and dark-mode contrast to verify — the decision
             `x-ss.contextual-help-link`'s own header records. --}}

        <div class="ss-card">
            <div class="ss-card__body">
                <h2 class="h5 mb-1">{{ __('Who answers which tickets') }}</h2>

                <p class="ss-muted mb-0">
                    {{ __('A team is a group of your own people and the queues they answer. When a ticket arrives it goes to the team that claimed its queue, and if no team claimed it, to the team you mark as answering anything not claimed.') }}
                </p>

                <p class="ss-muted mb-0 mt-2">
                    {{ __('A ticket does not carry a topic, so these three queues are worked out from the ticket itself: whether it names an order, and whether a shopper raised it. There is nothing else to route on.') }}
                </p>
            </div>
        </div>

        {{-- THE QUEUE VOCABULARY, EXPLAINED ONCE rather than repeated inside every team card. With
             twelve teams the same four sentences would otherwise be printed twelve times, which is
             a screen reader hearing them twelve times. --}}
        <div class="ss-card">
            <div class="ss-card__body">
                <h2 class="h6 mb-2">{{ __('The queues') }}</h2>

                <dl class="mb-0">
                    @foreach ($kinds as $kind)
                        <dt class="ss-field__label">{{ __(\App\Support\SupportDesk\SupportSubjectKinds::labelKey($kind)) }}</dt>
                        <dd class="ss-muted mb-2">
                            {{ __(\App\Support\SupportDesk\SupportSubjectKinds::descriptionKey($kind)) }}
                            @if (isset($claimed[$kind]))
                                @php $holderName = null; @endphp
                                @foreach ($teams as $candidate)
                                    @if ($candidate->id === $claimed[$kind])
                                        @php $holderName = $candidate->name; @endphp
                                    @endif
                                @endforeach
                                @if ($holderName !== null)
                                    <strong class="d-block mt-1">{{ __('Answered by :team right now.', ['team' => $holderName]) }}</strong>
                                @endif
                            @else
                                <strong class="d-block mt-1">{{ __('No team has claimed this yet.') }}</strong>
                            @endif
                        </dd>
                    @endforeach
                </dl>
            </div>
        </div>

        @if (count($teams) < $maxTeams)
            <div class="ss-card">
                <div class="ss-card__body">
                    <h2 class="h6 mb-1">{{ __('Add a team') }}</h2>

                    <x-ss.error-summary :errors="$errors" :fieldIds="['name' => 'support_team_name']" />

                    <form method="POST" action="{{ route('support_team.store') }}" class="row g-3 mt-2">
                        @csrf

                        <div class="col-md-8">
                            <label class="ss-field__label" for="support_team_name">{{ __('Team name') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                            <input class="form-control" type="text" maxlength="{{ $nameMax }}"
                                   id="support_team_name" name="name" required aria-required="true"
                                   value="{{ old('name') }}"
                                   aria-describedby="support_team_name_hint">
                            <span class="ss-field__hint d-block" id="support_team_name_hint">
                                {{ __('Your own words — whatever your people already call this desk. You can change it later.') }}
                            </span>
                        </div>

                        <div class="col-md-4 d-flex align-items-end">
                            <button class="ss-btn ss-btn--primary" type="submit">{{ __('Add team') }}</button>
                        </div>
                    </form>
                </div>
            </div>
        @else
            <x-ss.attention>
                {{ __('You already have the most teams a store can have (:count). Delete one to add another.', ['count' => $maxTeams]) }}
            </x-ss.attention>
        @endif

        @if (count($teams) === 0)
            <x-ss.empty
                :title="__('No support teams yet')"
                :body="__('Until you add one, every ticket simply waits for whoever opens the desk. Add a team, choose who is in it, and claim the queues it should answer.')" />
        @endif

        @foreach ($teams as $team)
            <div class="ss-card" data-ss-support-team="{{ $team->id }}">
                <div class="ss-card__body">

                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                        <h2 class="h6 mb-0">{{ $team->name }}</h2>

                        <div>
                            @if (count($team->kinds) === 0)
                                <x-ss.status-badge :tone="'neutral'" :label="__('Answers no queue yet')" />
                            @else
                                @foreach ($team->kinds as $kind)
                                    <x-ss.status-badge :tone="'info'" :label="__(\App\Support\SupportDesk\SupportSubjectKinds::labelKey($kind))" />
                                @endforeach
                            @endif
                        </div>
                    </div>

                    {{-- THE QUEUES FIRST. See this file's header: the routing rule is the decision with
                         consequences, and the membership is how it is carried out. --}}
                    <form method="POST" action="{{ route('support_team.queues', $team->id) }}" class="mt-3">
                        @csrf

                        <fieldset>
                            <legend class="ss-field__label">{{ __('Which queues this team answers') }}</legend>

                            @foreach ($kinds as $kind)
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox"
                                           id="support_team_{{ $team->id }}_kind_{{ \Illuminate\Support\Str::slug($kind) ?: 'fallback' }}"
                                           name="kinds[]" value="{{ $kind }}"
                                           @checked(in_array($kind, $team->kinds, true))>
                                    <label class="form-check-label"
                                           for="support_team_{{ $team->id }}_kind_{{ \Illuminate\Support\Str::slug($kind) ?: 'fallback' }}">
                                        {{ __(\App\Support\SupportDesk\SupportSubjectKinds::labelKey($kind)) }}

                                        @if (isset($claimed[$kind]) && $claimed[$kind] !== $team->id)
                                            {{-- SAID BEFORE THE TICK, NOT AFTER THE SAVE. The service MOVES a
                                                 claimed queue rather than refusing it, so a merchant must be able
                                                 to see that a tick is a move. --}}
                                            <span class="ss-field__hint d-block">
                                                @foreach ($teams as $holder)
                                                    @if ($holder->id === $claimed[$kind])
                                                        {{ __('Currently answered by :team — ticking this moves it here.', ['team' => $holder->name]) }}
                                                    @endif
                                                @endforeach
                                            </span>
                                        @endif
                                    </label>
                                </div>
                            @endforeach
                        </fieldset>

                        <button class="ss-btn ss-btn--secondary mt-2" type="submit">{{ __('Save queues') }}</button>
                    </form>

                    <form method="POST" action="{{ route('support_team.members', $team->id) }}" class="mt-4">
                        @csrf

                        <fieldset>
                            <legend class="ss-field__label">{{ __('Who is in this team') }}</legend>

                            @if (count($colleagues) === 0)
                                <p class="ss-muted mb-0">
                                    {{ __('You have no other panel users yet, so there is nobody to add. Create a user first and they will appear here.') }}
                                </p>
                            @else
                                @foreach ($colleagues as $colleague)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox"
                                               id="support_team_{{ $team->id }}_member_{{ $colleague->id }}"
                                               name="members[]" value="{{ $colleague->id }}"
                                               @checked(in_array((int) $colleague->id, $team->member_ids, true))>
                                        <label class="form-check-label" for="support_team_{{ $team->id }}_member_{{ $colleague->id }}">
                                            {{ $colleague->name }}
                                            <span class="ss-field__hint d-block">{{ $colleague->email }}</span>
                                        </label>
                                    </div>
                                @endforeach
                            @endif
                        </fieldset>

                        @if (count($colleagues) > 0)
                            <button class="ss-btn ss-btn--secondary mt-2" type="submit">{{ __('Save members') }}</button>
                        @endif
                    </form>

                    <div class="d-flex flex-wrap gap-3 align-items-end mt-4">
                        <form method="POST" action="{{ route('support_team.rename', $team->id) }}" class="d-flex gap-2 align-items-end">
                            @csrf

                            <div>
                                <label class="ss-field__label" for="support_team_{{ $team->id }}_name">{{ __('Rename this team') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                <input class="form-control" type="text" maxlength="{{ $nameMax }}"
                                       id="support_team_{{ $team->id }}_name" name="name" required aria-required="true"
                                       value="{{ $team->name }}">
                            </div>

                            <button class="ss-btn ss-btn--secondary" type="submit">{{ __('Rename') }}</button>
                        </form>

                        {{-- THE CONFIRMATION IS THE THEME'S OWN `.show_confirm`, AND THREE DETAILS OF IT
                             ARE LOAD-BEARING RATHER THAN COPIED.

                             `type="button"`, not `type="submit"`: `custom.js` fires SweetAlert
                             ASYNCHRONOUSLY and submits in the `.then()`, so a submit trigger's own
                             default action completes first and the row is deleted whether the merchant
                             answers Yes or No. That handler's F204 note records 65 triggers measured
                             for exactly this, and the two it had to fix.

                             `data-confirm-tone="danger"` opts into the design system's buttons. Without
                             it the confirming button is the vendored `btn btn-danger`, measured at
                             1.04:1 in dark mode — a label a merchant cannot read on the one dialog
                             where reading it matters.

                             THE TRIGGER IS INSIDE THE FORM because the handler takes
                             `$(this).closest("form")`. A button beside the form would open the dialog,
                             find nothing, and silently do nothing on Yes. --}}
                        <form method="POST" action="{{ route('support_team.destroy', $team->id) }}">
                            @csrf
                            @method('DELETE')

                            <button class="ss-btn ss-btn--danger show_confirm" type="button"
                                    data-confirm-tone="danger"
                                    data-confirm="{{ __('Delete this support team?') }}"
                                    data-text="{{ __('Its members and the queues it answers go with it. Any queue it answered falls back to the team that answers anything not claimed, or to nobody if you have not set one.') }}"
                                    data-text-yes="{{ __('Yes, delete it') }}"
                                    data-text-no="{{ __('Keep it') }}">
                                {{ __('Delete team') }}
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        @endforeach

    </div>
</div>
@endsection
