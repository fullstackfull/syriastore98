<?php

namespace Tests\Feature\Documentation;

use App\Models\User;
use App\Support\Docs\DocumentationEditorialAccess;
use App\Support\Docs\DocumentationReviewHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * OWNER RULING `I10` + `I19` — DELEGATION, REVIEWER PERMISSIONS, AND A VERSION HISTORY.
 * =================================================================================================
 *
 * > `I10` / `I19` — Implement the documentation editorial workflow, **role-based reviewer
 * > permissions, delegation and version history**. The owner will assign actual people later. **Do
 * > not invent named personnel.**
 *
 * `PHASE-03-DOCS-EDITORIAL-WORKFLOW.md` §7 carried all three as owner questions and said exactly
 * what the third needed: *"Doing so needs a permission seeded in `Utility.php`, which is a decision
 * about who may read unreleased platform content."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE ONE THING THIS FILE EXISTS TO PROVE: THE GATE IS A CONJUNCTION.
 *
 * The seeded permission on its own must grant NOTHING, because the workflow document's reason for
 * gating on identity is still true — *"A merchant creates their own roles through the product, so
 * any permission name is substantially self-assignable."* A merchant can mint a role, tick
 * `Review Documentation` and grant it to themselves, so a gate on the permission alone would hand
 * every merchant on the platform the right to read the platform's unreleased content.
 *
 * **SO ALL FOUR COMBINATIONS ARE DRIVEN, NOT THE TWO THAT LOOK INTERESTING.** Testing only
 * "permission + delegation = yes" and "neither = no" would pass for an implementation that checks
 * either one. The two middle cases are the test:
 *
 *     permission  delegation  expected
 *     ----------  ----------  --------
 *     no          no          refused
 *     YES         no          **refused** -- the self-assignable half alone
 *     no          YES         **refused** -- the operator-written half alone
 *     YES         YES         admitted
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE HANDLER IS CALLED DIRECTLY FOR EVERY REFUSAL.
 *
 * CLAUDE.md: *"A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP
 * TEST. The middleware answers 403 and the handler is never reached, so the route returns 403
 * whether or not the handler checks anything"* — and `GAP-307` found a real gate admitting a
 * `Customer` typed `super admin` behind exactly that. Here the hazard has an extra edge: the
 * middleware and the handler call the SAME predicate, so an HTTP 403 cannot tell which refused, and
 * a handler that checked nothing would look identical.
 */
class DocumentationDelegationTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** An article that exists in both languages in the shipped corpus. */
    private const CATEGORY = 'getting-started';
    private const ARTICLE = 'create-your-account';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    private function operator(): User
    {
        $operator = $this->makePlatformAdmin(['name' => 'Platform Operator']);
        $this->makeStore($operator, ['default_language' => 'en']);

        (new User)->flushCache();
        Cache::forget('admin_details');

        return User::find($operator->id);
    }

    /** A merchant, optionally holding one or both of the seeded documentation permissions. */
    private function candidate(array $permissions = []): User
    {
        [$merchant] = $this->makeTenant();

        foreach ($permissions as $permission) {
            $this->grantPermission($merchant, $permission);
        }

        (new User)->flushCache();
        Cache::forget('admin_details');

        return User::find($merchant->id);
    }

    // ---------------------------------------------------------------------------------------------
    // premises
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_premise_both_tables_and_the_shipped_article_exist(): void
    {
        $this->assertTrue(Schema::hasTable('documentation_reviewers'),
            'The delegation table is absent, so the gate fails closed and every "admitted" case '
            . 'below would be measuring the operator limb only.');

        $this->assertTrue(Schema::hasTable('documentation_review_records'));

        $this->assertNotNull(
            DocumentationReviewHistory::revisionOf('en', self::CATEGORY, self::ARTICLE),
            'The article this file records decisions about does not exist in English, so '
            . 'DocumentationReviewHistory::record() would refuse for a reason that has nothing to '
            . 'do with the gate.'
        );

        $this->assertNotNull(
            DocumentationReviewHistory::revisionOf('ar', self::CATEGORY, self::ARTICLE),
            'The same article does not exist in Arabic, so the per-locale delegation cases below '
            . 'cannot distinguish a locale refusal from a missing file.'
        );
    }

    /**
     * BOTH PERMISSION NAMES ARE SEEDED, so a role can actually hold them.
     *
     * `Utility::addNewData()` is the only host mechanism that creates a `Permission` row, and
     * CLAUDE.md records what happens without it: *"a permission absent from here cannot exist in a
     * from-source database, which means it can never be granted to any role through the UI and every
     * gated route above is a permanent 403."* This asserts the seeding rather than the list, by
     * granting each name to a real role and reading `isAbleTo()` back.
     */
    #[Test]
    public function test_premise_both_reviewer_permissions_can_be_held(): void
    {
        $holder = $this->candidate([
            DocumentationEditorialAccess::PERMISSION_REVIEW,
            DocumentationEditorialAccess::PERMISSION_APPROVE,
        ]);

        $this->assertTrue($holder->isAbleTo(DocumentationEditorialAccess::PERMISSION_REVIEW),
            'A role could not be given `' . DocumentationEditorialAccess::PERMISSION_REVIEW
            . '`. A permission with no row can be held by nobody, so the whole delegation feature '
            . 'would be a permanent refusal.');

        $this->assertTrue($holder->isAbleTo(DocumentationEditorialAccess::PERMISSION_APPROVE));

        /* AND `isAbleTo()` IS THE QUESTION, NEVER `can()`. CLAUDE.md: `permissions_as_gates` is
           false, so `$user->can()` is ALWAYS false and a gate written with it refuses everybody. */
        $this->assertFalse($holder->can(DocumentationEditorialAccess::PERMISSION_REVIEW),
            'Premise: `can()` is still always false here. If it ever starts answering, a gate '
            . 'written with it would silently begin to work and this codebase\'s rule would change.');
    }

    // ---------------------------------------------------------------------------------------------
    // the conjunction -- all four combinations
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_neither_half_alone_admits_anybody_and_both_together_do(): void
    {
        $operator = $this->operator();

        $neither = $this->candidate();
        $permissionOnly = $this->candidate([DocumentationEditorialAccess::PERMISSION_REVIEW]);
        $delegationOnly = $this->candidate();
        $both = $this->candidate([DocumentationEditorialAccess::PERMISSION_REVIEW]);

        DocumentationEditorialAccess::delegate((int) $delegationOnly->id, DocumentationEditorialAccess::LOCALE_ANY, $operator);
        DocumentationEditorialAccess::delegate((int) $both->id, DocumentationEditorialAccess::LOCALE_ANY, $operator);

        /* PREMISES, so no row below is refused for a reason other than the one it is named for. */
        $this->assertTrue($permissionOnly->isAbleTo(DocumentationEditorialAccess::PERMISSION_REVIEW),
            'Premise: the permission-only candidate really holds the permission.');
        $this->assertFalse(DocumentationEditorialAccess::hasLiveDelegation((int) $permissionOnly->id),
            'Premise: the permission-only candidate really has no delegation.');
        $this->assertTrue(DocumentationEditorialAccess::hasLiveDelegation((int) $delegationOnly->id),
            'Premise: the delegation-only candidate really has a delegation.');
        $this->assertFalse($delegationOnly->isAbleTo(DocumentationEditorialAccess::PERMISSION_REVIEW),
            'Premise: the delegation-only candidate really lacks the permission.');

        $cases = [
            'neither' => [$neither, false],
            'the permission alone -- the half a merchant can give themselves' => [$permissionOnly, false],
            'the delegation alone -- the half only the operator can write' => [$delegationOnly, false],
            'both' => [$both, true],
            'the platform operator, who needs neither' => [$operator, true],
        ];

        foreach ($cases as $what => [$principal, $expected]) {
            $this->assertSame(
                $expected,
                DocumentationEditorialAccess::allows(User::find($principal->id)),
                'The gate answered wrongly for: ' . $what . '. It is a CONJUNCTION -- a merchant '
                . 'mints their own roles, so `Review Documentation` is substantially '
                . 'self-assignable and must grant nothing on its own; and a delegation must grant '
                . 'nothing without it, or the operator would be handing out access to accounts '
                . 'whose roles nobody checked.'
            );
        }
    }

    /**
     * AND THE SAME FOUR WAYS THROUGH THE REAL SCREEN, because the gate is only half the delivery.
     *
     * The route must admit a delegate and refuse the other three; over HTTP a delegate landing on
     * the editorial list is the only evidence that the middleware swap actually happened.
     */
    #[Test]
    public function test_the_editorial_screen_admits_a_delegate_and_refuses_the_three_others(): void
    {
        $operator = $this->operator();

        $permissionOnly = $this->candidate([DocumentationEditorialAccess::PERMISSION_REVIEW]);
        $delegationOnly = $this->candidate();
        $both = $this->candidate([DocumentationEditorialAccess::PERMISSION_REVIEW]);

        DocumentationEditorialAccess::delegate((int) $delegationOnly->id, DocumentationEditorialAccess::LOCALE_ANY, $operator);
        DocumentationEditorialAccess::delegate((int) $both->id, DocumentationEditorialAccess::LOCALE_ANY, $operator);

        $admitted = $this->actingAs(User::find($both->id))->get('/platform/documentation');

        $admitted->assertOk();
        $admitted->assertSee('ss-docs-editorial-list-end', false);

        foreach (['the permission alone' => $permissionOnly, 'the delegation alone' => $delegationOnly] as $what => $principal) {
            $this->assertSame(403,
                $this->actingAs(User::find($principal->id))->get('/platform/documentation')->status(),
                'The editorial screen admitted a principal with ' . $what . '.');
        }
    }

    /**
     * `J47`'s POSTURE ONE SURFACE OVER: A DELEGATE DOES NOT SEE WHO ELSE IS DELEGATED.
     *
     * Who else may read the platform's unreleased content is the operator's business. A reviewer who
     * could read that list would learn the names of their colleagues on the platform's side, and the
     * form would let them delegate onward.
     *
     * ASSERTED ON BOTH SIDES OF THE BOUNDARY: the controller passes an empty list to a delegate, AND
     * the delegate's rendered page carries neither the other reviewer's name nor the form. An
     * assertion on only the view would pass against a controller that handed the data over.
     */
    #[Test]
    public function test_a_delegate_sees_neither_the_other_delegations_nor_the_delegation_form(): void
    {
        $operator = $this->operator();

        $other = $this->candidate();
        $other->name = 'Zq Other Reviewer';
        $other->save();
        (new User)->flushCache();

        $delegate = $this->candidate([DocumentationEditorialAccess::PERMISSION_REVIEW]);

        DocumentationEditorialAccess::delegate((int) $other->id, 'ar', $operator, 'reviews the Arabic');
        DocumentationEditorialAccess::delegate((int) $delegate->id, DocumentationEditorialAccess::LOCALE_ANY, $operator);

        /* THE OPERATOR'S CONTROL, FIRST: the name and the form ARE on their screen, so the absences
           below are the boundary and not a section that renders for nobody. */
        $operatorScreen = (string) $this->actingAs($operator)->get('/platform/documentation')->getContent();

        $this->assertStringContainsString('Zq Other Reviewer', $operatorScreen,
            'The operator cannot see who is delegated, so the delegation record is written and '
            . 'shown to nobody.');
        $this->assertStringContainsString('Delegate review', $operatorScreen,
            'The operator has no delegation form.');

        $delegateScreen = (string) $this->actingAs(User::find($delegate->id))
            ->get('/platform/documentation')->getContent();

        $this->assertStringContainsString('ss-docs-editorial-list-end', $delegateScreen,
            'Premise: the delegate reached the editorial list, or the absences below are vacuous.');

        $this->assertStringNotContainsString('Zq Other Reviewer', $delegateScreen,
            'A delegated reviewer can read the name of another reviewer on the platform\'s side.');

        $this->assertStringNotContainsString('Delegate review', $delegateScreen,
            'A delegated reviewer is shown the delegation form, so they could delegate onward -- '
            . 'which would make the audit of who may read unreleased content a chain nobody '
            . 'reviewed.');
    }

    // ---------------------------------------------------------------------------------------------
    // the locale half of a delegation
    // ---------------------------------------------------------------------------------------------

    /**
     * AN ARABIC REVIEWER CANNOT OPEN AN ENGLISH DRAFT, AND THE DRIVER IS THE APPLICATION LOCALE.
     *
     * §3.1's second blank role is *"Arabic reviewer: a native Arabic reader. Approves the Arabic
     * text of an article before it is published"* — so a delegation that could not say "the Arabic
     * only" would make that role unexpressible, which is the whole point of building the mechanism
     * before the people are chosen.
     *
     * THE GATE IS ASKED DIRECTLY WITH EACH LOCALE, because the HTTP path resolves the locale from
     * the session and driving it that way would be testing `SetLocate` rather than the delegation.
     */
    #[Test]
    public function test_a_delegation_for_one_language_does_not_cover_the_other(): void
    {
        $operator = $this->operator();
        $arabicOnly = $this->candidate([DocumentationEditorialAccess::PERMISSION_REVIEW]);

        DocumentationEditorialAccess::delegate((int) $arabicOnly->id, 'ar', $operator);

        $principal = User::find($arabicOnly->id);

        $this->assertTrue(DocumentationEditorialAccess::allows($principal, 'ar'),
            'An Arabic reviewer cannot read the Arabic.');

        $this->assertFalse(DocumentationEditorialAccess::allows($principal, 'en'),
            'An Arabic-only reviewer can open the English drafts. A delegation for one language '
            . 'must not cover the other, or the Arabic-reviewer role cannot be expressed at all.');

        /* AND THE SCREEN STILL ADMITS THEM, which is the deliberate asymmetry: the middleware asks
           "any live delegation" so the LIST renders, and the per-article handler narrows. A reviewer
           who could not open the list could not find the Arabic article to review. */
        $this->assertTrue(DocumentationEditorialAccess::allows($principal),
            'An Arabic-only reviewer is refused the editorial LIST, so they cannot reach the '
            . 'articles their delegation covers.');

        /* A REGIONAL TAG RESOLVES TO ITS LANGUAGE. `TimelineMoment` asks Carbon for `ar_SY`
           precisely because a Syrian reader needs it, so that spelling reaches this gate through
           an application locale. */
        $this->assertTrue(DocumentationEditorialAccess::allows($principal, 'ar_SY'),
            '`ar_SY` was not read as the Arabic delegation. That spelling is what this application '
            . 'uses for a Syrian reader.');
    }

    /** A WILDCARD DELEGATION COVERS BOTH, which is the other half of the same rule. */
    #[Test]
    public function test_a_delegation_for_both_languages_covers_each_one(): void
    {
        $operator = $this->operator();
        $anyLanguage = $this->candidate([DocumentationEditorialAccess::PERMISSION_REVIEW]);

        DocumentationEditorialAccess::delegate((int) $anyLanguage->id, DocumentationEditorialAccess::LOCALE_ANY, $operator);

        $principal = User::find($anyLanguage->id);

        foreach (['ar', 'en'] as $locale) {
            $this->assertTrue(DocumentationEditorialAccess::allows($principal, $locale),
                'A both-languages delegation did not cover ' . $locale . '.');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // revocation
    // ---------------------------------------------------------------------------------------------

    /**
     * REVOKING TAKES THE ACCESS AWAY AND KEEPS THE RECORD.
     *
     * `CTRL-004`'s shape applied here: who could read the platform's unreleased content, and between
     * which dates, is the question asked after a leak, and a delete answers it with silence.
     */
    #[Test]
    public function test_revoking_removes_the_access_and_keeps_the_row(): void
    {
        $operator = $this->operator();
        $reviewer = $this->candidate([DocumentationEditorialAccess::PERMISSION_REVIEW]);

        $id = DocumentationEditorialAccess::delegate((int) $reviewer->id, DocumentationEditorialAccess::LOCALE_ANY, $operator);

        $this->assertTrue(DocumentationEditorialAccess::allows(User::find($reviewer->id)),
            'Premise: the delegation worked before it was revoked.');

        $this->assertTrue(DocumentationEditorialAccess::revoke((int) $id, $operator));

        $this->assertFalse(DocumentationEditorialAccess::allows(User::find($reviewer->id)),
            'A revoked delegation still admits its reviewer.');

        $row = DB::table('documentation_reviewers')->where('id', $id)->first();

        $this->assertNotNull($row,
            'Revoking DELETED the row. Who could read unreleased content and between which dates '
            . 'is the question asked after a leak, and a delete answers it with silence.');

        $this->assertNotNull($row->revoked_at, 'The revoked row is not stamped.');
        $this->assertSame((int) $operator->id, (int) $row->revoked_by);

        /* REVOKING TWICE IS NOT AN ERROR AND NOT A SECOND ROW: the second call answers false. */
        $this->assertFalse(DocumentationEditorialAccess::revoke((int) $id, $operator));
        $this->assertSame(1, DB::table('documentation_reviewers')->count());
    }

    /** DELEGATING TWICE REUSES THE LIVE GRANT RATHER THAN ADDING ONE. */
    #[Test]
    public function test_delegating_twice_does_not_create_a_second_live_grant(): void
    {
        $operator = $this->operator();
        $reviewer = $this->candidate([DocumentationEditorialAccess::PERMISSION_REVIEW]);

        $first = DocumentationEditorialAccess::delegate((int) $reviewer->id, 'ar', $operator, 'first note');
        $second = DocumentationEditorialAccess::delegate((int) $reviewer->id, 'ar', $operator, 'second note');

        $this->assertSame($first, $second,
            'A second delegation for the same user and locale created a new row. The identity is '
            . '(reviewer, locale, revoked_at) and MySQL treats each NULL as distinct, so a unique '
            . 'index cannot enforce this and the writer has to.');

        $this->assertSame(1, DB::table('documentation_reviewers')->whereNull('revoked_at')->count());

        $this->assertSame('second note',
            DB::table('documentation_reviewers')->where('id', $first)->value('note'),
            'The existing grant\'s note was not refreshed.');
    }

    /** A USER ID NOBODY HAS IS REFUSED, and nothing is stored. */
    #[Test]
    public function test_delegating_to_a_user_that_does_not_exist_is_refused(): void
    {
        $operator = $this->operator();

        $absent = (int) DB::table('users')->max('id') + 1000;

        $this->assertNull(DocumentationEditorialAccess::delegate($absent, 'ar', $operator));
        $this->assertSame(0, DB::table('documentation_reviewers')->count());

        $this->actingAs($operator)->post('/platform/documentation/delegate', [
            'action' => 'grant',
            'reviewer_id' => $absent,
            'locale' => 'ar',
        ])->assertSessionHas('error', __('No user has that identifier, so no delegation was made.'));

        $this->assertSame(0, DB::table('documentation_reviewers')->count());
    }

    // ---------------------------------------------------------------------------------------------
    // the version history
    // ---------------------------------------------------------------------------------------------

    /**
     * A DECISION IS RECORDED AGAINST A REVISION, AND A LATER EDIT MAKES IT STALE.
     *
     * This is the whole reason the history is a table rather than a `status:` line. The article file
     * is copied aside, edited, the staleness asserted, and restored — because the claim cannot be
     * tested without changing the text, and the corpus is the shipped product.
     */
    #[Test]
    public function test_an_approval_goes_stale_when_the_text_changes(): void
    {
        $operator = $this->operator();

        /* THE REAL FILE, RESOLVED THROUGH THE LIBRARY. `resources/docs/en/<category>/<slug>.md`
           does not exist: the corpus carries ordering prefixes that the library strips, so the file
           is `01-getting-started/01-create-your-account.md`. Building the path by hand is the bug
           this test's own premise case found in `revisionOf()`. */
        $path = \App\Support\Docs\DocumentationLibrary::pathOf('en', self::CATEGORY, self::ARTICLE);

        $this->assertNotNull($path, 'The article file could not be resolved, so nothing below is '
            . 'measuring a revision.');

        $original = (string) file_get_contents($path);

        try {
            $this->assertNotNull(
                DocumentationReviewHistory::record('en', self::CATEGORY, self::ARTICLE,
                    DocumentationReviewHistory::APPROVED, $operator, 'reads well'),
                'The decision was not recorded at all.'
            );

            $this->assertTrue(
                DocumentationReviewHistory::approvesCurrentText('en', self::CATEGORY, self::ARTICLE),
                'An approval recorded a moment ago does not cover the current text.'
            );

            /* ONE BYTE IS ENOUGH, because the record is a hash of the file. A trailing newline is
               the smallest edit that leaves the article renderable and parseable. */
            file_put_contents($path, $original . "\n");

            $this->assertFalse(
                DocumentationReviewHistory::approvesCurrentText('en', self::CATEGORY, self::ARTICLE),
                'The approval still covers the text after it changed. A `status:` line cannot '
                . 'express this, which is why the record stores a content hash -- and without it a '
                . 'screen would credit an approval to wording nobody reviewed.'
            );

            $history = DocumentationReviewHistory::forArticle(self::CATEGORY, self::ARTICLE);

            $this->assertCount(1, $history);
            $this->assertFalse($history[0]['is_current'],
                'The history entry is not flagged stale, so the screen cannot tell a reader that '
                . 'the approval is out of date.');
            $this->assertSame('reads well', $history[0]['note']);
            $this->assertSame($operator->name, $history[0]['reviewer_name'],
                'The record does not name who decided. The name is denormalised precisely so it '
                . 'still says so when the account is gone.');
        } finally {
            /* RESTORED WHATEVER HAPPENS. The corpus is the shipped product and a test that leaves
               a byte behind would change what every other documentation test measures. */
            file_put_contents($path, $original);
        }

        $this->assertSame($original, (string) file_get_contents($path),
            'The article file was not restored, so this test has changed the shipped corpus.');
    }

    /**
     * `approvesCurrentText()` IS THREE-VALUED, and the third value is the one a boolean loses.
     *
     * "Nobody has looked at this" and "a reviewer asked for changes" are the two states a person
     * about to publish most needs to tell apart.
     */
    #[Test]
    public function test_no_decision_and_a_refusal_are_different_answers(): void
    {
        $operator = $this->operator();

        $this->assertNull(
            DocumentationReviewHistory::approvesCurrentText('en', self::CATEGORY, self::ARTICLE),
            'With nothing recorded the answer must be null -- "nobody has looked at this" -- and '
            . 'not false, which means "somebody looked and it is not approved".'
        );

        DocumentationReviewHistory::record('en', self::CATEGORY, self::ARTICLE,
            DocumentationReviewHistory::CHANGES_REQUESTED, $operator, 'step 3 is wrong');

        $this->assertFalse(
            DocumentationReviewHistory::approvesCurrentText('en', self::CATEGORY, self::ARTICLE),
            'A recorded request for changes must answer false, not null.'
        );
    }

    /** A DECISION ABOUT A LANGUAGE THE ARTICLE IS NOT WRITTEN IN IS REFUSED, not stored as a guess. */
    #[Test]
    public function test_a_decision_about_a_missing_translation_is_refused(): void
    {
        $operator = $this->operator();

        $this->assertNull(
            DocumentationReviewHistory::record('en', self::CATEGORY, 'an-article-nobody-wrote',
                DocumentationReviewHistory::APPROVED, $operator),
            'A decision was recorded about an article that does not exist. record() hashes the '
            . 'file itself, so there was nothing to hash.'
        );

        $this->assertSame(0, DB::table('documentation_review_records')->count());
    }

    /**
     * A PATH OUTSIDE THE CORPUS ANSWERS NULL — AND IT IS A MISS RATHER THAN A REFUSAL.
     *
     * `$category` and `$slug` arrive from a route, so this is the case that matters. The mechanism
     * changed while this file was being written and the new one is stronger:
     * `DocumentationLibrary::pathOf()` globs the corpus and compares `slugOf(basename(...))`, so
     * every candidate path came out of `glob()` inside `base_path(ROOT)` and the request bytes
     * decide only which of those paths MATCHES. Nothing is concatenated, so there is no path to
     * confine.
     *
     * The first draft built the path and then asked `realpath()` where it had landed. That is the
     * weaker form — CLAUDE.md records a `..` that *"leaves the application and comes back in by its
     * own directory name"* defeating a lexical collapse, and a `realpath()` check is one
     * implementation detail away from that class of problem. `slugOf()` additionally strips every
     * character that is not `[A-Za-z0-9-]`, so a dot cannot survive into a comparison at all.
     *
     * The OUTCOME is identical and the assertions are unchanged, which is why they are kept: what
     * a caller can observe is "null", and that is the contract this pins.
     */
    #[Test]
    public function test_a_revision_outside_the_corpus_is_refused(): void
    {
        foreach ([
            '../../../composer' => ['en', '../../..', 'composer'],
            'an absolute escape' => ['en', '/etc', 'passwd'],
            'a traversal in the slug' => ['en', self::CATEGORY, '../../../../composer'],
            'an encoded traversal' => ['en', self::CATEGORY, '..%2F..%2Fcomposer'],
        ] as $what => [$locale, $category, $slug]) {
            $this->assertNull(
                DocumentationReviewHistory::revisionOf($locale, $category, $slug),
                'A revision was computed for a path outside resources/docs: ' . $what
            );
        }

        /* THE CONTROL: the real article still resolves, so the nulls above are the lookup missing
           and not a resolver that answers null for everything. */
        $this->assertNotNull(DocumentationReviewHistory::revisionOf('en', self::CATEGORY, self::ARTICLE));

        /*
         * AND A TRAVERSAL IN THE **LOCALE** IS NORMALISED RATHER THAN REFUSED, WHICH IS SAFER AND
         * IS THE OPPOSITE OF WHAT THIS TEST FIRST ASSERTED.
         *
         * A case here expected `revisionOf('../../../', …)` to answer null and it answered the real
         * article's hash. Measured, and the code is right: `DocumentationLibrary::resolveLocale()`
         * folds any value to one of the two locales the corpus has directories for, so a traversal
         * in that segment cannot reach a path at all -- it reaches `resources/docs/en`. Refusing
         * would have been the WEAKER behaviour, because then the question "did it escape" would
         * depend on a check rather than on there being nowhere to go.
         *
         * THE WRITE PATH IS NARROWER STILL, and that is asserted rather than assumed: `record()`
         * validates the locale against `DocumentationLibrary::LOCALES` before anything else, so a
         * decision cannot be STORED against a locale the corpus does not have -- which is what
         * stops a normalised read from becoming a mislabelled row.
         */
        $this->assertNotNull(
            DocumentationReviewHistory::revisionOf('../../../', self::CATEGORY, self::ARTICLE),
            'A traversal in the locale segment is expected to normalise to the default locale. If '
            . 'this now answers null, resolveLocale() has changed and the reasoning above needs '
            . 're-reading rather than the assertion flipping.'
        );

        $this->assertNull(
            DocumentationReviewHistory::record('../../../', self::CATEGORY, self::ARTICLE,
                DocumentationReviewHistory::APPROVED, $this->operator()),
            'A decision was STORED against a locale the corpus does not have. The read normalises; '
            . 'the write must refuse, or the row would say a reviewer approved the Arabic when '
            . 'they read the English.'
        );

        $this->assertSame(0, DB::table('documentation_review_records')->count());
    }

    // ---------------------------------------------------------------------------------------------
    // approving is a second grant
    // ---------------------------------------------------------------------------------------------

    /**
     * READING AND SIGNING OFF ARE DIFFERENT GRANTS, driven on the handler directly.
     *
     * §3.1 has a reviewer who reads the Arabic and an approver who merges the change, and they are
     * different rows — so a delegate can be given reading without the authority to record a verdict.
     *
     * CALLED DIRECTLY, because the route's middleware and the handler call the SAME predicate for
     * READING: an HTTP 403 cannot tell which of the two refused, and a handler that checked nothing
     * would look identical.
     */
    #[Test]
    public function test_a_reader_delegate_cannot_record_a_decision_without_the_approve_permission(): void
    {
        $operator = $this->operator();
        $readerOnly = $this->candidate([DocumentationEditorialAccess::PERMISSION_REVIEW]);

        DocumentationEditorialAccess::delegate((int) $readerOnly->id, DocumentationEditorialAccess::LOCALE_ANY, $operator);

        $principal = User::find($readerOnly->id);

        $this->assertTrue(DocumentationEditorialAccess::allows($principal),
            'Premise: this delegate can READ, or the refusal below is about reading.');
        $this->assertFalse(DocumentationEditorialAccess::allowsApproval($principal),
            'A delegate holding only `Review Documentation` may record a decision. Reading and '
            . 'signing off are different grants.');

        $this->actingAs($principal);

        $request = \Illuminate\Http\Request::create('/platform/documentation/review', 'POST', [
            'category' => self::CATEGORY,
            'article' => self::ARTICLE,
            'locale' => 'en',
            'decision' => DocumentationReviewHistory::APPROVED,
        ]);

        try {
            (new \App\Http\Controllers\DocumentationEditorialController)->review($request);
            $this->fail('The review handler admitted a delegate without `Approve Documentation`.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $refusal) {
            $this->assertSame(403, $refusal->getStatusCode());
        }

        $this->assertSame(0, DB::table('documentation_review_records')->count());

        /* THE CONTROL: with the second permission the same delegate IS admitted, so the refusal
           above is that permission and not the handler being broken for everybody. */
        $approver = $this->candidate([
            DocumentationEditorialAccess::PERMISSION_REVIEW,
            DocumentationEditorialAccess::PERMISSION_APPROVE,
        ]);

        DocumentationEditorialAccess::delegate((int) $approver->id, DocumentationEditorialAccess::LOCALE_ANY, $operator);

        $this->assertTrue(DocumentationEditorialAccess::allowsApproval(User::find($approver->id)));

        $this->actingAs(User::find($approver->id))->post('/platform/documentation/review', [
            'category' => self::CATEGORY,
            'article' => self::ARTICLE,
            'locale' => 'en',
            'decision' => DocumentationReviewHistory::APPROVED,
        ])->assertSessionHas('success');

        $this->assertSame(1, DB::table('documentation_review_records')->count());
        $this->assertSame((int) $approver->id,
            (int) DB::table('documentation_review_records')->value('reviewer_id'));
    }

    /**
     * AN ARABIC-ONLY APPROVER CANNOT SIGN OFF THE ENGLISH, which is the locale half on the write.
     */
    #[Test]
    public function test_an_arabic_only_approver_cannot_sign_off_the_english(): void
    {
        $operator = $this->operator();
        $arabic = $this->candidate([
            DocumentationEditorialAccess::PERMISSION_REVIEW,
            DocumentationEditorialAccess::PERMISSION_APPROVE,
        ]);

        DocumentationEditorialAccess::delegate((int) $arabic->id, 'ar', $operator);

        $this->actingAs(User::find($arabic->id))->post('/platform/documentation/review', [
            'category' => self::CATEGORY,
            'article' => self::ARTICLE,
            'locale' => 'en',
            'decision' => DocumentationReviewHistory::APPROVED,
        ])->assertForbidden();

        $this->assertSame(0, DB::table('documentation_review_records')->count(),
            'An Arabic-only approver signed off the English text.');

        /* THE CONTROL: the same principal CAN sign off the Arabic. */
        $this->actingAs(User::find($arabic->id))->post('/platform/documentation/review', [
            'category' => self::CATEGORY,
            'article' => self::ARTICLE,
            'locale' => 'ar',
            'decision' => DocumentationReviewHistory::APPROVED,
        ])->assertSessionHas('success');

        $this->assertSame('ar', DB::table('documentation_review_records')->value('locale'));
    }

    /** A MERCHANT WITH NEITHER GRANT CANNOT RECORD ANYTHING, called directly. */
    #[Test]
    public function test_a_plain_merchant_cannot_record_a_decision(): void
    {
        $this->actingAs($this->candidate());

        $request = \Illuminate\Http\Request::create('/platform/documentation/review', 'POST', [
            'category' => self::CATEGORY,
            'article' => self::ARTICLE,
            'locale' => 'en',
            'decision' => DocumentationReviewHistory::APPROVED,
        ]);

        try {
            (new \App\Http\Controllers\DocumentationEditorialController)->review($request);
            $this->fail('The review handler admitted a plain merchant when called directly. The '
                . 'route middleware would have refused them over HTTP, which is exactly why that '
                . 'test cannot see this.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $refusal) {
            $this->assertSame(403, $refusal->getStatusCode());
        }

        $this->assertSame(0, DB::table('documentation_review_records')->count());
    }

    /** AND A DELEGATE CANNOT DELEGATE ONWARD, called directly for the same reason. */
    #[Test]
    public function test_a_delegate_cannot_delegate_onward(): void
    {
        $operator = $this->operator();
        $delegate = $this->candidate([
            DocumentationEditorialAccess::PERMISSION_REVIEW,
            DocumentationEditorialAccess::PERMISSION_APPROVE,
        ]);
        $target = $this->candidate([DocumentationEditorialAccess::PERMISSION_REVIEW]);

        DocumentationEditorialAccess::delegate((int) $delegate->id, DocumentationEditorialAccess::LOCALE_ANY, $operator);

        $this->actingAs(User::find($delegate->id));

        $request = \Illuminate\Http\Request::create('/platform/documentation/delegate', 'POST', [
            'action' => 'grant',
            'reviewer_id' => $target->id,
            'locale' => DocumentationEditorialAccess::LOCALE_ANY,
        ]);

        try {
            (new \App\Http\Controllers\DocumentationEditorialController)->delegate($request);
            $this->fail('A delegated reviewer delegated onward. Who may read unreleased content is '
                . 'the operator\'s decision, and onward delegation makes its audit a chain nobody '
                . 'reviewed.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $refusal) {
            $this->assertSame(403, $refusal->getStatusCode());
        }

        $this->assertFalse(DocumentationEditorialAccess::hasLiveDelegation((int) $target->id));
    }

    /**
     * A REVIEWER'S NOTE SURVIVES THE WRITE INTACT AND IS ESCAPED WHERE IT IS PRINTED.
     *
     * **THIS TEST EXISTS BECAUSE TWO DOCBLOCKS CLAIMED IT BEFORE IT DID.** `routes/web.php` and
     * `platform/docs/article.blade.php` both said *"DocumentationDelegationTest drives a hostile
     * note to that screen and asserts the escaping"*, and it did not. A docblock naming coverage
     * that does not exist is the same defect as one naming a control that does not exist — this
     * schema's own `merchant_favourite_pages` migration records a `prune()` that *"was NEVER
     * WRITTEN and does not exist"* for the same reason. Found by reviewing my own diff against the
     * reviewer checklist rather than by a ratchet, because no ratchet reads prose about a test.
     *
     * THE WRITE ROUTE DROPS `xss` DELIBERATELY, which is what makes the escaping the control rather
     * than a convenience. `App\Http\Middleware\XSS` deletes `['&lt;', '&gt;', 'javascript',
     * 'alert']` from every string it handles, so a reviewer writing *"the javascript example in
     * step 3 is wrong"* would have the word removed from their own note with nothing anywhere to
     * say it had happened. So BOTH halves are asserted: the note is STORED as typed, and it is
     * ESCAPED on the only screen that prints it.
     */
    #[Test]
    public function test_a_reviewers_note_is_stored_as_typed_and_escaped_where_it_is_printed(): void
    {
        $operator = $this->operator();

        $hostile = 'the javascript alert in step 3 is wrong <script>x</script>';

        $this->actingAs($operator)->post('/platform/documentation/review', [
            'category' => self::CATEGORY,
            'article' => self::ARTICLE,
            'locale' => 'en',
            'decision' => DocumentationReviewHistory::CHANGES_REQUESTED,
            'note' => $hostile,
        ])->assertSessionHas('success');

        $this->assertSame($hostile, DB::table('documentation_review_records')->value('note'),
            'The stored note is not what the reviewer typed. The write route drops `xss` so that '
            . '"the javascript example is wrong" does not store with the word deleted; if the '
            . 'stored value has changed, that exemption has been lost and a reviewer cannot say '
            . 'what is wrong with an article about JavaScript.');

        /* AND ON THE SCREEN THAT PRINTS IT -- the editorial PREVIEW, which is the only reader. */
        $preview = (string) $this->actingAs($operator)
            ->get('/platform/documentation/' . self::CATEGORY . '/' . self::ARTICLE)
            ->getContent();

        $this->assertStringContainsString('ss-docs-review-history-end', $preview,
            'Premise: the review history section rendered, or the assertions below are about a '
            . 'page that does not show the note at all.');

        $this->assertStringContainsString('&lt;script&gt;', $preview,
            'The preview did not escape the reviewer\'s markup, so the prose exemption on the '
            . 'write route has no output encoding behind it.');

        $this->assertStringNotContainsString('<script>x</script>', $preview,
            'The preview printed raw reviewer markup.');

        /* AND THE WORDS THE SANITISER WOULD HAVE EATEN ARE STILL THERE for the reader, which is the
           whole reason the route drops it. */
        $this->assertStringContainsString('the javascript alert in step 3 is wrong', $preview,
            'The reviewer\'s note reached the screen with words missing.');
    }

    // ---------------------------------------------------------------------------------------------
    // no personnel is invented
    // ---------------------------------------------------------------------------------------------

    /**
     * `I19`: *"The owner will assign actual people later. Do not invent named personnel."*
     *
     * Asserted as an absence of data rather than as an absence of code: on a freshly migrated and
     * seeded database, nobody is delegated and no review has been recorded. A seeder, a factory or a
     * default that quietly named somebody would fail here, and the two names the process document
     * leaves blank stay blank.
     */
    #[Test]
    public function test_nothing_in_this_change_names_a_person(): void
    {
        $this->assertSame(0, DB::table('documentation_reviewers')->count(),
            'A delegation exists on a database nobody has delegated on. I19 says the owner assigns '
            . 'the people later and that no personnel is to be invented.');

        $this->assertSame(0, DB::table('documentation_review_records')->count(),
            'A review decision exists that nobody made.');

        /* AND THE PROCESS DOCUMENT'S TWO ROLES ARE STILL UNFILLED, which is the documentary half of
           the same claim: the mechanism exists and the names do not. */
        $process = (string) file_get_contents(
            base_path('docs/development/phase-3/PHASE-03-DOCS-EDITORIAL-WORKFLOW.md')
        );

        $this->assertStringContainsString('NOT YET NAMED', $process,
            'The editorial workflow document no longer records its two roles as unnamed. If a name '
            . 'has been added, it was not added by an engineering change: I19 reserves that to the '
            . 'owner.');
    }
}
