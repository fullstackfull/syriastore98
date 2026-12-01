#!/usr/bin/env python3
"""
GAP-105 / P03-D-02 -- the mutation group for the troubleshooting category and its role badges.

Content is harder to falsify than code, and the honest way to do it is to take the content away
rather than to invent a defect. Each row below removes one thing this change added.

 1. THE `audience` PARSE        -- `DocumentationLibrary` stops carrying the field, so every view
    draws nothing. This is the state at HEAD before the change.
 2. THE ARTICLE BADGE           -- the article view's chip removed. The listing keeps its own, so a
    test that only read the category page would pass this.
 3. THE LISTING BADGE           -- the converse of 2.
 4. THE `everyone` EXCLUSION    -- `isNamed()` accepts `everyone`, so every page in the centre
    draws a chip and the structure stops carrying information. THIS SURVIVED FIRST, and what it
    exposed is in the product rather than the test: `labelKeyFor('everyone')` is null and
    `__(null)` renders an EMPTY chip, a styled bordered box with nothing in it, which an
    assertion of the form "neither named label appears" cannot see. The case now asserts that an
    `everyone` article draws NO chip at all.
 5. THE ARABIC LABEL            -- `ar.json`'s row for "For staff" becomes the English text, i.e.
    the "translated to itself" state the Arabic coverage work measured 29 times elsewhere. A test
    asserting only that a chip EXISTS passes this.
 6. THE ROLE SEPARATION         -- the staff article is relabelled `owner`, so the whole category
    is one voice again: exactly the state the traceability row measured ("every article is written
    for the merchant/owner voice"). The category still exists and still has four articles, so
    every other assertion stays green -- this is the mutation the requirement is really about.
 7. THE CODE SAMPLE ITSELF      -- the CSV heading line replaced with prose, so the Arabic page
    has no code to isolate and the bidirectional case is unexercised. THIS ROW WAS FIRST WRITTEN
    AS "remove the fence, keep the indentation" AND SURVIVED: CommonMark renders a four-space
    INDENTED block as `<pre><code>` as well, so the isolation still applied and the mutation had
    not removed anything. Read the renderer, not the source -- which is the same lesson the link
    census learned the hard way.
 8. THE DIRECTION ISOLATION     -- `DocumentationRenderer::isolateCode()`'s `<pre><code>` rule
    neutered, so LTR code sits unisolated inside the RTL Arabic page.
"""

import sys

sys.path.insert(0, __file__.rsplit('/', 1)[0])

from mutate import Mutation, run  # noqa: E402

LIB = 'app/Support/Docs/DocumentationLibrary.php'
AUD = 'app/Support/Docs/DocumentationAudience.php'
RENDER = 'app/Support/Docs/DocumentationRenderer.php'
ARTICLE_VIEW = 'resources/views/platform/docs/article.blade.php'
CATEGORY_VIEW = 'resources/views/platform/docs/category.blade.php'
AR_LANG = 'resources/lang/ar.json'
AR_IMPORT = 'resources/docs/ar/06-troubleshooting/04-an-import-or-export-failed.md'
EN_STAFF = 'resources/docs/en/06-troubleshooting/03-a-colleague-cannot-reach-a-screen.md'

UNIT = 'tests/Unit/Ui/DocumentationAudienceTest.php'
RENDERED = 'tests/Feature/Documentation/TroubleshootingRoleBadgesRenderTest.php'

MUTATIONS = [
    Mutation(
        name='1. the audience parse',
        path=LIB,
        old="            'audience' => DocumentationAudience::of($meta),",
        new="            'audience' => 'everyone',",
        test_file=UNIT,
        filter='test_the_audience_reaches_the_rendered_index_for_both_locales',
    ),
    Mutation(
        name='2. the article badge',
        path=ARTICLE_VIEW,
        old='<span class="ss-ps-tag">{{ __(\\App\\Support\\Docs\\DocumentationAudience::labelKeyFor($article[\'audience\'])) }}</span>',
        new='',
        test_file=RENDERED,
        filter='test_the_staff_article_carries_the_staff_badge',
    ),
    Mutation(
        name='3. the listing badge',
        path=CATEGORY_VIEW,
        old='<span class="ss-ps-tag">{{ __(\\App\\Support\\Docs\\DocumentationAudience::labelKeyFor($entry[\'audience\'])) }}</span>',
        new='',
        test_file=RENDERED,
        filter='test_the_category_listing_shows_both_roles',
    ),
    Mutation(
        name='4. the everyone exclusion',
        path=AUD,
        old="        return $audience === self::OWNER || $audience === self::STAFF;",
        new="        return true;",
        test_file=RENDERED,
        filter='test_an_article_for_everybody_draws_no_role_chip',
    ),
    Mutation(
        name='5. the Arabic label',
        path=AR_LANG,
        old='"For staff": "للعاملين"',
        new='"For staff": "For staff"',
        test_file=UNIT,
        filter='test_only_a_named_role_has_a_label_and_both_labels_are_translated',
    ),
    Mutation(
        name='6. the role separation',
        path=EN_STAFF,
        old='audience: staff',
        new='audience: owner',
        test_file=UNIT,
        filter='test_the_troubleshooting_category_is_separated_by_role_in_both_locales',
    ),
    Mutation(
        name='7. the code sample itself',
        path=AR_IMPORT,
        old='Product Name,Product Slug Name,Main Category Name,Sale Price,Final Price,Product Stock',
        new='the heading line',
        test_file=RENDERED,
        filter='test_the_code_sample_is_direction_isolated_on_the_served_page',
    ),
    Mutation(
        name='8. the direction isolation',
        path=RENDER,
        old="""        $html = str_replace('<pre><code', '<pre dir="ltr"><code dir="ltr"', $html);""",
        new="""        $html = str_replace('<pre><code', '<pre><code', $html);""",
        test_file=RENDERED,
        filter='test_the_code_sample_is_direction_isolated_on_the_served_page',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
