{{--
    SUPPORT-001 — THE SUPPORT QUEUE: what this desk owes this morning, and who owes it.

    Recovered decision text (plan section 06-F): «نظام تذاكر، وفرق الدعم وSLA» — a ticket system,
    support teams and an SLA. The assignee, the SLA and the teams landed first and all three were
    visible ONE TICKET AT A TIME. Nothing told a merchant which tickets nobody owned, which had
    blown their deadline, or which belonged to a colleague who has since left.

    WHAT THIS SCREEN SAYS, IN THIS ORDER, AND THE ORDER IS A DECISION. The attention block first,
    because a merchant opens a queue to find out what is wrong; then the hand-over, because a
    departed colleague's tickets are the one problem the queue can fix in one action; then the work
    itself, grouped by the team that owes it. The teams screen is linked and not duplicated.

    EVERY FIGURE ON THIS SCREEN IS PRINTED BESIDE THE SENTENCE IT JUSTIFIES, and both are asserted.
    A screen that prints a number next to a derived verdict and is only tested on the verdict leaves
    the number free to be wrong — measured on the operator approvals screen, where a fabricated
    eligibility count survived a mutation because "Not ready" came from a boolean and the number came
    from the measurement.

    @extends + @section, NEVER the component-slot shape. `layouts/app.blade.php` is the vendored
    WorkDo layout and holds zero slot references, so a view in that shape renders perfect chrome,
    HTTP 200 and an EMPTY content area — measured in all four language/theme combinations.
    `tests/Unit/Ui/SlotLayoutViewsRenderTest` fails on it because the failure is otherwise invisible.

    NOT TAILWIND. The merchant admin is Blade plus the vendored Bootstrap 5 theme plus
    `public/css/store-syria-ds.css`; there is no build, so a utility class written here would not
    paint. Buttons are `ss-btn`, not the host's `btn btn-primary`, which the real contrast harness
    read at 2.58:1 against a 4.5 floor in both dark combinations.

    LOGICAL SPACING ONLY — `ms-`/`me-`, never `ml-`/`mr-`. Half this screen's audience reads it
    right-to-left and a physical margin mirrors the wrong way.

    NO INLINE SCRIPT. Every control is a form the server validates. The sibling operator screen
    records what the one comment in its script cost: a JavaScript comment that spelled out a Blade
    echo while explaining the rule about Blade inside script compiled to a bare `e()` call and the
    page answered HTTP 500, on a message naming neither Blade nor a comment.
--}}
@extends('layouts.app')

@section('page-title')
    {{ __('Support Queue') }}
@endsection

@section('breadcrumb')
    {{-- No Home item: the breadcrumb component supplies it, so it cannot drift per screen. --}}
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('support_ticket.index') }}">{{ __('Support Ticket') }}</a></li>
    <li class="ss-breadcrumb__item ss-breadcrumb__item--current" aria-current="page">{{ __('Support Queue') }}</li>
@endsection

@section('content')
@php
    /*
     * THE SLA VOCABULARY, ONCE. The keys are `SupportTicketAssignments::STATES` and the tones are
     * the design system's, mapped here rather than in the service because a colour is a view
     * decision — the ticket screen maps the same six states the same way.
     */
    $ssSlaLabels = [
        'unassigned' => [__('Not assigned'), 'neutral'],
        'no_target' => [__('No deadline'), 'neutral'],
        'pending' => [__('Due'), 'info'],
        'breached' => [__('Late'), 'danger'],
        'met' => [__('Answered in time'), 'success'],
        'missed' => [__('Answered late'), 'warning'],
    ];
    $ssCounts = $queue['counts'];
    $ssAttention = $ssCounts['unassigned'] + $ssCounts['breached'] + $ssCounts['departed'];
@endphp

<div class="row" data-ss-support-queue>
    <div class="col-12">

        {{-- NO HELP COMPONENT IN THE BODY. `x-ss.contextual-help-link` sits in
             `partision/header.blade.php` for every panel screen and resolves its surface SERVER-SIDE
             from the route name, so this screen gained contextual help by one line in
             `ContextualHelp::routeSegments()` and this view is untouched. A second help affordance
             here would be a second surface showing the same articles, with its own RTL placement and
             dark-mode contrast to verify. --}}

        <div class="ss-card">
            <div class="ss-card__body">
                <h2 class="h5 mb-1">{{ __('What your desk owes') }}</h2>

                <p class="ss-muted mb-0">
                    {{ __('Every ticket that is still open, grouped by the team whose queue it belongs to. Late tickets come first inside each group, then the ones nobody owns.') }}
                </p>

                @if (! $queue['assignments_available'])
                    {{-- THE CAPABILITY IS ASKED FOR RATHER THAN ASSUMED: the migration that creates
                         `support_ticket_assignments` is CLAUDE.md §2's owner escalation and may not have
                         run. The list still works and says what it cannot show, rather than answering
                         HTTP 500 on a merchant's own desk. --}}
                    <p class="ss-muted mb-0 mt-2" data-ss-queue-unavailable="assignments">
                        {{ __('Owners and response deadlines are not available on this installation, so this list shows the tickets only.') }}
                    </p>
                @endif

                @if (! $queue['teams_available'])
                    <p class="ss-muted mb-0 mt-2" data-ss-queue-unavailable="teams">
                        {{ __('Support teams are not available on this installation, so every ticket is listed together rather than by team.') }}
                    </p>
                @endif
            </div>
        </div>

        @if ($ssAttention > 0)
            {{-- RENDERED ONLY WHEN THERE IS SOMETHING IN IT, which is the component's own stated
                 rule: a permanent "0 items need attention" panel teaches merchants to stop looking
                 at this part of the screen. --}}
            <x-ss.attention :title="__('Needs a person today')"
                            :severity="$ssCounts['breached'] > 0 ? 'danger' : 'warning'">
                @if ($ssCounts['breached'] > 0)
                    <x-ss.attention-item :count="$ssCounts['breached']"
                                         :text="__('past the response deadline you set. Answering now does not clear the record of a late reply.')" />
                @endif

                @if ($ssCounts['unassigned'] > 0)
                    <x-ss.attention-item :count="$ssCounts['unassigned']"
                                         :text="__('with nobody named as the owner, so they wait for whoever opens the desk next.')" />
                @endif

                @if ($ssCounts['departed'] > 0)
                    <x-ss.attention-item :count="$ssCounts['departed']"
                                         :text="__('held by somebody who is no longer on this desk. Hand them to a colleague below.')" />
                @endif
            </x-ss.attention>
        @endif

        @if (count($queue['departed']) > 0)
            <div class="ss-card" data-ss-queue-departed>
                <div class="ss-card__body">
                    <h2 class="h6 mb-1">{{ __('Tickets held by somebody who has left') }}</h2>

                    {{-- THE SENTENCE SAYS WHAT THE PRODUCT DOES AND WHAT IT DOES NOT, because the
                         absence of a cascade is deliberate: removing a colleague from a team does not
                         move their tickets, since silently reassigning a merchant's work would be a
                         decision nobody authorised. Saying so is the difference between a state and a
                         bug. --}}
                    <p class="ss-muted">
                        {{ __('When somebody leaves a team, or their panel user is deleted, the tickets they owned stay theirs — nothing moves on its own, because moving a colleague\'s work without being asked is not ours to do. Hand them over here. The response deadline on each ticket is left exactly as it is.') }}
                    </p>

                    @foreach ($queue['departed'] as $ssDeparted)
                        <div class="border-top pt-3 mt-3" data-ss-queue-departed-person="{{ $ssDeparted->id }}">
                            <p class="mb-2">
                                <strong>{{ $ssDeparted->name ?? __('Unknown') }}</strong>
                                <span class="ss-muted">
                                    {{ trans_choice('{1} holds one ticket.|[2,*] holds :count tickets.', $ssDeparted->count, ['count' => $ssDeparted->count]) }}
                                </span>
                            </p>

                            @if (count($colleagues) > 0 && $queue['assignments_available'])
                                <form method="POST" action="{{ route('support_queue.reassign') }}" class="row g-2 align-items-end">
                                    @csrf
                                    <input type="hidden" name="from" value="{{ $ssDeparted->id }}">

                                    <div class="col-md-6">
                                        <label class="ss-field__label" for="ss_queue_to_{{ $ssDeparted->id }}">{{ __('Hand these tickets to') }}</label><span class="ss-label__required" aria-hidden="true">*</span>
                                        <select class="form-control" id="ss_queue_to_{{ $ssDeparted->id }}" name="to" required aria-required="true">
                                            <option value="">{{ __('Choose a colleague') }}</option>
                                            @foreach ($colleagues as $ssColleague)
                                                <option value="{{ $ssColleague->id }}">{{ $ssColleague->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <div class="col-md-6">
                                        <button class="ss-btn ss-btn--primary" type="submit">{{ __('Hand over') }}</button>
                                    </div>
                                </form>
                            @else
                                <p class="ss-muted mb-0">
                                    {{ __('You have no other panel users to hand these to. Create a user first and they will appear here.') }}
                                </p>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="ss-card">
            <div class="ss-card__body">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h2 class="h6 mb-0">
                        {{ trans_choice('{0} No open tickets|{1} One open ticket|[2,*] :count open tickets', $ssCounts['total'], ['count' => $ssCounts['total']]) }}
                    </h2>

                    <div class="d-flex flex-wrap gap-2">
                        @if ($includeSolved)
                            <a class="ss-btn ss-btn--secondary ss-btn--sm" href="{{ route('support_queue.index') }}">{{ __('Hide solved tickets') }}</a>
                        @else
                            <a class="ss-btn ss-btn--secondary ss-btn--sm" href="{{ route('support_queue.index', ['include' => 'solved']) }}">
                                {{ trans_choice('{0} Show solved tickets|{1} Show the one solved ticket|[2,*] Show :count solved tickets', $queue['solved_hidden'], ['count' => $queue['solved_hidden']]) }}
                            </a>
                        @endif

                        @if ($teamsScreen)
                            <a class="ss-btn ss-btn--secondary ss-btn--sm" href="{{ route('support_team.index') }}">{{ __('Support Teams') }}</a>
                        @endif
                    </div>
                </div>

                @if ($queue['truncated'])
                    <p class="ss-muted mb-0 mt-2" data-ss-queue-truncated>
                        {{ __('This list shows the most recent :count tickets. There are more.', ['count' => \App\Services\SupportQueue::LIMIT]) }}
                    </p>
                @endif
            </div>
        </div>

        @if (count($queue['groups']) === 0)
            <x-ss.empty
                :title="__('Nothing is waiting')"
                :body="__('No open tickets on this desk. Solved tickets are hidden — use the button above to see them.')" />
        @endif

        @foreach ($queue['groups'] as $ssGroup)
            <div class="ss-card" data-ss-queue-group="{{ $ssGroup->team_id ?? 'none' }}">
                <div class="ss-card__body">

                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                        <h2 class="h6 mb-0">
                            {{ $ssGroup->name ?? __('No team answers these yet') }}
                        </h2>

                        <div>
                            @foreach ($ssGroup->kinds as $ssKind)
                                <x-ss.status-badge tone="info" :label="$kindLabels[$ssKind] ?? $ssKind" />
                            @endforeach
                        </div>
                    </div>

                    @if ($ssGroup->team_id === null)
                        {{-- THE UNROUTED GROUP IS LAST AND SAYS WHY IT EXISTS. A ticket no team claims is
                             not more urgent than a late one; it is a gap in the merchant's ROUTING, which
                             is one setting to change rather than work to do this morning. --}}
                        <p class="ss-muted mb-0 mt-1">
                            {{ __('No team has claimed the queue these belong to, and no team answers whatever is not claimed, so they wait for whoever opens the desk.') }}
                            @if ($teamsScreen)
                                <a href="{{ route('support_team.index') }}">{{ __('Choose who answers them') }}</a>
                            @endif
                        </p>
                    @endif

                    <div class="table-responsive mt-3">
                        <table class="table ss-table mb-0">
                            <caption class="visually-hidden">
                                {{ __('Open tickets in this queue, the person who owns each one, and where it stands against its response deadline.') }}
                            </caption>

                            <thead>
                                <tr>
                                    <th scope="col">{{ __('Ticket') }}</th>
                                    <th scope="col">{{ __('Title') }}</th>
                                    <th scope="col">{{ __('Queue') }}</th>
                                    <th scope="col">{{ __('Status') }}</th>
                                    <th scope="col">{{ __('Assigned To') }}</th>
                                    <th scope="col">{{ __('Response deadline') }}</th>
                                </tr>
                            </thead>

                            <tbody>
                                @foreach ($ssGroup->tickets as $ssTicket)
                                    @php
                                        [$ssSlaLabel, $ssSlaTone] = $ssSlaLabels[$ssTicket->sla_state] ?? $ssSlaLabels['unassigned'];
                                    @endphp
                                    <tr data-ss-queue-ticket="{{ $ssTicket->id }}">
                                        {{-- `<th scope="row">` AND NOT A `<td>`: the ticket reference is this row's
                                             header, so a screen reader announces it with every cell that follows.
                                             A mutation dropping the scope is caught by the accessibility suite. --}}
                                        <th scope="row">
                                            <a href="{{ route('support_ticket.edit', $ssTicket->id) }}">
                                                #{{ $ssTicket->reference !== '' ? $ssTicket->reference : $ssTicket->id }}
                                            </a>
                                        </th>
                                        <td>{{ $ssTicket->title }}</td>
                                        <td>{{ $kindLabels[$ssTicket->kind] ?? $ssTicket->kind }}</td>
                                        <td class="text-capitalize">{{ __($ssTicket->status) }}</td>
                                        <td>
                                            @if ($ssTicket->assignee_id === null)
                                                <span class="ss-muted">{{ __('Not assigned') }}</span>
                                            @else
                                                {{ $ssTicket->assignee_name ?? __('Unknown') }}
                                                @if ($ssTicket->departed)
                                                    <x-ss.status-badge tone="warning" :label="__('No longer on this desk')" class="d-inline-block mt-1" />
                                                @endif
                                            @endif
                                        </td>
                                        <td>
                                            <x-ss.status-badge :tone="$ssSlaTone" :label="$ssSlaLabel" />
                                            @if ($ssTicket->due_at !== null)
                                                <span class="ss-muted d-block ss-num">{{ $ssTicket->due_at->format('Y-m-d H:i') }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endforeach

    </div>
</div>
@endsection
