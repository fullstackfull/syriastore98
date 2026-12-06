#!/usr/bin/env python3
"""
PROVE THE SUPPORT TICKET DESK'S COMPOSITION IS ASSERTED AND NOT MERELY DESCRIBED (P2.5-F-02).

Every structural claim the redesign makes is reverted on purpose, and each revert is a shape the
screen really had before this slice -- not an invented one:

  1. THE CARD. Mutation 1 puts the host `.card`/`.card-body` back around the ticket, which is what
     kept the host's own background and border on a screen the design system is meant to own.

  2-3. THE STATUS COLOUR. Mutation 2 puts `badge rounded p-2 bg-warning` back on the ticket status
     -- 1.68:1 on the light card, measured. Mutation 3 puts `bg-primary` back on the closed state,
     which is white on the merchant's own brand fill and fails for 4 of the 10 shipped presets.

  4. THE SLA HOOK. Mutation 4 drops `ss-ticket-sla--{{ $ssSlaState }}`, leaving a translated label
     as the only signal -- a test keyed on that would pass in English and fail in Arabic.

  5. THE ASSIGNEE'S OWN ELEMENT. Mutation 5 moves `ss-ticket-assignment__assignee` off the `<bdi>`
     and onto the `<dd>`, which is what makes `TicketAssignmentAndSlaTest`'s capture empty -- the
     reason the class sits where it does, asserted rather than commented.

  6. THE HEADING OUTLINE. Mutation 6 puts an `<h6>` back as the reply form's title, which is the
     h1 -> h6 jump the whole screen had.

  7. THE DEAD CLASS. Mutation 7 puts `text-right` back. It matches zero declarations in the shipped
     stylesheet, so nothing about the page CHANGES -- which is exactly why a census has to be the
     instrument rather than a look.

  8. THE DANGLING LABEL. Mutation 8 restores the second, `for`-less label on the file field.

  9. THE HINT'S BINDING. Mutation 9 breaks `aria-describedby`, leaving an orphan hint a screen
     reader never announces.

 10. THE BIDI ISOLATION. Mutation 10 drops `<bdi>` from the uploaded filename, so a Latin extension
     inside an Arabic page is reordered.

 11. A RAW PRINT LEAVES. Mutation 11 turns the `{!! Form::label !!}` into a plain `<label>` -- the
     change that would redden a REQUIRED repository-wide gate for a reason unrelated to this
     screen, and the reason both `Form::` calls were kept.

 12. AN AUTHORISATION ARRIVES. Mutation 12 wraps the reply form in a `@permission`, which is a
     change to who can reply arriving inside a design change. That is the one thing a composition
     slice must not be able to do quietly, and the empty-set assertion is what stops it.

    python3 tests/Support/bin/mutate-p25-f02-support-ticket-desk.py
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run   # noqa: E402

UNIT = 'tests/Unit/Ui/SupportTicketScreenCompositionTest.php'
HTTP = 'tests/Feature/Merchant/SupportTicketScreenRendersTest.php'
VIEW = 'resources/views/support/edit.blade.php'

MUTATIONS = [
    Mutation(
        name='1. the ticket goes back inside a host card',
        path=VIEW,
        old='<article class="ss-scope ss-card mb-3">\n                <div class="ss-card__header">',
        new='<div class="card">\n                <div class="card-header">',
        test_file=UNIT,
        filter='test_the_containers_are_design_system_cards_and_not_host_cards',
    ),
    Mutation(
        name='2. the ticket status goes back to the host warning badge',
        path=VIEW,
        old='<x-ss.status-badge :tone="$ssStatusTone" :label="__($ticket->status)" />',
        new='<span class="badge rounded p-2 bg-warning">{{ __($ticket->status) }}</span>',
        test_file=HTTP,
        filter='test_the_desk_renders_its_redesigned_cards_in_both_directions_and_schemes',
    ),
    Mutation(
        name='3. the closed state goes back to white on the brand fill',
        path=VIEW,
        old="'Closed' => 'brand',",
        new="'Closed' => 'bg-primary',",
        test_file=HTTP,
        filter='test_a_closed_ticket_uses_the_brand_pair_and_offers_no_reply_form',
    ),
    Mutation(
        name='4. the SLA state hook is dropped, leaving only a translated label',
        path=VIEW,
        old='ss-ticket-sla ss-ticket-sla--{{ $ssSlaState }}',
        new='ss-ticket-sla',
        test_file=UNIT,
        filter='test_no_status_is_painted_by_a_host_badge_or_by_the_merchants_own_fill',
    ),
    Mutation(
        name="5. the assignee's class moves off the bdi and onto the dd",
        path=VIEW,
        old='<dd class="ss-deflist__val"><bdi class="ss-ticket-assignment__assignee">{{ $assigneeName ?? __(\'Not Assigned\') }}</bdi></dd>',
        new='<dd class="ss-deflist__val ss-ticket-assignment__assignee"><bdi>{{ $assigneeName ?? __(\'Not Assigned\') }}</bdi></dd>',
        test_file='tests/Feature/Support/TicketAssignmentAndSlaTest.php',
        filter='test_the_reply_screen_names_the_assignee_and_the_sla_state',
    ),
    Mutation(
        name='6. the reply form title goes back to an h6',
        path=VIEW,
        old='<h2 class="ss-card__title">{{ __(\'Add Reply\') }}</h2>',
        new='<h6>{{ __(\'Add Reply\') }}</h6>',
        test_file=UNIT,
        filter='test_the_heading_outline_has_a_level_between_the_page_and_its_parts',
    ),
    Mutation(
        name='7. a dead Bootstrap 4 class comes back',
        path=VIEW,
        old='<dl class="ss-deflist mb-0">\n                        <dt class="ss-deflist__key">{{ __(\'Customer\') }}</dt>',
        new='<dl class="ss-deflist mb-0 text-right">\n                        <dt class="ss-deflist__key">{{ __(\'Customer\') }}</dt>',
        test_file=UNIT,
        filter='test_the_dead_bootstrap_3_and_4_class_names_are_gone_and_really_were_dead',
    ),
    Mutation(
        name='8. the dangling second label on the file field returns',
        path=VIEW,
        old='<label class="ss-label" for="file">{{ __(\'Attachments\') }}</label>',
        new='<label class="require form-label">{{ __(\'Attachments\') }}</label>',
        test_file=UNIT,
        filter='test_the_hint_is_bound_to_the_control_it_describes',
    ),
    Mutation(
        name='9. the hint loses its binding to the control',
        path=VIEW,
        old='aria-describedby="file-help"',
        new='data-help="file-help"',
        test_file=HTTP,
        filter='test_the_desk_renders_its_redesigned_cards_in_both_directions_and_schemes',
    ),
    Mutation(
        name='10. the uploaded filename loses its bidi isolation',
        path=VIEW,
        # THE ANCHOR HAD TO BE PINNED FROM THE PRECEDING NEWLINE, and the second attempt is the
        # lesson. The two attachment lists -- the ticket's and each reply's -- render the identical
        # anchor, so the first draft matched twice and the runner reported NOT APPLIED rather than a
        # survivor. Indenting the anchor to the ticket's 40 spaces did NOT disambiguate it either:
        # the reply's line is at 44, and a 40-space run is a SUBSTRING of a 44-space run. Only
        # anchoring at `<li>` plus EXACTLY 40 spaces makes the match unique, which is the same
        # mistake-shape as a census keyed on a dangerous spelling: the text I chose looked specific
        # and was contained in the other instance.
        old='<li>\n' + ' ' * 40 + '<a download="" href="{{ get_file($attachment) }}"><bdi>{{ $attachment }}</bdi>',
        new='<li>\n' + ' ' * 40 + '<a download="" href="{{ get_file($attachment) }}">{{ $attachment }}',
        test_file=HTTP,
        filter='test_the_desk_renders_its_redesigned_cards_in_both_directions_and_schemes',
    ),
    Mutation(
        name='11. a raw print leaves the view, moving a repository-wide census figure',
        path=VIEW,
        old="{!! Form::label('description', __('Description'), ['class' => 'ss-label']) !!}",
        new='<label class="ss-label" for="description">{{ __(\'Description\') }}</label>',
        test_file=UNIT,
        filter='test_the_raw_print_sites_are_unchanged_in_number_and_shape',
    ),
    Mutation(
        name='12. an authorisation arrives inside the design change',
        path=VIEW,
        old="            @if($ticket->status != 'Closed')",
        new="            @permission('Manage Support Ticket')\n            @if($ticket->status != 'Closed')",
        test_file=UNIT,
        filter='test_the_redesign_moved_no_authorisation',
    ),
]

if __name__ == '__main__':
    raise SystemExit(run(MUTATIONS))
