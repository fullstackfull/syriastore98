#!/usr/bin/env python3
"""
BOTH DIRECTIONS FOR EVERY `path:line` -> SYMBOL CONVERSION (2026-12-01).

Six inventories keyed an assertion on `path:line`. The line is useless in one direction and
useful in the other: it reddens on an insertion above it (noise -- six such notes in
`EloquentScopeBypassInventoryTest` alone, not one of them a finding) and it reddens on a change to
the thing it names (the whole value). A symbol key has to keep the second while losing the first,
and the way a conversion can go wrong is to lose BOTH -- which reads exactly like success, because
the inventory is then green through every change.

So every converted assertion is driven twice here, with the verdict DECLARED per mutation:

  SURVIVE  an insertion above the cited sites, usually a comment, which is what really happened
           each of the six times. The converted ratchet must not notice.
  CAUGHT   a change to the construct, the method or the set the key names. The converted ratchet
           must notice, or it is strictly worse than the line it replaced.

`mutate.run()` does the applying, reverting, mtime restoration and its own three anti-lying
guards (anchor must occur exactly once; the filter must select a test; a Blade mutation clears the
compiled view). This script adds only the EXPECTATION, because `mutate.run()` treats a survivor as
a failure and half of these mutations are supposed to survive. A run whose verdict cannot be read
out of the harness's own output -- an unmatched anchor, a filter that selected nothing -- is a hard
failure here rather than a survivor, since it proves nothing in either direction.

Run from the repository root:  python3 tests/Support/bin/mutate-symbol-keyed-inventories.py
"""

from __future__ import annotations

import contextlib
import io
import sys
import os

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

SURVIVE = 'SURVIVE'
CAUGHT = 'CAUGHT'

# A docblock-shaped insertion high in the file: the real cause of five of the six recorded shifts.
COMMENT_BLOCK = (
    '/*\n'
    + ' * An insertion about something else entirely, of the shape that moved these sites\n' * 20
    + ' */\n'
)


def main() -> int:
    cases: list[tuple[str, Mutation]] = []

    # ---------------------------------------------------------------------------------------
    # EloquentScopeBypassInventoryTest -- the three geographic truncate sites.
    # Keyed on `app/Models/Utility.php:3513` and two more until 2026-12-01; six re-pointing
    # notes, five of them caused by a docblock.
    # ---------------------------------------------------------------------------------------
    cases.append((SURVIVE, Mutation(
        name='truncate inventory / 22 lines of comment inserted above the sites',
        path='app/Models/Utility.php',
        old='class Utility extends Model\n{',
        new='class Utility extends Model\n{\n' + COMMENT_BLOCK,
        test_file='tests/Feature/Tenancy/EloquentScopeBypassInventoryTest.php',
        filter='test_no_first_party_truncate_targets_a_scoped_model',
    )))

    cases.append((CAUGHT, Mutation(
        name='truncate inventory / a FOURTH truncate site appears',
        path='app/Models/Utility.php',
        old='        City::truncate();',
        new='        City::truncate();\n        \\App\\Models\\Product::truncate();',
        test_file='tests/Feature/Tenancy/EloquentScopeBypassInventoryTest.php',
        filter='test_no_first_party_truncate_targets_a_scoped_model',
    )))

    cases.append((CAUGHT, Mutation(
        name='truncate inventory / the method holding a cited site is renamed',
        path='app/Models/Utility.php',
        old='    public static function city_insert()',
        new='    public static function municipality_insert()',
        test_file='tests/Feature/Tenancy/EloquentScopeBypassInventoryTest.php',
        filter='test_no_first_party_truncate_targets_a_scoped_model',
    )))

    cases.append((CAUGHT, Mutation(
        name='truncate inventory / a cited site moves to a different method',
        path='app/Models/Utility.php',
        old='        State::truncate();',
        new='        /* moved */',
        test_file='tests/Feature/Tenancy/EloquentScopeBypassInventoryTest.php',
        filter='test_no_first_party_truncate_targets_a_scoped_model',
    )))

    # ---------------------------------------------------------------------------------------
    # SettingsRefusalNamesEveryFieldTest -- `REPAIRED` was `585 => 'saveEmailSettings'` and nine
    # more, plus a 12-line `array_slice($lines, 1254, 12)` window for customMassage. BOTH were
    # RED on the integration branch when this conversion started.
    # ---------------------------------------------------------------------------------------
    settings = 'tests/Feature/Merchant/SettingsRefusalNamesEveryFieldTest.php'

    cases.append((SURVIVE, Mutation(
        name='settings premise / 22 lines of comment inserted at the top of the controller',
        path='app/Http/Controllers/SettingController.php',
        old='class SettingController extends Controller\n{',
        new='class SettingController extends Controller\n{\n' + COMMENT_BLOCK,
        test_file=settings,
        filter='test_premise_every_repaired_handler_carries_the_joined_expression',
    )))

    cases.append((CAUGHT, Mutation(
        name='settings premise / one handler\'s repair is reverted to first()',
        path='app/Http/Controllers/SettingController.php',
        old="return redirect()->back()->with('error', implode(' ', $messages->all()));\n        }\n        $post['whatsapp_item_variable']",
        new="return redirect()->back()->with('error', $messages->first());\n        }\n        $post['whatsapp_item_variable']",
        test_file=settings,
        filter='test_premise_every_repaired_handler_carries_the_joined_expression',
    )))

    cases.append((CAUGHT, Mutation(
        name='settings premise / a SECOND joined site appears inside a named handler',
        path='app/Http/Controllers/SettingController.php',
        old='    public function StockSettings(Request $request)\n    {',
        new="    public function StockSettings(Request $request)\n    {\n        if (false) { $messages = null; return implode(' ', $messages->all()); }",
        test_file=settings,
        filter='test_premise_every_repaired_handler_carries_the_joined_expression',
    )))

    cases.append((CAUGHT, Mutation(
        name='settings premise / a named handler is renamed',
        path='app/Http/Controllers/SettingController.php',
        old='    public function StockSettings(Request $request)',
        new='    public function StockLevelSettings(Request $request)',
        test_file=settings,
        filter='test_premise_every_repaired_handler_carries_the_joined_expression',
    )))

    cases.append((CAUGHT, Mutation(
        name='settings exhaustiveness / an ELEVENTH joined site in an unnamed handler',
        path='app/Http/Controllers/SettingController.php',
        old='    public function StockSettings(Request $request)\n    {',
        new="    public function anEleventhSite()\n    {\n        $messages = null;\n\n        return implode(' ', $messages->all());\n    }\n\n    public function StockSettings(Request $request)\n    {",
        test_file=settings,
        filter='test_the_file_carries_no_eleventh_joined_site',
    )))

    cases.append((SURVIVE, Mutation(
        name='customMassage window / 22 lines of comment inserted at the top of the controller',
        path='app/Http/Controllers/SettingController.php',
        old='class SettingController extends Controller\n{',
        new='class SettingController extends Controller\n{\n' + COMMENT_BLOCK,
        test_file=settings,
        filter='test_custommassage_is_gated_in_the_handler_not_on_its_route',
    )))

    cases.append((CAUGHT, Mutation(
        name='customMassage window / the gate stops being ahead of the write',
        path='app/Http/Controllers/SettingController.php',
        old='    public function customMassage(Request $request, $slug = null)\n    {',
        new="    public function customMassage(Request $request, $slug = null)\n    {\n        session()->put(['setting_tab' => 'whatsapp_msg_setting']);",
        test_file=settings,
        filter='test_custommassage_is_gated_in_the_handler_not_on_its_route',
    )))

    # ---------------------------------------------------------------------------------------
    # StoreAndStaffRefusalNamesEveryFieldTest -- the four excluded sites, re-measured BY HAND
    # FIVE TIMES in three weeks (StoreController 750 -> 786 -> 819 -> 926 -> 942 -> 985 -> 1005).
    # ---------------------------------------------------------------------------------------
    staff = 'tests/Feature/Merchant/StoreAndStaffRefusalNamesEveryFieldTest.php'

    cases.append((SURVIVE, Mutation(
        name='excluded sites / 22 lines of comment inserted at the top of StoreController',
        path='app/Http/Controllers/StoreController.php',
        old='class StoreController extends Controller\n{',
        new='class StoreController extends Controller\n{\n' + COMMENT_BLOCK,
        test_file=staff,
        filter='test_the_four_excluded_sites_are_untouched',
    )))

    cases.append((SURVIVE, Mutation(
        name='excluded sites / 22 lines of comment inserted at the top of UserController',
        path='app/Http/Controllers/UserController.php',
        old='class UserController extends Controller\n{',
        new='class UserController extends Controller\n{\n' + COMMENT_BLOCK,
        test_file=staff,
        filter='test_the_four_excluded_sites_are_untouched',
    )))

    cases.append((CAUGHT, Mutation(
        name='excluded sites / an exclusion is overridden without reading it',
        path='app/Http/Controllers/StoreController.php',
        old="$messages->first()",
        new="implode(' ', $messages->all())",
        test_file=staff,
        filter='test_the_four_excluded_sites_are_untouched',
    )))

    # MIS-AIMED FIRST TIME, AND THE DISAGREEMENT WAS RIGHT. This was written as a new METHOD
    # carrying a `first()` and declared CAUGHT; it SURVIVED, correctly -- the excluded-sites
    # assertion asks about four named methods and a fifth method is none of them. The pair below
    # is what the claim actually needs: a second site INSIDE an excluded method is caught by the
    # count in that assertion, and a site in an UNNAMED method is caught by the per-file count in
    # its sibling. Keeping both means neither test is credited with the other's coverage.
    cases.append((CAUGHT, Mutation(
        name='excluded sites / an excluded method gains a SECOND first() site',
        path='app/Http/Controllers/UserController.php',
        old='    public function editprofile(Request $request)\n    {',
        new='    public function editprofile(Request $request)\n    {\n        if (false) { $messages = null; return $messages->first(); }',
        test_file=staff,
        filter='test_the_four_excluded_sites_are_untouched',
    )))

    # AND THIS ONE HAD TO BE RE-AIMED TWICE, WHICH IS ITSELF THE FINDING. The per-file count is
    # keyed on `$messages->first())` -- WITH the closing paren -- so it counts `first()` used as
    # the last argument of a call, i.e. a REFUSAL SITE, and not every mention of the method. A
    # bare `return $messages->first();` is invisible to it and that is correct: it is a census of
    # refusals, not of a method name. The mutation below is the shape a real new refusal site has,
    # and it is caught twice over -- the `getMessageBag()` premise rises from 4 to 5, and the
    # `first()` count from 3 to 4.
    cases.append((CAUGHT, Mutation(
        name='owned-file counts / a NEW REFUSAL SITE in an unnamed method is caught by the per-file count',
        path='app/Http/Controllers/UserController.php',
        old='    public function editprofile(Request $request)',
        new="    public function anotherRefusalSite()\n    {\n        $messages = \\Validator::make([], [])->getMessageBag();\n\n        return redirect()->back()->with('error', $messages->first());\n    }\n\n    public function editprofile(Request $request)",
        test_file=staff,
        filter='test_each_owned_controller_carries_the_join_at_exactly_the_repaired_sites',
    )))

    cases.append((CAUGHT, Mutation(
        name='excluded sites / the STATED REASON stops being true (a password site gains withErrors)',
        path='app/Http/Controllers/StoreController.php',
        old="$messages->first()",
        new="$messages->first())->withErrors($validator",
        test_file=staff,
        filter='test_the_four_excluded_sites_are_untouched',
    )))

    # ---------------------------------------------------------------------------------------
    # SecurityLogInventoryTest -- 358 rows, keyed on `app/path.php:line` in a DOCUMENT until
    # 2026-12-01. It had a repair tool and the tool was simply not run; the habit failed twice in
    # one day, once on a comment-only change.
    # ---------------------------------------------------------------------------------------
    logs = 'tests/Feature/Security/SecurityLogInventoryTest.php'

    cases.append((SURVIVE, Mutation(
        name='log inventory / 22 lines of comment above a logged line',
        path='app/Services/ProductStockService.php',
        old='class ProductStockService\n{',
        new='class ProductStockService\n{\n' + COMMENT_BLOCK,
        test_file=logs,
        filter='test_the_observability_inventory_matches_the_source',
    )))

    cases.append((CAUGHT, Mutation(
        name='log inventory / a logged line is DELETED',
        path='app/Services/ProductStockService.php',
        # NOT the `Stock decremented below zero` message: it occurs TWICE in this file -- one of
        # the 13 identical-message groups -- so the harness refused the anchor and said so instead
        # of reporting a survivor. That is guard 1 doing its job on a real duplicate.
        old="'Warehouse sourcing was not recorded for a stock decrement'",
        new="'Warehouse sourcing was not recorded for a stock decrement, deleted'",
        test_file=logs,
        filter='test_the_observability_inventory_matches_the_source',
    )))

    # THE DIRECTION THE OLD KEY COULD NOT SEE AT ALL. Under `file:line` the key was the same
    # before and after a reworded message, so both diffs found nothing and the document went on
    # describing a message that no longer existed. The document's own notes complained about
    # exactly this ("a paraphrase passes SecurityLogInventoryTest, which keys on file:line").
    cases.append((CAUGHT, Mutation(
        name='log inventory / a message is REWORDED in the code (invisible to the old key)',
        path='app/Services/ProductStockService.php',
        old="'Could not flush the model cache after a stock change'",
        new="'Could not clear the model cache after a stock change'",
        test_file=logs,
        filter='test_the_observability_inventory_matches_the_source',
    )))

    cases.append((CAUGHT, Mutation(
        name='log inventory / a NEW logged line appears',
        path='app/Services/ProductStockService.php',
        old='class ProductStockService\n{',
        new="class ProductStockService\n{\n    public function anUndocumentedSignal(): void\n    {\n        \\Log::critical('an undocumented security signal with no stated destination');\n    }\n",
        test_file=logs,
        filter='test_the_observability_inventory_matches_the_source',
    )))

    cases.append((CAUGHT, Mutation(
        name='log inventory / a hand-edited (n of m) ordinal',
        path='docs/security/P01-OBSERVABILITY-INVENTORY.md',
        old='| `app/Http/Controllers/PaymentCallbackController.php` (2 of 4) | Paytm plan callback refused at the intent. |',
        new='| `app/Http/Controllers/PaymentCallbackController.php` (4 of 4) | Paytm plan callback refused at the intent. |',
        test_file=logs,
        filter='test_the_declared_ordinals_match_the_row_order',
    )))

    cases.append((CAUGHT, Mutation(
        name='log inventory / a level heading drifts from its row count',
        path='docs/security/P01-OBSERVABILITY-INVENTORY.md',
        old='### `warning` — ',
        new='### `warning` — 9999 lines, was ',
        test_file=logs,
        filter='test_each_level_heading_states_the_number_of_rows_beneath_it',
    )))

    wrong: list[str] = []

    for expected, mutation in cases:
        buffer = io.StringIO()

        with contextlib.redirect_stdout(buffer):
            run([mutation])

        output = buffer.getvalue()

        if '!!' in output:
            verdict = 'PROVES NOTHING'
        elif '  CAUGHT  ' in output:
            verdict = CAUGHT
        elif '  SURVIVED ' in output:
            verdict = SURVIVE
        else:
            verdict = 'UNREADABLE'

        ok = verdict == expected
        print(f'  {"ok  " if ok else "WRONG"}  expected {expected:<8} got {verdict:<14} {mutation.name}')

        if not ok:
            wrong.append(f'{mutation.name}: expected {expected}, got {verdict}')
            for line in output.splitlines():
                if line.strip():
                    print('           | ' + line)

    print()

    if wrong:
        print('DISAGREEMENTS: ' + '; '.join(wrong))
        return 1

    print(f'ALL {len(cases)} MUTATIONS AGREED WITH THEIR DECLARED VERDICT')

    return 0


if __name__ == '__main__':
    sys.exit(main())
