{{--
    The support ticket desk, on the design system.
    =============================================================================================

    `P2.5-F-02 (aiming list)`. This screen carried ZERO design-system composition: every container
    was a host `.card`, every card title an `<h6>`, every status a raw Bootstrap `.badge bg-*`, and
    the two definition lists a `<dl class="row">` of grid columns. What follows is what a merchant
    actually experienced, MEASURED before anything was changed -- and measured across the real
    cascade in load order (`style[-dark].css` -> `custom.css` -> `store-syria-a11y.css` ->
    `store-syria-ds.css`), with the winning declaration identified, NOT read off the host theme's
    own rule. That distinction cost two findings that looked real and were not:

      * `.btn-info` / `.btn-success` on the STATUS CONTROL measured 2.52:1 and 1.88-2.16:1 against
        the host's declarations -- and both are ALREADY repaired, by
        `store-syria-ds.css`'s `--ss-cyan-900` and `--ss-success-fg` arms. No defect, no change.
      * `{{ Form::label(..., ['class' => 'form-label text-dark']) }}` elsewhere in the admin reads
        1.11:1 in dark against `.text-dark`'s own value -- and `custom.css`'s P2.5-A-05 arm
        (`html[data-ss-theme="dark"] body .text-dark`) already lifts it to 12.39:1.

    SO THE BEFORES BELOW ARE THE ONES THAT SURVIVED THAT CHECK.

    (1) THE "OVERDUE" SLA BADGE IS 1.03:1 IN THE DARK SCHEME. `.badge.bg-danger` composites
        `rgba(255,174,189,0.41)` over the dark card `#292A33` -> `rgb(129,96,108)` and then puts
        `color: #d80027 !important` on it. Nothing in `custom.css`, `store-syria-a11y.css` or
        `store-syria-ds.css` carries a `.bg-danger` colour arm, so that IS the winner. It is the
        one state a support desk exists to surface. (Light: 4.26:1, also under AA.)

    (2) THE "ON HOLD" TICKET BADGE IS 1.68:1 IN THE LIGHT SCHEME. `.badge.bg-warning` composites
        `#f4b41a` at alpha `0x26` over white -> `rgb(253,244,221)`, text `#f4b41a !important`.
        The same pair carried the SLA state `missed`, which `SUPPORT-002` wrote as
        `'bg-warning text-dark'` -- and `text-dark` LOSES there: `.text-dark` is declared at
        `style.css:9424` and `.bg-warning` at `:9508`, both `!important`, both (0,1,0), so the
        later one wins and the explicit ink does nothing in the one scheme that needed it. In dark
        the P2.5-A-05 arm is more specific and that single state was fine.

    (3) "CLOSED" AND "SOLVED" ARE WHITE ON THE MERCHANT'S OWN BRAND FILL, in BOTH schemes, and
        4 of the 10 shipped presets are below 4.5:1 there -- theme-2 2.19:1, theme-3 (THE DEFAULT)
        2.59:1, theme-6 3.66:1, theme-8 2.49:1. `--ss-on-brand` is the mechanism that solves this
        and `custom.css` applies it to `.btn-primary` only; it never reached `.badge`.

    (4) THE HEADING OUTLINE WAS h1 -> h6, SIX TIMES OVER. The layout prints the page's only
        `<h1 class="h3">` and every section title here was an `<h6>`: the ticket, its attachments,
        the assignment panel, each reply's sender, each reply's attachments and the reply form. So
        a screen-reader outline of a support thread had no level at all between the page and its
        parts.

    (5) FIVE BOOTSTRAP 3/4 CLASS NAMES THAT MATCH NOTHING THIS ADMIN SHIPS. This item originally
        counted zero declarations each in `public/assets/css/style.css`, and that premise was
        NARROWER THAN THE CLAIM -- which the widened census then proved by refuting part of it.
        Re-measured across all 25 stylesheets `layouts/app.blade.php` actually links
        (`Tests\Support\Ui\LoadedAdminStylesheets`): `text-left`, `text-right`, `ml-2` and
        `font-weight-bold` have zero declarations in ANY loaded sheet, so `<span class="text-right">`
        aligned nothing and the download icon's `ml-2` added no gap. But `pull-right` -- cited here
        from the record in `setting/whatsapp_msg_setting.blade.php` -- is NOT undeclared: it has
        exactly one declaration in the loaded set, in `assets/css/summernote/summernote-bs4.css`,
        scoped to `.note-editor.note-frame .note-status-output .pull-right`. It is inert on a view's
        own element, which is why the original verdict held in practice, but "zero declarations"
        was false and only the wider question could say so.

    (6) THE FILE FIELD HAD TWO LABELS AND THE SECOND NAMED NOTHING.
        `<label class="require form-label">Attachments</label>` carried no `for` and wrapped no
        control (`require` is not a class this admin defines either), while the real control sat
        INSIDE a second `<label for="file">`. The preview `<img src="" id="blah">` had no `alt`.

    (7) EVERY DOWNLOAD LINK WAS NAMED `title="Download"` AND NOTHING ELSE, with the filename as
        plain text beside it -- so a ticket with three attachments reads out as "Download,
        Download, Download". The filename is now the link text.

    (8) A DEAD `@php $logo = get_file('/') @endphp`: `$logo` was read nowhere in the file.

    WHAT IS DELIBERATELY NOT CHANGED, because it is behaviour rather than composition:

      * The status button's label stays `{{ $ticket->status }}` UNTRANSLATED. The AJAX handler
        below writes `data.ticket_status` back into the same element in English, so translating
        only the server-rendered half would make the control disagree with itself after a change.
      * Which transitions exist, and which colour each status means. The badge tones are a
        ONE-FOR-ONE mapping of the classes that were there: `bg-secondary`->neutral,
        `bg-info`->info, `bg-warning`->warning, `bg-primary`->brand, `bg-success`->success.
      * All four `{!! !!}` prints keep their exact shape, including both `Form::` calls.
        `UnescapedOutputCensusTest` asserts the raw-print site count to the unit, so changing the
        number of them here would redden a required gate for a reason unrelated to this screen.
      * `printableArea`, `order_status_btn`, `deliver_btn`, `ss-ticket-assignment`,
        `ss-ticket-sla`, `ss-ticket-sla--<state>` and `ss-ticket-assignment__assignee` are all
        load-bearing for existing tests and are preserved. `ss-ticket-assignment__assignee` is on
        the `<bdi>` itself, because `TicketAssignmentAndSlaTest` reads its content with
        `~ss-ticket-assignment__assignee[^>]*>([^<]*)<~` and a nested tag would empty the capture.

    NO AUTHORISATION MOVED: this view carries no `@permission` directive before or after, and the
    route keeps `['auth','xss','setlocate','verified']` with `EmailTemplateController`-style
    ownership enforced in `SupportTicketController`. `SupportTicketScreenCompositionTest` pins the
    empty set in both directions.

    NOT CLAIMED: no capture was taken, no pixel was measured, and no native speaker has read the
    Arabic. Every string here already existed in both catalogues; no key was added.
--}}
@extends('layouts.app')

@section('page-title', __('Reply Ticket'))

@section('action-button')
    <div class="d-flex flex-wrap justify-content-md-end justify-content-center gap-2 all-button-box">
        {{-- A `<button>`, not `<a href="#">`: this runs a script, it does not go anywhere, and the
             `#` put a history entry and a scroll-to-top in the way of a keyboard user. The
             accessible name is the translated `aria-label`, which `IconOnlyControlNameTest`
             requires of every icon-only tooltip control -- `title` does not survive the tooltip
             plugin. --}}
        <button type="button" onclick="saveAsPDF();" id="download-buttons"
            class="ss-btn ss-btn--secondary ss-btn--sm ss-btn--icon"
            data-bs-toggle="tooltip" data-bs-placement="top"
            title="{{ __('Print') }}" aria-label="{{ __('Print') }}">
            <i class="ti ti-printer" aria-hidden="true"></i>
        </button>
        @php
            /* ONE CONDITION, NOT THREE THAT DISAGREED. The button's `dropdown-toggle` class, its
             * `data-bs-toggle` attribute and the menu's presence were each decided separately, and
             * the three lists did not match -- measured on this file:
             *
             *   class       in_array($status, ['open', 'In Progress', 'solved'])   lowercase 's'
             *   attribute   in_array($status, ['Solved'])                          capital 'S'
             *   the menu    in_array($status, ['open', 'In Progress', 'solved'])   lowercase 's'
             *
             * `SupportTicket::ticket_status_change()` writes 'Solved' with a capital S, so the
             * lowercase 'solved' in two of those lists MATCHES NOTHING THIS APPLICATION WRITES. For
             * a solved ticket the menu was therefore absent while the button still carried a
             * hard-coded `data-bs-toggle="dropdown"` on the next line (which also meant the
             * attribute appeared TWICE in that one state) plus `aria-haspopup="true"` and
             * `aria-expanded="true"` -- a control that announces itself to a screen reader as an
             * already-open menu, with no menu anywhere on the page.
             *
             * The question is not "which status is this" but "is there anywhere to go from here",
             * so it is asked once, from the transitions the screen itself offers below. The
             * transitions are UNCHANGED: open -> In Progress or Solved, In Progress -> Solved,
             * Solved -> nowhere. Which transitions exist is product behaviour and is not this fix's
             * to alter.
             *
             * `aria-expanded` is now `false`, which is what a closed menu is; Bootstrap flips it on
             * open. It was hard-coded `true` in every state, so the announcement was wrong even
             * when the menu did exist. */
            $ssTicketTransitions = [
                'open' => ['In Progress', 'Solved'],
                'In Progress' => ['Solved'],
            ];
            $ssTicketNext = $ssTicketTransitions[$ticket->status] ?? [];

            /* THE STATUS TONE, DECLARED ONCE AND USED TWICE -- the badge in the card header and
               nothing else. A one-for-one translation of the five `bg-*` classes that were in the
               markup, so no status changes meaning; what changes is that each tone now pairs its
               own ink with its own fill instead of taking the host's. The `default` is the branch
               the old `@else bg-success` was. */
            $ssStatusTones = [
                'New Ticket' => 'neutral',
                'In Progress' => 'info',
                'On Hold' => 'warning',
                'Closed' => 'brand',
            ];
            $ssStatusTone = $ssStatusTones[$ticket->status] ?? 'success';
        @endphp
        <div class="btn-group" id="deliver_btn">
            {{-- `.ss-btn--secondary` rather than the host's `btn-info`/`btn-success` pair: the old
                 classes carried the STATUS IN THE BUTTON'S COLOUR as well as in its text, which
                 made the control change colour under the merchant while the badge beside it was
                 already saying the same thing. The text is the signal; the badge is the colour. --}}
            <button class="ss-btn ss-btn--secondary ss-btn--sm order_status_btn {{ $ssTicketNext !== [] ? 'dropdown-toggle' : '' }}" type="button"
                    @if($ssTicketNext !== []) data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false" @endif
                    >{{ __('Status') }} : {{ $ticket->status }}
            </button>
            @if($ssTicketNext !== [])
                <div class="dropdown-menu" data-popper-placement="bottom-start">
                    <h2 class="dropdown-header ss-label">{{ __('Set Ticket status') }}</h2>
                    @foreach($ssTicketNext as $ssNextStatus)
                        <a class="dropdown-item ticket_status" href="#" data-value="{{ $ssNextStatus }}">
                            <i class="ti ti-check" aria-hidden="true"></i> {{ __($ssNextStatus) }}
                        </a>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
@endsection

@section('breadcrumb')
    <li class="ss-breadcrumb__item"><a class="ss-breadcrumb__link" href="{{ route('support_ticket.index') }}">{{ __('Support Ticket') }}</a></li>
    <li aria-current="page" class="ss-breadcrumb__item"> {{ __('Reply Ticket') }} - {{ $ticket->ticket_id }}</li>
@endsection

@section('content')
    <div class="row mt-3 g-3">
        <div class="col-12" id="printableArea">
            {{-- THE TICKET ITSELF. `<article>` because a ticket and each of its replies are
                 self-contained entries a reader consumes on their own, which is also what makes
                 the heading levels below mean something. --}}
            <article class="ss-scope ss-card mb-3">
                <div class="ss-card__header">
                    <div class="ss-page-header__text">
                        <h2 class="ss-card__title"><bdi>{{ $ticket->title }}</bdi></h2>
                    </div>
                    <x-ss.status-badge :tone="$ssStatusTone" :label="__($ticket->status)" />
                </div>
                <div class="ss-card__body">
                    {{-- THE IDENTITY PAIR STAYS ONE LINE, deliberately. `TicketStatusControlTest`
                         scopes its "a ticket with no customer still renders" assertion by finding
                         the age marker and walking back to the nearest `<div`, so the name and the
                         age must remain inside one block with no element between them. That test
                         is the reason the guard below exists at all. --}}
                    <dl class="ss-deflist mb-0">
                        <dt class="ss-deflist__key">{{ __('Customer') }}</dt>
                        {{-- `$ticket->UserData` IS NULL FOR A TICKET WHOSE CUSTOMER IS GONE, and
                             `->name` on null is an HTTP 500 on the merchant's own screen --
                             measured by rendering this view for a ticket with no
                             `customer_id`. `customers` is soft-deleted AND store-scoped, so
                             the relation answers null both for a deleted shopper and for one
                             the current scope cannot see. `Unknown` is an existing key in
                             both language files; no new string is introduced. --}}
                        <dd class="ss-deflist__val"><bdi>{{ $ticket->UserData->name ?? __('Unknown') }}</bdi> <small>({{ $ticket->created_at ? $ticket->created_at->diffForHumans() : '-' }})</small></dd>
                        <dt class="ss-deflist__key">{{ __('Ticket Id') }}</dt>
                        <dd class="ss-deflist__val"><code class="ss-code">{{ $ticket->ticket_id }}</code></dd>
                    </dl>

                    <div class="mt-3">{!! \App\Support\Html\RichText::clean($ticket->description) !!}</div>

                    @php $attachments = json_decode($ticket->attachment); @endphp

                    @if (!empty($attachments) && count($attachments))
                        <div class="mt-4">
                            <h3 class="ss-label">{{ __('Attachments') }}</h3>
                            {{-- THE FILENAME IS THE LINK, which is the whole repair: the anchor
                                 used to be an icon named `title="Download"`, repeated once per
                                 file, with the name as inert text beside it. `<bdi>` because an
                                 uploaded filename is arbitrary script inside either UI direction
                                 and a trailing extension otherwise jumps to the wrong end. --}}
                            <ul class="list-unstyled mb-0 d-flex flex-column gap-1">
                                @foreach ($attachments as $index => $attachment)
                                    <li>
                                        <a download="" href="{{ get_file($attachment) }}"><bdi>{{ $attachment }}</bdi><i class="ti ti-download ms-2" aria-hidden="true"></i></a>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </article>

            {{-- `SUPPORT-001` -- WHO OWNS THIS TICKET, AND BY WHEN.
                 The card is absent, not broken, on an installation where the assignment migration
                 has not run: that migration is CLAUDE.md section 2's owner escalation, so
                 `SupportTicketAssignments::available()` is asked rather than assumed and the rest of
                 this screen keeps working either way. --}}
            @if(!empty($assignmentAvailable))
                @php
                    $ssSlaState = $sla['state'] ?? 'unassigned';
                    /* STATE -> LABEL AND TONE, declared once. The six states are
                       `SupportTicketAssignments::STATES`; the tones are a ONE-FOR-ONE translation
                       of the Bootstrap badge classes that were here, so no state changes meaning.
                       `missed` was `'bg-warning text-dark'`, and the docblock above records why
                       that `text-dark` never won -- `warning` now pairs its own ink with its own
                       fill, so the second class is not needed and no longer silently absent.
                       `ss-ticket-sla--<state>` is a STABLE HOOK with no styling of its own: a test
                       must not key on a label, or it would pass in English and fail in Arabic. */
                    $ssSlaLabels = [
                        'unassigned' => ['Not Assigned', 'neutral'],
                        'no_target' => ['No Response Target', 'neutral'],
                        'pending' => ['Awaiting Reply', 'info'],
                        'breached' => ['Overdue', 'danger'],
                        'met' => ['Replied In Time', 'success'],
                        'missed' => ['Replied Late', 'warning'],
                    ];
                    [$ssSlaLabel, $ssSlaTone] = $ssSlaLabels[$ssSlaState] ?? $ssSlaLabels['unassigned'];
                @endphp
                <section class="ss-scope ss-card ss-ticket-assignment mb-3">
                    <div class="ss-card__header">
                        <div class="ss-page-header__text">
                            <h2 class="ss-card__title">{{ __('Assignment and SLA') }}</h2>
                        </div>
                        <x-ss.status-badge :tone="$ssSlaTone" :label="__($ssSlaLabel)"
                            class="ss-badge ss-badge--{{ $ssSlaTone }} ss-ticket-sla ss-ticket-sla--{{ $ssSlaState }}" />
                    </div>
                    <div class="ss-card__body">
                        <dl class="ss-deflist mb-0">
                            <dt class="ss-deflist__key">{{ __('Assigned To') }}</dt>
                            {{-- THE VALUE CARRIES ITS OWN CLASS so a test can assert THIS element
                                 rather than the page. Without it an assertion on the assignee's name
                                 passes on the DROPDOWN below, which lists the same person -- measured:
                                 a mutation that stopped resolving the name entirely SURVIVED a
                                 whole-page `assertSee`. CLAUDE.md's rule, from a stylesheet where a
                                 dropped 44px target survived because another component had the same
                                 rule: scope the search to the block.
                                 THE CLASS IS ON THE `<bdi>` ITSELF, not on the `<dd>`, because
                                 `TicketAssignmentAndSlaTest` reads the value with
                                 `~ss-ticket-assignment__assignee[^>]*>([^<]*)<~` and a nested
                                 element would make that capture empty. --}}
                            <dd class="ss-deflist__val"><bdi class="ss-ticket-assignment__assignee">{{ $assigneeName ?? __('Not Assigned') }}</bdi></dd>

                            @if(!empty($assignment) && !empty($assignment->response_due_at))
                                <dt class="ss-deflist__key">{{ __('Respond By') }}</dt>
                                {{-- Formatted through the application's own helper so the date reads
                                     the same here as everywhere else on the desk. --}}
                                <dd class="ss-deflist__val">{{ \Illuminate\Support\Carbon::parse($assignment->response_due_at)->format('Y-m-d H:i') }}</dd>
                            @endif

                            @if(!empty($sla['first_response_at']))
                                <dt class="ss-deflist__key">{{ __('First Reply') }}</dt>
                                <dd class="ss-deflist__val">{{ $sla['first_response_at']->format('Y-m-d H:i') }}</dd>
                            @endif
                        </dl>

                        {{-- SUPPORT-001 — WHICH TEAM THE ROUTING RULE SENDS THIS TICKET TO.

                             PRINTED WHETHER OR NOT THE READER MAY ASSIGN, deliberately: "who is
                             supposed to answer this" is a fact about the ticket, and a colleague
                             without `Manage Support Ticket` still needs to know whether it is
                             theirs. The assign form below is the thing the permission gates.

                             THE ABSENCE IS PRINTED TOO. A desk with no teams is the shipped state,
                             so "no team answers this yet" has to read as a state rather than as a
                             missing element — and it carries the link to the screen that fixes it,
                             which is the only place a merchant would otherwise have to go hunting
                             in the menu for. --}}
                        @if(!empty($routedTeam))
                            <p class="ss-muted mb-0 mt-3" data-ss-routed-team="{{ $routedTeam->id }}">
                                {{ __('This ticket belongs to the :team queue.', ['team' => $routedTeam->name]) }}
                            </p>
                        @elseif(!empty($canAssign))
                            <p class="ss-muted mb-0 mt-3" data-ss-routed-team="none">
                                {{ __('No team answers this kind of ticket yet.') }}
                                <a href="{{ route('support_team.index') }}">{{ __('Set up your support teams') }}</a>
                            </p>
                        @endif

                        @if(!empty($canAssign) && $assignableUsers->isNotEmpty())
                            <form method="post" action="{{ route('support_ticket.assign', $ticket->id) }}" class="row g-3 mt-3 align-items-end">
                                @csrf
                                <div class="col-md-5">
                                    <div class="ss-field">
                                        {{-- THE DESIGN SYSTEM'S REQUIRED MARKER, which `RequiredFieldMarkerTest`
                                             requires beside any control carrying the `required` attribute: a
                                             browser's own untranslated refusal is the only other notice an
                                             Arabic merchant would get. `aria-hidden` because the `required`
                                             attribute is what announces the constraint to assistive
                                             technology; the asterisk is for sighted readers.
                                             `.ss-label-line` wraps BOTH, because `.ss-field` is a column
                                             flex container and a bare sibling span would take a row of its
                                             own -- the measurement in `store-syria-ds.css`'s own note. --}}
                                        {{-- SUPPORT-001 — THE ROUTED TEAM'S PEOPLE FIRST, IN AN `optgroup`.
                                             [p-k-premium integration 2026-12-06: p-k's `ss-field` composition
                                             KEEPS SUPPORT-001's routed-team grouping. Both are approved
                                             features; neither is dropped.]

                                             GROUPED RATHER THAN RE-ORDERED. A flat list silently
                                             reordered would make the first name look like a default
                                             somebody chose, which is exactly what a merchant should not
                                             read into it; an `optgroup` labelled with the team's name
                                             says WHY those names are at the top, and a screen reader
                                             announces the group.

                                             EVERY ASSIGNABLE COLLEAGUE IS STILL IN THE LIST. The team
                                             is a routing suggestion and not a restriction: the door
                                             validates against `assignableUserIds()`, which is this same
                                             query, so narrowing the control here would refuse a real
                                             merchant decision (covering an absence, moving a ticket to
                                             whoever is in today) that the product allows.

                                             `$routedTeamMembers` IS ALREADY INTERSECTED with the
                                             assignable set by the controller, so a departed colleague's
                                             stored membership cannot put a name in this group that the
                                             list below does not carry. --}}
                                        @php
                                            $ssRoutedMembers = $routedTeamMembers ?? [];
                                        @endphp
                                        <span class="ss-label-line"><label class="ss-label" for="assigned_to">{{ __('Assigned To') }}</label><span class="ss-label__required" aria-hidden="true">*</span></span>
                                        <select name="assigned_to" id="assigned_to" class="ss-input" required>
                                            <option value="">{{ __('Select Staff Member') }}</option>

                                            @if(!empty($routedTeam) && count($ssRoutedMembers) > 0)
                                                <optgroup label="{{ $routedTeam->name }}">
                                                    @foreach($assignableUsers as $ssCandidate)
                                                        @if(in_array((int) $ssCandidate->id, $ssRoutedMembers, true))
                                                            <option value="{{ $ssCandidate->id }}" @if(!empty($assignment) && (int) $assignment->assigned_to === (int) $ssCandidate->id) selected @endif>{{ $ssCandidate->name }}</option>
                                                        @endif
                                                    @endforeach
                                                </optgroup>

                                                <optgroup label="{{ __('Everyone else') }}">
                                                    @foreach($assignableUsers as $ssCandidate)
                                                        @if(! in_array((int) $ssCandidate->id, $ssRoutedMembers, true))
                                                            <option value="{{ $ssCandidate->id }}" @if(!empty($assignment) && (int) $assignment->assigned_to === (int) $ssCandidate->id) selected @endif>{{ $ssCandidate->name }}</option>
                                                        @endif
                                                    @endforeach
                                                </optgroup>
                                            @else
                                                @foreach($assignableUsers as $ssCandidate)
                                                    <option value="{{ $ssCandidate->id }}" @if(!empty($assignment) && (int) $assignment->assigned_to === (int) $ssCandidate->id) selected @endif>{{ $ssCandidate->name }}</option>
                                                @endforeach
                                            @endif
                                        </select>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="ss-field">
                                        <label class="ss-label" for="response_due_hours">{{ __('Respond Within') }}</label>
                                        {{-- The SAME safe set the door validates against, so the control
                                             cannot offer a window the handler refuses. --}}
                                        <select name="response_due_hours" id="response_due_hours" class="ss-input">
                                            @foreach($dueWindows as $ssWindow)
                                                <option value="{{ $ssWindow }}" @if((int) $ssWindow === (int) $defaultDueWindow) selected @endif>{{ __('Within :hours hours', ['hours' => $ssWindow]) }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <button type="submit" class="ss-btn ss-btn--primary">{{ __('Assign') }}</button>
                                </div>
                            </form>
                        @endif
                    </div>
                </section>
            @endif

            @foreach ($ticket->conversions as $conversion)
                <article class="ss-scope ss-card mb-3">
                    <div class="ss-card__header">
                        <div class="ss-page-header__text">
                            {{-- `SupportConversion::replyBy()` ends in `->first()`, so it returns NULL
                                 when the sender's row is gone -- and it is called once per reply, so a
                                 single orphaned reply made the whole conversation a 500 rather than
                                 hiding one name. Null-safe rather than re-shaped: turning it into a real
                                 relation is a wider change than this screen's repair, and it is recorded
                                 in the evidence document as the N+1 it also is. --}}
                            <h2 class="ss-card__title"><bdi>{{ $conversion->replyBy()?->name ?? __('Unknown') }}</bdi></h2>
                            {{-- GUARDED LIKE THE TICKET'S OWN, which already was. `support_conversions.created_at`
                                 is nullable, so an imported or legacy reply made the whole conversation a 500 --
                                 the same shape as the two name reads above, one line apart from them. --}}
                            <p class="ss-page-header__subtitle mb-0">{{ $conversion->created_at ? $conversion->created_at->diffForHumans() : '-' }}</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <div>{!! \App\Support\Html\RichText::clean($conversion->description) !!}</div>
                        @php $attachments = json_decode($conversion->attachments); @endphp
                        @if (!empty($attachments) && count($attachments))
                            <div class="mt-4">
                                <h3 class="ss-label">{{ __('Attachments') }}</h3>
                                <ul class="list-unstyled mb-0 d-flex flex-column gap-1">
                                    @foreach ($attachments as $index => $attachment)
                                        <li>
                                            <a download="" href="{{ get_file($attachment) }}"><bdi>{{ $attachment }}</bdi><i class="ti ti-download ms-2" aria-hidden="true"></i></a>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>

        <div class="col-12">
            @if($ticket->status != 'Closed')
                <form method="post" action="{{ route('conversion.store', $ticket->id) }}"
                    enctype="multipart/form-data">
                    @csrf
                    <section class="ss-scope ss-card">
                        <div class="ss-card__header">
                            <div class="ss-page-header__text">
                                <h2 class="ss-card__title">{{ __('Add Reply') }}</h2>
                            </div>
                        </div>
                        <div class="ss-card__body">
                            <div class="row g-3">
                                <div class="col-md-7">
                                    <div class="ss-field">
                                        {!! Form::label('description', __('Description'), ['class' => 'ss-label']) !!}
                                        {!! Form::textarea('reply_description', old('reply_description'), ['class' => 'ss-input summernote-simple-product', 'rows' => 1, 'id' => 'description']) !!}
                                    </div>
                                </div>
                                <div class="col-md-7">
                                    {{-- ONE LABEL FOR ONE CONTROL. There were two: a
                                         `<label class="require form-label">` with no `for` and no
                                         control inside it, and a second `<label for="file">` that
                                         WRAPPED the input. The hint is a `<span>` the control
                                         points at with `aria-describedby` -- `x-ss.field-help`,
                                         whose id `ContextualFieldHelpTest` requires the control to
                                         reference -- which is what a hint is;
                                         `require` was not a class this admin defines. --}}
                                    <div class="ss-field file-group">
                                        <label class="ss-label" for="file">{{ __('Attachments') }}</label>
                                        <x-ss.field-help for="file">{{ __('You can select multiple files') }}</x-ss.field-help>
                                        <input type="file" name="reply_attachments[]" id="file" class="ss-input {{ $errors->has('reply_attachments') ? ' is-invalid' : '' }}" multiple="" data-filename="multiple_reply_file_selection" aria-describedby="file-help" onchange="document.getElementById('blah').src = window.URL.createObjectURL(this.files[0])">
                                        {{-- `alt=""` and `aria-hidden`: it is a preview of a file the
                                             merchant has just chosen themselves, so it carries no
                                             information a name could add, and an empty `src` was
                                             otherwise announced as an unnamed image. --}}
                                        <img src="" id="blah" width="20%" alt="" aria-hidden="true"/>
                                        <div class="invalid-feedback">
                                            {{ $errors->first('reply_attachments.*') }}
                                        </div>
                                        <p class="multiple_reply_file_selection mb-0"></p>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="ss-card__footer ss-card__footer--end">
                            <button class="ss-btn ss-btn--primary btn-submit" type="submit">{{ __('Submit') }}</button>
                        </div>
                    </section>
                </form>
            @endif
        </div>
    </div>
@endsection

@push('custom-script')
    <script src="{{ asset('js/html2pdf.bundle.min.js') }}{{ '?' . time() }}"></script>
    <script>
        var filename ='{{$ticket->ticket_id}}';
        function saveAsPDF() {
            var element = document.getElementById('printableArea');
            var opt = {
                margin: 0.3,
                filename: filename,
                image: {
                    type: 'jpeg',
                    quality: 1
                },
                html2canvas: {
                    scale: 4,
                    dpi: 72,
                    letterRendering: true
                },
                jsPDF: {
                    unit: 'in',
                    format: 'A2'
                }
            };
            html2pdf().set(opt).from(element).save();

        }

    </script>
    <script>

        $(document).on('click', '.ticket_status', function() {
            var status = $(this).attr('data-value');
            var data = {
                status: status,
                // THE HANDLER IGNORES THIS. It reads the route parameter, which is the id in the
                // url below; a posted `id` used to beat the url and that was the defect. Kept
                // rather than deleted because `TicketStatusChangeDoorTest` posts a DIFFERENT id
                // here deliberately, to prove the route wins.
                id: "{{ $ticket->id }}",
            };

            $.ajax({
                url: '{{ route('support_ticket.status.change', $ticket->id) }}',
                method: 'POST',
                data: data,
                context: this,
                /* THE SUCCESS TOAST WAS IN `complete:`, WHICH FIRES ON SUCCESS *AND* ON FAILURE.
                   So every refusal produced TWO toasts -- the error from `success:` and then
                   "Ticket status updated successfully" from `complete:`, in that order, the
                   reassuring one last. An HTTP failure (403, 422, 500) skips `success:` entirely
                   and produced ONLY the success toast, so the merchant was told the status had
                   changed when nothing had been written. Same class as ORD-12, where the order
                   screen announced status changes that had not happened.

                   The toast now follows the response: success on a success payload, the handler's
                   own message on a refusal, and a stated failure when the request itself fails.
                   `complete:` keeps only the loader, which genuinely must hide either way. */
                success: function(data) {
                    $('#loader').fadeOut();
                    if (!data || data.status !== 'success') {
                        show_toastr('{{ __('Error') }}',
                            (data && data.message) ? data.message : '{{ __('The ticket status could not be updated.') }}',
                            'error');
                        return;
                    }
                    $('.order_status_btn').text('{{ __('Status') }} : ' + data.ticket_status);
                    show_toastr('{{ __('Success') }}', '{{ __('Ticket status updated successfully') }}', 'success');
                },
                error: function() {
                    $('#loader').fadeOut();
                    show_toastr('{{ __('Error') }}', '{{ __('The ticket status could not be updated.') }}', 'error');
                },
                complete: function() {
                    $('#loader').fadeOut();
                }
            });
        });
    </script>

@endpush
