#!/usr/bin/env python3
"""
OWNER RULING J45, the fourth condition: an announcement already sent is not retargetable.

THE RULE HAS FIVE MOVING PARTS AND EACH ONE CAN FAIL SILENTLY, which is the whole reason this file
exists rather than a note saying the tests pass. The freeze is: a handler refusal the operator
reads, a service-level keep that no caller can bypass, a definition of "already sent" that survives
a withdrawal, a sentence on the screen beside a disabled picker, and a hidden field so that the
disabled picker does not post an EMPTY audience and widen the thing it was protecting.

THE TWO DIRECTIONS THAT MATTER ARE OPPOSITE, and the list drives both. A freeze that stops working
lets a sent announcement be retargeted; a freeze that works too hard refuses an operator fixing a
typo in a live notice -- and that one is worse than it sounds, because the operator's way round it
is a SECOND announcement, and then the audience is fragmented for a reason that has nothing to do
with targeting.

Run from the repository root:  python3 tests/Support/bin/mutate-j45-sent-not-retargetable.py
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

TEST = 'tests/Feature/Control/SentAnnouncementIsNotRetargetableTest.php'

MUTATIONS = [
    Mutation(
        name='the handler stops refusing a retarget, so the operator is never told',
        path='app/Http/Controllers/PlatformMaintenanceController.php',
        old="""        if (! MaintenanceAnnouncements::audienceIsFrozen($id)) {
            return null;
        }""",
        new="""        if (true) {
            return null;
        }""",
        test_file=TEST,
        filter='test_a_published_announcement_cannot_be_retargeted_and_says_why',
    ),
    Mutation(
        name='the service stops keeping the stored audience, so a caller off the screen retargets',
        path='app/Support/Control/MaintenanceAnnouncements.php',
        old="""            if (self::audienceIsFrozen((int) $row->getKey())) {
                $clean['audience_type'] = $row->resolvedAudienceType();""",
        new="""            if (false) {
                $clean['audience_type'] = $row->resolvedAudienceType();""",
        test_file=TEST,
        filter='test_the_service_refuses_a_retarget_even_without_the_screen',
    ),
    Mutation(
        name='"already sent" becomes "currently published", so withdraw-retarget-republish works',
        path='app/Support/Control/MaintenanceAnnouncements.php',
        old="""        return PlatformChangeLog::subjectsWithAction(
            PlatformChangeLog::SUBJECT_ANNOUNCEMENT,
            PlatformChangeLog::ACTION_PUBLISHED,
            [(string) $row->getKey()]
        ) !== [];""",
        new="""        return false;""",
        test_file=TEST,
        filter='test_withdrawing_does_not_thaw_it',
    ),
    Mutation(
        name='the screen stops saying why the picker is disabled',
        path='resources/views/components/ss/announcement-audience-field.blade.php',
        old="""            {{ __('This announcement has already been sent, so who it reaches can no longer be changed. Its wording, its urgency and its dates are still editable; to reach a different audience, write a new one.') }}""",
        new="""            {{ __('Who it is for') }}""",
        test_file=TEST,
        filter='test_the_freeze_is_visible_to_the_operator_before_they_try',
    ),
    Mutation(
        name='the frozen flag never reaches the screen, so the picker stays live',
        path='app/Support/Control/MaintenanceAnnouncements.php',
        old="""                'audience_is_frozen' => (bool) $row->is_published
                    || in_array((string) $row->getKey(), $everPublished, true),""",
        new="""                'audience_is_frozen' => false,""",
        test_file=TEST,
        filter='test_the_freeze_is_visible_to_the_operator_before_they_try',
    ),
    Mutation(
        name='the disabled picker posts nothing, so a wording edit arrives with no audience',
        path='resources/views/components/ss/announcement-audience-field.blade.php',
        old="""        <input type="hidden" name="audience_type" value="{{ $selectedType }}">""",
        new="""        {{-- the hidden field is gone --}}""",
        test_file=TEST,
        filter='test_a_typo_in_a_live_targeted_notice_is_still_fixable',
    ),
    Mutation(
        name='an absent audience field is read as a retarget, so a typo in a live notice is refused',
        path='app/Http/Controllers/PlatformMaintenanceController.php',
        old="""        if (trim((string) $request->input('audience_type', '')) === '') {
            return null;        // the save says nothing about the audience; see the docblock
        }""",
        new="""        if (false) {
            return null;
        }""",
        test_file=TEST,
        filter='test_a_typo_in_a_live_targeted_notice_is_still_fixable',
    ),
    Mutation(
        # MEASURED 2026-12-06: this mutation SURVIVES `test_the_wording_...`, which was the
        # obvious filter and the wrong one -- that case posts no audience field at all, so the
        # presence check returns before the comparison is reached and the mutation is invisible
        # to it. The case that drives the comparison with an UNCHANGED audience is the typo one,
        # whose first edit resubmits the same store. Written down because a filter that cannot
        # see its mutation is the second way a mutation run lies, and it lied here.
        name='the freeze widens to any save that names the audience, so a live notice cannot be corrected',
        path='app/Http/Controllers/PlatformMaintenanceController.php',
        old="""        if (! MaintenanceAnnouncements::audienceWouldChange($validated, $id)) {
            return null;        // resubmitting the same audience changes nothing
        }""",
        new="""        if (false) {
            return null;
        }""",
        test_file=TEST,
        filter='test_a_typo_in_a_live_targeted_notice_is_still_fixable',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
