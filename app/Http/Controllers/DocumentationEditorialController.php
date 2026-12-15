<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Docs\DocumentationEditorialAccess;
use App\Support\Docs\DocumentationLibrary;
use App\Support\Docs\DocumentationRenderer;
use App\Support\Docs\DocumentationReviewHistory;
use App\Support\Docs\DocumentationStatus;
use Illuminate\Http\Request;

/**
 * GAP-107 (P03-D-04) — THE DOCUMENTATION CENTRE'S EDITORIAL SURFACE.
 * =================================================================================================
 *
 * The gap: "working documentation exists; an editorial workflow does not". The workflow itself is
 * three front-matter states (`DocumentationStatus`), an enforcement in the library (only
 * `published` is served to a reader) and a written process
 * (`docs/development/phase-3/PHASE-03-DOCS-EDITORIAL-WORKFLOW.md`). This controller is the part a
 * person uses: WHERE IS EVERY ARTICLE IN THE PIPELINE, and CAN I READ THE DRAFT BEFORE I APPROVE IT.
 *
 * WHY THERE IS NO WRITE ACTION HERE, which is the first thing a reader of this file will look for.
 * The content is Markdown in the repository, and the transition between states IS the reviewed
 * commit that changes the `status` line — a record that already carries an author, a timestamp, a
 * diff and a reviewer. A button that rewrote `resources/docs/*.md` would write to a container
 * filesystem that the next deploy replaces, so the approval would be lost with no trace; that is a
 * worse workflow than none. `DocumentationStatus`'s docblock sets this out in full.
 *
 * -------------------------------------------------------------------------------------------------
 * THE GATE IS THE PLATFORM OPERATOR'S IDENTITY, AND EVERY PART OF THAT SENTENCE IS DELIBERATE.
 *
 *   - NOT `@can()` / `$user->can()`. This application runs Laratrust with
 *     `permissions_as_gates => false`, so both are ALWAYS FALSE and a gate written with them
 *     refuses everybody, operator included.
 *
 *   - NOT `isAbleTo('...')` ALONE. There is no super-admin bypass in this codebase: the platform
 *     operator holds no Laratrust role, so `isAbleTo()` refuses the one person who may use this
 *     screen. An authorization check here has to test the operator FIRST.
 *
 *   - NOT A PERMISSION NAME AT ALL, and this is the substantive choice rather than a workaround.
 *     A merchant creates their own roles through the product, so any permission name is
 *     substantially self-assignable; the documentation centre is the PLATFORM's own published
 *     content, not tenant content, and an unpublished article is the platform's unreleased work.
 *     `platform/analytics`, `platform/resources` and `platform/revenue` take `PlatformOperatorOnly`
 *     for exactly this reason and this screen joins them.
 *
 *     A consequence worth stating: the operator cannot DELEGATE documentation review to a
 *     non-operator user today. Doing so needs a real permission seeded in
 *     `Utility.php::$arrPermissions`, because a gate naming an unseeded permission refuses
 *     everybody — and seeding one is a product decision about who may read unreleased content.
 *     That is recorded as an owner question rather than guessed at.
 *
 *     **THAT QUESTION WAS ANSWERED ON 2026-12-02 AND THE PARAGRAPH ABOVE IS KEPT BECAUSE IT WAS
 *     RIGHT TO ASK IT.** `I10`/`I19`: *"Implement the documentation editorial workflow, role-based
 *     reviewer permissions, delegation and version history. The owner will assign actual people
 *     later. Do not invent named personnel."* Both permissions are now seeded and the gate is
 *     `App\Support\Docs\DocumentationEditorialAccess`, whose docblock carries the whole argument.
 *     The short form, because it is the part a reader of THIS file must not miss: **the gate is a
 *     CONJUNCTION, not a permission check.** The paragraph above is still true about a permission
 *     ON ITS OWN — a merchant mints their own roles, so `Review Documentation` is substantially
 *     self-assignable — so what admits a delegate is that permission **AND** an unrevoked row in
 *     `documentation_reviewers`, which only the platform operator can write. Neither half grants
 *     anything alone, and `DocumentationDelegationTest` drives all four combinations.
 *
 *     AND THE ROUTE GATE CHANGED WITH IT. `PlatformOperatorOnly` `abort(403)`s every non-operator
 *     before any handler runs, so it could not stay: a delegate would have been refused before
 *     this class was reached, and every HTTP test would have agreed. The two read routes now carry
 *     `DocumentationEditorialAccessOnly`, whose operator limb is `PlatformOperatorOnly`'s own.
 *
 *   - `UserPolicy::isOperator()` AND NOT A SECOND SPELLING OF IT. It is `strtolower(rtrim($type, ' '))`,
 *     matching MySQL's PAD SPACE: a TRAILING space is ignored by the engine and a LEADING one is
 *     not, so `' super admin'` is a non-operator to the database and must be one here too. A gate
 *     written with `trim()` admits that row.
 *
 * THE CHECK IS IN THE HANDLERS AS WELL AS ON THE ROUTES. `PlatformOperatorOnly` is on both routes;
 * this class checks again. Relying on route grouping alone has failed in this repository before
 * (the pattern SEC-F2 established), and a later edit that moves a route out of the group would
 * otherwise silently open the platform's unpublished content.
 *
 * 403 AND NEVER 401 for a signed-in non-operator: the shipped Flutter client maps any 401 to a
 * forced logout. The anonymous case belongs to `auth`, which runs first and redirects to sign-in.
 */
class DocumentationEditorialController extends Controller
{
    /** Every article, once, with what each language says about it. */
    public function index()
    {
        $this->refuseAnyoneButTheEditorialAudience();

        $rows = DocumentationLibrary::editorialRows();
        $actor = auth()->user();

        /*
         * `I19`. THE REVIEW STATE PER ARTICLE AND LANGUAGE, resolved once per row.
         *
         * THREE-VALUED, because a boolean would make "nobody has looked at this" and "a reviewer
         * asked for changes" the same answer -- which is the distinction a person about to publish
         * most needs. `DocumentationReviewHistory::approvesCurrentText()` has the argument.
         *
         * AND IT IS ABOUT THE CURRENT TEXT, not about the article. An approval recorded against a
         * revision that has since changed reads as NOT approving, so the screen cannot credit an
         * approval to wording nobody reviewed.
         */
        foreach ($rows as $index => $row) {
            $reviewed = [];

            foreach (DocumentationLibrary::LOCALES as $locale) {
                $reviewed[$locale] = $row['locales'][$locale] === null
                    ? null
                    : DocumentationReviewHistory::approvesCurrentText($locale, $row['category'], $row['slug']);
            }

            $rows[$index]['reviewed'] = $reviewed;
        }

        return view('platform.docs.editorial', [
            'rows'   => $rows,
            'counts' => $this->countsByStatus($rows),
            'states' => DocumentationStatus::ALL,
            /*
             * `I19`. THE DELEGATIONS, AND THE OPERATOR'S OWN SECTION IS THE ONLY PLACE THEY APPEAR.
             *
             * A DELEGATE SEES NEITHER THE LIST NOR THE FORM. Who else may read the platform's
             * unreleased content is the operator's business, and a reviewer who could read the
             * list would learn the names of their colleagues on the platform's side -- which is
             * `J47`'s posture about internal targeting applied to a different internal fact. The
             * view keys both on `canDelegate`, and the test asserts the absence for a delegate.
             */
            'canDelegate' => $actor instanceof User && UserPolicy::isOperator($actor),
            'canApprove' => DocumentationEditorialAccess::allowsApproval($actor),
            'delegations' => $actor instanceof User && UserPolicy::isOperator($actor)
                ? DocumentationEditorialAccess::all()
                : [],
            'reviewLocales' => DocumentationLibrary::LOCALES,
            'delegationLocales' => DocumentationEditorialAccess::LOCALES,
        ]);
    }

    /**
     * One article rendered as a reader would see it, published or not.
     *
     * THE SAME VIEW AS THE PUBLIC PAGE, on purpose: a reviewer approving an article must see what
     * will ship, not an approximation of it. The only difference is the notice, which the view
     * renders when `editorialNotice` is passed and the public controller never passes.
     */
    public function preview(string $category, string $article)
    {
        $locale = DocumentationLibrary::resolveLocale(app()->getLocale() ?: 'en');

        /*
         * `I19`. THE ARTICLE'S OWN LOCALE NARROWS THE GATE, AND IT COMES FROM THE LIBRARY.
         *
         * A delegation can be for the Arabic only -- §3.1's *"Arabic reviewer: a native Arabic
         * reader"* -- so an Arabic reviewer must not be able to open an English draft. The locale
         * is `DocumentationLibrary::resolveLocale()`'s answer about the APPLICATION's locale, which
         * `SetLocate` resolved from the session, the cookie or `users.language`; it is NOT a route
         * segment or a query parameter. CLAUDE.md records a predicate built from caller input as
         * the cause of four separate defects, and here the input would decide which language's
         * drafts a reviewer may read.
         *
         * THE MIDDLEWARE ASKS THE BROADER QUESTION and this asks the narrow one, which is why both
         * run: the middleware admits anybody with any live delegation so the LIST renders, and this
         * refuses a reviewer whose delegation does not cover the article in front of them.
         */
        $this->refuseAnyoneButTheEditorialAudience($locale);

        $row    = DocumentationLibrary::editorialArticle($locale, $category, $article);

        if ($row === null) {
            abort(404);
        }

        return view('platform.docs.article', [
            'locale'     => $locale,
            'article'    => $row,
            'isFallback' => $row['locale'] !== $locale,
            'html'       => DocumentationRenderer::html($row['body']),
            'toc'        => DocumentationRenderer::tableOfContents($row['body']),
            /* THE PUBLISHED projections, not the editorial ones: the sidebar, the related list and
               the pager are a READER's navigation, and offering a reviewer links to other people's
               unfinished drafts would make the preview a second, quieter documentation centre. */
            'related'    => DocumentationLibrary::related($locale, $row),
            'neighbours' => DocumentationLibrary::neighbours($locale, $row),
            'category'   => DocumentationLibrary::category($locale, $row['category']),
            'categories' => DocumentationLibrary::categories($locale),
            /* What makes this page honest. Shown for every state that is not published. */
            'editorialNotice' => DocumentationStatus::isPublic($row['status'])
                ? null
                : DocumentationStatus::label($row['status']),
            /*
             * `I19`. THE REVIEW HISTORY OF THIS ARTICLE, on the page a reviewer reads before
             * deciding -- so "has anybody already asked for changes to this wording" is answered
             * where the question arises rather than one navigation away. Each entry carries whether
             * it is CURRENT: a decision about a revision that has since changed is shown as stale.
             */
            'reviewHistory' => DocumentationReviewHistory::forArticle($category, $article),
            'canApprove' => DocumentationEditorialAccess::allowsApproval(auth()->user(), $row['locale']),
            'reviewDecisions' => DocumentationReviewHistory::DECISIONS,
        ]);
    }

    /**
     * @return array<string, int> how many articles sit in each state, by the English file's status
     *
     * BY THE ENGLISH FILE because English is the fallback locale and is therefore what a reader
     * gets when the Arabic is not published yet; the per-language columns on the screen are where
     * the Arabic state is read. An article with no English file at all is counted by whichever
     * locale has it, so the total always equals the number of rows.
     */
    private function countsByStatus(array $rows): array
    {
        $counts = array_fill_keys(DocumentationStatus::ALL, 0);

        foreach ($rows as $row) {
            $article = $row['locales'][DocumentationLibrary::LOCALES[0]]
                ?? array_values(array_filter($row['locales']))[0]
                ?? null;

            if ($article === null) {
                continue;
            }

            $counts[$article['status']] = ($counts[$article['status']] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * `I19`. RECORD ONE REVIEW DECISION about one revision of one article in one language.
     *
     * THE REVISION IS NOT IN THE REQUEST. `DocumentationReviewHistory::record()` hashes the file on
     * disk itself, so a caller cannot record an approval against a revision that was never there.
     * CLAUDE.md names *"Authenticate a principal, then act entirely on request input"* as the most
     * productive defect class in this codebase, and a posted hash would be exactly that shape with
     * an approval at the end of it.
     *
     * `Approve Documentation` ON TOP OF THE DELEGATION, asked HERE and not only on the route. The
     * route's middleware answers the broader question (may this person reach the editorial surface
     * at all); this asks whether they may sign something off, and the two are different grants
     * because §3.1's reviewer and approver are different rows. CLAUDE.md records that a
     * handler-level check behind an `abort()`ing middleware is invisible to an HTTP test, so the
     * test calls this method directly.
     *
     * AND THE LOCALE IS VALIDATED AGAINST THE LIBRARY'S OWN TWO, then used to narrow the gate: a
     * reviewer delegated for the Arabic cannot sign off the English text.
     */
    public function review(Request $request)
    {
        $this->refuseAnyoneButTheEditorialAudience();

        $validated = $request->validate([
            'category' => 'required|string|max:191',
            'article' => 'required|string|max:191',
            'locale' => 'required|string|in:' . implode(',', DocumentationLibrary::LOCALES),
            'decision' => 'required|string|in:' . implode(',', DocumentationReviewHistory::DECISIONS),
            'note' => 'nullable|string|max:20000',
        ]);

        $locale = (string) $validated['locale'];

        if (! DocumentationEditorialAccess::allowsApproval(auth()->user(), $locale)) {
            abort(403, __('Permission denied.'));
        }

        $recorded = DocumentationReviewHistory::record(
            $locale,
            (string) $validated['category'],
            (string) $validated['article'],
            (string) $validated['decision'],
            auth()->user(),
            $validated['note'] ?? null
        );

        if ($recorded === null) {
            /*
             * THE ONE THING THAT CAN FAIL HERE AFTER VALIDATION: no article file in that language.
             * `record()` refuses rather than storing a hash of nothing, and the message says which
             * half is missing rather than "something went wrong".
             */
            return redirect()->route('platform.documentation.index')
                ->with('error', __('There is no article with that name in that language, so nothing was recorded.'));
        }

        return redirect()->route('platform.documentation.index')->with(
            'success',
            $validated['decision'] === DocumentationReviewHistory::APPROVED
                ? __('Your approval is recorded against this wording. If the text changes, the approval is shown as out of date rather than carried over.')
                : __('Your request for changes is recorded against this wording.')
        );
    }

    /**
     * `I19`. DELEGATE REVIEW TO A USER, OR REVOKE A DELEGATION. THE OPERATOR ONLY.
     *
     * **NO NAME IS INVENTED ANYWHERE IN THIS METHOD.** The ruling says *"The owner will assign
     * actual people later. Do not invent named personnel"*, so this takes a `users.id` the operator
     * typed and an optional note in their own words. There is no default reviewer and no seeded row.
     *
     * THE OPERATOR AND NOT A DELEGATE, which is the one place this surface is deliberately NARROWER
     * than its read gate. A delegate must not be able to delegate onward: who may read the
     * platform's unreleased content is the operator's decision, and onward delegation would make
     * the audit of that decision a chain nobody reviewed. The route carries `PlatformOperatorOnly`
     * and this repeats the test, because `RouteCollection` keys on method+domain+uri and a later
     * declaration of the same pair silently drops the earlier middleware (`GAP-268` found a real
     * instance in `routes/web.php`).
     */
    public function delegate(Request $request)
    {
        $this->refuseAnyoneButTheOperator();

        $validated = $request->validate([
            'action' => 'required|string|in:grant,revoke',
            'reviewer_id' => 'nullable|integer|min:1',
            'delegation_id' => 'nullable|integer|min:1',
            'locale' => 'nullable|string|in:' . implode(',', DocumentationEditorialAccess::LOCALES),
            'note' => 'nullable|string|max:255',
        ]);

        $actor = auth()->user();

        if ((string) $validated['action'] === 'revoke') {
            $done = DocumentationEditorialAccess::revoke((int) ($validated['delegation_id'] ?? 0), $actor);

            return redirect()->route('platform.documentation.index')->with(
                $done ? 'success' : 'error',
                $done
                    ? __('That delegation is revoked. The row is kept, so the record still shows who could read unreleased articles and when.')
                    : __('That delegation no longer exists, or it was already revoked.')
            );
        }

        $delegated = DocumentationEditorialAccess::delegate(
            (int) ($validated['reviewer_id'] ?? 0),
            (string) ($validated['locale'] ?? DocumentationEditorialAccess::LOCALE_ANY),
            $actor,
            $validated['note'] ?? null
        );

        if ($delegated === null) {
            return redirect()->route('platform.documentation.index')
                ->with('error', __('No user has that identifier, so no delegation was made.'));
        }

        return redirect()->route('platform.documentation.index')->with(
            'success',
            __('That user can now read unpublished articles, once they also hold the Review Documentation permission. A delegation on its own grants nothing.')
        );
    }

    /**
     * `I19`. THE PLATFORM OPERATOR, OR A DELEGATED REVIEWER. See `DocumentationEditorialAccess`.
     *
     * A SECOND CHECK BEHIND THE ROUTE'S MIDDLEWARE, not a replacement for it, and it is the same
     * predicate rather than a second spelling of one -- both call
     * `DocumentationEditorialAccess::allows()`, which is the only place the conjunction is written.
     * CLAUDE.md records a second SPELLING of an operator test as how `PlatformOperatorOnly` came to
     * admit `' super admin'` while every other check refused it.
     *
     * WHY BOTH: `RouteCollection::addToCollections()` keys on method+domain+uri, so a later
     * declaration of the same verb and URI replaces the earlier one and silently drops its
     * middleware. Relying on route grouping alone has failed in this repository before.
     *
     * 403 AND NEVER 401 for a signed-in principal who may not pass: the shipped Flutter client maps
     * any 401 to a forced logout. The anonymous case belongs to `auth`, which runs first.
     */
    private function refuseAnyoneButTheEditorialAudience(?string $locale = null): void
    {
        if (! DocumentationEditorialAccess::allows(auth()->user(), $locale)) {
            abort(403, __('Permission denied.'));
        }
    }

    /**
     * The platform operator and nobody else. See the class docblock for every part of this.
     *
     * `instanceof User` FIRST, AND IT IS NOT DECORATION. `UserPolicy::isOperator()` takes `$actor`
     * untyped and reads `$actor->type`, and `customers` HAS a `type` column -- measured, with
     * `'type'` in `Customer::$fillable` (`app/Models/Customer.php:35`), so a registration path
     * that mass-assigns request input decides its value. The remaining step, a `Customer` arriving
     * as `auth()->user()` on this route, needs the DEFAULT guard to be `customers`, which these
     * routes never make it: they sit in the `web` group, carry `auth` with no guard argument, and
     * do not carry `custom.auth`. So against a production request this is HARDENING and not a live
     * hole -- but it is load-bearing wherever the default guard IS `customers`, and that was
     * measured rather than argued: with this line removed and the customers guard made the default
     * (`actingAs($customer, 'customers')`, the shape CLAUDE.md records as hiding guard confusion),
     * the route's own `auth` middleware admitted the Customer and the handler answered HTTP 200
     * with the platform's unpublished content. `EditorialWorkflowGateTest` drives exactly that.
     */
    private function refuseAnyoneButTheOperator(): void
    {
        $user = auth()->user();

        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {
            abort(403, __('Permission denied.'));
        }
    }
}
