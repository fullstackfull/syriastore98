#!/usr/bin/env python3
"""
GAP-391 / GAP-392 -- the mutation group for the two XSS fixes of 2026-11-30.

Each mutation is the smallest edit that undoes one behaviour, and each is named for the sentence it
is evidence for. This project's rule is "revert the fix and confirm the test fails again", so every
row here is a revert of something this change added, never an invented defect.

GAP-392 -- THE THEME-SETTING VALIDATOR'S SEPARATOR CLASS

  1. THE WHOLE FIX, REVERTED      -- `[\\s/]` back to `\\s` in the event-handler rule. This is the
     one-character difference the finding is about, so if the separator table does not notice it the
     table is decoration.
  2. THE SOLIDUS ALONE            -- `[\\s/]` to `[/]`. Whitespace stops being a separator while the
     solidus starts being one. A test that only drives the new spellings passes this and tells you
     the OLD refusals were never pinned; the five whitespace rows in the provider are there for it.
     THESE TWO ANCHORS WERE RE-POINTED ONCE. They first named the whole round-1 pattern, and round 2
     replaced it -- so the harness reported "anchor appears 0 times -- NOT APPLIED, proves nothing",
     which is the one job it exists for. They now name only the separator class, which is what they
     were ever about.
  3. THE REASON STRING            -- the event-handler rule keeps refusing but under the tag rule's
     wording. "It was refused" is satisfied; "it was refused BY THIS RULE" is not. CLAUDE.md records
     that a refusal asserted without its reason is one of the ways these tests pass for the wrong
     reason, and this is the mutation that shows the difference.
  9. THE TAG-INTERNALS SEGMENT    -- round 2 reverted: `[^>]*` cannot cross a `>`, so the eight
     quoted-value spellings go back to being admitted.
 10. THE OLD BRANCH DROPPED       -- the union loses its second alternative, keeping only HTML5's
     paired-quote model. The eight new spellings stay closed, but TWO values the old segment refused
     become admitted, and one of them composes with a second printed setting into a live handler.
     This is the mutation for "a fix must not remove an accidental safety", and the two rows pinned
     at the end of `quotedAngleBracketProvider()` exist for it.
 11. THE FAIL-CLOSED LINE         -- `checkFreeText()` goes back to `=== 1`, so a value the engine
     gives up on is ADMITTED. The union's nested alternation makes that reachable at ~24.5 KiB, well
     under the 256 KiB value ceiling.

GAP-391 -- THE LANDING-PAGE WRITE ROUTES

  4. ONE WRITE ROUTE UNGATED      -- `POST landingpage` loses its manifest key, which is exactly the
     state the finding found. `ModuleRouteManifest::administrativeRule()` answers null and
     `ModuleAdministrativeRouteGuard` returns `$next` before it reads the user.
  5. THE RULE WEAKENED TO `auth`  -- `POST custom_store` keeps a key but takes the rule that admits
     EVERY signed-in user. Registration is open, so `auth` is not a control on platform content;
     a test that asserts only "the route is classified" passes this.
  6. THE OPERATOR ARM REMOVED     -- `ModuleAdministrativeRouteGuard::isOperator()` stops matching
     `super admin`. Laratrust has no super-admin bypass, so this is a LOCKOUT rather than a
     loosening, and it is the failure the positive control exists for: without that control the
     whole file would still be green against a door that works for nobody.
  7. THE PREMISE INVERTED         -- `$staticAddons` loses `LandingPage`. The module then needs an
     `add_on_managers` row like every other, the routes are absent, and the premise test must say
     so instead of the behavioural cases quietly passing on a 404.
  8. THE COSTLY DIRECTION         -- the PUBLIC newsletter form gated `operator` as well.
     Over-refusal is the way this change could do real damage (the platform's own public endpoints
     refusing visitors), and a structural "the key is not in the administrative table" assertion
     cannot see it, because this mutation puts it there and the structural test is a different test.

     THIS MUTATION FIRST NAMED `GET landing-pages/{slug}` AND SURVIVED, which is the useful half.
     Measured from the route census: that route resolves with an **EMPTY middleware list** -- the
     module declares it outside every group, so it carries no `web`, no session, no CSRF and NOT
     `ModuleAdministrativeRouteGuard`. No manifest key can gate it, so there was nothing for the
     test to catch. `POST join_us/store` declares `['web', 'xss']` and therefore DOES carry the
     guard, so it is the public route where over-refusal is actually possible and where the
     mutation has something to prove.

Run: python3 tests/Support/bin/mutate-gap391-gap392.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

VALIDATOR = 'app/Support/Theme/ThemeSettingValidator.php'
VALIDATOR_TEST = 'tests/Unit/Theme/ThemeSettingValidatorTest.php'

MANIFEST = 'app/Support/ModuleRouteManifest.php'
GUARD = 'app/Http/Middleware/ModuleAdministrativeRouteGuard.php'
PROVIDER = 'app/Providers/PackageServiceProvider.php'
WRITE_TEST = 'tests/Feature/Security/LandingPageWriteRoutesAreOperatorOnlyTest.php'
PUBLIC_TEST = 'tests/Feature/Security/LandingPagePublicReadsStayAnonymousTest.php'

MUTATIONS = [
    Mutation(
        name='1. GAP-392: the separator class reverted to whitespace only',
        path=VALIDATOR,
        old=")[\\s/]on[a-z]+\\s*=~i'",
        new=")\\son[a-z]+\\s*=~i'",
        test_file=VALIDATOR_TEST,
        filter='test_every_separator_html5_accepts_before_an_attribute_name_is_refused',
    ),
    Mutation(
        name='2. GAP-392: the separator class narrowed to the solidus alone',
        path=VALIDATOR,
        old=")[\\s/]on[a-z]+\\s*=~i'",
        new=")[/]on[a-z]+\\s*=~i'",
        test_file=VALIDATOR_TEST,
        filter='test_every_separator_html5_accepts_before_an_attribute_name_is_refused',
    ),
    Mutation(
        name='3. GAP-392: the refusal reason replaced by another rule\'s wording',
        path=VALIDATOR,
        old="=> 'contains an inline event handler attribute (onclick, onerror and similar)',",
        new="=> 'contains an HTML tag that can execute or exfiltrate',",
        test_file=VALIDATOR_TEST,
        filter='test_every_separator_html5_accepts_before_an_attribute_name_is_refused',
    ),
    Mutation(
        name='9. GAP-392 r2: the tag-internals segment reverted to `[^>]*`',
        path=VALIDATOR,
        old='\'~<[a-z](?:(?:[^>"\\x27]|"[^"]*"|\\x27[^\\x27]*\\x27)*|[^>]*)[\\s/]on[a-z]+\\s*=~i\'',
        new="'~<[a-z][^>]*[\\s/]on[a-z]+\\s*=~i'",
        test_file=VALIDATOR_TEST,
        filter='test_a_handler_behind_a_quoted_angle_bracket_is_refused',
    ),
    Mutation(
        name='10. GAP-392 r2: the OLD branch dropped from the union (an accidental refusal removed)',
        path=VALIDATOR,
        old='(?:(?:[^>"\\x27]|"[^"]*"|\\x27[^\\x27]*\\x27)*|[^>]*)',
        new='(?:[^>"\\x27]|"[^"]*"|\\x27[^\\x27]*\\x27)*',
        test_file=VALIDATOR_TEST,
        filter='test_a_handler_behind_a_quoted_angle_bracket_is_refused',
    ),
    Mutation(
        name='11. GAP-392 r2: checkFreeText() stops failing closed on a PCRE error',
        path=VALIDATOR,
        old='\n            if ($matched === false) {\n                return self::ENGINE_GAVE_UP;\n            }\n',
        new='',
        test_file=VALIDATOR_TEST,
        filter='test_a_value_the_engine_cannot_judge_is_refused_rather_than_admitted',
    ),
    Mutation(
        name='4. GAP-391: `POST landingpage` loses its manifest key',
        path=MANIFEST,
        old="        'POST landingpage' => 'operator',\n",
        new='',
        test_file=WRITE_TEST,
        filter='test_a_merchant_cannot_write_the_platforms_landing_page',
    ),
    Mutation(
        name='5. GAP-391: `POST custom_store` weakened from `operator` to `auth`',
        path=MANIFEST,
        old="        'POST custom_store' => 'operator',",
        new="        'POST custom_store' => 'auth',",
        test_file=WRITE_TEST,
        filter='test_a_merchant_cannot_write_the_platforms_landing_page',
    ),
    Mutation(
        name='6. GAP-391: the guard stops recognising the platform operator',
        path=GUARD,
        old="return strtolower(trim((string) $user->type)) === 'super admin';",
        new="return false;",
        test_file=WRITE_TEST,
        filter='test_the_platform_operator_can_still_write_every_one_of_them',
    ),
    Mutation(
        name='8. GAP-391: the PUBLIC newsletter form gated `operator` too (over-refusal)',
        path=MANIFEST,
        old="        'POST custom_store' => 'operator',",
        new="        'POST custom_store' => 'operator',\n        'POST join_us/store' => 'operator',",
        test_file=PUBLIC_TEST,
        filter='test_an_anonymous_visitor_can_still_post_the_public_newsletter_form',
    ),
    Mutation(
        name='7. GAP-391: LandingPage removed from $staticAddons (the premise)',
        path=PROVIDER,
        old="$staticAddons = ['LandingPage', 'LynomiaChat'];",
        new="$staticAddons = ['LynomiaChat'];",
        test_file=WRITE_TEST,
        filter='test_premise_landing_page_resolves_with_the_add_on_managers_table_empty',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
